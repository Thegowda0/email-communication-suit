import { describe, expect, it } from "vitest";
import { getAgentThread, listAgentThreads } from "../src/agent-threads";
import type { Env } from "../src/types";

const env = { API_BEARER_TOKEN: "server-secret" } as Env;

describe("agent thread API authorization", () => {
  it("rejects requests without the server-side bearer token", async () => {
    const response = await listAgentThreads(new Request("https://worker.test/v1/agent/threads"), env);
    expect(response.status).toBe(401);
  });

  it("rejects requests without a trusted agent identity", async () => {
    const response = await getAgentThread(new Request("https://worker.test/v1/agent/threads/7", {
      headers: { authorization: "Bearer server-secret" },
    }), env, 7);
    expect(response.status).toBe(401);
  });

  it("rejects an invalid agent identity format", async () => {
    const response = await listAgentThreads(new Request("https://worker.test/v1/agent/threads", {
      headers: { authorization: "Bearer server-secret", "x-hccs-agent-id": "agent with spaces" },
    }), env);
    expect(response.status).toBe(401);
  });
});
