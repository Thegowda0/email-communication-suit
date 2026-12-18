import type { Env } from "./types";
import { json, safeEqual } from "./security";

type ProviderObject = Record<string, unknown>;
interface ProviderResponse {
  request_id?: string;
  data?: ProviderObject;
  error?: string;
  error_code?: string;
}

export class SenderVerificationError extends Error {
  constructor(message: string, readonly statusCode: number, readonly retryable: boolean) {
    super(message);
    this.name = "SenderVerificationError";
  }
}

function isObject(value: unknown): value is ProviderObject {
  return !!value && typeof value === "object" && !Array.isArray(value);
}

export function normalizeDomain(value: string): string {
  return value.trim().toLowerCase().replace(/\.$/, "");
}

export function validDomain(value: string): boolean {
  return value.length <= 253 &&
    value.includes(".") &&
    value.split(".").every((part) => /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(part));
}

function normalizeEmail(value: string): string {
  return value.trim().toLowerCase();
}

function validEmail(value: string): boolean {
  return value.length <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}

async function smtp2goRequest(
  env: Env,
  path: string,
  body: ProviderObject,
  fetcher: typeof fetch = fetch,
): Promise<ProviderResponse> {
  if (!env.SMTP2GO_API_KEY) throw new SenderVerificationError("SMTP2GO_API_KEY is not configured.", 503, false);
  let response: Response;
  try {
    response = await fetcher(`https://api.smtp2go.com/v3/${path}`, {
      method: "POST",
      headers: {
        "content-type": "application/json",
        accept: "application/json",
        "X-Smtp2go-Api-Key": env.SMTP2GO_API_KEY,
      },
      body: JSON.stringify(body),
    });
  } catch {
    throw new SenderVerificationError("SMTP2GO network request failed.", 502, true);
  }

  let payload: ProviderResponse;
  try { payload = await response.json() as ProviderResponse; }
  catch { throw new SenderVerificationError("SMTP2GO returned an unreadable response.", response.status, response.status >= 500); }

  const providerError = payload.data?.error ?? payload.error;
  if (!response.ok || providerError) {
    const status = response.status || 502;
    throw new SenderVerificationError(
      typeof providerError === "string" ? providerError : `SMTP2GO request failed with HTTP ${status}.`,
      status,
      status === 408 || status === 429 || status >= 500,
    );
  }
  return payload;
}

function listRecords(data: ProviderObject | undefined): ProviderObject[] {
  if (!data) return [];
  for (const key of ["domains", "sender_domains", "single_sender_emails", "emails", "items"]) {
    const value = data[key];
    if (Array.isArray(value)) return value.filter(isObject);
  }
  return [];
}

export function recordVerified(record: ProviderObject): boolean | null {
  if (typeof record.verified === "boolean") return record.verified;
  if (typeof record.is_verified === "boolean") return record.is_verified;
  if (typeof record.status === "string") {
    const status = record.status.toLowerCase();
    if (["verified", "active", "complete", "completed"].includes(status)) return true;
    if (["pending", "unverified", "failed", "error", "awaiting_verification"].includes(status)) return false;
  }
  if (typeof record.verified_status === "string") {
    const status = record.verified_status.toLowerCase();
    if (["verified", "active", "complete", "completed"].includes(status)) return true;
    if (["pending", "unverified", "failed", "error"].includes(status)) return false;
  }
  return null;
}

function recordMatches(record: ProviderObject, key: "domain" | "email_address", value: string): boolean {
  const candidate = record[key];
  return typeof candidate === "string" && candidate.toLowerCase() === value;
}

function publicProviderData(payload: ProviderResponse): ProviderObject {
  return payload.data ?? {};
}

function adminAuthorized(request: Request, env: Env): boolean {
  const authorization = request.headers.get("authorization") ?? "";
  return !!env.API_BEARER_TOKEN && safeEqual(authorization, `Bearer ${env.API_BEARER_TOKEN}`);
}

export async function addSenderDomain(request: Request, env: Env): Promise<Response> {
  if (!adminAuthorized(request, env)) return json({ error: "unauthorized" }, 401);
  let input: unknown;
  try { input = await request.json(); } catch { return json({ error: "invalid_json" }, 400); }
  if (!isObject(input) || typeof input.domain !== "string") return json({ error: "domain_required" }, 400);
  const domain = normalizeDomain(input.domain);
  if (!validDomain(domain)) return json({ error: "invalid_domain" }, 400);

  try {
    // Do not trigger automatic verification or SSL provisioning. The admin must
    // review and add the provider-issued DNS records manually before verification.
    const payload = await smtp2goRequest(env, "domain/add", {
      domain,
      auto_verify: false,
      requisition_ssl: false,
    });
    await env.DB.prepare(
      "INSERT INTO sender_domains (domain, provider_status, last_checked_at, created_at, updated_at) VALUES (?, 'pending_dns', ?, ?, ?) ON CONFLICT(domain) DO UPDATE SET provider_status = 'pending_dns', last_checked_at = excluded.last_checked_at, updated_at = excluded.updated_at",
    ).bind(domain, new Date().toISOString(), new Date().toISOString(), new Date().toISOString()).run();
    return json({ status: "pending_dns", domain, provider: publicProviderData(payload) }, 202);
  } catch (error) {
    if (error instanceof SenderVerificationError) return json({ error: error.message, retryable: error.retryable }, error.statusCode);
    return json({ error: "sender_domain_registration_failed" }, 502);
  }
}

export async function refreshSenderDomain(request: Request, env: Env): Promise<Response> {
  if (!adminAuthorized(request, env)) return json({ error: "unauthorized" }, 401);
  const domain = normalizeDomain(new URL(request.url).searchParams.get("domain") ?? "");
  if (!validDomain(domain)) return json({ error: "valid_domain_query_required" }, 400);
  try {
    const payload = await smtp2goRequest(env, "domain/view", { domain });
    const record = listRecords(payload.data).find((item) => recordMatches(item, "domain", domain));
    const verified = record ? recordVerified(record) : null;
    const status = verified === true ? "verified" : verified === false ? "pending_dns" : "unknown";
    const now = new Date().toISOString();
    await env.DB.batch([
      env.DB.prepare(
        "INSERT INTO sender_domains (domain, provider_status, last_checked_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT(domain) DO UPDATE SET provider_status = excluded.provider_status, last_checked_at = excluded.last_checked_at, updated_at = excluded.updated_at",
      ).bind(domain, status, now, now, now),
      env.DB.prepare(
        "UPDATE inboxes SET sender_verified = ?, updated_at = ? WHERE lower(substr(email_address, instr(email_address, '@') + 1)) = ?",
      ).bind(verified === true ? 1 : 0, now, domain),
    ]);
    return json({ domain, status, verified, provider: record ?? null });
  } catch (error) {
    if (error instanceof SenderVerificationError) return json({ error: error.message, retryable: error.retryable }, error.statusCode);
    return json({ error: "sender_domain_status_failed" }, 502);
  }
}

export async function requestSingleSenderVerification(request: Request, env: Env): Promise<Response> {
  if (!adminAuthorized(request, env)) return json({ error: "unauthorized" }, 401);
  let input: unknown;
  try { input = await request.json(); } catch { return json({ error: "invalid_json" }, 400); }
  if (!isObject(input) || typeof input.email_address !== "string") return json({ error: "email_address_required" }, 400);
  const email = normalizeEmail(input.email_address);
  if (!validEmail(email)) return json({ error: "invalid_email_address" }, 400);
  try {
    const payload = await smtp2goRequest(env, "single_sender_emails/add", { email_address: email });
    return json({ status: "verification_email_requested", email_address: email, provider: publicProviderData(payload) }, 202);
  } catch (error) {
    if (error instanceof SenderVerificationError) return json({ error: error.message, retryable: error.retryable }, error.statusCode);
    return json({ error: "single_sender_verification_request_failed" }, 502);
  }
}

export async function refreshSingleSenderVerification(request: Request, env: Env): Promise<Response> {
  if (!adminAuthorized(request, env)) return json({ error: "unauthorized" }, 401);
  const email = normalizeEmail(new URL(request.url).searchParams.get("email_address") ?? "");
  if (!validEmail(email)) return json({ error: "valid_email_address_query_required" }, 400);
  try {
    const payload = await smtp2goRequest(env, "single_sender_emails/view", { email_address: email });
    const record = listRecords(payload.data).find((item) => recordMatches(item, "email_address", email));
    const verified = record ? recordVerified(record) : null;
    const now = new Date().toISOString();
    await env.DB.prepare(
      "UPDATE inboxes SET sender_verified = ?, updated_at = ? WHERE lower(email_address) = ?",
    ).bind(verified === true ? 1 : 0, now, email).run();
    return json({ email_address: email, status: verified === true ? "verified" : verified === false ? "pending_verification" : "unknown", verified, provider: record ?? null });
  } catch (error) {
    if (error instanceof SenderVerificationError) return json({ error: error.message, retryable: error.retryable }, error.statusCode);
    return json({ error: "single_sender_status_failed" }, 502);
  }
}
