# Communication Suite session-auth migration map

Status: scoped-session authentication and the portal password-recovery entry point are implemented on the feature branch. The latest logout/attachment integration changes require a clean CI run; this is not a production release.

## Existing identity contract

WordPress users remain the identity and credential source. Communication Suite sessions are separate, opaque bearer sessions stored as SHA-256 token digests in `hccs_sessions`. The existing `HCCS_Sessions` provider creates, resolves, and revokes those records and revalidates the relevant HelpCenter/HCK permission.

The portal login authenticates with `wp_authenticate()` and issues only a scoped HttpOnly Communication Suite session cookie. It does not issue a WordPress auth cookie. The request bridge resolves admin, agent and staff-only routes by scope; protected REST mutations require a same-origin request and a CSRF nonce tied to that individual session. The portal links to the existing WordPress password-reset flow; reset completion uses the existing password hooks to revoke active scoped sessions. Full production validation remains separate follow-up work.

## Route authorization inventory

| Route family | Intended session scope | Additional authorization |
| --- | --- | --- |
| `/hccs/v1/agent/threads*` | agent | Existing assignment and reply checks remain authoritative |
| `/hccs/v1/agent/presence*` | agent | Agent workspace permission |
| `/hccs/v1/agent/attachments/*` | agent | Attachment must belong to a thread the agent may access |
| `/hccs/v1/agent/internal-*` | agent or admin | Internal messaging permission; group membership/participant checks remain authoritative |
| `/hccs/v1/agent/notification-*` | agent or admin | Internal messaging permission |
| `/hccs/v1/admin/*` | admin | Suite-management permission |
| `/hccs/v1/health` | public | No private account data |
| `/hccs/v1/inbound` | signed provider request | Existing webhook HMAC authentication; never a browser session |
| `/hccs/v1/delivery-webhook*` | signed provider request | Existing provider signature verification; never a browser session |

The internal messaging routes intentionally live below the `/agent/` URL prefix while allowing supervisors as well as agents. Their effective scope must therefore be `staff` (either valid admin or agent session), not inferred solely from the URL prefix.

## Migration status

1. **Complete:** Separate HttpOnly, Secure-when-HTTPS, SameSite=Lax admin and agent cookies. Raw tokens are not stored in the database or exposed to page JavaScript.
2. **Complete:** The request bridge resolves admin, agent and staff-only route scopes. Cross-scope cookies are rejected; internal staff routes accept either scope and retain their existing permission checks.
3. **Complete:** REST mutations require same-origin Origin validation and a CSRF nonce derived from the active session ID. Portal REST clients now send the session-specific nonce.
4. **Implemented on the feature branch:** Portal sign-in creates the scoped session; sign-out revokes it; the standalone workspace requires the matching scope. Both login pages link to the existing WordPress password-reset flow, whose password-change hooks revoke active scoped sessions. Live-environment reset verification remains pending.
5. **Complete in the request path:** Existing REST and attachment permission callbacks now receive the scoped user identity, while thread assignment, group membership, participant, scan-status and provider-signature checks remain in place.
6. **Integration cases added:** CI covers scope separation, internal staff scope, password-change revocation, CSRF origin/nonce rejection, expiry, role removal, scoped logout, and agent attachment route scope. The newest CI failure identified logout cookie cleanup and has been fixed; a clean run is still required before these changes are considered verified.

## Security invariants

- Admin sessions never authorize agent thread access or agent attachment downloads unless the account separately signs into the agent portal and holds an agent-scoped session.
- Agent sessions never authorize suite administration.
- Internal staff messaging accepts either authenticated staff scope but never customer sessions.
- Permission is revalidated against the current WordPress account on every session resolution.
- State-changing browser requests require CSRF validation; GET downloads still require scoped authentication and resource-level authorization.
- Provider webhooks retain their independent signature authentication and are not routed through browser session authentication.
- No session token, password, CSRF secret, or attachment encryption key is written to logs.
