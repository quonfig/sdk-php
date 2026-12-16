#!/usr/bin/env bash
#
# Run the failover + canonical-ordering chaos rigs against sdk-php
# (qfg-mbxe1.4, plan D12). Modeled on sdk-ruby's scripts/run-failover-chaos.sh.
#
# The rigs spawn their own api-delivery fixture upstream(s) from inside
# chaos/failover-chaos.php:
#   - failover suite (f01-f04): ONE upstream behind the primary ('http') and
#     'secondary' proxies; faults hit the primary leg, the SDK must resolve
#     off the secondary, fast.
#   - ordering suite (o01-o05): TWO upstreams pinned to divergent
#     Meta.generations (one pair per scenario via FIXTURE_GENERATION).
# The SDK itself runs in chaos/app.php, one long-lived PHP process emulating
# a stream of PHP-FPM requests, with the shipped defaults; the runner reads
# the host's shared snapshot store.
#
# So this wrapper:
#   1. Builds the api-delivery binary once (GOWORK=off so the pinned sdk-go
#      module resolves, not the local sibling).
#   2. Boots toxiproxy via the shared launcher (no upstream: the runner spawns
#      its own and repoints the seeded 'http'/'secondary'/'sse' proxies).
#   3. Runs the PHP runner.
#
# Expects sibling checkouts of integration-test-data and api-delivery next
# to sdk-php (the CI layout) and composer dependencies installed.
#
# Env knobs:
#   CHAOS_RUN     only-run regex on scenario file basename (default empty)
#   CHAOS_SKIP    skip regex on scenario file basename. CI sets "f05": f05
#                 asserts SSE never fails over, and sdk-php v1 has no SSE.
#   CHAOS_POLL_MS expectation poll interval (default 200)
#
# Examples:
#   CHAOS_SKIP=f05 ./scripts/run-failover-chaos.sh
#   CHAOS_SKIP=f05 CHAOS_RUN='^f0' ./scripts/run-failover-chaos.sh   # failover suite only
#   CHAOS_RUN='^o0' ./scripts/run-failover-chaos.sh                  # ordering suite only

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SDK_DIR="$(cd "$HERE/.." && pwd)"
REPO_ROOT="$(cd "$SDK_DIR/.." && pwd)"
HARNESS_DIR="$REPO_ROOT/integration-test-data/chaos"

if [[ ! -d "$HARNESS_DIR" ]]; then
  echo "chaos harness not found at $HARNESS_DIR: is integration-test-data checked out as a sibling?" >&2
  exit 1
fi
if [[ ! -d "$REPO_ROOT/api-delivery" ]]; then
  echo "api-delivery not found at $REPO_ROOT/api-delivery: is it checked out as a sibling?" >&2
  exit 1
fi

# Identify ourselves to the shared chaos lock (qfg-47c2.32). Owner PID is THIS
# wrapper's pid so the lock survives the whole run.
export QUONFIG_CHAOS_SESSION="${QUONFIG_CHAOS_SESSION:-sdk-php-failover-$$-$(date +%s)}"
export QUONFIG_CHAOS_OWNER_PID=$$

cleanup_done=0
cleanup() {
  if [[ "$cleanup_done" == "1" ]]; then
    return
  fi
  cleanup_done=1
  echo "==> tearing down chaos harness"
  "$HARNESS_DIR/stop-chaos.sh" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

echo "==> building api-delivery binary (GOWORK=off)"
API_BIN="$SDK_DIR/.chaos-api-delivery"
( cd "$REPO_ROOT/api-delivery" && GOWORK=off go build -o "$API_BIN" ./cmd/server )

echo "==> booting toxiproxy via shared launcher (no upstream: the runner spawns its own)"
"$HARNESS_DIR/start-chaos.sh"

echo "==> running failover + ordering scenarios"
cd "$SDK_DIR"
CHAOS_API_DELIVERY_BIN="$API_BIN" \
  CHAOS_FIXTURE_DIR="$REPO_ROOT/integration-test-data/data/integration-tests" \
  CHAOS_SDK_KEYS_FILE="$REPO_ROOT/api-delivery/testdata/fixture-sdk-keys.json" \
  CHAOS_ITD_DIR="$REPO_ROOT/integration-test-data" \
  CHAOS_UPSTREAM_HOST="${CHAOS_UPSTREAM_HOST:-host.docker.internal}" \
  php chaos/failover-chaos.php "$@"
