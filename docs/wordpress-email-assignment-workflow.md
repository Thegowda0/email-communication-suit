# WordPress email assignment workflow

This document describes the supervisor queue and agent inbox in the WordPress Communication Suite plugin. It is separate from the Cloudflare service API documentation.

## Supervisor queue

Open the standalone admin workspace at \`/control/?view=conversations\`. The queue offers four views:

- **Unassigned** — active conversations with no agent.
- **All open** — active conversations whether assigned or unassigned.
- **Closed** — closed conversations, shown read-only.
- **All conversations** — all statuses, including archived records, shown read-only where assignment is not allowed.

For an open conversation, a supervisor can assign it to an eligible HelpCenter agent, reassign it to another agent, or set it to **Unassigned**. Assignment changes are recorded in the audit log.

## Manual assignment override

Manual assignment and manual unassignment are deliberate overrides of inbox auto-routing. The thread's \`assignment_locked\` flag records that override. Automatic inbound assignment and the unassigned-thread retry job skip a thread with this flag, so a supervisor's unassignment does not get silently undone by the next customer email or retry pass.

The inbox routing rule itself is not changed by a per-thread assignment. Agent availability and capacity continue to apply to automatic assignment; a supervisor's manual assignment is an administrative override.

Closed conversations can be reopened by a supervisor from the queue. Archived threads remain read-only and cannot be assigned or reopened through this workflow.

## Agent workspace

Agents use \`/workspace/\` and the **Assigned to me** and **Closed conversations** views. Agent thread queries remain scoped to the authenticated agent's own assignments. The existing supervisor visibility rule does not grant supervisor-only accounts access to the agent workspace; the user must also have the agent capability.

Agents can close an active conversation from its detail view. The close operation locks the thread and rechecks ownership, so a stale page cannot close a conversation after it has been reassigned. A supervisor can reopen a closed conversation from the admin queue; reopening returns it to the open queue without discarding its assignment. Agent reply persistence also rechecks current ownership under the thread lock, so a reassigned agent cannot continue replying from a previously loaded page.

## REST endpoints

The WordPress REST namespace is \`/wp-json/hccs/v1\`:

- \`GET /admin/threads?view=unassigned|open|closed|all\` — supervisor-only queue.
- \`POST /admin/threads/{thread_id}/assignment\` — supervisor-only assignment mutation. JSON body: \`{"assigned_user_id": 123}\` to assign, or \`{"assigned_user_id": 0}\` to return the thread to the manually unassigned queue.
- \`GET /agent/threads?view=assigned|closed\` — authenticated agent's own thread list.
- \`GET /agent/threads/{thread_id}\` — thread detail, restricted to its assigned agent (or an agent who is also a supervisor).

Admin and agent routes continue to use their separate Communication Suite sessions and route-specific REST authentication. Assignment mutations require the admin session and the session-bound CSRF nonce.

## Schema

Database version 18 adds \`hccs_threads.assignment_locked\` and an index used by assignment retry selection. Existing rows default to unlocked, preserving the configured automatic routing behavior for historical unassigned threads.


## Admin conversation history

In \`/control/?view=conversations\`, open a customer or subject link to review the full customer-visible email history. Inbound customer emails and outbound team replies are displayed chronologically with sender, recipient, timestamp and delivery state. Clean attachments can be downloaded through an admin-session-protected route; pending or quarantined attachments remain blocked. Internal staff chat messages and internal attachments are never included in this customer conversation history.

## Agent email notifications

The assigned agent workspace shows unread email alerts for new assignments, reassignments, removed assignments, customer replies and reopened/closed conversations. Each alert is stored against its recipient's WordPress user ID, and an agent cannot mark another agent's alerts as read. Opening an assigned thread marks that user's alerts for that thread as read. The thread list shows a per-thread unread count.

The notification API is scoped to an authenticated agent session:

- \`GET /agent/thread-notifications?after_id={notification_id}\` — latest unread alerts, newly arrived alerts, unread total and current notification cursor.
- \`POST /agent/thread-notifications/read\` — mark all alerts, selected notification IDs or one thread's alerts as read.

Optional desktop notifications use the browser's notification permission and the existing per-user desktop-alert preference. The in-app notification panel remains available without granting desktop permission.

Email-thread notification records use database version 19 and are separate from the internal-messaging notification table, preserving the boundary between customer email and private staff conversations.

## Search, filters and sorting

The `/workspace/` agent inbox and `/control/?view=conversations` supervisor queue support search across customer name, customer email and subject. Both lists can be narrowed by priority and last-activity date range, then sorted by newest activity, oldest activity, priority or customer name. Invalid sort values fall back to newest activity; date values are accepted only as valid `YYYY-MM-DD` dates. SQL values are prepared separately from the whitelisted sort expressions. Each view remains bounded to 200 matching rows.

The REST list endpoints accept the same optional controls:

- `GET /agent/threads?view=assigned|closed&q=...&priority=all|low|normal|high|urgent&sort=recent|oldest|priority|customer&date_from=YYYY-MM-DD&date_to=YYYY-MM-DD`
- `GET /admin/threads?view=unassigned|open|closed|all&q=...&priority=all|low|normal|high|urgent&sort=recent|oldest|priority|customer&date_from=YYYY-MM-DD&date_to=YYYY-MM-DD`

## Supervisor bulk assignment

In an active supervisor queue, select up to 50 open conversations and choose one agent or **Unassigned**. The server revalidates supervisor permission and agent eligibility, locks all selected rows in ascending thread-ID order, and verifies that every thread still exists and is active before it changes any row. If even one selected conversation is closed, archived or missing, the full batch is cancelled. Successful batches write per-thread audit entries and issue assignment/reassignment notifications only after the transaction commits.

The REST equivalent is `POST /admin/threads/bulk-assignment` with JSON `{"thread_ids":[101,102],"assigned_user_id":123}`; use `0` for manual unassignment. The selected ID list is restricted to 1–50 entries and uses the same all-or-nothing validation as the standalone control centre.

## Pagination

The agent inbox and supervisor queue now show 10, 25 or 50 conversations per page. The list shows the displayed range and total number of matches, and page navigation retains the active queue and search filters. Requests for pages beyond the last page are clamped to the final available page. Existing internal callers of `for_agent()` and `for_admin()` retain their prior array return shape and 200-row ceiling; the portal and REST list endpoints use the new page-aware query methods.

The REST list endpoints accept `page` (minimum 1) and `per_page` (10, 25 or 50), and return a `pagination` object containing `page`, `per_page`, `total` and `total_pages`.

## Saved filter views

Agents can save and reuse their own inbox filters from `/workspace/`; supervisors can do the same in `/control/?view=conversations`. A saved view captures search text, priority, sort order and the date range. Applying a saved view restores those filters and starts at the first page. Each user can save up to 10 views in each workspace; a view is updated when a new view is saved under the same normalized name.

Saved views are held in WordPress user metadata, with separate `agent` and `admin` keys. They are not shared among agents, do not alter inbox routing or assignment, and require the corresponding existing agent-workspace or supervisor permission. No database schema change is required.

## End-to-end lifecycle integration test

The WordPress database integration suite includes `test_end_to_end_inbound_agent_reply_smtp_delivery_customer_reply_and_closure`. It exercises a complete email support lifecycle against the WordPress persistence layer:

1. A signed raw-MIME customer email is dispatched through the inbound REST route and routed to an available team agent.
2. The assigned agent posts a customer-facing reply through the agent REST endpoint; the test verifies the transactional message/outbox records and RFC `In-Reply-To` / `References` headers.
3. The normal outbound batch worker claims and delivers the queued email. WordPress's `pre_http_request` filter intercepts only the SMTP2GO send URL and returns a deterministic provider response, so no external email is sent and no live SMTP2GO credential is required.
4. An authenticated SMTP2GO `delivered` webhook is dispatched and the message/provider delivery state is verified.
5. A customer reply referencing the outbound RFC Message-ID is received and must append to the original thread, preserving assignment and generating the assigned agent's customer-reply notification.
6. The agent closes the thread, a supervisor reopens it, and the agent closes it again.

This is an automated integration test rather than a live-provider acceptance test. It validates the WordPress workflow, worker state transitions, webhook authentication and email threading without sending real customer messages. Live SMTP2GO account verification, provider-side delivery and actual mailbox receipt still require a separately controlled staging test with approved test addresses.


The delivery-event regression coverage verifies the early-webhook case inside the actual WordPress outbox worker's mocked HTTP request: while the SMTP2GO send request is in flight, the test delivers a provider event using the RFC `Message-ID`, before the provider `email_id` is returned. The webhook receiver preserves the angle-bracketed identifier and correlates the event to the queued message; when the mocked send API response then returns, outbox finalization must retain the earlier `delivered` state rather than downgrade it to `sent/processed`. This remains a mocked integration test; it does not contact SMTP2GO or send live mail.
