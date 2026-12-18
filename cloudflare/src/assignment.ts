import type { Env } from "./types";

interface Assignment {
  assigned_agent_id: string | null;
  assigned_team_id: number | null;
}

/**
 * Atomically claims a thread for one eligible agent. The UPDATE itself selects
 * and writes the agent, so simultaneous inbound requests cannot both claim it.
 * Capacity counters are reconciled from the canonical thread table afterwards.
 */
export async function assignIncomingThread(env: Env, threadId: number, inboxId: number): Promise<Assignment | null> {
  const now = new Date().toISOString();
  const candidate = `SELECT ap.agent_id
    FROM agent_presence ap
    WHERE ap.available = 1
      AND (ap.max_open_threads = 0 OR ap.open_thread_count < ap.max_open_threads)
      AND (
        EXISTS (
          SELECT 1 FROM inbox_routes r
          JOIN team_members tm ON tm.team_id = r.team_id AND tm.agent_id = ap.agent_id AND tm.eligible = 1
          WHERE r.inbox_id = ? AND r.mode = 'team' AND r.status = 'active'
        )
        OR EXISTS (
          SELECT 1 FROM inbox_routes r
          JOIN agent_pool_members pm ON pm.pool_key = r.pool_key AND pm.agent_id = ap.agent_id AND pm.eligible = 1
          WHERE r.inbox_id = ? AND r.mode = 'shared_pool' AND r.status = 'active'
        )
      )
    ORDER BY ap.open_thread_count ASC, ap.last_assigned_at ASC, ap.agent_id ASC
    LIMIT 1`;

  const assigned = await env.DB.prepare(`UPDATE email_threads
    SET assigned_agent_id = (${candidate}),
        assigned_team_id = (
          SELECT r.team_id FROM inbox_routes r
          WHERE r.inbox_id = ? AND r.mode = 'team' AND r.status = 'active'
          ORDER BY r.id ASC LIMIT 1
        ),
        updated_at = ?
    WHERE id = ? AND assigned_agent_id IS NULL
    RETURNING assigned_agent_id, assigned_team_id`)
    .bind(inboxId, inboxId, inboxId, now, threadId)
    .first<Assignment>();

  if (!assigned?.assigned_agent_id) return null;

  await env.DB.batch([
    env.DB.prepare(`UPDATE agent_presence
      SET last_assigned_at = ?,
          open_thread_count = (SELECT COUNT(*) FROM email_threads WHERE assigned_agent_id = ? AND status IN ('open','pending'))
      WHERE agent_id = ?`).bind(now, assigned.assigned_agent_id, assigned.assigned_agent_id),
    env.DB.prepare(`INSERT INTO outbox
      (event_key,event_type,aggregate_type,aggregate_id,payload,status,available_at,created_at)
      VALUES (?,'thread.assigned','thread',?,?, 'pending',?,?)`)
      .bind(`thread.assigned:${threadId}`, threadId, JSON.stringify({ threadId, agentId: assigned.assigned_agent_id, teamId: assigned.assigned_team_id }), now, now),
  ]);
  return assigned;
}
