#!/usr/bin/env bash
#
# Regression tests for scripts/check-boundaries.sh.
# Each directory in scripts/tests/fixtures/ is a fake plugin root.
#
# Usage (from the repo root): bash scripts/tests/check-boundaries.test.sh

set -u

HERE="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="$HERE/../check-boundaries.sh"
FIXTURES="scripts/tests/fixtures"

failures=0
total=0

# expect <fixture> <exit code> [text the output must contain]...
expect() {
	local fixture="$1" want_code="$2"
	shift 2
	total=$((total + 1))

	local out code
	out="$(bash "$SCRIPT" "$FIXTURES/$fixture" 2>&1)"
	code=$?

	local problems=""
	if [ "$code" -ne "$want_code" ]; then
		problems="${problems}    exit code $code, want $want_code"$'\n'
	fi
	local needle
	for needle in "$@"; do
		case "$out" in
			*"$needle"*) ;;
			*) problems="${problems}    output lacks: $needle"$'\n' ;;
		esac
	done

	if [ -n "$problems" ]; then
		failures=$((failures + 1))
		echo "not ok $total - $fixture"
		printf '%s' "$problems"
		local line
		while IFS= read -r line; do
			printf '    | %s\n' "$line"
		done <<< "$out"
	else
		echo "ok $total - $fixture"
	fi
}

expect clean 0 "OK, no forbidden calls"

expect uppercase-calls 1 \
	"class-checks.php:3: WP_REMOTE_POST(" \
	"class-checks.php:4: Wp_Safe_Remote_Head(" \
	"class-checks.php:5: FSOCKOPEN(" \
	"class-checks.php:6: File_Get_Contents( 'HTTPS:"

expect open-route 1 \
	"(B6)" \
	"class-rest.php:8: 'PERMISSION_CALLBACK' => '__RETURN_TRUE'"

expect http-client-request 1 \
	"includes/class-http-client.php:3: wp_remote_request("

expect http-client-elsewhere 1 \
	"includes/checks/class-http-client.php:3: curl_init("

echo "1..$total, failed: $failures"
[ "$failures" -eq 0 ]
