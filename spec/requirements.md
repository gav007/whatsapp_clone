# PulseLink Professional Messaging Spec

## Goal
Build a professional web messaging app with account security, explicit social graph controls, and WhatsApp-style chat behavior.

## Core Product Model
- Every account has a unique shareable `pulse_id` (example: `PL-A3F9X2`).
- Users connect through contact requests and acceptance.
- Contacts are not "all users"; contacts are explicit accepted relationships.

## Scope
- PHP + MySQL backend APIs.
- Single-page web client (HTML/CSS/JS).
- Register/login/logout + email verification.
- Contact search by Pulse ID, request send/respond, pending request inbox.
- One-to-one messaging with text + attachment support.
- Read receipts and message status ticks.
- Profile/settings panel with editable display name and copyable Pulse ID.

## Data Requirements
### Users
Each user record includes:
- `id`
- `email`
- `password_hash`
- `pulse_id` (unique)
- `display_name`
- `avatar_color`
- `last_seen`
- `created_at`
- `email_verified_at`

### Contacts
Contact relationship record includes:
- `id`
- `requester_id`
- `recipient_id`
- `status` (`pending`, `accepted`, `declined`, `blocked`)
- `created_at`
- `accepted_at`
- `updated_at`

### Messages
Message record includes:
- `id`
- `sender_id`
- `receiver_id`
- `text`
- `attachment_json` (nullable)
- `timestamp`
- `delivered_at` (nullable)
- `read_at` (nullable)
- `deleted_for_json` (nullable)

## Functional Requirements
1. User can register and receive a unique `pulse_id`.
2. User can login/logout with session auth.
3. User can view and edit profile display name.
4. User can search users by `pulse_id` without exposing email.
5. User can send contact requests.
6. Recipient can accept/decline requests.
7. Contact list shows only accepted contacts.
8. User can send text and attachments.
9. Sender sees optimistic message bubble immediately.
10. Sender sees message ticks: sent, delivered, read.
11. Receiver opening a conversation marks messages read.
12. Polling adapts with tab visibility state.
13. Browser tab title shows unread count.

## UI Requirements
- Theme: yellow/black visual language.
- Desktop: three-column layout.
  - Left: chats/requests/search/add-contact.
  - Center: active chat.
  - Right: profile/settings.
- Mobile: collapses to panel-based flow.
- Add-contact modal with debounced Pulse ID lookup.

## Storage Requirements
- Backend is MySQL-first and mandatory in runtime.
- JSON fallback is removed from app runtime.
- One-time migration script imports legacy JSON data into MySQL.
- App returns clear configuration error when DB env vars are missing.
- Local testing supports per-tab isolated sessions so two accounts can be used side-by-side in one browser.

## Out of Scope
- Group chat.
- Voice/video calling.
- End-to-end encryption.

## Acceptance Criteria
- Two verified users can connect only after request acceptance.
- Unconnected users cannot open/send direct messages.
- Read receipts update when recipient opens conversation.
- Add-by-Pulse-ID flow works end-to-end.
- Profile panel shows Pulse ID + copy interaction.
- App behavior remains stable with adaptive polling and no heavy flicker.
