#!/usr/bin/env bash
#
# Static guard for the passive-audit boundaries (intent B1, B5; ADR 0001 p. 6).
#
# Fails when the plugin PHP source contains:
#   - non-GET HTTP helpers: wp_remote_post / wp_remote_request / wp_remote_head
#     (and their wp_safe_remote_* twins), anywhere, Http_Client included (B1: GET only);
#   - raw network calls: curl_*(), fsockopen(), file_get_contents('http...'),
#     anywhere except the Http_Client class at exactly <plugin-dir>/includes/class-http-client.php;
#   - a REST route whose permission_callback is __return_true (B6).
# All patterns are case-insensitive, as PHP function names are.
#
# Usage: scripts/check-boundaries.sh [plugin-dir]   (default: wp-zero-audit)
# Tests: scripts/tests/check-boundaries.test.sh
#
# The matching is done in Perl, not grep, so it behaves the same with BSD grep (macOS),
# GNU grep (GitHub Actions) and BusyBox (wp-env cli container).

set -euo pipefail

ROOT="${1:-wp-zero-audit}"
ROOT="${ROOT%/}"
HTTP_CLIENT_FILE="$ROOT/includes/class-http-client.php"

if [ ! -d "$ROOT" ]; then
	echo "check-boundaries: directory not found: $ROOT" >&2
	exit 2
fi

# Whole files are read at once, so a call split over several lines is still caught.
# shellcheck disable=SC2016 # the single-quoted block is Perl code, not shell.
find "$ROOT" -type f -name '*.php' \
	-not -path '*/build/*' -not -path '*/vendor/*' -not -path '*/node_modules/*' \
	-print0 | sort -z | HTTP_CLIENT_FILE="$HTTP_CLIENT_FILE" xargs -0 perl -0777 -e '
	my $http_client = $ENV{HTTP_CLIENT_FILE};
	my @rules = (
		[ "Non-GET HTTP helper (B1: only wp_remote_get, also in Http_Client)",
		  qr{\bwp_(?:safe_)?remote_(?:post|request|head)\s*\(}i, 0 ],
		[ "Raw network call outside Http_Client (ADR 0001 p. 6)",
		  qr{\b(?:curl_[a-z0-9_]+|fsockopen)\s*\(|\bfile_get_contents\s*\(\s*[\x27"]https?:}i, 1 ],
		[ "Open REST route: permission_callback must check manage_options (B6)",
		  qr{[\x27"]permission_callback[\x27"]\s*=>\s*[\x27"]\\?__return_true[\x27"]}i, 0 ],
	);
	my $found = 0;
	for my $file (@ARGV) {
		open my $fh, "<", $file or die "check-boundaries: cannot read $file: $!\n";
		my $src = do { local $/; <$fh> };
		close $fh;
		for my $rule (@rules) {
			my ( $title, $re, $allowed_in_http_client ) = @$rule;
			next if $allowed_in_http_client && $file eq $http_client;
			while ( $src =~ /$re/g ) {
				my $line  = 1 + ( substr( $src, 0, $-[0] ) =~ tr/\n// );
				my $match = $&;
				$match =~ s/\s+/ /g;
				print "FAIL $title\n    $file:$line: $match\n";
				$found = 1;
			}
		}
	}
	exit $found;
' || {
	echo "check-boundaries: forbidden calls found in $ROOT (see intent B1-B9, ADR 0001)." >&2
	exit 1
}

echo "check-boundaries: OK, no forbidden calls in $ROOT"
