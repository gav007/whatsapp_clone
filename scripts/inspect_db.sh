#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

if [[ ! -f storage/db_config.php ]]; then
  echo "Missing storage/db_config.php. Run ./scripts/setup_system_mariadb.sh first."
  exit 1
fi

readarray -t CFG < <(php -r '$c=require "storage/db_config.php"; preg_match("/host=([^;]+)/", $c["dsn"], $h); preg_match("/port=([0-9]+)/", $c["dsn"], $p); preg_match("/dbname=([^;]+)/", $c["dsn"], $d); echo ($h[1]??"127.0.0.1")."\n".($p[1]??"3306")."\n".($d[1]??"")."\n".$c["user"]."\n".$c["pass"];')

DB_HOST="${CFG[0]}"
DB_PORT="${CFG[1]}"
DB_NAME="${CFG[2]}"
DB_USER="${CFG[3]}"
DB_PASS="${CFG[4]}"

mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" <<'SQL'
SELECT 'users' AS table_name, COUNT(*) AS count FROM users
UNION ALL SELECT 'contacts', COUNT(*) FROM contacts
UNION ALL SELECT 'messages', COUNT(*) FROM messages
UNION ALL SELECT 'email_verifications', COUNT(*) FROM email_verifications;

SELECT id, pulse_id, display_name, email, FROM_UNIXTIME(created_at) AS created_at, FROM_UNIXTIME(last_seen) AS last_seen
FROM users
ORDER BY created_at DESC
LIMIT 10;

SELECT id, requester_id, recipient_id, status, FROM_UNIXTIME(created_at) AS created_at, FROM_UNIXTIME(updated_at) AS updated_at
FROM contacts
ORDER BY id DESC
LIMIT 20;

SELECT id, sender_id, receiver_id, LEFT(text,80) AS preview, FROM_UNIXTIME(timestamp) AS sent_at,
       delivered_at IS NOT NULL AS delivered,
       read_at IS NOT NULL AS read_flag
FROM messages
ORDER BY timestamp DESC
LIMIT 30;
SQL
