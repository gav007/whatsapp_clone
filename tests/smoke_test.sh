#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

if [[ -z "${PULSELINK_DB_DSN:-}" || -z "${PULSELINK_DB_USER:-}" ]]; then
  if [[ -f "storage/db_config.php" ]]; then
    readarray -t CFG < <(php -r '$c=require "storage/db_config.php"; echo ($c["dsn"]??"")."\n".($c["user"]??"")."\n".($c["pass"]??"");')
    export PULSELINK_DB_DSN="${CFG[0]:-}"
    export PULSELINK_DB_USER="${CFG[1]:-}"
    export PULSELINK_DB_PASS="${CFG[2]:-}"
  fi
fi

if [[ -z "${PULSELINK_DB_DSN:-}" || -z "${PULSELINK_DB_USER:-}" ]]; then
  echo "SKIP: Set PULSELINK_DB_DSN/PULSELINK_DB_USER or create storage/db_config.php to run integration smoke tests."
  exit 0
fi

assert_ok() {
  local output="$1"
  local label="$2"
  if ! php -r '
    $d = json_decode(stream_get_contents(STDIN), true);
    if (!is_array($d) || empty($d["ok"])) {
      fwrite(STDERR, "FAIL: '"$label"' returned non-ok response\n");
      exit(1);
    }
  ' <<< "$output"; then
    echo "DEBUG payload for '$label': $output" >&2
    exit 1
  fi
  echo "PASS: $label"
}

assert_error() {
  local output="$1"
  local label="$2"
  php -r '
    $d = json_decode(stream_get_contents(STDIN), true);
    if (!is_array($d) || !array_key_exists("ok", $d) || !empty($d["ok"]) || empty($d["error"])) {
      fwrite(STDERR, "FAIL: '"$label"' expected error response\n");
      exit(1);
    }
  ' <<< "$output"
  echo "PASS: $label"
}

extract_json_path() {
  local output="$1"
  local path="$2"
  php -r '
    $d = json_decode(stream_get_contents(STDIN), true);
    $v = $d;
    foreach (explode(".", "'"$path"'") as $part) {
      if (ctype_digit($part)) {
        $part = (int)$part;
      }
      if (!is_array($v) || !array_key_exists($part, $v)) {
        fwrite(STDERR, "Missing path: '"$path"'\n");
        exit(1);
      }
      $v = $v[$part];
    }
    if (!is_scalar($v)) {
      fwrite(STDERR, "Path is not scalar: '"$path"'\n");
      exit(1);
    }
    echo (string)$v;
  ' <<< "$output"
}

run_get() {
  local sid="$1"
  local endpoint="$2"
  local get_literal="${3:-[]}"
  php -r 'session_id("'"$sid"'"); $_SERVER["REQUEST_METHOD"]="GET"; $_GET='"$get_literal"'; include "'"$endpoint"'";'
}

run_post() {
  local sid="$1"
  local endpoint="$2"
  local payload="$3"
  printf '%s' "$payload" | php -r 'session_id("'"$sid"'"); $_SERVER["REQUEST_METHOD"]="POST"; include "'"$endpoint"'";'
}

run_get_tab() {
  local tab_key="$1"
  local endpoint="$2"
  local get_literal="${3:-[]}"
  php -r '$_SERVER["HTTP_X_PULSELINK_TAB_SESSION"]="'"$tab_key"'"; $_SERVER["REQUEST_METHOD"]="GET"; $_GET='"$get_literal"'; include "'"$endpoint"'";'
}

run_post_tab() {
  local tab_key="$1"
  local endpoint="$2"
  local payload="$3"
  printf '%s' "$payload" | php -r '$_SERVER["HTTP_X_PULSELINK_TAB_SESSION"]="'"$tab_key"'"; $_SERVER["REQUEST_METHOD"]="POST"; include "'"$endpoint"'";'
}

run_upload() {
  local sid="$1"
  local filename="$2"
  local content="$3"
  php -r '
    session_id("'"$sid"'");
    $_SERVER["REQUEST_METHOD"] = "POST";
    $tmp = tempnam(sys_get_temp_dir(), "upl");
    file_put_contents($tmp, "'"$content"'");
    $_FILES = [
      "file" => [
        "name" => "'"$filename"'",
        "type" => "text/plain",
        "tmp_name" => $tmp,
        "error" => 0,
        "size" => filesize($tmp),
      ]
    ];
    include "api/upload.php";
  '
}

seed="$(date +%s)_$RANDOM"
sid_one="smoke-one-${RANDOM}"
sid_two="smoke-two-${RANDOM}"
email_one="smoke.one.${seed}@example.com"
email_two="smoke.two.${seed}@example.com"

register_one="$(run_post "$sid_one" "api/auth_register.php" "{\"display_name\":\"Smoke One\",\"email\":\"${email_one}\",\"password\":\"StrongPass123\"}")"
assert_ok "$register_one" "register account one"
user_one_id="$(extract_json_path "$register_one" "data.user.id")"
code_one="$(extract_json_path "$register_one" "data.verification.debug_code")"

register_two="$(run_post "$sid_two" "api/auth_register.php" "{\"display_name\":\"Smoke Two\",\"email\":\"${email_two}\",\"password\":\"StrongPass123\"}")"
assert_ok "$register_two" "register account two"
user_two_id="$(extract_json_path "$register_two" "data.user.id")"
pulse_two="$(extract_json_path "$register_two" "data.user.pulse_id")"
code_two="$(extract_json_path "$register_two" "data.verification.debug_code")"

verify_one="$(run_post "$sid_one" "api/auth_verify_email.php" "{\"code\":\"${code_one}\"}")"
assert_ok "$verify_one" "verify account one"

verify_two="$(run_post "$sid_two" "api/auth_verify_email.php" "{\"code\":\"${code_two}\"}")"
assert_ok "$verify_two" "verify account two"

find_two="$(run_get "$sid_one" "api/find_user.php" "['pulse_id'=>'${pulse_two}']")"
assert_ok "$find_two" "find user by pulse id"

request_send="$(run_post "$sid_one" "api/contact_request.php" "{\"pulse_id\":\"${pulse_two}\"}")"
assert_ok "$request_send" "send contact request"
request_id="$(extract_json_path "$request_send" "data.request_id")"

contacts_before_accept="$(run_get "$sid_one" "api/contacts.php")"
assert_ok "$contacts_before_accept" "contacts before accept endpoint"

incoming_for_two="$(run_get "$sid_two" "api/contact_requests.php")"
assert_ok "$incoming_for_two" "incoming requests endpoint"
php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  $id = $d["data"][0]["id"] ?? 0;
  if (!is_int($id) || $id <= 0) {
    fwrite(STDERR, "FAIL: incoming request id must be a positive integer\n");
    exit(1);
  }
' <<< "$incoming_for_two"
echo "PASS: incoming request id shape"

accept_request="$(run_post "$sid_two" "api/contact_respond.php" "{\"id\":\"${request_id}\",\"action\":\"accept\"}")"
assert_ok "$accept_request" "accept contact request (id alias)"

contacts_after_accept="$(run_get "$sid_one" "api/contacts.php")"
assert_ok "$contacts_after_accept" "contacts after accept endpoint"

upload_one="$(run_upload "$sid_one" "note.txt" "attachment smoke test ${seed}")"
assert_ok "$upload_one" "upload endpoint"
attachment_id="$(extract_json_path "$upload_one" "data.id")"
attachment_name="$(extract_json_path "$upload_one" "data.name")"
attachment_mime="$(extract_json_path "$upload_one" "data.mime")"
attachment_size="$(extract_json_path "$upload_one" "data.size")"
attachment_filename="$(extract_json_path "$upload_one" "data.filename")"

send_one="$(run_post "$sid_one" "api/send.php" "{\"contact_id\":\"${user_two_id}\",\"text\":\"Automated smoke message\",\"attachment\":{\"id\":\"${attachment_id}\",\"name\":\"${attachment_name}\",\"mime\":\"${attachment_mime}\",\"size\":${attachment_size},\"filename\":\"${attachment_filename}\"}}")"
assert_ok "$send_one" "send endpoint"

messages_two="$(run_get "$sid_two" "api/messages.php" "['contact_id'=>'${user_one_id}']")"
assert_ok "$messages_two" "messages endpoint"

read_two="$(run_post "$sid_two" "api/read_receipt.php" "{\"contact_id\":\"${user_one_id}\"}")"
assert_ok "$read_two" "read receipt endpoint"

profile_one="$(run_post "$sid_one" "api/profile.php" "{\"display_name\":\"Smoke One Updated\"}")"
assert_ok "$profile_one" "profile update endpoint"

logout_one="$(run_post "$sid_one" "api/auth_logout.php" "{}")"
assert_ok "$logout_one" "logout endpoint"

me_after_logout="$(run_get "$sid_one" "api/me.php")"
assert_error "$me_after_logout" "me endpoint after logout"

tab_key_one="tab-one-${RANDOM}-$(date +%s)"
tab_key_two="tab-two-${RANDOM}-$(date +%s)"
tab_seed="$(date +%s)_$RANDOM"
tab_email_one="tab.one.${tab_seed}@example.com"
tab_email_two="tab.two.${tab_seed}@example.com"

tab_register_one="$(run_post_tab "$tab_key_one" "api/auth_register.php" "{\"display_name\":\"Tab One\",\"email\":\"${tab_email_one}\",\"password\":\"StrongPass123\"}")"
assert_ok "$tab_register_one" "tab-session register one"
tab_user_one_id="$(extract_json_path "$tab_register_one" "data.user.id")"

tab_me_one="$(run_get_tab "$tab_key_one" "api/me.php")"
assert_ok "$tab_me_one" "tab-session me for first tab"
tab_me_one_id="$(extract_json_path "$tab_me_one" "data.user.id")"
if [[ "$tab_me_one_id" != "$tab_user_one_id" ]]; then
  echo "FAIL: tab-session me returned wrong user for first tab" >&2
  exit 1
fi
echo "PASS: tab-session first tab user binding"

tab_me_two_before="$(run_get_tab "$tab_key_two" "api/me.php")"
assert_error "$tab_me_two_before" "tab-session second tab unauthenticated before login"

tab_register_two="$(run_post_tab "$tab_key_two" "api/auth_register.php" "{\"display_name\":\"Tab Two\",\"email\":\"${tab_email_two}\",\"password\":\"StrongPass123\"}")"
assert_ok "$tab_register_two" "tab-session register two"
tab_user_two_id="$(extract_json_path "$tab_register_two" "data.user.id")"

tab_me_one_after="$(run_get_tab "$tab_key_one" "api/me.php")"
assert_ok "$tab_me_one_after" "tab-session me first tab after second login"
tab_me_one_after_id="$(extract_json_path "$tab_me_one_after" "data.user.id")"
if [[ "$tab_me_one_after_id" != "$tab_user_one_id" ]]; then
  echo "FAIL: first tab auth was clobbered after second tab login" >&2
  exit 1
fi
echo "PASS: tab-session isolation keeps first tab identity"

tab_me_two_after="$(run_get_tab "$tab_key_two" "api/me.php")"
assert_ok "$tab_me_two_after" "tab-session me second tab after login"
tab_me_two_after_id="$(extract_json_path "$tab_me_two_after" "data.user.id")"
if [[ "$tab_me_two_after_id" != "$tab_user_two_id" ]]; then
  echo "FAIL: second tab me returned wrong user after login" >&2
  exit 1
fi
echo "PASS: tab-session isolation keeps second tab identity"

echo "All smoke tests passed."
