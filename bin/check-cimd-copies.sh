#!/usr/bin/env bash
# Compare the client documents shipped with the plugin with the live ones.
#
# Prints one word per file:
#   SAME         the live document says the same.
#   CHANGED      the live document differs; the diff follows.
#   UNSUPPORTED  the live document is over 16,384 bytes, more than the plugin reads.
#   UNREACHABLE  no answer with status 200, or the answer is not JSON.
#
# Exit 0: all the same. 1: one is CHANGED or UNSUPPORTED. 2: the only problem is UNREACHABLE.
#
# Usage: bin/check-cimd-copies.sh [folder]
set -u

dir="${1:-$(cd "$(dirname "$0")/.." && pwd)/includes/oauth/cimd-documents}"
live="$(mktemp)"
trap 'rm -f "$live"' EXIT
changed=0
unreachable=0

for file in "$dir"/*.json; do
	name="$(basename "$file")"
	id="$(jq -er .client_id "$file")" || { echo "$name CHANGED (the copy has no client_id)"; changed=1; continue; }
	status="$(curl -sS --max-time 15 -H 'Accept: application/json' -A 'Agent Abilities for MCP (client metadata)' -o "$live" -w '%{http_code}' -- "$id")"
	if [ "$status" != 200 ] || ! jq -e . "$live" >/dev/null 2>&1; then
		echo "$name UNREACHABLE (status $status)"
		unreachable=1
	elif [ "$(wc -c <"$live")" -gt 16384 ]; then
		echo "$name UNSUPPORTED"
		changed=1
	elif diff="$(diff <(jq -S . "$file") <(jq -S . "$live"))"; then
		echo "$name SAME"
	else
		printf '%s CHANGED\n%s\n' "$name" "$diff"
		changed=1
	fi
done

[ "$changed" = 0 ] || exit 1
[ "$unreachable" = 0 ] || exit 2
