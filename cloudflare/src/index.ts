import { isSenderOnly, json, safeEqual, verifyHmac } from "./security";
import { assignIncomingThread } from "./assignment";
import { getAgentThread, listAgentThreads } from "./agent-threads";
import { handleCloudflareEmail } from "./email-ingress";
import { consumeOutbound, createReply, dispatchPendingOutbound } from "./outbound";
import { addSenderDomain, refreshSenderDomain, requestSingleSenderVerification, refreshSingleSenderVerification } from "./sender-verification";
import { listTeams, createTeam, setTeamMember, listAgents, updateAgentPresence, listPools, createPool, setPoolMember } from "./team-admin";
import type { Env, InboundEmailPayload, OutboundQueueMessage } from "./types";

const MAX_BODY_BYTES = 1_000_000;

function validEmail(value: string): boolean {
  return value.length <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}

async function handleInbound(request: Request, env: Env): Promise<Response> {
  const raw = await request.text();
  if (new TextEncoder().encode(raw).byteLength > MAX_BODY_BYTES) return json({ error: "payload_too_large" }, 413);
  const signature = request.headers.get("x-hccs-signature") ?? "";
  if (!(await verifyHmac(raw, signature, env.INBOUND_WEBHOOK_SECRET))) return json({ error: "invalid_signature" }, 401);

  let payload: InboundEmailPayload;
  try { payload = JSON.parse(raw) as InboundEmailPayload; }
  catch { return json({ error: "invalid_json" }, 400); }

  const recipient = (payload.recipient ?? "").trim().toLowerCase();
  const sender = (payload.sender ?? "").trim().toLowerCase();
  const messageId = (payload.messageId ?? "").trim();
  if (!validEmail(recipient) || !validEmail(sender) || !messageId || messageId.length > 255) {
    return json({ error: "invalid_message_fields" }, 400);
  }
  if (isSenderOnly(recipient)) return json({ error: "sender_only_address_cannot_receive" }, 403);

  const inbox = await env.DB.prepare(
    "SELECT id, email_address FROM inboxes WHERE email_address = ? COLLATE NOCASE AND receiving_enabled = 1 AND status = 'active' LIMIT 1",
  ).bind(recipient).first<{ id: number; email_address: string }>();
  if (!inbox) return json({ error: "receiving_inbox_not_found" }, 404);

  const duplicate = await env.DB.prepare("SELECT id FROM email_messages WHERE provider_message_id = ? LIMIT 1")
    .bind(messageId).first<{ id: number }>();
  if (duplicate) return json({ status: "duplicate", messageId: duplicate.id }, 200);

  const customer = sender;
  const subject = String(payload.subject ?? "").slice(0, 998);
  const now = new Date().toISOString();
  // Resolve replies through the parent Message-ID first. References may contain
  // multiple IDs; the final one is the nearest parent in the RFC thread chain.
  const referenceIds = (payload.references ?? "").match(/<[^>]+>/g) ?? [];
  const parentMessageId = payload.inReplyTo?.trim() || referenceIds.at(-1) || "";
  let threadId: number | undefined;
  if (parentMessageId) {
    const parent = await env.DB.prepare(
      "SELECT thread_id FROM email_messages WHERE provider_message_id = ? LIMIT 1",
    ).bind(parentMessageId).first<{ thread_id: number }>();
    threadId = parent?.thread_id;
  }

  // If this is a new conversation (or the parent is outside our retained history),
  // use its own Message-ID as the stable provider thread key.
  if (!threadId) {
    await env.DB.prepare(
      "INSERT OR IGNORE INTO email_threads (provider_thread_key, customer_email, customer_name, subject, inbox_id, status, last_message_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?)",
    ).bind(messageId, customer, String(payload.senderName ?? "").slice(0, 191), subject, inbox.id, now, now, now).run();
    const created = await env.DB.prepare(
      "SELECT id FROM email_threads WHERE provider_thread_key = ? LIMIT 1",
    ).bind(messageId).first<{ id: number }>();
    threadId = created?.id;
  }
  if (!threadId) return json({ error: "thread_persist_failed" }, 500);

  const eventKey = "email.received:" + messageId;
  try {
    await env.DB.batch([
      env.DB.prepare(
        "INSERT INTO email_messages (thread_id, provider_message_id, in_reply_to, references_header, sender_email, recipient_email, subject, text_body, html_body, direction, visibility, delivery_status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'inbound', 'customer', 'received', ?)",
      ).bind(threadId, messageId, payload.inReplyTo ?? null, payload.references ?? null, sender, recipient, subject, payload.textBody ?? null, payload.htmlBody ?? null, now),
      env.DB.prepare(
        "UPDATE email_threads SET last_message_at = ?, updated_at = ? WHERE id = ?",
      ).bind(now, now, threadId),
      env.DB.prepare(
        "INSERT INTO outbox (event_key, event_type, aggregate_type, aggregate_id, payload, status, available_at, created_at) VALUES (?, 'email.received', 'thread', ?, ?, 'pending', ?, ?)",
      ).bind(eventKey, threadId, JSON.stringify({ threadId, inboxId: inbox.id, messageId }), now, now),
      env.DB.prepare(
        "INSERT INTO audit_log (event_type, object_type, object_id, details_json, created_at) VALUES ('email.received', 'thread', ?, ?, ?)",
      ).bind(threadId, JSON.stringify({ inboxId: inbox.id, providerMessageId: messageId }), now),
    ]);
  } catch (error) {
    // Unique provider ID means a provider retry cannot create a second customer message.
    const existing = await env.DB.prepare("SELECT id FROM email_messages WHERE provider_message_id = ?").bind(messageId).first<{ id: number }>();
    if (existing) return json({ status: "duplicate", messageId: existing.id }, 200);
    return json({ error: "persist_failed" }, 500);
  }

  let assignment: Awaited<ReturnType<typeof assignIncomingThread>> = null;
  try { assignment = await assignIncomingThread(env, threadId, inbox.id); } catch { /* thread remains safely queued for manual assignment */ }
  return json({ status: "accepted", threadId, assignedAgentId: assignment?.assigned_agent_id ?? null, assignedTeamId: assignment?.assigned_team_id ?? null }, 202);
}

export default {
  async email(message: ForwardableEmailMessage, env: Env): Promise<void> {
    await handleCloudflareEmail(message, env);
  },

  async fetch(request: Request, env: Env): Promise<Response> {
    const url = new URL(request.url);
    if (request.method === "GET" && url.pathname === "/health") {
      return json({ service: "hccs-communication-api", environment: env.APP_ENV, status: "ok" });
    }
    if (request.method === "POST" && url.pathname === "/v1/inbound/email") {
      return handleInbound(request, env);
    }
    if (request.method === "GET" && url.pathname === "/v1/agent/threads") {
      return listAgentThreads(request, env);
    }
    const agentThreadMatch = url.pathname.match(new RegExp("^/v1/agent/threads/([0-9]+)$"));
    if (request.method === "GET" && agentThreadMatch) {
      const agentThreadId = Number(agentThreadMatch[1]);
      if (!Number.isSafeInteger(agentThreadId) || agentThreadId <= 0) return json({ error: "invalid_thread_id" }, 400);
      return getAgentThread(request, env, agentThreadId);
    }
    const replyParts = url.pathname.split("/");
    const replyId = Number(replyParts[3]);
    const replyThreadId = replyParts.length === 5 && replyParts[1] === "v1" && replyParts[2] === "threads" && replyParts[4] === "reply" && Number.isSafeInteger(replyId) && String(replyId) === replyParts[3] ? replyId : null;
    if (request.method === "POST" && replyThreadId !== null) {
      return createReply(request, env, replyThreadId);
    }
    if (request.method === "POST" && url.pathname === "/v1/admin/senders/domain") {
      return addSenderDomain(request, env);
    }
    if (request.method === "GET" && url.pathname === "/v1/admin/senders/domain") {
      return refreshSenderDomain(request, env);
    }
    if (request.method === "POST" && url.pathname === "/v1/admin/senders/email") {
      return requestSingleSenderVerification(request, env);
    }
    if (request.method === "GET" && url.pathname === "/v1/admin/senders/email") {
      return refreshSingleSenderVerification(request, env);
    }
    if (url.pathname === "/v1/admin/teams" && request.method === "GET") return listTeams(request, env);
    if (url.pathname === "/v1/admin/teams" && request.method === "POST") return createTeam(request, env);
    const teamMemberMatch = url.pathname.match(new RegExp("^/v1/admin/teams/([0-9]+)/members$"));
    if (teamMemberMatch && request.method === "POST") {
      const teamId = Number(teamMemberMatch[1]);
      if (!Number.isSafeInteger(teamId) || teamId <= 0) return json({ error: "invalid_team_id" }, 400);
      return setTeamMember(request, env, teamId);
    }
    if (url.pathname === "/v1/admin/agents" && request.method === "GET") return listAgents(request, env);
    const agentPresenceMatch = url.pathname.match(new RegExp("^/v1/admin/agents/([^/]+)/presence$"));
    if (agentPresenceMatch && request.method === "PUT") return updateAgentPresence(request, env, decodeURIComponent(agentPresenceMatch[1]));
    if (url.pathname === "/v1/admin/pools" && request.method === "GET") return listPools(request, env);
    if (url.pathname === "/v1/admin/pools" && request.method === "POST") return createPool(request, env);
    const poolMemberMatch = url.pathname.match(new RegExp("^/v1/admin/pools/([a-zA-Z0-9_-]+)/members$"));
    if (poolMemberMatch && request.method === "POST") return setPoolMember(request, env, poolMemberMatch[1]);
    if (request.method === "GET" && url.pathname === "/v1/admin/inboxes") {
      const auth = request.headers.get("authorization") ?? "";
      if (!env.API_BEARER_TOKEN || !safeEqual(auth, "Bearer " + env.API_BEARER_TOKEN)) return json({ error: "unauthorized" }, 401);
      const rows = await env.DB.prepare("SELECT id, email_address, display_name, receiving_enabled, sending_enabled, routing_mode, status FROM inboxes ORDER BY id DESC LIMIT 500").all();
      return json({ items: rows.results ?? [] });
    }
    return json({ error: "not_found" }, 404);
  },

  async queue(batch: MessageBatch<OutboundQueueMessage>, env: Env): Promise<void> {
    await consumeOutbound(batch, env);
  },

  async scheduled(_controller: ScheduledController, env: Env): Promise<void> {
    await dispatchPendingOutbound(env);
  },
};
