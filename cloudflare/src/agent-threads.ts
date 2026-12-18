import { json, safeEqual } from "./security";
import type { Env } from "./types";

function authorize(request: Request, env: Env): string | Response {
  const authorization = request.headers.get("authorization") ?? "";
  if (!env.API_BEARER_TOKEN || !safeEqual(authorization, `Bearer ${env.API_BEARER_TOKEN}`)) {
    return json({ error: "unauthorized" }, 401);
  }
  const agentId = (request.headers.get("x-hccs-agent-id") ?? "").trim();
  if (!agentId || agentId.length > 128 || !/^[a-zA-Z0-9._:-]+$/.test(agentId)) {
    return json({ error: "agent_identity_required" }, 401);
  }
  return agentId;
}

export async function listAgentThreads(request: Request, env: Env): Promise<Response> {
  const agentId = authorize(request, env);
  if (agentId instanceof Response) return agentId;
  const url = new URL(request.url);
  const view = url.searchParams.get("view") === "closed" ? "closed" : "assigned";

  const rows = await env.DB.prepare(`
    SELECT t.id, t.customer_email, t.customer_name, t.subject, t.status, t.priority,
           t.last_message_at, t.updated_at, i.email_address AS inbox_email,
           i.display_name AS inbox_name
      FROM email_threads t
      JOIN inboxes i ON i.id = t.inbox_id
     WHERE t.assigned_agent_id = ? AND (
       (? = 'closed' AND t.status = 'closed') OR
       (? = 'assigned' AND t.status NOT IN ('closed','archived'))
     )
     ORDER BY COALESCE(t.last_message_at, t.updated_at) DESC, t.id DESC
     LIMIT 100
  `).bind(agentId, view, view).all();
  return json({ items: rows.results ?? [], view });
}

export async function getAgentThread(request: Request, env: Env, threadId: number): Promise<Response> {
  const agentId = authorize(request, env);
  if (agentId instanceof Response) return agentId;
  const thread = await env.DB.prepare(`
    SELECT t.id, t.customer_email, t.customer_name, t.subject, t.status, t.priority,
           t.last_message_at, t.updated_at, i.email_address AS inbox_email,
           i.display_name AS inbox_name, i.sending_enabled, i.sender_verified, i.reply_policy
      FROM email_threads t
      JOIN inboxes i ON i.id = t.inbox_id
     WHERE t.id = ? AND t.assigned_agent_id = ? LIMIT 1
  `).bind(threadId, agentId).first();
  if (!thread) return json({ error: "thread_not_found_or_not_assigned" }, 404);
  const messages = await env.DB.prepare(`
    SELECT id, sender_email, recipient_email, subject, text_body, html_body,
           direction, delivery_status, created_at
      FROM email_messages
     WHERE thread_id = ? AND visibility = 'customer'
     ORDER BY created_at ASC, id ASC
     LIMIT 500
  `).bind(threadId).all();
  return json({ thread, messages: messages.results ?? [] });
}
