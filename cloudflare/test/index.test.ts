import { describe, expect, it } from "vitest";
import worker from "../src/index";
import type { Env } from "../src/types";

describe("retired D1 inbound route", () => {
  it("returns 410 and does not process or persist legacy JSON email payloads", async () => {
    const response = await worker.fetch(
      new Request("https://worker.example/v1/inbound/email", {
        method: "POST",
        headers: { "content-type": "application/json" },
        body: JSON.stringify({
          messageId: "<legacy@example.net>",
          recipient: "contact@example.com",
          sender: "customer@example.net",
          textBody: "must not be persisted in Cloudflare",
        }),
      }),
      { APP_ENV: "test" } as Env,
    );

    expect(response.status).toBe(410);
    await expect(response.json()).resolves.toMatchObject({
      error: "inbound_endpoint_retired",
    });
  });
});

describe("retired D1 management routes", () => {
  const cases: Array<[string, string]> = [
    ["GET", "/v1/admin/teams"],
    ["POST", "/v1/admin/teams"],
    ["POST", "/v1/admin/teams/12/members"],
    ["GET", "/v1/admin/agents"],
    ["PUT", "/v1/admin/agents/agent-1/presence"],
    ["GET", "/v1/admin/pools"],
    ["POST", "/v1/admin/pools"],
    ["POST", "/v1/admin/pools/support/members"],
    ["GET", "/v1/admin/inboxes"],
  ];

  it.each(cases)("retires %s %s in favor of WordPress persistence", async (method, path) => {
    const response = await worker.fetch(
      new Request(`https://worker.example${path}`, {
        method,
        headers: { "content-type": "application/json" },
        body: method === "GET" ? undefined : JSON.stringify({}),
      }),
      { APP_ENV: "test", INBOUND_WEBHOOK_SECRET: "test-secret", INBOUND_WORDPRESS_URL: "https://wordpress.example/wp-json/hccs/v1/inbound" } satisfies Env,
    );

    expect(response.status).toBe(410);
    await expect(response.json()).resolves.toMatchObject({
      error: "management_api_retired",
    });
  });
});

describe("retired D1 agent workspace routes", () => {
  const cases: Array<[string, string]> = [
    ["GET", "/v1/agent/threads"],
    ["GET", "/v1/agent/threads/42"],
    ["POST", "/v1/threads/42/reply"],
  ];

  it.each(cases)("retires %s %s in favor of WordPress conversation persistence", async (method, path) => {
    const response = await worker.fetch(
      new Request(`https://worker.example${path}`, {
        method,
        headers: { "content-type": "application/json" },
        body: method === "GET" ? undefined : JSON.stringify({ body: "legacy reply" }),
      }),
      { APP_ENV: "test", INBOUND_WEBHOOK_SECRET: "test-secret", INBOUND_WORDPRESS_URL: "https://wordpress.example/wp-json/hccs/v1/inbound" } satisfies Env,
    );

    expect(response.status).toBe(410);
    await expect(response.json()).resolves.toMatchObject({
      error: "agent_api_retired",
    });
  });
});

describe("retired D1 sender verification routes", () => {
  const cases: Array<[string, string]> = [
    ["POST", "/v1/admin/senders/domain"],
    ["GET", "/v1/admin/senders/domain"],
    ["POST", "/v1/admin/senders/email"],
    ["GET", "/v1/admin/senders/email"],
  ];

  it.each(cases)("retires %s %s in favor of WordPress sender verification", async (method, path) => {
    const response = await worker.fetch(
      new Request(`https://worker.example${path}`, {
        method,
        headers: { "content-type": "application/json" },
        body: method === "GET" ? undefined : JSON.stringify({ domain: "example.com", email: "support@example.com" }),
      }),
      { APP_ENV: "test" } as Env,
    );

    expect(response.status).toBe(410);
    await expect(response.json()).resolves.toMatchObject({
      error: "sender_verification_api_retired",
    });
  });
});
