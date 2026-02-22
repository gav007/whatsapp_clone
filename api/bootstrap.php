<?php
declare(strict_types=1);

const VERIFICATION_TTL_SECONDS = 900;
const VERIFICATION_RESEND_COOLDOWN_SECONDS = 60;
const MAX_UPLOAD_BYTES = 10485760;
const PULSE_ID_PREFIX = 'PL-';

start_app_session();

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $override = tab_session_override_id();
    if ($override !== null) {
        session_id($override);
    }

    session_name('pulselink_sid');
    ensure_session_storage_ready();
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function tab_session_override_enabled(): bool
{
    return getenv('PULSELINK_DISABLE_TAB_SESSION_OVERRIDE') !== '1';
}

function tab_session_override_token(): ?string
{
    static $token = null;
    static $resolved = false;
    if ($resolved) {
        return $token;
    }
    $resolved = true;

    if (!tab_session_override_enabled()) {
        return null;
    }

    $header = $_SERVER['HTTP_X_PULSELINK_TAB_SESSION'] ?? '';
    if (!is_string($header) || $header === '') {
        return null;
    }

    $header = trim($header);
    if (!preg_match('/^[A-Za-z0-9_-]{20,120}$/', $header)) {
        return null;
    }

    $token = $header;
    return $token;
}

function tab_session_override_id(): ?string
{
    $token = tab_session_override_token();
    if ($token === null) {
        return null;
    }

    return 'pls-' . substr(hash('sha256', 'pulselink-tab-session:' . $token), 0, 48);
}

function has_tab_session_override(): bool
{
    return tab_session_override_token() !== null;
}

function ensure_session_storage_ready(): void
{
    $fallback = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'pulselink_sessions';
    if (!is_dir($fallback) && !mkdir($fallback, 0777, true) && !is_dir($fallback)) {
        runtime_fail('Unable to initialize session storage.');
    }
    @chmod($fallback, 0777);
    session_save_path($fallback);
}

function json_response(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function error_response(int $status, string $message): void
{
    json_response($status, [
        'ok' => false,
        'error' => $message,
    ]);
}

function runtime_fail(string $message): void
{
    if (PHP_SAPI === 'cli') {
        throw new RuntimeException($message);
    }

    error_response(500, $message);
}

function db_dsn(): string
{
    $env = trim((string) getenv('PULSELINK_DB_DSN'));
    if ($env !== '') {
        return $env;
    }

    $cfg = local_db_config();
    return trim((string) ($cfg['dsn'] ?? ''));
}

function db_user(): string
{
    $env = (string) getenv('PULSELINK_DB_USER');
    if ($env !== '') {
        return $env;
    }

    $cfg = local_db_config();
    return (string) ($cfg['user'] ?? '');
}

function db_pass(): string
{
    $env = (string) getenv('PULSELINK_DB_PASS');
    if ($env !== '') {
        return $env;
    }

    $cfg = local_db_config();
    return (string) ($cfg['pass'] ?? '');
}

/**
 * @return array<string,mixed>
 */
function local_db_config(): array
{
    static $cfg = null;
    if (is_array($cfg)) {
        return $cfg;
    }

    $file = __DIR__ . '/../storage/db_config.php';
    if (!is_file($file)) {
        $cfg = [];
        return $cfg;
    }

    if (!is_readable($file)) {
        runtime_fail('Database config file exists but is not readable: storage/db_config.php');
    }

    $loaded = @include $file;
    if ($loaded === false) {
        runtime_fail('Failed to load database config file: storage/db_config.php');
    }
    $cfg = is_array($loaded) ? $loaded : [];
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = db_dsn();
    $user = db_user();
    $pass = db_pass();

    if ($dsn === '' || $user === '') {
        runtime_fail('Database is not configured. Set PULSELINK_DB_DSN, PULSELINK_DB_USER, and PULSELINK_DB_PASS.');
    }

    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (PDOException $e) {
        runtime_fail('Database connection failed: ' . $e->getMessage());
    }

    ensure_db_schema($pdo);

    return $pdo;
}

function ensure_db_schema(PDO $pdo): void
{
    static $initialized = false;
    if ($initialized) {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS users (
            id VARCHAR(32) PRIMARY KEY,
            email VARCHAR(191) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            pulse_id VARCHAR(16) NOT NULL UNIQUE,
            display_name VARCHAR(80) NOT NULL,
            avatar_color VARCHAR(7) NOT NULL,
            last_seen INT UNSIGNED NOT NULL,
            created_at INT UNSIGNED NOT NULL,
            email_verified_at INT UNSIGNED NULL,
            INDEX idx_users_pulse_id (pulse_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS contacts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            requester_id VARCHAR(32) NOT NULL,
            recipient_id VARCHAR(32) NOT NULL,
            status ENUM('pending','accepted','declined','blocked') NOT NULL DEFAULT 'pending',
            created_at INT UNSIGNED NOT NULL,
            accepted_at INT UNSIGNED NULL,
            updated_at INT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_request_pair (requester_id, recipient_id),
            INDEX idx_contacts_recipient_status (recipient_id, status),
            INDEX idx_contacts_requester_status (requester_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS messages (
            id VARCHAR(32) PRIMARY KEY,
            sender_id VARCHAR(32) NOT NULL,
            receiver_id VARCHAR(32) NOT NULL,
            text TEXT NOT NULL,
            attachment_json TEXT NULL,
            timestamp INT UNSIGNED NOT NULL,
            delivered_at INT UNSIGNED NULL,
            read_at INT UNSIGNED NULL,
            deleted_for_json TEXT NULL,
            INDEX idx_messages_sender_receiver_time (sender_id, receiver_id, timestamp),
            INDEX idx_messages_receiver_read (receiver_id, read_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS email_verifications (
            id VARCHAR(32) PRIMARY KEY,
            user_id VARCHAR(32) NOT NULL,
            code_hash VARCHAR(255) NOT NULL,
            expires_at INT UNSIGNED NOT NULL,
            used_at INT UNSIGNED NULL,
            created_at INT UNSIGNED NOT NULL,
            INDEX idx_verifications_user_created (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $initialized = true;
}

function storage_dir(): string
{
    $path = __DIR__ . '/../storage';
    if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
        runtime_fail('Unable to initialize storage directory.');
    }
    @chmod($path, 0777);

    return $path;
}

function uploads_dir(): string
{
    $dir = storage_dir() . '/uploads';
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        runtime_fail('Unable to initialize uploads directory.');
    }
    @chmod($dir, 0777);

    return $dir;
}

function outbox_file_path(): string
{
    $path = storage_dir() . '/mail_outbox.log';
    if (!is_file($path)) {
        file_put_contents($path, '', LOCK_EX);
    }
    @chmod($path, 0666);

    return $path;
}

function require_get_param(string $name): string
{
    $value = $_GET[$name] ?? null;
    if (!is_string($value) || trim($value) === '') {
        error_response(422, "Missing required parameter: {$name}");
    }

    return trim($value);
}

/**
 * @return array<string,mixed>
 */
function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if (($raw === false || $raw === '') && PHP_SAPI === 'cli') {
        $raw = stream_get_contents(STDIN);
    }

    $decoded = json_decode($raw ?: '{}', true);
    if (!is_array($decoded)) {
        error_response(400, 'Invalid JSON request body.');
    }

    return $decoded;
}

function sanitize_email(string $email): string
{
    $clean = mb_strtolower(trim($email));
    if (!filter_var($clean, FILTER_VALIDATE_EMAIL)) {
        error_response(422, 'Please enter a valid email address.');
    }

    return $clean;
}

function sanitize_display_name(string $name): string
{
    $clean = trim(preg_replace('/\s+/', ' ', $name) ?? '');
    $length = mb_strlen($clean);
    if ($length < 2 || $length > 80) {
        error_response(422, 'Display name must be between 2 and 80 characters.');
    }

    return $clean;
}

function validate_password(string $password): string
{
    $len = mb_strlen($password);
    if ($len < 8 || $len > 200) {
        error_response(422, 'Password must be between 8 and 200 characters.');
    }

    return $password;
}

function sanitize_message_text(string $text): string
{
    $clean = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    if (mb_strlen($clean) > 4000) {
        error_response(422, 'Message text too long (max 4000 characters).');
    }

    return $clean;
}

function sanitize_pulse_id(string $pulseId): string
{
    $clean = strtoupper(trim($pulseId));
    if (!preg_match('/^PL-[A-Z0-9]{6}$/', $clean)) {
        error_response(422, 'Pulse ID format must be PL-XXXXXX.');
    }

    return $clean;
}

function random_avatar_color(string $seed): string
{
    $palette = ['#FFD000', '#FFA500', '#F57C00', '#00E676', '#29B6F6', '#AB47BC', '#EF5350', '#26A69A'];
    $idx = hexdec(substr(hash('sha256', $seed), 0, 2)) % count($palette);

    return $palette[$idx];
}

/**
 * @param array<string,mixed> $row
 * @return array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null}
 */
function map_user_row(array $row): array
{
    return [
        'id' => (string) $row['id'],
        'email' => (string) $row['email'],
        'password_hash' => (string) $row['password_hash'],
        'pulse_id' => (string) $row['pulse_id'],
        'display_name' => (string) $row['display_name'],
        'avatar_color' => (string) $row['avatar_color'],
        'last_seen' => (int) $row['last_seen'],
        'created_at' => (int) $row['created_at'],
        'email_verified_at' => ($row['email_verified_at'] === null ? null : (int) $row['email_verified_at']),
    ];
}

/**
 * @return array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null}|null
 */
function find_user_by_id(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    return $row ? map_user_row($row) : null;
}

/**
 * @return array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null}|null
 */
function find_user_by_email(string $email): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([sanitize_email($email)]);
    $row = $stmt->fetch();

    return $row ? map_user_row($row) : null;
}

/**
 * @return array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null}|null
 */
function find_user_by_pulse_id(string $pulseId): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE pulse_id = ? LIMIT 1');
    $stmt->execute([sanitize_pulse_id($pulseId)]);
    $row = $stmt->fetch();

    return $row ? map_user_row($row) : null;
}

function generate_unique_pulse_id(): string
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM users WHERE pulse_id = ?');
    for ($i = 0; $i < 30; $i++) {
        $candidate = PULSE_ID_PREFIX . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $stmt->execute([$candidate]);
        if ((int) $stmt->fetchColumn() === 0) {
            return $candidate;
        }
    }

    runtime_fail('Unable to generate unique Pulse ID.');
    return '';
}

/**
 * @return array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null}
 */
function create_user_record(string $displayName, string $email, string $password): array
{
    $cleanEmail = sanitize_email($email);
    $cleanName = sanitize_display_name($displayName);
    $cleanPassword = validate_password($password);

    if (find_user_by_email($cleanEmail) !== null) {
        error_response(409, 'An account with this email already exists.');
    }

    $id = 'u_' . bin2hex(random_bytes(6));
    $createdAt = time();
    $pulseId = generate_unique_pulse_id();
    $avatarColor = random_avatar_color($id . $pulseId);

    $stmt = db()->prepare(
        'INSERT INTO users (id, email, password_hash, pulse_id, display_name, avatar_color, last_seen, created_at, email_verified_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL)'
    );

    $stmt->execute([
        $id,
        $cleanEmail,
        password_hash($cleanPassword, PASSWORD_DEFAULT),
        $pulseId,
        $cleanName,
        $avatarColor,
        $createdAt,
        $createdAt,
    ]);

    $user = find_user_by_id($id);
    if ($user === null) {
        runtime_fail('Failed to create user account.');
    }

    return $user;
}

function update_user_last_seen(string $userId): void
{
    $stmt = db()->prepare('UPDATE users SET last_seen = ? WHERE id = ?');
    $stmt->execute([time(), $userId]);
}

function update_user_display_name(string $userId, string $displayName): void
{
    $stmt = db()->prepare('UPDATE users SET display_name = ? WHERE id = ?');
    $stmt->execute([sanitize_display_name($displayName), $userId]);
}

function mark_user_email_verified(string $userId): void
{
    $stmt = db()->prepare('UPDATE users SET email_verified_at = ? WHERE id = ?');
    $stmt->execute([time(), $userId]);
}

/**
 * @param array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null} $user
 * @return array{id:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,email:string,email_verified:bool,status:string}
 */
function public_user(array $user): array
{
    return [
        'id' => $user['id'],
        'pulse_id' => $user['pulse_id'],
        'display_name' => $user['display_name'],
        'avatar_color' => $user['avatar_color'],
        'last_seen' => $user['last_seen'],
        'email' => $user['email'],
        'email_verified' => $user['email_verified_at'] !== null,
        'status' => 'Last seen ' . date('M j, H:i', $user['last_seen']),
    ];
}

function login_user(string $userId): void
{
    if (PHP_SAPI !== 'cli' && !has_tab_session_override()) {
        session_regenerate_id(true);
    }

    $_SESSION['user_id'] = $userId;
}

function logout_user(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'] ?? '/',
            $params['domain'] ?? '',
            (bool) ($params['secure'] ?? false),
            (bool) ($params['httponly'] ?? true)
        );
    }

    session_destroy();
}

/**
 * @return array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null}|null
 */
function current_auth_user(): ?array
{
    $id = $_SESSION['user_id'] ?? null;
    if (!is_string($id) || $id === '') {
        return null;
    }

    return find_user_by_id($id);
}

/**
 * @return array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null}
 */
function require_auth_user(): array
{
    $user = current_auth_user();
    if ($user === null) {
        error_response(401, 'Authentication required.');
    }

    update_user_last_seen($user['id']);
    $fresh = find_user_by_id($user['id']);
    if ($fresh === null) {
        error_response(401, 'User account no longer exists.');
    }

    return $fresh;
}

/**
 * @return array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null}
 */
function require_verified_auth_user(): array
{
    $user = require_auth_user();
    if ($user['email_verified_at'] === null) {
        error_response(403, 'Email verification required before using messaging.');
    }

    return $user;
}

function should_expose_debug_verification_code(): bool
{
    return PHP_SAPI === 'cli' || getenv('PULSELINK_DEBUG_VERIFICATION') === '1';
}

function can_attempt_mail_delivery(): bool
{
    if (getenv('PULSELINK_DISABLE_MAIL') === '1') {
        return false;
    }

    $sendmailPath = trim((string) ini_get('sendmail_path'));
    if ($sendmailPath === '') {
        return false;
    }

    $binary = preg_split('/\s+/', $sendmailPath)[0] ?? '';
    return $binary !== '' && is_executable($binary);
}

function append_outbox(string $to, string $subject, string $body): void
{
    $line = sprintf('[%s] to=%s subject=%s body=%s%s', date('c'), $to, $subject, str_replace(["\r", "\n"], [' ', ' '], $body), PHP_EOL);
    file_put_contents(outbox_file_path(), $line, FILE_APPEND | LOCK_EX);
}

/**
 * @param array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null} $user
 * @return array{delivery:string,debug_code:?string}
 */
function issue_verification_code_for_user(array $user): array
{
    if ($user['email_verified_at'] !== null) {
        return ['delivery' => 'already-verified', 'debug_code' => null];
    }

    $now = time();
    $stmtLatest = db()->prepare('SELECT created_at FROM email_verifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 1');
    $stmtLatest->execute([$user['id']]);
    $latestCreated = $stmtLatest->fetchColumn();
    if ($latestCreated !== false && ($now - (int) $latestCreated) < VERIFICATION_RESEND_COOLDOWN_SECONDS) {
        error_response(429, 'Please wait before requesting another verification code.');
    }

    $code = (string) random_int(100000, 999999);
    $stmtInsert = db()->prepare(
        'INSERT INTO email_verifications (id, user_id, code_hash, expires_at, used_at, created_at)
         VALUES (?, ?, ?, ?, NULL, ?)'
    );
    $stmtInsert->execute([
        'v_' . bin2hex(random_bytes(6)),
        $user['id'],
        password_hash($code, PASSWORD_DEFAULT),
        $now + VERIFICATION_TTL_SECONDS,
        $now,
    ]);

    $subject = 'PulseLink verification code';
    $body = "Hello {$user['display_name']}, your PulseLink verification code is {$code}. It expires in 15 minutes.";

    $delivery = 'outbox';
    if (can_attempt_mail_delivery() && @mail($user['email'], $subject, $body, 'From: noreply@pulselink.local')) {
        $delivery = 'email';
    } else {
        append_outbox($user['email'], $subject, $body);
    }

    return [
        'delivery' => $delivery,
        'debug_code' => should_expose_debug_verification_code() ? $code : null,
    ];
}

/**
 * @param array{id:string,email:string,password_hash:string,pulse_id:string,display_name:string,avatar_color:string,last_seen:int,created_at:int,email_verified_at:int|null} $user
 */
function verify_email_code_for_user(array $user, string $code): void
{
    $cleanCode = trim($code);
    if (!preg_match('/^[0-9]{6}$/', $cleanCode)) {
        error_response(422, 'Verification code must be 6 digits.');
    }

    $now = time();
    $stmt = db()->prepare(
        'SELECT id, code_hash, expires_at, used_at
         FROM email_verifications
         WHERE user_id = ?
         ORDER BY created_at DESC
         LIMIT 10'
    );
    $stmt->execute([$user['id']]);
    $rows = $stmt->fetchAll();

    $matchedId = null;
    foreach ($rows as $row) {
        if ($row['used_at'] !== null || (int) $row['expires_at'] < $now) {
            continue;
        }
        if (password_verify($cleanCode, (string) $row['code_hash'])) {
            $matchedId = (string) $row['id'];
            break;
        }
    }

    if ($matchedId === null) {
        error_response(422, 'Invalid or expired verification code.');
    }

    $stmtUsed = db()->prepare('UPDATE email_verifications SET used_at = ? WHERE id = ?');
    $stmtUsed->execute([$now, $matchedId]);

    mark_user_email_verified($user['id']);
}

/**
 * @return array{id:int,requester_id:string,recipient_id:string,status:string,created_at:int,accepted_at:int|null,updated_at:int}|null
 */
function find_contact_relation(string $userA, string $userB): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM contacts
         WHERE (requester_id = ? AND recipient_id = ?) OR (requester_id = ? AND recipient_id = ?)
         ORDER BY id DESC
         LIMIT 1'
    );
    $stmt->execute([$userA, $userB, $userB, $userA]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'requester_id' => (string) $row['requester_id'],
        'recipient_id' => (string) $row['recipient_id'],
        'status' => (string) $row['status'],
        'created_at' => (int) $row['created_at'],
        'accepted_at' => ($row['accepted_at'] === null ? null : (int) $row['accepted_at']),
        'updated_at' => (int) $row['updated_at'],
    ];
}

function can_message_contact(string $userId, string $contactId): bool
{
    $relation = find_contact_relation($userId, $contactId);
    return $relation !== null && $relation['status'] === 'accepted';
}

function is_valid_user(string $id): bool
{
    return find_user_by_id($id) !== null;
}

function send_contact_request(string $requesterId, string $targetPulseId): array
{
    $target = find_user_by_pulse_id($targetPulseId);
    if ($target === null) {
        error_response(404, 'User not found for that Pulse ID.');
    }

    if ($target['id'] === $requesterId) {
        error_response(422, 'You cannot add yourself as a contact.');
    }

    $relation = find_contact_relation($requesterId, $target['id']);
    if ($relation !== null) {
        if ($relation['status'] === 'accepted') {
            error_response(409, 'You are already connected with this user.');
        }
        if ($relation['status'] === 'pending' && $relation['requester_id'] === $requesterId) {
            error_response(409, 'Contact request already sent.');
        }
        if ($relation['status'] === 'pending' && $relation['recipient_id'] === $requesterId) {
            error_response(409, 'This user already requested you. Check your requests inbox.');
        }
        if ($relation['status'] === 'blocked' && $relation['recipient_id'] === $requesterId) {
            error_response(403, 'You cannot contact this user.');
        }
        if ($relation['status'] === 'declined' && $relation['requester_id'] === $requesterId && $relation['recipient_id'] === $target['id']) {
            $now = time();
            $stmtRetry = db()->prepare(
                'UPDATE contacts
                 SET status = \"pending\", accepted_at = NULL, updated_at = ?, created_at = ?
                 WHERE id = ?'
            );
            $stmtRetry->execute([$now, $now, $relation['id']]);

            return [
                'request_id' => $relation['id'],
                'recipient' => public_user($target),
                'status' => 'pending',
            ];
        }
    }

    $now = time();
    $stmt = db()->prepare(
        'INSERT INTO contacts (requester_id, recipient_id, status, created_at, accepted_at, updated_at)
         VALUES (?, ?, "pending", ?, NULL, ?)'
    );
    $stmt->execute([$requesterId, $target['id'], $now, $now]);

    return [
        'request_id' => (int) db()->lastInsertId(),
        'recipient' => public_user($target),
        'status' => 'pending',
    ];
}

/**
 * @return array<int, array{id:int,user:array<string,mixed>,created_at:int}>
 */
function incoming_contact_requests(string $userId): array
{
    $stmt = db()->prepare(
        'SELECT
            c.id AS request_id,
            c.created_at AS request_created_at,
            u.id,
            u.email,
            u.password_hash,
            u.pulse_id,
            u.display_name,
            u.avatar_color,
            u.last_seen,
            u.created_at,
            u.email_verified_at
         FROM contacts c
         INNER JOIN users u ON u.id = c.requester_id
         WHERE c.recipient_id = ? AND c.status = "pending"
         ORDER BY c.created_at DESC'
    );
    $stmt->execute([$userId]);

    $items = [];
    foreach ($stmt->fetchAll() as $row) {
        $user = map_user_row($row);
        $items[] = [
            'id' => (int) $row['request_id'],
            'created_at' => (int) $row['request_created_at'],
            'user' => public_user($user),
        ];
    }

    return $items;
}

/**
 * @return array<string,mixed>
 */
function respond_contact_request(string $userId, int $requestId, string $action): array
{
    if (!in_array($action, ['accept', 'decline', 'block'], true)) {
        error_response(422, 'Action must be accept, decline, or block.');
    }

    $stmt = db()->prepare('SELECT * FROM contacts WHERE id = ? LIMIT 1');
    $stmt->execute([$requestId]);
    $row = $stmt->fetch();
    if (!$row) {
        error_response(404, 'Contact request not found.');
    }

    if ((string) $row['recipient_id'] !== $userId) {
        error_response(403, 'You cannot respond to this request.');
    }

    if ((string) $row['status'] !== 'pending') {
        error_response(409, 'This request is no longer pending.');
    }

    $status = ($action === 'accept') ? 'accepted' : (($action === 'block') ? 'blocked' : 'declined');
    $acceptedAt = ($status === 'accepted') ? time() : null;
    $updatedAt = time();

    $stmtUpdate = db()->prepare('UPDATE contacts SET status = ?, accepted_at = ?, updated_at = ? WHERE id = ?');
    $stmtUpdate->execute([$status, $acceptedAt, $updatedAt, $requestId]);

    return [
        'id' => $requestId,
        'status' => $status,
        'accepted_at' => $acceptedAt,
    ];
}

/**
 * @return array<string,mixed>|null
 */
function decode_attachment(?string $json): ?array
{
    if ($json === null || $json === '') {
        return null;
    }

    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return null;
    }

    if (!isset($decoded['id'], $decoded['name'], $decoded['mime'], $decoded['size'], $decoded['filename'])) {
        return null;
    }

    return [
        'id' => (string) $decoded['id'],
        'name' => (string) $decoded['name'],
        'mime' => (string) $decoded['mime'],
        'size' => (int) $decoded['size'],
        'filename' => basename((string) $decoded['filename']),
        'url' => 'api/file.php?id=' . rawurlencode((string) $decoded['id']),
    ];
}

/**
 * @param array<string,mixed>|null $payload
 * @return array<string,mixed>|null
 */
function attachment_from_payload(?array $payload): ?array
{
    if ($payload === null) {
        return null;
    }

    if (!isset($payload['id'], $payload['name'], $payload['mime'], $payload['size'], $payload['filename'])) {
        error_response(422, 'Attachment payload missing required fields.');
    }

    $id = (string) $payload['id'];
    if (!preg_match('/^a_[a-f0-9]{16}$/', $id)) {
        error_response(422, 'Invalid attachment id.');
    }

    $filename = basename((string) $payload['filename']);
    $path = uploads_dir() . '/' . $filename;
    if (!is_file($path)) {
        error_response(422, 'Attachment file not found.');
    }

    return [
        'id' => $id,
        'name' => (string) $payload['name'],
        'mime' => (string) $payload['mime'],
        'size' => (int) filesize($path),
        'filename' => $filename,
        'url' => 'api/file.php?id=' . rawurlencode($id),
    ];
}

function save_uploaded_attachment(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        error_response(422, 'Upload failed. Please choose a valid file.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > MAX_UPLOAD_BYTES) {
        error_response(422, 'File size must be between 1 byte and 10 MB.');
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || (!is_uploaded_file($tmpPath) && !is_file($tmpPath))) {
        error_response(422, 'Invalid uploaded file.');
    }

    $originalName = trim((string) ($file['name'] ?? 'file'));
    if ($originalName === '') {
        $originalName = 'file';
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? (string) finfo_file($finfo, $tmpPath) : 'application/octet-stream';
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowed = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
        'application/pdf', 'text/plain', 'application/zip',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    if (!in_array($mime, $allowed, true)) {
        error_response(422, 'Unsupported file type.');
    }

    $safeBase = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($originalName)) ?: 'file';
    $ext = pathinfo($safeBase, PATHINFO_EXTENSION);
    $id = 'a_' . bin2hex(random_bytes(8));
    $filename = $id . ($ext !== '' ? '.' . strtolower($ext) : '');
    $targetPath = uploads_dir() . '/' . $filename;

    $moved = move_uploaded_file($tmpPath, $targetPath);
    if (!$moved && PHP_SAPI === 'cli') {
        $moved = rename($tmpPath, $targetPath);
    }

    if (!$moved) {
        error_response(500, 'Could not store uploaded file.');
    }

    @chmod($targetPath, 0666);

    return [
        'id' => $id,
        'name' => $safeBase,
        'mime' => $mime,
        'size' => $size,
        'filename' => $filename,
        'url' => 'api/file.php?id=' . rawurlencode($id),
    ];
}

/**
 * @return array<string,mixed>|null
 */
function find_attachment_by_id_for_user(string $attachmentId, string $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT attachment_json FROM messages
         WHERE (sender_id = ? OR receiver_id = ?)
         AND attachment_json IS NOT NULL'
    );
    $stmt->execute([$userId, $userId]);

    foreach ($stmt->fetchAll() as $row) {
        $attachment = decode_attachment((string) $row['attachment_json']);
        if ($attachment !== null && $attachment['id'] === $attachmentId) {
            return $attachment;
        }
    }

    return null;
}

/**
 * @return array<string,mixed>
 */
function create_message_record(string $senderId, string $receiverId, string $text, ?array $attachment): array
{
    $cleanText = sanitize_message_text($text);
    if ($cleanText === '' && $attachment === null) {
        error_response(422, 'Message must include text or an attachment.');
    }

    if (!can_message_contact($senderId, $receiverId)) {
        error_response(403, 'You can only message accepted contacts.');
    }

    $message = [
        'id' => 'm_' . bin2hex(random_bytes(6)),
        'sender_id' => $senderId,
        'receiver_id' => $receiverId,
        'text' => $cleanText,
        'attachment' => $attachment,
        'timestamp' => time(),
        'delivered_at' => null,
        'read_at' => null,
    ];

    $stmt = db()->prepare(
        'INSERT INTO messages (id, sender_id, receiver_id, text, attachment_json, timestamp, delivered_at, read_at, deleted_for_json)
         VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, NULL)'
    );
    $stmt->execute([
        $message['id'],
        $senderId,
        $receiverId,
        $message['text'],
        $attachment ? json_encode($attachment, JSON_UNESCAPED_SLASHES) : null,
        $message['timestamp'],
    ]);

    return $message;
}

function mark_thread_delivered(string $userId, string $contactId): void
{
    $stmt = db()->prepare(
        'UPDATE messages
         SET delivered_at = ?
         WHERE sender_id = ? AND receiver_id = ? AND delivered_at IS NULL'
    );
    $stmt->execute([time(), $contactId, $userId]);
}

function mark_thread_read(string $userId, string $contactId): int
{
    $now = time();
    $stmt = db()->prepare(
        'UPDATE messages
         SET delivered_at = COALESCE(delivered_at, ?), read_at = ?
         WHERE sender_id = ? AND receiver_id = ? AND read_at IS NULL'
    );
    $stmt->execute([$now, $now, $contactId, $userId]);

    return $stmt->rowCount();
}

function message_deleted_for_user(?string $deletedForJson, string $userId): bool
{
    if ($deletedForJson === null || $deletedForJson === '') {
        return false;
    }

    $decoded = json_decode($deletedForJson, true);
    if (!is_array($decoded)) {
        return false;
    }

    return in_array($userId, $decoded, true);
}

/**
 * @return array<int, array<string,mixed>>
 */
function conversation_messages(string $userId, string $contactId, ?int $since = null): array
{
    if (!can_message_contact($userId, $contactId)) {
        error_response(403, 'You can only view accepted contact conversations.');
    }

    mark_thread_delivered($userId, $contactId);

    $params = [$userId, $contactId, $contactId, $userId];
    $sql = 'SELECT * FROM messages
            WHERE ((sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?))';

    if ($since !== null) {
        $sql .= ' AND timestamp > ?';
        $params[] = $since;
    }

    $sql .= ' ORDER BY timestamp ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    $items = [];
    foreach ($stmt->fetchAll() as $row) {
        if (message_deleted_for_user((string) ($row['deleted_for_json'] ?? ''), $userId)) {
            continue;
        }

        $items[] = [
            'id' => (string) $row['id'],
            'sender_id' => (string) $row['sender_id'],
            'receiver_id' => (string) $row['receiver_id'],
            'text' => (string) $row['text'],
            'attachment' => decode_attachment($row['attachment_json'] === null ? null : (string) $row['attachment_json']),
            'timestamp' => (int) $row['timestamp'],
            'delivered_at' => ($row['delivered_at'] === null ? null : (int) $row['delivered_at']),
            'read_at' => ($row['read_at'] === null ? null : (int) $row['read_at']),
        ];
    }

    return $items;
}

function unread_count_for_contact(string $userId, string $contactId): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(*)
         FROM messages
         WHERE sender_id = ? AND receiver_id = ? AND read_at IS NULL'
    );
    $stmt->execute([$contactId, $userId]);

    return (int) $stmt->fetchColumn();
}

/**
 * @return array<int, array<string,mixed>>
 */
function list_contacts_for_user(string $userId): array
{
    $stmt = db()->prepare(
        'SELECT * FROM contacts
         WHERE status = "accepted" AND (requester_id = ? OR recipient_id = ?)
         ORDER BY updated_at DESC'
    );
    $stmt->execute([$userId, $userId]);

    $contacts = [];
    foreach ($stmt->fetchAll() as $row) {
        $contactId = ((string) $row['requester_id'] === $userId) ? (string) $row['recipient_id'] : (string) $row['requester_id'];
        $user = find_user_by_id($contactId);
        if ($user === null) {
            continue;
        }

        $lastStmt = db()->prepare(
            'SELECT * FROM messages
             WHERE ((sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?))
             ORDER BY timestamp DESC
             LIMIT 1'
        );
        $lastStmt->execute([$userId, $contactId, $contactId, $userId]);
        $last = $lastStmt->fetch();

        $lastMessage = null;
        if ($last) {
            $attachment = decode_attachment($last['attachment_json'] === null ? null : (string) $last['attachment_json']);
            $previewText = trim((string) $last['text']);
            if ($previewText === '' && $attachment !== null) {
                $previewText = '[Attachment] ' . $attachment['name'];
            }
            $lastMessage = [
                'text' => $previewText,
                'timestamp' => (int) $last['timestamp'],
                'sender_id' => (string) $last['sender_id'],
            ];
        }

        $public = public_user($user);
        $contacts[] = [
            'id' => $public['id'],
            'pulse_id' => $public['pulse_id'],
            'display_name' => $public['display_name'],
            'avatar_color' => $public['avatar_color'],
            'last_seen' => $public['last_seen'],
            'status' => 'Last seen ' . date('M j, H:i', $public['last_seen']),
            'unread_count' => unread_count_for_contact($userId, $contactId),
            'last_message' => $lastMessage,
        ];
    }

    usort($contacts, static function (array $a, array $b): int {
        $aTime = $a['last_message']['timestamp'] ?? 0;
        $bTime = $b['last_message']['timestamp'] ?? 0;
        if ($aTime === $bTime) {
            return strcmp($a['display_name'], $b['display_name']);
        }
        return $bTime <=> $aTime;
    });

    return $contacts;
}
