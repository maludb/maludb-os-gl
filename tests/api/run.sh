#!/usr/bin/env bash
# The application API — tests/api/run.sh (docs/gl-application-api.md; db/021).
# A fresh SCRATCH database (gl_dev_api — never the installed one), the application on :8391 (php -S), a fake kernel (:8392), a fake MaluDB (:8393),
# a fake MaluMail (:8396). Needs `sudo -n -u postgres` and php.
set -uo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
export GL_DEV_DB=${GL_DEV_DB:-gl_dev_api} GL_DEV_ENV=${GL_DEV_ENV:-/tmp/gl-dev-api.env} GL_DEV_STATE=${GL_DEV_STATE:-/tmp/gl-dev-api-state}
mkdir -p "$GL_DEV_STATE"
"$ROOT/tests/setup_dev.sh" >/dev/null || { echo "setup failed"; exit 1; }
"$ROOT/tests/phase2/servers.sh" start >/dev/null || { echo "servers failed"; exit 1; }
trap '"$ROOT/tests/phase2/servers.sh" stop' EXIT
set -a; . "$GL_DEV_ENV"; set +a
export FAKE_KERNEL_STATE="$GL_DEV_STATE/kernel.json" FAKE_MALUDB_LOG="$GL_DEV_STATE/maludb.log"
cd "$ROOT"
php bin/directory_sync.php --full >/dev/null || { echo "the first sync failed"; exit 1; }
status=0
echo "== api"; php tests/api/api.php || status=1
echo "== registry"; php bin/build_action_registry.php --check >/dev/null 2>&1 && echo "  ok   the registry matches the manifest" || { echo "  FAIL the registry is stale — run bin/build_action_registry.php"; status=1; }
[ $status -eq 0 ] && echo "ALL API PROOFS PASSED" || echo "SOME API PROOFS FAILED"
exit $status
