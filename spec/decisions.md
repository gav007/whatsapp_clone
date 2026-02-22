# Key Decisions

## 2026-02-22
- Replaced implicit "all users are contacts" model with explicit contact request graph.
- Added unique shareable `pulse_id` for user discovery.
- Added profile identity fields: `display_name`, `avatar_color`, `last_seen`.
- Added `contacts` relation table with statuses (`pending`, `accepted`, `declined`, `blocked`).
- Added message state fields (`delivered_at`, `read_at`, `deleted_for_json`) for tick/read behavior.
- Added required APIs for search/request/respond/read-receipt/profile management.
- Shifted UI to yellow/black three-panel design with add-contact modal and requests inbox.
- Implemented adaptive polling via Page Visibility API.
- Added optimistic send flow and unread document title count.
- Committed runtime storage to MySQL only, removed JSON fallback from message/account runtime.
- Added one-time migration script to import legacy JSON data into MySQL.
- Kept local filesystem use only for attachment files and outbox debug log.
- Added `storage/db_config.php` fallback for local LAMP testing when Apache env vars are not yet configured.
- Added helper scripts `scripts/setup_system_mariadb.sh` and `scripts/inspect_db.sh` for DB setup/inspection workflow.
- Added periodic session identity sync (`api/me.php`) in the web client to prevent stale account context when multiple tabs share the same PHP session cookie.
- Added per-tab session override (`X-PulseLink-Tab-Session`) so separate browser tabs can test different accounts without clobbering each other in local LAMP mode.
- Aliased contact-request query columns to avoid `contacts.id`/`users.id` collisions that could produce invalid request IDs in some PDO environments.
