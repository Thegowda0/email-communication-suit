import type { Env } from "./types";

interface Assignment {
  assigned_agent_id: string | null;
  assigned_team_id: number | null;
}

/**
 * Reserves agent capacity and claims the thread in one D1 batch.
 *
 * The unique reservation token links the presence reservation to the thread
 * update inside the same transaction. A competing inbound event cannot select
 * the same agent using a stale capacity counter after the first reservation.
 */
export async function assignIncomingThread(env: Env, threadId: number, inboxId: number): Promise<Assignment | null> {
  const now = new Date().toISOString();
  const reservationToken = now + ":" + crypto.randomUUID();

  // Manual routing deliberately has no eligible candidate. The inbox's
  // configured mode is authoritative; stale route rows cannot override it.
  const candidate = `SELECT ap.agent_id
    FROM agent_presence ap
    JOIN inboxes i ON i.id = ?
    WHERE ap.available = 1
      AND (
        (
          i.routing_mode = 'team'
          AND EXISTS (
            SELECT 1
            FROM inbox_routes r
            JOIN team_members tm ON tm.team_id = r.team_id
              AND tm.agent_id = ap.agent_id AND tm.eligible = 1
            WHERE r.inbox_id = i.id AND r.mode = 'team' AND r.status = 'active'
              AND (
                CASE
                  WHEN tm.max_open_threads > 0 AND ap.max_open_threads > 0
                    THEN MIN(tm.max_open_threads, ap.max_open_threads)
                  WHEN tm.max_open_threads > 0 THEN tm.max_open_threads
                  ELSE ap.max_open_threads
                END = 0
                OR ap.open_thread_count < CASE
                  WHEN tm.max_open_threads > 0 AND ap.max_open_threads > 0
                    THEN MIN(tm.max_open_threads, ap.max_open_threads)
                  WHEN tm.max_open_threads > 0 THEN tm.max_open_threads
                  ELSE ap.max_open_threads
                END
              )
          )
        )
        OR (
          i.routing_mode = 'shared_pool'
          AND (ap.max_open_threads = 0 OR ap.open_thread_count < ap.max_open_threads)
          AND EXISTS (
            SELECT 1
            FROM inbox_routes r
            JOIN agent_pool_members pm ON pm.pool_key = r.pool_key
              AND pm.agent_id = ap.agent_id AND pm.eligible = 1
            WHERE r.inbox_id = i.id AND r.mode = 'shared_pool' AND r.status = 'active'
          )
        )
      )
    ORDER BY
      CASE WHEN (SELECT assignment_strategy FROM inbox_routes
        WHERE inbox_id = i.id AND status = 'active' ORDER BY id LIMIT 1) = 'load_aware'
        THEN ap.open_thread_count END ASC,
      CASE WHEN (SELECT assignment_strategy FROM inbox_routes
        WHERE inbox_id = i.id AND status = 'active' ORDER BY id LIMIT 1) <> 'load_aware'
        THEN COALESCE(ap.last_assigned_at, '') END ASC,
      ap.open_thread_count ASC,
      COALESCE(ap.last_assigned_at, '') ASC,
      ap.agent_id ASC
    LIMIT 1`;

  const reserve = env.DB.prepare(`UPDATE agent_presence
    SET open_thread_count = open_thread_count + 1,
        last_assigned_at = ?,
        reservation_token = ?,
        updated_at = ?
    WHERE agent_id = (${candidate})
      AND EXISTS (SELECT 1 FROM email_threads WHERE id = ? AND assigned_agent_id IS NULL)
    RETURNING agent_id`)
    .bind(now, reservationToken, now, inboxId, threadId);

  const claim = env.DB.prepare(`UPDATE email_threads
    SET assigned_agent_id = (
          SELECT agent_id FROM agent_presence WHERE reservation_token = ? LIMIT 1
        ),
        assigned_team_id = (
          SELECT r.team_id FROM inbox_routes r
          JOIN inboxes i ON i.id = r.inbox_id
          JOIN team_members tm ON tm.team_id = r.team_id
            AND tm.agent_id = (SELECT agent_id FROM agent_presence WHERE last_assigned_at = ? LIMIT 1)
            AND tm.eligible = 1
          WHERE r.inbox_id = ? AND i.routing_mode = 'team'
            AND r.mode = 'team' AND r.status = 'active'
          ORDER BY r.id ASC LIMIT 1
        ),
        updated_at = ?
    WHERE id = ? AND assigned_agent_id IS NULL
      AND EXISTS (SELECT 1 FROM agent_presence WHERE reservation_token = ?)`)
    .bind(reservationToken, reservationToken, inboxId, now, threadId, reservationToken);

  const notify = env.DB.prepare(`INSERT OR IGNORE INTO outbox
    (event_key,event_type,aggregate_type,aggregate_id,payload,status,available_at,created_at)
    SELECT ?, 'thread.assigned', 'thread', t.id,
      json_object('threadId', t.id, 'agentId', t.assigned_agent_id, 'teamId', t.assigned_team_id),
      'pending', ?, ?
    FROM email_threads t
    WHERE t.id = ? AND t.assigned_agent_id = (
      SELECT agent_id FROM agent_presence WHERE last_assigned_at = ? LIMIT 1
    )`)
    .bind(`thread.assigned:${threadId}`, now, now, threadId, reservationToken);

  await env.DB.batch([reserve, claim, notify]);

  const assigned = await env.DB.prepare(`SELECT t.assigned_agent_id, t.assigned_team_id
    FROM email_threads t
    JOIN agent_presence ap ON ap.agent_id = t.assigned_agent_id
    WHERE t.id = ? AND ap.reservation_token = ?`)
    .bind(threadId, reservationToken)
    .first<Assignment>();

  return assigned?.assigned_agent_id ? assigned : null;
}
