# Dedicated Communication Suite access

The Communication Suite is exposed through front-end application routes rather than the WordPress administration menu.

## Dedicated URLs

- Administrator sign-in: `/communication/admin/login/`
- Administrator workspace: `/communication/admin/`
- Agent sign-in: `/communication/agent/login/`
- Agent workspace: `/communication/agent/`

These routes are registered by the plugin and use WordPress authentication as the credential verifier. The application authorization boundary is the suite-specific capability set.

## Roles and authorization

- `hccs_suite_admin`: suite management capabilities (`hccs_manage_suite`, inbox/team administration, and view-all).
- `hccs_email_agent`: agent workspace only (`hccs_use_agent_workspace`).
- `hccs_email_manager`: agent workspace plus team-inbox visibility; it does not receive suite administration capabilities.
- WordPress `administrator`: can administer the suite and retains normal site administration privileges.

Suite administrator and agent roles are not granted `manage_options`. Non-site-admin suite roles are redirected away from `/wp-admin/` to their own workspace. Agents cannot use the suite administrator route, and administrators cannot use agent-only access as a substitute for their administrator capability.

## Isolation status

- The plugin no longer registers the old Communication Suite wp-admin menu screens.
- The dedicated sign-in pages check the requested area capability after authentication.
- The portal checks authorization on every workspace request; hiding navigation is not treated as access control.
- Agent and suite administrator sessions use the existing WordPress authentication cookie. This is not a separate identity provider or independent password database.
- The current pages are a secure application shell. The full inbox, routing, sender settings, team management, and agent conversation UI still need to be migrated into these isolated routes before the suite is operational end-to-end.

## Operational notes

After updating/activating the plugin, rewrite rules are flushed so the dedicated URLs resolve. If a site uses a reverse proxy or custom WordPress permalink configuration, verify that these paths are passed to WordPress. Do not expose the Cloudflare service bearer token in browser code; portal requests must continue to use authenticated server-side proxies.
