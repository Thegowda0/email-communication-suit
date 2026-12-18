import { json } from "./security";
import { handleCloudflareEmail } from "./email-ingress";
import { consumeOutbound, dispatchPendingOutbound } from "./outbound";
import { addSenderDomain, refreshSenderDomain, requestSingleSenderVerification, refreshSingleSenderVerification } from "./sender-verification";
import type { Env, OutboundQueueMessage } from "./types";

/**
 * Agent workspace data and customer replies are persisted by WordPress.
 * Retire the old D1-backed thread API to prevent split-brain conversations.
 */
function rejectLegacyAgentWorkspace(): Response {
  return json({
    error: "agent_api_retired",
    message: "Use the authenticated WordPress Communication Suite agent workspace API.",
  }, 410);
}

/**
 * The legacy JSON/D1 inbound endpoint is intentionally disabled. All new
 * inbound mail must arrive through the Email Worker raw-MIME bridge and be
 * persisted by the WordPress Communication Suite endpoint.
 */
/**
 * Management state is owned by the WordPress plugin. These D1-backed
 * management routes are retired so Cloudflare cannot become a second source
 * of truth for teams, agents, pools, or inbox configuration.
 */
function rejectLegacyManagement(): Response {
  return json({
    error: "management_api_retired",
    message: "Manage inboxes, teams, agents and pools through the authenticated WordPress Communication Suite API.",
  }, 410);
}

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
    if (
      /^\/v1\/admin\/(teams|agents|pools|inboxes)$/.test(url.pathname) ||
      /^\/v1\/admin\/teams\/[0-9]+\/members$/.test(url.pathname) ||
      /^\/v1\/admin\/agents\/[^/]+\/presence$/.test(url.pathname) ||
      /^\/v1\/admin\/pools\/[a-zA-Z0-9_-]+\/members$/.test(url.pathname)
    ) {
      return rejectLegacyManagement();
    }
    if (
      url.pathname === "/v1/agent/threads" ||
      /^\/v1\/agent\/threads\/[0-9]+$/.test(url.pathname) ||
      /^\/v1\/threads\/[0-9]+\/reply$/.test(url.pathname)
    ) {
      return rejectLegacyAgentWorkspace();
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
    return json({ error: "not_found" }, 404);
  },

  async queue(batch: MessageBatch<OutboundQueueMessage>, env: Env): Promise<void> {
    await consumeOutbound(batch, env);
  },

  async scheduled(_controller: ScheduledController, env: Env): Promise<void> {
    await dispatchPendingOutbound(env);
  },
};
