#!/usr/bin/env bash
# Copies the ingest wire schema and its fixtures from the Node SDK (the source of the wire
# format) into tests/schema. Usage: scripts/sync-schema.sh [path to inspector-rest-sdk-node]
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
source_dir="${1:-$root/../inspector-rest-sdk-node}/schema"

if [ ! -f "$source_dir/ingest.schema.json" ]; then
	echo "schema not found in $source_dir" >&2
	exit 1
fi

rm -rf "$root/tests/schema"
mkdir -p "$root/tests/schema"
cp "$source_dir/ingest.schema.json" "$root/tests/schema/"
cp -R "$source_dir/fixtures" "$root/tests/schema/fixtures"
echo "synced from $source_dir"
