#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

MEMBERSHIP_ID="${1:?membership id required}"
ORGANIZATION_ID="${2:?organization id required}"
PRODUCT_ID="${3:?product id required}"
USER_ID="${4:?user id required}"
PORT="$((19000 + RANDOM % 1000))"
BASE="http://127.0.0.1:${PORT}"
SECRET="procura-http-media-test-${RANDOM}-${RANDOM}"
TMP="$(mktemp -d)"
SERVER_PID=""
STORAGE="$ROOT/storage/product-images"
mkdir -p "$STORAGE"
BEFORE_COUNT="$(find "$STORAGE" -maxdepth 1 -type f 2>/dev/null | wc -l | tr -d ' ')"

cleanup() {
    if [[ -n "$SERVER_PID" ]]; then
        kill "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
    fi
    rm -rf "$TMP"
}
trap cleanup EXIT

export PROCURA_TEST_MEDIA_SECRET="$SECRET"
php -S "127.0.0.1:$PORT" -t public tests/product_media_http_router.php >"$TMP/server.log" 2>&1 &
SERVER_PID="$!"
for _ in $(seq 1 50); do
    if curl -sS "$BASE/_test/product-media-image?product_id=invalid" -H "X-Procura-Test-Secret: $SECRET" >/dev/null 2>&1; then break; fi
    sleep 0.1
done

php -r 'if (!function_exists("imagecreatetruecolor")) { fwrite(STDERR, "GD extension is required for media HTTP tests.\n"); exit(2); } $im=imagecreatetruecolor(32,24); imagejpeg($im,$argv[1],85); imagedestroy($im);' "$TMP/first.jpg"
php -r '$im=imagecreatetruecolor(48,36); imagepng($im,$argv[1]); imagedestroy($im);' "$TMP/second.png"

request() {
    local method="$1" path="$2" product="$3" output="$4"
    shift 4
    curl -sS -o "$output" -w '%{http_code}' -X "$method" "$BASE$path" \
        -H "X-Procura-Test-Secret: $SECRET" \
        -H "X-Test-Membership: $MEMBERSHIP_ID" \
        -H "X-Test-Organization: $ORGANIZATION_ID" \
        "$@" 
}

JSON_CHECK='function($d){return is_array($d);}'
status="$(request POST /_test/product-media-update "$PRODUCT_ID" "$TMP/add.json" \
    -F "product_id=$PRODUCT_ID" -F "external_url=https://example.com/media-test" \
    -F "image=@$TMP/first.jpg;type=image/jpeg")"
[[ "$status" == "200" ]]
php -r '$d=json_decode(file_get_contents($argv[1]),true); if (!is_array($d)||!is_string($d["image_path"]??null)||empty($d["image_file_exists"])) exit(1);' "$TMP/add.json"
echo "PASS media_http_upload_persists_private_image"

status="$(request POST /_test/product-media-update "$PRODUCT_ID" "$TMP/replace.json" \
    -F "product_id=$PRODUCT_ID" -F "external_url=https://example.com/media-test" \
    -F "image=@$TMP/second.png;type=image/png")"
[[ "$status" == "200" ]]
php -r '$d=json_decode(file_get_contents($argv[1]),true); if (!is_array($d)||!is_string($d["image_path"]??null)||empty($d["image_file_exists"])||empty($d["previous_path"])||!empty($d["previous_file_exists"])) exit(1);' "$TMP/replace.json"
echo "PASS media_http_replace_removes_old_file_after_commit"

# Exercise the production image endpoint through public/index.php with a real session.
SESSION_ID="$(curl -sS "$BASE/_test/session" -H "X-Procura-Test-Secret: $SECRET" \
    -d "user_id=$USER_ID" -d "membership_id=$MEMBERSHIP_ID" -d "organization_id=$ORGANIZATION_ID" \
    | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["session_id"]??"";')"
[[ -n "$SESSION_ID" ]]
status="$(curl -sS -o "$TMP/served-image" -D "$TMP/image-headers" -w '%{http_code}' \
    "$BASE/catalog/image?id=$PRODUCT_ID" -H "Cookie: PROCURA_SESSION=$SESSION_ID")"
[[ "$status" == "200" ]]
grep -qi '^Content-Type: image/png' "$TMP/image-headers"
[[ -s "$TMP/served-image" ]]
echo "PASS media_http_production_image_route_serves_authenticated_image"

OTHER_SESSION_ID="$(curl -sS "$BASE/_test/session" -H "X-Procura-Test-Secret: $SECRET" \
    -d "user_id=$USER_ID" -d "membership_id=${PROCURA_TEST_OTHER_MEMBERSHIP:?}" \
    -d "organization_id=${PROCURA_TEST_OTHER_ORGANIZATION:?}" \
    | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["session_id"]??"";')"
status="$(curl -sS -o "$TMP/cross-tenant-image" -w '%{http_code}' \
    "$BASE/catalog/image?id=$PRODUCT_ID" -H "Cookie: PROCURA_SESSION=$OTHER_SESSION_ID")"
[[ "$status" == "404" ]]
echo "PASS media_http_production_image_route_hides_cross_tenant_image"

status="$(request POST /_test/product-media-update "$PRODUCT_ID" "$TMP/remove.json" \
    -F "product_id=$PRODUCT_ID" -F "remove_image=1" -F "external_url=https://example.com/media-test")"
[[ "$status" == "200" ]]
php -r '$d=json_decode(file_get_contents($argv[1]),true); if (!is_array($d)||($d["image_path"]??null)!==null||empty($d["previous_path"])||!empty($d["previous_file_exists"])) exit(1);' "$TMP/remove.json"
echo "PASS media_http_remove_clears_reference_and_file"

status="$(request POST /_test/product-media-update "missing-product" "$TMP/missing.json" \
    -F "product_id=00000000-0000-4000-8000-000000000001" -F "image=@$TMP/first.jpg;type=image/jpeg")"
[[ "$status" == "422" ]]
AFTER_MISSING_COUNT="$(find "$STORAGE" -maxdepth 1 -type f 2>/dev/null | wc -l | tr -d ' ')"
[[ "$AFTER_MISSING_COUNT" == "$BEFORE_COUNT" ]]
echo "PASS media_http_failed_database_lookup_cleans_uploaded_file"

printf 'not an image' > "$TMP/fake.jpg"
status="$(request POST /_test/product-media-update "$PRODUCT_ID" "$TMP/invalid.json" \
    -F "product_id=$PRODUCT_ID" -F "image=@$TMP/fake.jpg;type=image/jpeg")"
[[ "$status" == "422" ]]
echo "PASS media_http_rejects_fake_image_content"

dd if=/dev/zero of="$TMP/oversized.jpg" bs=1M count=6 status=none
status="$(request POST /_test/product-media-update "$PRODUCT_ID" "$TMP/oversized.json" \
    -F "product_id=$PRODUCT_ID" -F "image=@$TMP/oversized.jpg;type=image/jpeg")"
[[ "$status" == "422" ]]
echo "PASS media_http_rejects_upload_over_five_mb"

status="$(curl -sS -o "$TMP/denied.json" -w '%{http_code}' "$BASE/_test/product-media-image?product_id=$PRODUCT_ID" \
    -H "X-Procura-Test-Secret: $SECRET" -H "X-Test-Membership: ${PROCURA_TEST_OTHER_MEMBERSHIP:-$MEMBERSHIP_ID}" \
    -H "X-Test-Organization: ${PROCURA_TEST_OTHER_ORGANIZATION:-$ORGANIZATION_ID}")"
# Cross-tenant identity is supplied by the integration runner through optional environment values.
if [[ -n "${PROCURA_TEST_OTHER_MEMBERSHIP:-}" && -n "${PROCURA_TEST_OTHER_ORGANIZATION:-}" ]]; then
    [[ "$status" == "403" ]]
    echo "PASS media_http_denies_cross_tenant_image_access"
fi

echo "Product media HTTP lifecycle checks completed."
