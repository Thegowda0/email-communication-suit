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
