#!/usr/bin/env bash
set -Eeuo pipefail

# HTTP smoke checks for public routes that do not require a database query.
# Run only from a disposable checkout; this script creates and removes .env.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ -e .env ]]; then
    echo "Refusing to run: .env already exists. Use a disposable checkout." >&2
    exit 2
fi
command -v php >/dev/null || { echo "PHP CLI is required." >&2; exit 2; }
command -v curl >/dev/null || { echo "curl is required." >&2; exit 2; }

PORT="${PROCURA_HTTP_TEST_PORT:-$((18000 + RANDOM % 1000))}"
BASE_URL="http://127.0.0.1:${PORT}"
TMP_DIR="$(mktemp -d)"
SERVER_PID=""

cleanup() {
    if [[ -n "$SERVER_PID" ]]; then
        kill "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
    fi
    rm -f .env
    rm -rf "$TMP_DIR"
}
trap cleanup EXIT

cat > .env <<'ENV'
APP_TIMEZONE=Europe/Belgrade
APP_DEBUG=false
APP_KEY=local-http-smoke-test-key-change-before-any-real-use-123456
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=procura_http_smoke_test
DB_USERNAME=procura_test
DB_PASSWORD=not-used-by-public-smoke-routes
SESSION_SECURE=false
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=Lax
ENV

php -S "127.0.0.1:${PORT}" -t public public/index.php >"$TMP_DIR/server.log" 2>&1 &
SERVER_PID=$!

ready=0
for _ in $(seq 1 40); do
    if curl -fsS "$BASE_URL/health" >"$TMP_DIR/health.json"; then
        ready=1
        break
    fi
    sleep 0.1
done
if [[ "$ready" -ne 1 ]]; then
    cat "$TMP_DIR/server.log" >&2
    echo "HTTP server did not become ready." >&2
    exit 1
fi

grep -q '"status":"ok"' "$TMP_DIR/health.json"
echo "PASS health_endpoint"

ROOT_STATUS="$(curl -sS -o /dev/null -w '%{http_code}' "$BASE_URL/")"
ROOT_LOCATION="$(curl -sS -D "$TMP_DIR/root.headers" -o /dev/null "$BASE_URL/" && awk 'BEGIN{IGNORECASE=1} /^Location:/{gsub("\r",""); print $2}' "$TMP_DIR/root.headers")"
[[ "$ROOT_STATUS" == "303" && "$ROOT_LOCATION" == "/login" ]]
echo "PASS anonymous_root_redirect"

LOGIN_STATUS="$(curl -sS -D "$TMP_DIR/login.headers" -c "$TMP_DIR/cookies.txt" -o "$TMP_DIR/login.html" -w '%{http_code}' "$BASE_URL/login")"
[[ "$LOGIN_STATUS" == "200" ]]
grep -q 'name="_csrf"' "$TMP_DIR/login.html"
grep -qi '^Content-Security-Policy:' "$TMP_DIR/login.headers"
grep -qi '^X-Content-Type-Options: nosniff' "$TMP_DIR/login.headers"
grep -qi '^Cache-Control: no-store' "$TMP_DIR/login.headers"
grep -qi '^Set-Cookie: PROCURA_SESSION=.*HttpOnly' "$TMP_DIR/login.headers"
grep -qi 'SameSite=Lax' "$TMP_DIR/login.headers"
echo "PASS login_form_and_security_headers"

ACTIONS_STATUS="$(curl -sS -o "$TMP_DIR/app-actions.js" -w '%{http_code}' "$BASE_URL/assets/app-actions.js")"
[[ "$ACTIONS_STATUS" == "200" ]]
grep -q 'data-confirm' "$TMP_DIR/app-actions.js"
grep -q 'window.print()' "$TMP_DIR/app-actions.js"
echo "PASS external_actions_asset"


INVALID_CSRF_STATUS="$(curl -sS -b "$TMP_DIR/cookies.txt" -o "$TMP_DIR/csrf.html" -w '%{http_code}' \
    -X POST -d '_csrf=invalid' "$BASE_URL/login")"
[[ "$INVALID_CSRF_STATUS" == "419" ]]
grep -q 'Forma je istekla' "$TMP_DIR/csrf.html"
echo "PASS login_rejects_invalid_csrf"

# Protected routes must redirect anonymous visitors to the login page.
for route in "/app" "/select-organization" "/requisitions" "/procurement" "/purchase-orders/new" "/purchase-orders/create" "/purchase-orders" "/purchase-orders/mark-ordered" "/deliveries" "/deliveries/receive"; do
    STATUS="$(curl -sS -o /dev/null -w '%{http_code}' "$BASE_URL$route")"
    [[ "$STATUS" == "303" ]]
    echo "PASS anonymous_route_guard:$route"
done

# Logout is POST-only and still requires a valid CSRF token.
LOGOUT_GET_STATUS="$(curl -sS -o /dev/null -w '%{http_code}' "$BASE_URL/logout")"
[[ "$LOGOUT_GET_STATUS" == "404" ]]
LOGOUT_CSRF_STATUS="$(curl -sS -b "$TMP_DIR/cookies.txt" -o "$TMP_DIR/logout.html" -w '%{http_code}' \
    -X POST -d '_csrf=invalid' "$BASE_URL/logout")"
[[ "$LOGOUT_CSRF_STATUS" == "419" ]]
echo "PASS logout_requires_post_and_valid_csrf"

UNKNOWN_STATUS="$(curl -sS -o "$TMP_DIR/not-found.html" -w '%{http_code}' "$BASE_URL/route-that-does-not-exist")"
[[ "$UNKNOWN_STATUS" == "404" ]]
echo "PASS unknown_route_returns_404"

echo "HTTP smoke checks completed successfully."
