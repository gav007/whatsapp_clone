#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

DB_NAME="${PULSELINK_SETUP_DB_NAME:-pulselink}"
DB_USER="${PULSELINK_SETUP_DB_USER:-pulselink_app}"
DB_PASS="${PULSELINK_SETUP_DB_PASS:-pulselink_test_2026}"
DB_HOST="${PULSELINK_SETUP_DB_HOST:-127.0.0.1}"
DB_PORT="${PULSELINK_SETUP_DB_PORT:-3306}"

if [[ ! "$DB_NAME" =~ ^[A-Za-z0-9_]+$ ]]; then
  echo "Invalid DB name. Use only letters, numbers, and underscore." >&2
  exit 1
fi
if [[ ! "$DB_USER" =~ ^[A-Za-z0-9_]+$ ]]; then
  echo "Invalid DB user. Use only letters, numbers, and underscore." >&2
  exit 1
fi

cat <<INFO
[PulseLink DB Setup]
Database: ${DB_NAME}
User:     ${DB_USER}
Host:     ${DB_HOST}:${DB_PORT}
INFO

echo "Creating database and user (you may be prompted for sudo password)..."
DB_PASS_ESCAPED="${DB_PASS//\'/\'\'}"
sudo mysql <<SQL
CREATE DATABASE IF NOT EXISTS ${DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS_ESCAPED}';
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS_ESCAPED}';
GRANT ALL PRIVILEGES ON ${DB_NAME}.* TO '${DB_USER}'@'localhost';
GRANT ALL PRIVILEGES ON ${DB_NAME}.* TO '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

mkdir -p storage
cat > storage/db_config.php <<PHP
<?php
return [
    'dsn' => 'mysql:host=${DB_HOST};port=${DB_PORT};dbname=${DB_NAME};charset=utf8mb4',
    'user' => '${DB_USER}',
    'pass' => '${DB_PASS}',
];
PHP
chmod 644 storage/db_config.php

php scripts/migrate.php

echo ""
echo "Setup complete."
echo "Config file: storage/db_config.php"
echo "Inspect DB: ./scripts/inspect_db.sh"
