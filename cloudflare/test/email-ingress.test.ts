import { afterEach, describe, expect, it, vi } from "vitest";
import { handleCloudflareEmail } from "../src/email-ingress";
import { verifyHmac } from "../src/security";
import type { Env } from "../src/types";

function emailMessage(raw: string, rawSize = new TextEncoder().encode(raw).byteLength) {
  const setReject = vi.fn();
  const message = {
    to: "contact@example.com",
    from: "customer@example.net",
    rawSize,
    raw: new Response(raw).body!,
    setReject,
  } as unknown as ForwardableEmailMessage;
  return { message, setReject };
}

function env(): Env {
  return {
    INBOUND_WORDPRESS_URL: "https://support.example.com/wp-json/hccs/v1/inbound",
    INBOUND_WEBHOOK_SECRET: "test-secret-with-at-least-thirty-two-characters",
  } as Env;
}

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("Cloudflare inbound email transport", () => {
  it("forwards untouched raw MIME as base64 with the WordPress HMAC contract", async () => {
    const raw = "Authentication-Results: mx.cloudflare.net; spf=pass; dkim=pass; dmarc=pass\r\n"
      + "Authentication-Results: sender.example; dmarc=fail\r\n"
      + "From: customer@example.net\r\nTo: contact@example.com\r\nSubject: Hello\r\n\r\nOriginal body.";
    const { message, setReject } = emailMessage(raw);
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, init?: RequestInit) => {
      const headers = new Headers(init?.headers);
      const body = String(init?.body ?? "");
      expect(headers.get("content-type")).toBe("application/json");
      expect(headers.get("x-hccs-timestamp")).toMatch(/^[0-9]{10}$/);
      expect(await verifyHmac(headers.get("x-hccs-timestamp") + "." + body, headers.get("x-hccs-signature") ?? "", env().INBOUND_WEBHOOK_SECRET)).toBe(true);
      const payload = JSON.parse(body) as { raw_mime: string };
      expect(atob(payload.raw_mime)).toBe(raw);
      return new Response(JSON.stringify({ accepted: true }), { status: 201 });
    });
    vi.stubGlobal("fetch", fetchMock);

    await handleCloudflareEmail(message, env());

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(String(fetchMock.mock.calls[0][0])).toBe(env().INBOUND_WORDPRESS_URL);
    expect(setReject).not.toHaveBeenCalled();
  });

  it("permanently rejects messages larger than the WordPress receiving limit", async () => {
    const { message, setReject } = emailMessage("oversized", 15 * 1024 * 1024 + 1);
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);

    await handleCloudflareEmail(message, env());

    expect(setReject).toHaveBeenCalledOnce();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("rejects permanent WordPress 4xx validation failures without retrying", async () => {
    const { message, setReject } = emailMessage("From: a@example.net\r\n\r\nBody");
    vi.stubGlobal("fetch", vi.fn(async () => new Response("invalid recipient", { status: 422 })));

    await handleCloudflareEmail(message, env());

    expect(setReject).toHaveBeenCalledOnce();
  });

  it("throws on transient WordPress failures so the transport can retry", async () => {
    const { message, setReject } = emailMessage("From: a@example.net\r\n\r\nBody");
    vi.stubGlobal("fetch", vi.fn(async () => new Response("temporarily unavailable", { status: 503 })));

    await expect(handleCloudflareEmail(message, env())).rejects.toThrow("HTTP 503");
    expect(setReject).not.toHaveBeenCalled();
  });

  it("rejects mail when the forwarding secret is not configured", async () => {
    const { message, setReject } = emailMessage("From: a@example.net\r\n\r\nBody");
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);

    await handleCloudflareEmail(message, { ...env(), INBOUND_WEBHOOK_SECRET: "" });

    expect(setReject).toHaveBeenCalledOnce();
    expect(fetchMock).not.toHaveBeenCalled();
  });
});
