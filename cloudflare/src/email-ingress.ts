import PostalMime from "postal-mime";
import { isSenderOnly } from "./security";
import { assignIncomingThread } from "./assignment";
import type { Env } from "./types";

const MAX_RAW_EMAIL_BYTES = 25 * 1024 * 1024;

function cleanFileName(value: string, index: number): string {
  const safe = value.replace(/[^a-zA-Z0-9._-]/g, "_").replace(/^\.+/, "").slice(0, 160);
  return safe || `attachment-${index + 1}.bin`;
}

function contentByteLength(content: string | ArrayBuffer | Uint8Array): number {
  return typeof content === "string" ? new TextEncoder().encode(content).byteLength : content.byteLength;
}

function extractMessageId(value: string | undefined | null): string {
  return (value ?? "").trim().slice(0, 255);
}

export async function handleCloudflareEmail(message: ForwardableEmailMessage, env: Env): Promise<void> {
  const recipient = message.to.trim().toLowerCase();
  const envelopeSender = message.from.trim().toLowerCase();

  if (message.rawSize > MAX_RAW_EMAIL_BYTES) {
    message.setReject("Message exceeds the supported size limit.");
    return;
  }
  if (isSenderOnly(recipient)) {
    message.setReject("This address does not accept incoming support email.");
    return;
  }

  const inbox = await env.DB.prepare(
    "SELECT id, email_address FROM inboxes WHERE email_address = ? COLLATE NOCASE AND receiving_enabled = 1 AND status = 'active' LIMIT 1",
  ).bind(recipient).first<{ id: number; email_address: string }>();
  if (!inbox) {
    message.setReject("This email address is not configured to receive support requests.");
    return;
  }

  // The Email Worker stream is single-use. Tee once: PostalMime parses one branch,
  // while the other is preserved privately in R2 for audit/reprocessing.
  const [parseStream, archiveStream] = message.raw.tee();
  const rawKey = `inbound/raw/${new Date().toISOString().slice(0, 10)}/${crypto.randomUUID()}.eml`;
  const [parsed] = await Promise.all([
    PostalMime.parse(parseStream),
    env.RAW_EMAILS.put(rawKey, archiveStream, {
      httpMetadata: { contentType: "message/rfc822" },
      customMetadata: { inboxId: String(inbox.id), receivedAt: new Date().toISOString() },
    }),
  ]);

  const messageId = extractMessageId(parsed.messageId) || extractMessageId(message.headers.get("message-id"));
  if (!messageId) {
    message.setReject("A valid Message-ID header is required.");
    await env.RAW_EMAILS.delete(rawKey);
    return;
  }

  const duplicate = await env.DB.prepare(
    "SELECT id FROM email_messages WHERE provider_message_id = ? LIMIT 1",
  ).bind(messageId).first<{ id: number }>();
  if (duplicate) {
    await env.RAW_EMAILS.delete(rawKey);
    return;
  }

  const sender = (parsed.from?.address || envelopeSender).trim().toLowerCase();
  const senderName = String(parsed.from?.name ?? "").slice(0, 191);
  const subject = String(parsed.subject ?? "").slice(0, 998);
  const inReplyTo = extractMessageId(parsed.inReplyTo);
  const references = Array.isArray(parsed.references)
    ? parsed.references.join(" ")
    : String(parsed.references ?? "");
  const referenceIds = references.match(/<[^>]+>/g) ?? [];
  const parentMessageId = inReplyTo || referenceIds.at(-1) || "";

  let threadId: number | undefined;
  if (parentMessageId) {
    const parent = await env.DB.prepare(
      "SELECT thread_id FROM email_messages WHERE provider_message_id = ? LIMIT 1",
    ).bind(parentMessageId).first<{ thread_id: number }>();
    threadId = parent?.thread_id;
  }

  const now = new Date().toISOString();
  if (!threadId) {
    await env.DB.prepare(
      "INSERT OR IGNORE INTO email_threads (provider_thread_key, customer_email, customer_name, subject, inbox_id, status, last_message_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?)",
    ).bind(messageId, sender, senderName, subject, inbox.id, now, now, now).run();
    const thread = await env.DB.prepare(
      "SELECT id FROM email_threads WHERE provider_thread_key = ? LIMIT 1",
    ).bind(messageId).first<{ id: number }>();
    threadId = thread?.id;
  }
  if (!threadId) throw new Error("Could not create or resolve inbound email thread.");

  const insertResult = await env.DB.prepare(
    "INSERT INTO email_messages (thread_id, provider_message_id, in_reply_to, references_header, sender_email, recipient_email, subject, text_body, html_body, direction, visibility, delivery_status, raw_object_key, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'inbound', 'customer', 'received', ?, ?) RETURNING id",
  ).bind(
    threadId,
    messageId,
    inReplyTo || null,
    references || null,
    sender,
    inbox.email_address,
    subject,
    parsed.text ?? null,
    parsed.html ?? null,
    rawKey,
    now,
  ).first<{ id: number }>();

  if (!insertResult?.id) throw new Error("Could not persist inbound email message.");

  const attachmentRows = [];
  for (let i = 0; i < (parsed.attachments ?? []).length; i++) {
    const attachment = parsed.attachments[i];
    const fileName = cleanFileName(attachment.filename ?? "", i);
    const objectKey = `inbound/attachments/${threadId}/${insertResult.id}/${crypto.randomUUID()}-${fileName}`;
    await env.RAW_EMAILS.put(objectKey, attachment.content, {
      httpMetadata: { contentType: attachment.mimeType || "application/octet-stream" },
      customMetadata: { messageId: String(insertResult.id), fileName },
    });
    attachmentRows.push(
      env.DB.prepare(
        "INSERT INTO attachments (message_id, object_key, file_name, mime_type, file_size, scan_status, created_at) VALUES (?, ?, ?, ?, ?, 'pending', ?)",
      ).bind(
        insertResult.id,
        objectKey,
        fileName,
        attachment.mimeType || "application/octet-stream",
        contentByteLength(attachment.content),
        now,
      ),
    );
  }

  const eventKey = `email.received:${messageId}`;
  const statements = [
    env.DB.prepare("UPDATE email_threads SET last_message_at = ?, updated_at = ? WHERE id = ?").bind(now, now, threadId),
    env.DB.prepare(
      "INSERT INTO outbox (event_key, event_type, aggregate_type, aggregate_id, payload, status, available_at, created_at) VALUES (?, 'email.received', 'thread', ?, ?, 'pending', ?, ?)",
    ).bind(eventKey, threadId, JSON.stringify({ threadId, inboxId: inbox.id, messageId: insertResult.id }), now, now),
    env.DB.prepare(
      "INSERT INTO audit_log (event_type, object_type, object_id, details_json, created_at) VALUES ('email.received', 'thread', ?, ?, ?)",
    ).bind(threadId, JSON.stringify({ inboxId: inbox.id, providerMessageId: messageId, attachmentCount: attachmentRows.length }), now),
    ...attachmentRows,
  ];
  await env.DB.batch(statements);

  try {
    await assignIncomingThread(env, threadId, inbox.id);
  } catch (error) {
    // Persistence is complete. Leave the thread unassigned for the retry/outbox
    // reconciler or an administrator rather than rejecting an already-stored email.
    console.error(JSON.stringify({
      event: "email.assignment_deferred",
      threadId,
      error: error instanceof Error ? error.message : "unknown",
    }));
  }

  console.log(JSON.stringify({
    event: "email.received",
    threadId,
    inboxId: inbox.id,
    messageId: insertResult.id,
    attachmentCount: attachmentRows.length,
  }));
}
