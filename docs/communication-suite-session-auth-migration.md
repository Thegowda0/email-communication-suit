# Communication Suite session-auth migration map

Status: implementation planning and route inventory; no authentication behavior is changed by this document.

## Existing identity contract

WordPress users remain the identity and credential source. Communication Suite sessions are separate, opaque bearer sessions stored as SHA-256 token digests in `hccs_sessions`. The existing `HCCS_Sessions` provider creates, resolves, and revokes those records and revalidates the relevant HelpCenter/HCK permission.

The portal login currently authenticates with `wp_authenticate()`, then issues a WordPress auth cookie. This is a compatibility bridge, not independent portal authentication. Do not describe the portal as independently authenticated until the cookie and REST migration below is complete.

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

## Required migration sequence

1. Add separate HttpOnly, Secure-when-HTTPS, SameSite=Lax cookies for admin and agent sessions. Cookie values are the one-time opaque tokens; never store the raw token in the database or expose it to page JavaScript.
2. Add a session-authentication bridge that resolves the correct cookie for each route family and establishes the WordPress user context only for the duration of that request. Reject cross-scope use. For staff-only messaging routes, accept either scope but still run the existing internal-messaging authorization.
3. Add a session-bound CSRF token for browser mutations. Compare it in constant time and validate the request Origin against the site origin. Do not treat a WordPress REST nonce as a substitute for a session-bound CSRF token.
4. Convert portal page guards, sign-in, sign-out, and password-reset completion to use the scoped sessions. Do not call `wp_logout()` as a side effect of entering the wrong portal.
5. Migrate REST and attachment authorization together. Preserve all existing assignment, group-membership, participant, attachment scan-status, and provider-signature checks.
6. Add integration tests for cross-scope rejection, expiry, revocation, role removal, CSRF missing/invalid, foreign Origin, logout, and attachment authorization. Only then remove the WordPress-cookie dependency from the standalone portal.

## Security invariants

- Admin sessions never authorize agent thread access or agent attachment downloads unless the account separately signs into the agent portal and holds an agent-scoped session.
- Agent sessions never authorize suite administration.
- Internal staff messaging accepts either authenticated staff scope but never customer sessions.
- Permission is revalidated against the current WordPress account on every session resolution.
- State-changing browser requests require CSRF validation; GET downloads still require scoped authentication and resource-level authorization.
- Provider webhooks retain their independent signature authentication and are not routed through browser session authentication.
- No session token, password, CSRF secret, or attachment encryption key is written to logs.
