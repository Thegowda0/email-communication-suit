import type { Env } from "./types";

const MAX_RAW_EMAIL_BYTES = 15 * 1024 * 1024;
const REQUEST_TIMEOUT_MS = 20_000;

function bytesToBase64(bytes: Uint8Array): string {
  // Avoid spreading a large message into one function call (argument limits vary).
  let binary = "";
  const chunkSize = 0x8000;
  for (let offset = 0; offset < bytes.length; offset += chunkSize) {
    const chunk = bytes.subarray(offset, Math.min(offset + chunkSize, bytes.length));
    binary += String.fromCharCode(...chunk);
  }
  return btoa(binary);
}

async function signRequest(timestamp: string, body: string, secret: string): Promise<string> {
  const key = await crypto.subtle.importKey(
    "raw",
    new TextEncoder().encode(secret),
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"],
  );
  const signature = new Uint8Array(await crypto.subtle.sign(
    "HMAC",
    key,
    new TextEncoder().encode(timestamp + "." + body),
  ));
  const hex = Array.from(signature, (byte) => byte.toString(16).padStart(2, "0")).join("");
  return "sha256=" + hex;
}

/**
 * Cloudflare is deliberately only the SMTP ingress transport. It forwards the
 * original RFC 5322 bytes to WordPress; it does not parse, persist, route, or
 * assign customer email data.
 */
export async function handleCloudflareEmail(message: ForwardableEmailMessage, env: Env): Promise<void> {
  if (!env.INBOUND_WORDPRESS_URL || !env.INBOUND_WEBHOOK_SECRET || env.INBOUND_WEBHOOK_SECRET.length < 32) {
    message.setReject("Inbound email forwarding is not configured.");
    console.error(JSON.stringify({ event: "inbound.forwarding_not_configured" }));
    return;
  }

  if (message.rawSize <= 0 || message.rawSize > MAX_RAW_EMAIL_BYTES) {
    message.setReject("Message exceeds the supported 15 MB receiving limit.");
    console.warn(JSON.stringify({ event: "inbound.message_size_rejected", rawSize: message.rawSize }));
    return;
  }

  let raw: ArrayBuffer;
  try {
    raw = await new Response(message.raw).arrayBuffer();
  } catch (error) {
    // A stream read failure is transient. Throwing allows the email transport
    // to retry rather than permanently rejecting a message we did not forward.
    console.error(JSON.stringify({
      event: "inbound.raw_stream_read_failed",
      error: error instanceof Error ? error.message : "unknown",
    }));
    throw error;
  }

  if (raw.byteLength === 0 || raw.byteLength > MAX_RAW_EMAIL_BYTES) {
    message.setReject("Message exceeds the supported 15 MB receiving limit.");
    return;
  }

  const payload = JSON.stringify({\n    raw_mime: bytesToBase64(new Uint8Array(raw)),\n    envelope_recipient: message.to.trim().toLowerCase(),\n  });
  const timestamp = Math.floor(Date.now() / 1000).toString();
  const signature = await signRequest(timestamp, payload, env.INBOUND_WEBHOOK_SECRET);

  let response: Response;
  try {
    response = await fetch(env.INBOUND_WORDPRESS_URL, {
      method: "POST",
      headers: {
        "content-type": "application/json",
        "x-hccs-timestamp": timestamp,
        "x-hccs-signature": signature,
      },
      body: payload,
      signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
    });
  } catch (error) {
    console.error(JSON.stringify({
      event: "inbound.wordpress_transport_failed",
      error: error instanceof Error ? error.message : "unknown",
    }));
    throw error;
  }

  if (response.ok) {
    console.log(JSON.stringify({
      event: "inbound.forwarded",
      recipient: message.to.trim().toLowerCase(),
      status: response.status,
    }));
    return;
  }

  const status = response.status;
  const responseText = (await response.text()).slice(0, 300);
  console.error(JSON.stringify({
    event: "inbound.wordpress_rejected",
    status,
    response: responseText.replace(/[\r\n\t]/g, " "),
  }));

  // Invalid or oversized mail is permanent. Rate limits, timeouts, and server
  // failures are transient and must be retried by the email transport.
  if ((status >= 400 && status < 500) && ![408, 425, 429].includes(status)) {
    message.setReject("WordPress rejected this inbound email (HTTP " + status + ").");
    return;
  }
  throw new Error("WordPress inbound endpoint returned HTTP " + status + ".");
}
