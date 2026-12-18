# Team, agent and pool administration

The authenticated Cloudflare admin API provides:

- `GET/POST /v1/admin/teams` to list and create teams.
- `POST /v1/admin/teams/:id/members` to add or update an agent's team role, eligibility and team capacity override.
- `GET /v1/admin/agents` to inspect agent availability and workload counters.
- `PUT /v1/admin/agents/:agentId/presence` to set availability and the global maximum open-thread limit.
- `GET/POST /v1/admin/pools` to list and create shared pools.
- `POST /v1/admin/pools/:poolKey/members` to add or update pool eligibility.

All routes require the server-side bearer token. Agent IDs are opaque WordPress user identifiers represented as strings; no browser-supplied sender identity is accepted. Newly registered agents start unavailable. A zero capacity means no explicit cap. Setting an agent unavailable prevents future automatic assignment but does not reassign existing threads.

## Assignment behavior

- The inbox's `routing_mode` is authoritative. `team` considers eligible members of active team routes; `shared_pool` considers eligible members of active pool routes; `manual` deliberately does not auto-assign.
- Candidates must be marked available.
- Team-specific capacity overrides the global agent cap when set; if both are set, the lower positive limit applies. A zero limit means inherit/unlimited.
- Load-aware routing prefers the lowest open-thread count. Round-robin routing prefers the agent with the oldest assignment timestamp, then lower workload and stable agent ID.
- Capacity reservation and thread claim are performed in one D1 batch. A unique reservation token links the presence reservation to the claimed thread.
- Migration `0007_assignment_capacity_triggers.sql` reconciles workload counters from canonical open/pending threads whenever assignment, status or deletion changes occur.

These changes are the initial assignment implementation. Full D1 integration/concurrency tests, assignment lifecycle endpoints, agent self-service presence and the complete agent workspace remain outstanding. Do not treat this milestone as production-ready.

## Management UI

The prior WordPress wp-admin management menu has been removed from plugin initialization. The isolated application entry points are:

- Administrator sign-in: `/communication/admin/login/`
- Administrator workspace: `/communication/admin/`
- Agent sign-in: `/communication/agent/login/`
- Agent workspace: `/communication/agent/`

The current portal is an access-controlled shell; team, inbox, routing and sender-management screens still need to be migrated into the isolated administrator workspace. The old wp-admin screen must not be used as the management interface.
