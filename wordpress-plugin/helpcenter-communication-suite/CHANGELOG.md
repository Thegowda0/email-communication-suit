# Changelog

## 0.1.1 — Unreleased

- Added canonical standalone agent workspace routes: `/workspace/` and `/workspace/login/`.
- Added canonical standalone administrator control-centre routes: `/control/` and `/control/login/`.
- Preserved the earlier `/communication/agent/` and `/communication/admin/` routes as compatibility aliases.
- Updated portal navigation, login redirects and post-action redirects to use the canonical standalone URLs.
- Added one-time rewrite-rule refresh for the new route set.
- Added standalone administrator delivery-queue and attachment-security read views with live status counts and recent records.
- Added nonce-protected standalone retry controls for failed outbound email, reusing the transactional retry primitive and its audit event.
- Added standalone attachment rescan and quarantined-file deletion controls; scanner verdicts remain authoritative, and destructive actions retain their existing audit logging.
- No mail delivery, routing, identity, permissions or stored conversation data was intentionally changed.

## 0.1.0

- Initial Communication Suite plugin foundation.
