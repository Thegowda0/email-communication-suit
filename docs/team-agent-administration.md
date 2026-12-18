# Team, agent and pool administration

The authenticated Cloudflare admin API provides:

- `GET/POST /v1/admin/teams` to list and create teams.
- `POST /v1/admin/teams/:id/members` to add or update an agent's team role, eligibility and capacity override.
- `GET /v1/admin/agents` to inspect agent availability and workload counters.
- `PUT /v1/admin/agents/:agentId/presence` to set availability and an optional maximum open-thread limit.
- `GET/POST /v1/admin/pools` to list and create shared pools.
- `POST /v1/admin/pools/:poolKey/members` to add or update pool eligibility.

All routes require the server-side bearer token. Agent IDs are opaque WordPress user identifiers represented as strings; no browser-supplied sender identity is accepted. Newly registered agents start unavailable. A zero capacity means no explicit cap. Setting an agent unavailable prevents future automatic assignment but does not reassign existing threads.

These endpoints configure routing membership and availability. The WordPress administrator screen is available under Communication Suite → Teams & Agents. It can create teams and shared pools, add team/pool members, and update agent availability and capacity through the server-side Cloudflare API proxy. Agent self-service presence, assignment fairness/locking tests, and complete agent workspace remain follow-up work. Do not treat this milestone as production-ready.
