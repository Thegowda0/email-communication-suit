import { json, safeEqual } from "./security";
import { getAgentThread, listAgentThreads } from "./agent-threads";
import { handleCloudflareEmail } from "./email-ingress";
import { consumeOutbound, createReply, dispatchPendingOutbound } from "./outbound";
import { addSenderDomain, refreshSenderDomain, requestSingleSenderVerification, refreshSingleSenderVerification } from "./sender-verification";
import { listTeams, createTeam, setTeamMember, listAgents, updateAgentPresence, listPools, createPool, setPoolMember } from "./team-admin";
import type { Env, OutboundQueueMessage } from "./types";

/**
 * The legacy JSON/D1 inbound endpoint is intentionally disabled. All new
 * inbound mail must arrive through the Email Worker raw-MIME bridge and be
 * persisted by the WordPress Communication Suite endpoint.
 */
async function rejectLegacyInbound(): Promise<Response> {
  return json({
    error: "inbound_endpoint_retired",
    message: "Inbound email is handled by the WordPress Communication Suite transport endpoint.",
  }, 410);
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
      return rejectLegacyInbound();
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
