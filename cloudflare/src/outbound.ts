import { json, safeEqual } from "./security";
import { sendWithSmtp2Go, Smtp2GoError } from "./smtp2go";
import type { Env, OutboundQueueMessage } from "./types";

interface ReplyThread {
  id: number;
  customer_email: string;
  subject: string;
  inbox_id: number;
  assigned_agent_id: string | null;
  email_address: string;
  display_name: string;
  sending_enabled: number;
  sender_verified: number;
  reply_policy: string;
}

interface OutboundRecord {
  id: number;
  thread_id: number;
  provider_message_id: string;
  in_reply_to: string | null;
  references_header: string | null;
  sender_email: string;
  recipient_email: string;
  subject: string;
  text_body: string | null;
  html_body: string | null;
  delivery_status: string;
  delivery_started_at: string | null;
  provider_delivery_id: string | null;
  inbox_email: string;
  inbox_name: string;
  sending_enabled: number;
  sender_verified: number;
  reply_policy: string;
}

function validEmail(value: string): boolean {
  return value.length <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}

function safeSubject(value: string): string {
  const trimmed = value.trim().replace(/[\r\n]+/g, " ");
  return /^re:/i.test(trimmed) ? trimmed : `Re: ${trimmed}`;
}

export async function createReply(request: Request, env: Env, threadId: number): Promise<Response> {
  const authorization = request.headers.get("authorization") ?? "";
  if (!env.API_BEARER_TOKEN || !safeEqual(authorization, `Bearer ${env.API_BEARER_TOKEN}`)) {
    return json({ error: "unauthorized" }, 401);
  }
  const actorId = (request.headers.get("x-hccs-agent-id") ?? "").trim();
  const idempotencyKey = (request.headers.get("idempotency-key") ?? "").trim();
  if (!actorId || actorId.length > 128) return json({ error: "agent_identity_required" }, 401);
  if (!/^[a-zA-Z0-9._:-]{8,128}$/.test(idempotencyKey)) {
    return json({ error: "valid_idempotency_key_required" }, 400);
  }

  let input: { textBody?: string; htmlBody?: string };
  try {
    const parsed: unknown = await request.json();
    if (!parsed || typeof parsed !== "object" || Array.isArray(parsed)) return json({ error: "invalid_json" }, 400);
    input = parsed as { textBody?: string; htmlBody?: string };
  } catch { return json({ error: "invalid_json" }, 400); }
  const textBody = String(input.textBody ?? "").slice(0, 200_000);
  const htmlBody = String(input.htmlBody ?? "").slice(0, 500_000);
  if (!textBody.trim() && !htmlBody.trim()) return json({ error: "reply_body_required" }, 400);

  const thread = await env.DB.prepare(
    `SELECT t.id, t.customer_email, t.subject, t.inbox_id, t.assigned_agent_id,
            i.email_address, i.display_name, i.sending_enabled, i.sender_verified, i.reply_policy
       FROM email_threads t JOIN inboxes i ON i.id = t.inbox_id
      WHERE t.id = ? AND t.status NOT IN ('closed','archived') LIMIT 1`,
  ).bind(threadId).first<ReplyThread>();
  if (!thread) return json({ error: "thread_not_found" }, 404);
  if (thread.assigned_agent_id !== actorId) return json({ error: "thread_not_assigned_to_agent" }, 403);
  if (!thread.sending_enabled || thread.reply_policy !== "allowed") {
    return json({ error: "inbox_reply_disabled" }, 403);
  }
  if (!thread.sender_verified || !validEmail(thread.email_address)) {
    return json({ error: "inbox_sender_not_verified" }, 409);
  }

  const eventKey = `email.outbound:${threadId}:${idempotencyKey}`;
  const existingEvent = await env.DB.prepare(
    "SELECT payload, status FROM outbox WHERE event_key = ? LIMIT 1",
  ).bind(eventKey).first<{ payload: string; status: string }>();
  if (existingEvent) {
    const payload = JSON.parse(existingEvent.payload) as { providerMessageId: string };
    const existingMessage = await env.DB.prepare(
      "SELECT id, delivery_status FROM email_messages WHERE provider_message_id = ? LIMIT 1",
    ).bind(payload.providerMessageId).first<{ id: number; delivery_status: string }>();
    return json({ status: existingMessage?.delivery_status ?? existingEvent.status, messageId: existingMessage?.id ?? null, duplicate: true }, 202);
  }

  const history = await env.DB.prepare(
    "SELECT provider_message_id FROM email_messages WHERE thread_id = ? AND provider_message_id IS NOT NULL ORDER BY id ASC LIMIT 100",
  ).bind(threadId).all<{ provider_message_id: string }>();
  const references = (history.results ?? []).map((row) => row.provider_message_id).join(" ");
  const inReplyTo = (history.results ?? []).at(-1)?.provider_message_id ?? null;
  const domain = thread.email_address.split("@")[1];
  const providerMessageId = `<hccs-${crypto.randomUUID()}@${domain}>`;
  const now = new Date().toISOString();
  const subject = safeSubject(thread.subject);

  try {
    await env.DB.batch([
      env.DB.prepare(
        "INSERT INTO email_messages (thread_id, provider_message_id, in_reply_to, references_header, sender_email, recipient_email, subject, text_body, html_body, direction, visibility, delivery_status, actor_agent_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'outbound', 'customer', 'queued', ?, ?)",
      ).bind(threadId, providerMessageId, inReplyTo, references || null, thread.email_address, thread.customer_email, subject, textBody || null, htmlBody || null, actorId, now),
      env.DB.prepare(
        "INSERT INTO outbox (event_key, event_type, aggregate_type, aggregate_id, payload, status, available_at, created_at) VALUES (?, 'email.outbound.send', 'thread', ?, ?, 'pending', ?, ?)",
      ).bind(eventKey, threadId, JSON.stringify({ providerMessageId }), now, now),
    ]);
  } catch {
    const raced = await env.DB.prepare("SELECT payload FROM outbox WHERE event_key = ? LIMIT 1").bind(eventKey).first<{ payload: string }>();
    if (!raced) return json({ error: "reply_persistence_failed" }, 500);
    const racedPayload = JSON.parse(raced.payload) as { providerMessageId: string };
    const racedMessage = await env.DB.prepare("SELECT id, delivery_status FROM email_messages WHERE provider_message_id = ? LIMIT 1")
      .bind(racedPayload.providerMessageId).first<{ id: number; delivery_status: string }>();
    return json({ status: racedMessage?.delivery_status ?? "queued", messageId: racedMessage?.id ?? null, duplicate: true }, 202);
  }

  const saved = await env.DB.prepare(
    "SELECT id FROM email_messages WHERE provider_message_id = ? LIMIT 1",
  ).bind(providerMessageId).first<{ id: number }>();
  if (!saved) return json({ error: "reply_persistence_failed" }, 500);

  try {
    await env.OUTBOUND_QUEUE.send({ eventKey });
    await env.DB.prepare("UPDATE outbox SET status = 'queued' WHERE event_key = ? AND status = 'pending'").bind(eventKey).run();
  } catch (error) {
    // The outbox remains pending; the scheduled dispatcher will enqueue it again.
    console.error(JSON.stringify({ event: "outbound.enqueue_deferred", threadId, messageId: saved.id }));
  }
  return json({ status: "queued", messageId: saved.id }, 202);
}

async function sendOutboxEvent(env: Env, eventKey: string): Promise<void> {
  const event = await env.DB.prepare(
    "SELECT payload FROM outbox WHERE event_key = ? AND event_type = 'email.outbound.send' LIMIT 1",
  ).bind(eventKey).first<{ payload: string }>();
  if (!event) return;
  const payload = JSON.parse(event.payload) as { providerMessageId: string };
  const record = await env.DB.prepare(
    `SELECT m.id, m.thread_id, m.provider_message_id, m.in_reply_to, m.references_header,
            m.sender_email, m.recipient_email, m.subject, m.text_body, m.html_body,
            m.delivery_status, m.delivery_started_at, m.provider_delivery_id,
            i.email_address AS inbox_email, i.display_name AS inbox_name,
            i.sending_enabled, i.sender_verified, i.reply_policy
       FROM email_messages m
       JOIN email_threads t ON t.id = m.thread_id
       JOIN inboxes i ON i.id = t.inbox_id
      WHERE m.provider_message_id = ? AND m.direction = 'outbound' LIMIT 1`,
  ).bind(payload.providerMessageId).first<OutboundRecord>();
  if (!record) throw new Error("Outbound message record not found.");
  if (record.delivery_status === "sent") {
    await env.DB.prepare("UPDATE outbox SET status = 'delivered' WHERE event_key = ?").bind(eventKey).run();
    return;
  }
  if (!record.sending_enabled || !record.sender_verified || record.reply_policy !== "allowed") {
    await env.DB.batch([
      env.DB.prepare("UPDATE email_messages SET delivery_status = 'failed' WHERE id = ?").bind(record.id),
      env.DB.prepare("UPDATE outbox SET status = 'failed' WHERE event_key = ?").bind(eventKey),
    ]);
    return;
  }

  const now = new Date().toISOString();
  const leaseExpiry = new Date(Date.now() - 5 * 60 * 1000).toISOString();
  const lock = await env.DB.prepare(
    "UPDATE email_messages SET delivery_status = 'sending', delivery_started_at = ? WHERE id = ? AND (delivery_status IN ('queued','retrying') OR (delivery_status = 'sending' AND delivery_started_at < ?))",
  ).bind(now, record.id, leaseExpiry).run();
  if ((lock.meta?.changes ?? 0) === 0) {
    const latest = await env.DB.prepare("SELECT delivery_status FROM email_messages WHERE id = ?").bind(record.id).first<{ delivery_status: string }>();
    if (latest?.delivery_status === "sent" || latest?.delivery_status === "failed") return;
    throw new Smtp2GoError("Outbound message is already being processed.", true);
  }

  const headers = [
    { header: "Message-ID", value: record.provider_message_id },
    ...(record.in_reply_to ? [{ header: "In-Reply-To", value: record.in_reply_to }] : []),
    ...(record.references_header ? [{ header: "References", value: record.references_header }] : []),
  ];
  try {
    const result = await sendWithSmtp2Go(env.SMTP2GO_API_KEY, {
      sender: record.inbox_name ? `${record.inbox_name} <${record.inbox_email}>` : record.inbox_email,
      to: [record.recipient_email],
      subject: record.subject,
      textBody: record.text_body ?? undefined,
      htmlBody: record.html_body ?? undefined,
      customHeaders: headers,
    });
    await env.DB.batch([
      env.DB.prepare("UPDATE email_messages SET delivery_status = 'sent', provider_delivery_id = ? WHERE id = ?").bind(result.emailId, record.id),
      env.DB.prepare("UPDATE outbox SET status = 'delivered' WHERE event_key = ?").bind(eventKey),
      env.DB.prepare("UPDATE email_threads SET last_message_at = ?, updated_at = ? WHERE id = ?").bind(now, now, record.thread_id),
    ]);
  } catch (error) {
    if (error instanceof Smtp2GoError && !error.retryable) {
      await env.DB.batch([
        env.DB.prepare("UPDATE email_messages SET delivery_status = 'failed' WHERE id = ?").bind(record.id),
        env.DB.prepare("UPDATE outbox SET status = 'failed' WHERE event_key = ?").bind(eventKey),
      ]);
      return;
    }
    await env.DB.prepare("UPDATE email_messages SET delivery_status = 'retrying' WHERE id = ?").bind(record.id).run();
    throw error;
  }
}

export async function consumeOutbound(batch: MessageBatch<OutboundQueueMessage>, env: Env): Promise<void> {
  for (const message of batch.messages) {
    try {
      await sendOutboxEvent(env, message.body.eventKey);
      message.ack();
    } catch (error) {
      console.error(JSON.stringify({
        event: "outbound.delivery_retry",
        eventKey: message.body.eventKey,
        error: error instanceof Error ? error.message : "unknown",
      }));
      message.retry({ delaySeconds: 60 });
    }
  }
}

export async function dispatchPendingOutbound(env: Env): Promise<void> {
  const pending = await env.DB.prepare(
    "SELECT event_key FROM outbox WHERE event_type = 'email.outbound.send' AND status = 'pending' ORDER BY id ASC LIMIT 50",
  ).all<{ event_key: string }>();
  for (const row of pending.results ?? []) {
    try {
      await env.OUTBOUND_QUEUE.send({ eventKey: row.event_key });
      await env.DB.prepare("UPDATE outbox SET status = 'queued' WHERE event_key = ? AND status = 'pending'").bind(row.event_key).run();
    } catch {
      break;
    }
  }
}
