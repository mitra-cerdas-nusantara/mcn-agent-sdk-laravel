#!/usr/bin/env bash
# Serve the Testbench workbench with the MCN_* variables of this shell.
# Usage: scripts/serve-workbench.sh [--port N] [--no-seed]
set -euo pipefail

port=8099
seed=1
while [ $# -gt 0 ]; do
    case "$1" in
        --port) port="$2"; shift 2 ;;
        --no-seed) seed=0; shift ;;
        *) echo "Unknown argument: $1" >&2; exit 2 ;;
    esac
done

cd "$(dirname "$0")/.."
root="$(pwd)"
db="$root/storage/workbench.sqlite"
skeleton="vendor/orchestra/testbench-core/laravel"

export DB_CONNECTION=sqlite
export DB_DATABASE="$db"
export TESTBENCH_WORKING_PATH="$root"
export MCN_ENDPOINT_URL="${MCN_ENDPOINT_URL:-http://127.0.0.1:$port/mcn/mcp}"
# Parallel workers are needed by the conformance case idempotency-inflight-conflict.
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}"
export APP_DEBUG="${APP_DEBUG:-true}"
# The skeleton has no .env, so an unset key makes every request fail.
export APP_KEY="${APP_KEY:-$(php -r 'echo "base64:".base64_encode(random_bytes(32));')}"

if [ ! -f "$db" ]; then
    mkdir -p "$(dirname "$db")"
    : > "$db"
    seed=1
fi
if [ "$seed" = 1 ]; then
    php -d variables_order=EGPCS vendor/bin/testbench migrate:fresh --seeder='Workbench\Database\Seeders\DatabaseSeeder'
fi

echo "Workbench : http://127.0.0.1:$port/  (effective config shown there)"
echo "Database  : $db"
echo "MCN_URL   : ${MCN_URL:-(empty: conformance defaults)}"
echo "Endpoint  : $MCN_ENDPOINT_URL"

exec php -d variables_order=EGPCS -S "127.0.0.1:$port" -t "$skeleton/public" "$skeleton/server.php"
