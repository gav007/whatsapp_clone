# PulseLink to WhatsApp-Style (Pulse ID Only)

## Purpose
This roadmap defines a phased implementation path to evolve PulseLink into a production-grade WhatsApp-style app **without phone numbers**. Identity remains app-native (`pulse_id`) with email/password verification.

Audience: next AI/developer continuing this codebase.

## Current Baseline (already present)
- Account registration/login/logout with email verification.
- Unique `pulse_id` identity.
- Contact request + accept/decline flow.
- 1:1 messaging with attachments and read/delivery state.
- MariaDB-backed persistence and smoke tests.

## Delivery Rules (for next AI)
1. Implement one phase at a time.
2. For each phase:
- Update `spec/requirements.md` and `spec/api.md` first.
- Record decisions in `spec/decisions.md`.
- Add/adjust DB migration scripts in `scripts/`.
- Add or extend tests in `tests/`.
- Run `./tests/smoke_test.sh` before finishing.
3. Keep backward compatibility for existing API responses unless spec explicitly changes.

## Phase 1: Realtime + Presence (Critical UX)
Goal: Remove polling feel and make chat realtime.

### Backend
- Add WebSocket service (Ratchet/Swoole/Node sidecar) with session auth bridge.
- Emit events:
- `presence:update`
- `typing:start`, `typing:stop`
- `message:new`, `message:delivered`, `message:read`
- Add short-lived websocket auth token endpoint (`POST api/realtime_token.php`).

### Data
- Add `user_presence` table (`user_id`, `state`, `last_active_at`, `device_id`).
- Optional: `typing_state` in Redis/in-memory store (TTL-based).

### Frontend
- Replace frequent polling with websocket subscriptions.
- Keep polling fallback for network failures.
- Show online/offline and typing indicators in thread header.

### Tests
- Add integration test for message delivery within session.
- Add fallback test: websocket unavailable -> polling still works.

### Exit Criteria
- New messages and read states update sub-second for active peers.
- UI remains usable if realtime channel drops.

## Phase 2: Message UX Parity
Goal: Achieve expected modern messaging behavior.

### Backend
- New endpoints:
- `POST api/message_edit.php`
- `POST api/message_delete.php` (delete for me / everyone with time limit)
- `POST api/message_react.php`
- `POST api/message_reply.php`
- Add server-side validation for edit/delete windows.

### Data
- Extend `messages`:
- `edited_at`, `deleted_at`, `reply_to_message_id`, `forwarded_from_id`
- Add `message_reactions` table (`message_id`, `user_id`, `emoji`, unique pair).

### Frontend
- Context menu per message: reply/edit/delete/react/forward.
- Render reply preview cards and “edited” labels.
- Add in-chat search (local thread first, then server query endpoint).

### Tests
- Edit window enforcement tests.
- Delete-for-everyone authorization tests.
- Reaction idempotency tests.

### Exit Criteria
- Reply/edit/delete/react flows are stable and permission-safe.

## Phase 3: Media/Voice Feature Set
Goal: Match expected media messaging functionality.

### Backend
- Upload pipeline hardening:
- MIME sniffing (not only extension)
- Virus scan hook
- Image thumbnail generation
- Add audio message endpoint and waveform metadata support.

### Data
- Add `media_assets` table (`id`, `owner_id`, `kind`, `mime`, `size`, `duration_ms`, `thumb_path`, `storage_key`).
- Migrate message attachment references to `media_assets.id`.

### Frontend
- Voice note recorder (start/stop/playback).
- Image/video preview with lightbox.
- Upload progress bars and retry controls.

### Tests
- File type/size enforcement tests.
- Voice message upload + playback metadata roundtrip test.

### Exit Criteria
- Reliable media sends with previews and retries.

## Phase 4: Groups + Admin Controls
Goal: Add group communication core.

### Backend
- New entities/endpoints:
- `groups`, `group_members`, `group_invites`
- `api/groups_create.php`, `api/groups_update.php`, `api/groups_members.php`, `api/groups_invite.php`
- Group permissions model (owner/admin/member).

### Data
- Add group message scope (`conversation_type`, `conversation_id`) or separate `group_messages` table.
- Add member role/state columns.

### Frontend
- Group creation wizard.
- Member management UI (promote/demote/remove).
- Group chat list + badges.

### Tests
- Permission tests for admin actions.
- Message visibility tests for member vs non-member.

### Exit Criteria
- Stable group creation, membership changes, and messaging.

## Phase 5: Privacy + Security Hardening
Goal: Improve trust and abuse resistance.

### Backend
- Add rate limits (auth, requests, messaging, uploads).
- Add suspicious login detection and session/device listing endpoint.
- Add block/report endpoints and moderation queue.

### Data
- `user_devices`, `auth_events`, `abuse_reports`, `rate_limit_buckets`.

### Frontend
- Security settings:
- Active sessions list with revoke action
- Login alert preferences
- Privacy controls (last seen/profile visibility)

### Tests
- Brute-force mitigation tests.
- Block/report enforcement tests.

### Exit Criteria
- Abuse controls and session security are operational.

## Phase 6: Optional E2EE Architecture (Advanced)
Goal: Introduce end-to-end encryption model.

### Backend
- Store only encrypted payloads and key envelopes.
- Add pre-key upload/fetch APIs.

### Data
- `device_keys`, `pre_keys`, `message_key_envelopes`.

### Frontend
- Device key generation/rotation.
- Safety number / key verification UI.

### Tests
- Cross-device decrypt tests.
- Key rotation regression tests.

### Exit Criteria
- Server cannot decrypt message content.

## Phase 7: Multi-Device + Offline Sync
Goal: WhatsApp-like continuity across devices.

### Backend
- Device-scoped sessions and sync cursors.
- Delta sync APIs for contacts/messages/media.

### Data
- `sync_cursors`, per-device ack/read checkpoints.

### Frontend
- Device management panel.
- Offline queue + automatic replay with dedupe.

### Tests
- Conflict resolution and idempotent replay tests.

### Exit Criteria
- Two active devices stay consistent with minimal drift.

## Phase 8: Production Deployment Readiness
Goal: Make it safe to deploy and operate.

### Platform
- Split runtime roles:
- Web/API
- Realtime worker
- Queue worker
- Media processor
- Move uploads to object storage (S3-compatible) + CDN.
- Add backup/restore automation.

### Observability
- Central logs, metrics, tracing.
- Alerts for DB latency, queue lag, error rate.

### CI/CD
- Lint + unit + integration + smoke in pipeline.
- Migration checks and rollback strategy.

### Exit Criteria
- Repeatable deployments, monitoring, and rollback ready.

## Suggested Branching Strategy
- `main`: stable tested baseline.
- `feature/phase-1-realtime`, `feature/phase-2-message-ux`, etc.
- Merge only when phase exit criteria + tests pass.

## Immediate Next Branch Tasks (recommended)
1. Phase 1 spec updates (`spec/requirements.md`, `spec/api.md`).
2. Create realtime token endpoint scaffold.
3. Add websocket client abstraction with polling fallback.
4. Add tests for presence + typing event flow.
