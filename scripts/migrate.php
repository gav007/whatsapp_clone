#!/usr/bin/env php
<?php
declare(strict_types=1);

require __DIR__ . '/../api/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from CLI.\n");
    exit(1);
}

/**
 * @return array<int, array<string,mixed>>
 */
function read_json_file(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }

    return array_values(array_filter($decoded, 'is_array'));
}

function normalize_pulse_id(string $candidate): ?string
{
    $value = strtoupper(trim($candidate));
    if (preg_match('/^PL-[A-Z0-9]{6}$/', $value)) {
        return $value;
    }

    return null;
}

function generate_pulse_id_local(array &$used): string
{
    for ($i = 0; $i < 100; $i++) {
        $candidate = 'PL-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        if (!isset($used[$candidate])) {
            $used[$candidate] = true;
            return $candidate;
        }
    }

    throw new RuntimeException('Could not generate unique Pulse ID.');
}

function pair_key(string $a, string $b): string
{
    return ($a < $b) ? ($a . '|' . $b) : ($b . '|' . $a);
}

$storageDir = realpath(__DIR__ . '/../storage') ?: (__DIR__ . '/../storage');
$usersData = read_json_file($storageDir . '/users.json');
$messagesData = read_json_file($storageDir . '/messages.json');
$contactsData = read_json_file($storageDir . '/contacts.json');
$verificationsData = read_json_file($storageDir . '/verifications.json');

$pdo = db();

$now = time();
$userIdMap = [];
$usedPulse = [];

$createdUsers = 0;
$createdContacts = 0;
$createdMessages = 0;
$createdVerifications = 0;

try {
    $pdo->beginTransaction();

    $pdo->exec('DELETE FROM email_verifications');
    $pdo->exec('DELETE FROM messages');
    $pdo->exec('DELETE FROM contacts');
    $pdo->exec('DELETE FROM users');

    $insertUser = $pdo->prepare(
        'INSERT INTO users (id, email, password_hash, pulse_id, display_name, avatar_color, last_seen, created_at, email_verified_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($usersData as $idx => $row) {
        $legacyId = (string) ($row['id'] ?? ('legacy_user_' . $idx));
        $id = $legacyId !== '' ? $legacyId : ('u_' . bin2hex(random_bytes(6)));

        $email = isset($row['email']) && is_string($row['email']) && trim($row['email']) !== ''
            ? strtolower(trim((string) $row['email']))
            : ('migrated+' . $idx . '@pulselink.local');

        $passwordHash = isset($row['password_hash']) && is_string($row['password_hash']) && $row['password_hash'] !== ''
            ? (string) $row['password_hash']
            : password_hash('changeme123', PASSWORD_DEFAULT);

        $displayName = isset($row['display_name']) && is_string($row['display_name']) && trim($row['display_name']) !== ''
            ? trim((string) $row['display_name'])
            : (isset($row['name']) && is_string($row['name']) ? trim((string) $row['name']) : ('User ' . ($idx + 1)));

        $candidatePulse = isset($row['pulse_id']) && is_string($row['pulse_id']) ? normalize_pulse_id((string) $row['pulse_id']) : null;
        if ($candidatePulse !== null && !isset($usedPulse[$candidatePulse])) {
            $pulseId = $candidatePulse;
            $usedPulse[$pulseId] = true;
        } else {
            $pulseId = generate_pulse_id_local($usedPulse);
        }

        $avatarColor = isset($row['avatar_color']) && is_string($row['avatar_color']) && preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $row['avatar_color'])
            ? (string) $row['avatar_color']
            : random_avatar_color($id . $pulseId);

        $createdAt = isset($row['created_at']) ? (int) $row['created_at'] : $now;
        if ($createdAt <= 0) {
            $createdAt = $now;
        }

        $lastSeen = isset($row['last_seen']) ? (int) $row['last_seen'] : $createdAt;
        if ($lastSeen <= 0) {
            $lastSeen = $createdAt;
        }

        $emailVerifiedAt = isset($row['email_verified_at']) && $row['email_verified_at'] !== null
            ? (int) $row['email_verified_at']
            : null;

        $insertUser->execute([
            $id,
            $email,
            $passwordHash,
            $pulseId,
            $displayName,
            $avatarColor,
            $lastSeen,
            $createdAt,
            $emailVerifiedAt,
        ]);

        $userIdMap[$legacyId] = $id;
        $createdUsers++;
    }

    $knownUsers = [];
    foreach ($userIdMap as $mapped) {
        $knownUsers[$mapped] = true;
    }

    $contactPairs = [];

    $insertContact = $pdo->prepare(
        'INSERT INTO contacts (requester_id, recipient_id, status, created_at, accepted_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    );

    foreach ($contactsData as $row) {
        $requesterLegacy = (string) ($row['requester_id'] ?? '');
        $recipientLegacy = (string) ($row['recipient_id'] ?? '');
        if ($requesterLegacy === '' || $recipientLegacy === '') {
            continue;
        }

        $requester = $userIdMap[$requesterLegacy] ?? $requesterLegacy;
        $recipient = $userIdMap[$recipientLegacy] ?? $recipientLegacy;
        if (!isset($knownUsers[$requester]) || !isset($knownUsers[$recipient]) || $requester === $recipient) {
            continue;
        }

        $status = (string) ($row['status'] ?? 'pending');
        if (!in_array($status, ['pending', 'accepted', 'declined', 'blocked'], true)) {
            $status = 'pending';
        }

        $createdAt = isset($row['created_at']) ? max(1, (int) $row['created_at']) : $now;
        $acceptedAt = ($status === 'accepted')
            ? (isset($row['accepted_at']) && $row['accepted_at'] !== null ? max(1, (int) $row['accepted_at']) : $createdAt)
            : null;
        $updatedAt = isset($row['updated_at']) ? max(1, (int) $row['updated_at']) : ($acceptedAt ?? $createdAt);

        $insertContact->execute([$requester, $recipient, $status, $createdAt, $acceptedAt, $updatedAt]);
        if ($status === 'accepted') {
            $contactPairs[pair_key($requester, $recipient)] = true;
        }
        $createdContacts++;
    }

    foreach ($messagesData as $row) {
        $senderLegacy = (string) ($row['sender_id'] ?? '');
        $receiverLegacy = (string) ($row['receiver_id'] ?? '');

        $sender = $userIdMap[$senderLegacy] ?? $senderLegacy;
        $receiver = $userIdMap[$receiverLegacy] ?? $receiverLegacy;

        if ($sender === '' || $receiver === '' || $sender === $receiver) {
            continue;
        }
        if (!isset($knownUsers[$sender]) || !isset($knownUsers[$receiver])) {
            continue;
        }

        $pair = pair_key($sender, $receiver);
        if (!isset($contactPairs[$pair])) {
            $ts = isset($row['timestamp']) ? max(1, (int) $row['timestamp']) : $now;
            $insertContact->execute([$sender, $receiver, 'accepted', $ts, $ts, $ts]);
            $contactPairs[$pair] = true;
            $createdContacts++;
        }
    }

    $insertMessage = $pdo->prepare(
        'INSERT INTO messages (id, sender_id, receiver_id, text, attachment_json, timestamp, delivered_at, read_at, deleted_for_json)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($messagesData as $idx => $row) {
        $sender = $userIdMap[(string) ($row['sender_id'] ?? '')] ?? (string) ($row['sender_id'] ?? '');
        $receiver = $userIdMap[(string) ($row['receiver_id'] ?? '')] ?? (string) ($row['receiver_id'] ?? '');
        if ($sender === '' || $receiver === '' || $sender === $receiver) {
            continue;
        }
        if (!isset($knownUsers[$sender]) || !isset($knownUsers[$receiver])) {
            continue;
        }

        $id = isset($row['id']) && is_string($row['id']) && $row['id'] !== '' ? (string) $row['id'] : ('m_' . bin2hex(random_bytes(6)) . '_' . $idx);
        $text = isset($row['text']) && is_string($row['text']) ? (string) $row['text'] : '';
        $timestamp = isset($row['timestamp']) ? max(1, (int) $row['timestamp']) : $now;

        $attachmentJson = null;
        if (isset($row['attachment']) && is_array($row['attachment'])) {
            $att = $row['attachment'];
            if (isset($att['id'], $att['name'], $att['mime'], $att['size'], $att['filename'])) {
                $attachmentJson = json_encode([
                    'id' => (string) $att['id'],
                    'name' => (string) $att['name'],
                    'mime' => (string) $att['mime'],
                    'size' => (int) $att['size'],
                    'filename' => basename((string) $att['filename']),
                ], JSON_UNESCAPED_SLASHES);
            }
        } elseif (isset($row['attachment_json']) && is_string($row['attachment_json']) && trim((string) $row['attachment_json']) !== '') {
            $decoded = json_decode((string) $row['attachment_json'], true);
            if (is_array($decoded)) {
                $attachmentJson = json_encode($decoded, JSON_UNESCAPED_SLASHES);
            }
        }

        $deliveredAt = isset($row['delivered_at']) && $row['delivered_at'] !== null ? max(1, (int) $row['delivered_at']) : null;
        $readAt = isset($row['read_at']) && $row['read_at'] !== null ? max(1, (int) $row['read_at']) : null;
        if ($readAt !== null && $deliveredAt === null) {
            $deliveredAt = $readAt;
        }

        $deletedForJson = null;
        if (isset($row['deleted_for_json']) && is_string($row['deleted_for_json'])) {
            $decoded = json_decode((string) $row['deleted_for_json'], true);
            if (is_array($decoded)) {
                $deletedForJson = json_encode($decoded, JSON_UNESCAPED_SLASHES);
            }
        } elseif (isset($row['deleted_for']) && is_array($row['deleted_for'])) {
            $deletedForJson = json_encode(array_values($row['deleted_for']), JSON_UNESCAPED_SLASHES);
        }

        $insertMessage->execute([
            $id,
            $sender,
            $receiver,
            $text,
            $attachmentJson,
            $timestamp,
            $deliveredAt,
            $readAt,
            $deletedForJson,
        ]);

        $createdMessages++;
    }

    $insertVerification = $pdo->prepare(
        'INSERT INTO email_verifications (id, user_id, code_hash, expires_at, used_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    );

    foreach ($verificationsData as $idx => $row) {
        $legacyUser = (string) ($row['user_id'] ?? '');
        $userId = $userIdMap[$legacyUser] ?? $legacyUser;
        if ($userId === '' || !isset($knownUsers[$userId])) {
            continue;
        }

        $codeHash = isset($row['code_hash']) && is_string($row['code_hash']) ? (string) $row['code_hash'] : '';
        if ($codeHash === '') {
            continue;
        }

        $id = isset($row['id']) && is_string($row['id']) && $row['id'] !== ''
            ? (string) $row['id']
            : ('v_' . bin2hex(random_bytes(6)) . '_' . $idx);

        $expiresAt = isset($row['expires_at']) ? max(1, (int) $row['expires_at']) : ($now + 900);
        $usedAt = isset($row['used_at']) && $row['used_at'] !== null ? max(1, (int) $row['used_at']) : null;
        $createdAt = isset($row['created_at']) ? max(1, (int) $row['created_at']) : $now;

        $insertVerification->execute([$id, $userId, $codeHash, $expiresAt, $usedAt, $createdAt]);
        $createdVerifications++;
    }

    $pdo->commit();

    echo "Migration complete.\n";
    echo "Users: {$createdUsers}\n";
    echo "Contacts: {$createdContacts}\n";
    echo "Messages: {$createdMessages}\n";
    echo "Verifications: {$createdVerifications}\n";
    exit(0);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
