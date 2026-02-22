# PulseLink API Spec

Base path: `api/`

All JSON responses:
- Success: `{ "ok": true, "data": ... }`
- Error: `{ "ok": false, "error": "message" }`

## Auth
### `POST auth_register.php`
Request:
```json
{ "email": "x@example.com", "password": "secret123", "display_name": "Gav" }
```
Response includes user profile with `pulse_id`.

### `POST auth_login.php`
Request:
```json
{ "email": "x@example.com", "password": "secret123" }
```

### `POST auth_logout.php`
Destroy current session.

### `GET me.php`
Current authenticated user profile.

### `POST auth_resend_verification.php`
Resend email verification code.

### `POST auth_verify_email.php`
Request:
```json
{ "code": "123456" }
```

## Contact Graph
### `GET find_user.php?pulse_id=PL-XXXXXX`
Returns public profile for Add Contact search.

### `POST contact_request.php`
Request:
```json
{ "pulse_id": "PL-XXXXXX" }
```
Creates pending request.

### `GET contact_requests.php`
Returns pending incoming requests.

### `POST contact_respond.php`
Request:
```json
{ "request_id": 12, "action": "accept" }
```
Actions: `accept`, `decline`, `block`.

### `GET contacts.php`
Returns accepted mutual contacts with preview metadata.

## Messaging
### `GET messages.php?contact_id={user_id}&since={unix?}`
Returns thread messages sorted ascending.

### `POST send.php`
Request:
```json
{
  "contact_id": "u_xxx",
  "text": "Hello",
  "attachment": {
    "id": "a_xxx",
    "name": "image.png",
    "mime": "image/png",
    "size": 1024,
    "filename": "a_xxx.png"
  }
}
```
Creates message with optimistic-compatible status fields.

### `POST read_receipt.php`
Request:
```json
{ "contact_id": "u_xxx" }
```
Marks incoming thread messages as read.

## Profile
### `GET profile.php`
Returns own profile details.

### `POST profile.php`
Request:
```json
{ "display_name": "New Name" }
```
Updates display name.

## Attachments
### `POST upload.php` (`multipart/form-data`)
Field: `file`

### `GET file.php?id={attachment_id}`
Authorized attachment stream for sender/receiver only.
