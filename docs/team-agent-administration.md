# Team, agent and pool administration

The Communication Suite uses WordPress as its management database and HelpCenter as the source of agent identities and roles. Supervisors manage this configuration from the isolated **/control/** workspace under **Teams & agents**.

## Supervisor workspace

- Create and rename email teams.
- Add existing HelpCenter support-agent accounts to a team; set team-manager status, automatic-assignment eligibility, and an optional per-team open-thread cap.
- Remove an agent from an email team without changing their WordPress account or HCK ticket permissions.
- Set each agent's email availability to Available, Away or Unavailable and configure their global maximum number of open email threads.
- Create and rename named agent pools, add/remove existing agents, and change their routing eligibility.
- Activate or deactivate teams and pools without deleting membership data or changing their stable IDs/keys.
- Configure each inbox to route to a specific team, a named pool, the shared eligible-agent pool, or manual assignment.

The agent directory is read-only with respect to WordPress account creation and role assignment. New agent accounts must first be created or authorized through the existing HelpCenter user-management process; this plugin does not create or change HelpCenter/HCK roles.

## Active and inactive behavior

Deactivating a team or pool is reversible and preserves its memberships and inbox route references. A route attached to an inactive team or named pool remains visible in /control/, but automatic assignment pauses while that target is inactive. Inactive teams are also excluded from Shared Pool candidate selection, so their members cannot bypass a deactivation through another inbox's shared route. Reactivating the target resumes its existing route. Pool keys remain stable when the display name changes so inboxes do not lose their routing reference.

Changing a route or membership affects future automatic assignment only. It does not move existing conversations. Manual assignment overrides continue to take precedence until a supervisor changes the conversation assignment.

## Assignment behavior

- An inbox route is authoritative: Team routes use eligible team members; Named Pool routes use eligible pool members; Shared Pool routes consider eligible team members across teams; Manual routes do not auto-assign.
- Candidates must be marked Available and remain within their effective capacity.
- A positive per-team capacity overrides the agent's global limit when lower; zero means inherit the global agent limit.
- Agents marked Away or Unavailable are excluded from future automatic assignment. Existing assigned conversations remain with their current agent.
- The email workload counter includes open and pending email threads; it does not include HelpCenter/HCK tickets.

## Authenticated REST endpoints

All admin endpoints require the authenticated Communication Suite supervisor session and the existing same-origin/CSRF checks:

- `GET/POST /wp-json/hccs/v1/admin/teams` — list and create teams.
- `PUT/PATCH /wp-json/hccs/v1/admin/teams/{team_id}` — rename or change team status.
- `POST /wp-json/hccs/v1/admin/teams/{team_id}/members` and `DELETE /wp-json/hccs/v1/admin/teams/{team_id}/members/{user_id}` — manage team memberships, manager status, eligibility and team capacity.
- `GET /wp-json/hccs/v1/admin/agents` and `POST /wp-json/hccs/v1/admin/agents/{user_id}/presence` — view the agent directory and update email availability/global capacity.
- `GET/POST /wp-json/hccs/v1/admin/pools` and `PUT/PATCH /wp-json/hccs/v1/admin/pools/{pool_key}` — list/create/rename/activate/deactivate named pools.
- `POST /wp-json/hccs/v1/admin/pools/{pool_key}/members` and `DELETE /wp-json/hccs/v1/admin/pools/{pool_key}/members/{user_id}` — manage pool membership and eligibility.
- `POST /wp-json/hccs/v1/admin/inboxes/{inbox_id}/route` — save the routing mode, team or named pool for an inbox.

## Operational boundaries

These settings affect Communication Suite email only. They do not create WordPress users, grant HelpCenter roles, change HCK ticket assignments, or alter the customer's existing WordPress/HelpCenter identity. Production mail delivery still depends on the configured SMTP2GO or WordPress transport and verified senders.
