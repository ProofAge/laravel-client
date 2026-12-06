#!/usr/bin/env bash
# Boots a fresh laravel/laravel skeleton per Laravel major, installs proofage/laravel-client into it,
# and runs runtimes/smoke.php against runtimes/stand-in.mjs (which re-checks every signature with its
# own code). Needs the PHP each major requires, composer, node and tar on PATH; CI picks the PHP with
# setup-php, a developer can run it inside a container of that PHP.
#
#   runtimes/run.sh 12 13          the packed working tree, in a skeleton of each major
#   runtimes/run.sh --packagist 10 11
#       what `composer require proofage/laravel-client` resolves to on Packagist, in a Laravel 10 and
#       a Laravel 11 app: the guard that fails when it is a version that does not sign with X-Timestamp
#
# Environment:
#   PHP_SDK_DIR      a checkout of proofage/php-sdk to use instead of Packagist's (an unreleased SDK);
#                    it is installed as the version in its Client::VERSION
#   STAND_IN_IDEMPOTENCY=off   do not require an Idempotency-Key on creates (the 0.4.x line sends none)
set -euo pipefail

runtimes="$(cd "$(dirname "$0")" && pwd)"
root="$(dirname "$runtimes")"
work="$(mktemp -d)"
pids=()
cleanup() {
  for pid in "${pids[@]:-}"; do kill "$pid" 2>/dev/null || true; done
  rm -rf "$work"
}
trap cleanup EXIT

source=path

# Laravel 10 and 11 are past their security windows, so Composer refuses them by default; the point
# here is what a customer who still runs one gets, so it is installed anyway.
export COMPOSER_NO_SECURITY_BLOCKING=1
if [[ "${1:-}" == "--packagist" ]]; then source=packagist; shift; fi

native_path() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else echo "$1"; fi; }

node "$runtimes/stand-in.mjs" >"$work/stand-in.log" 2>&1 &
pids+=($!)
for _ in $(seq 1 50); do grep -q '^listening' "$work/stand-in.log" && break; sleep 0.1; done
base="http://127.0.0.1:$(awk '/^listening/ {print $2}' "$work/stand-in.log" | tail -n 1)"

if [[ "$source" == "path" ]]; then
  # A tar, not a zip: bsdtar and GNU tar both read it.
  (cd "$root" && composer archive --format=tar --dir="$work" --file=client --no-interaction >/dev/null)
  mkdir "$work/client" && tar -xf "$work/client.tar" -C "$work/client"
fi

for major in "$@"; do
  echo "── Laravel $major ($source)"
  app="$work/app-$major"
  composer create-project "laravel/laravel:^$major.0" "$app" --no-interaction --no-progress --no-ansi --quiet --no-scripts
  cd "$app"
  composer config --no-plugins allow-plugins false >/dev/null 2>&1 || true

  if [[ -n "${PHP_SDK_DIR:-}" ]]; then
    sdk_version="$(sed -n "s/.*public const VERSION = '\([0-9.]*\)'.*/\1/p" "$PHP_SDK_DIR/src/Client.php")"
    composer config repositories.sdk "{\"type\":\"path\",\"url\":\"$(native_path "$PHP_SDK_DIR")\",\"options\":{\"symlink\":false,\"versions\":{\"proofage/php-sdk\":\"$sdk_version\"}}}"
  fi

  if [[ "$source" == "path" ]]; then
    composer config repositories.client "{\"type\":\"path\",\"url\":\"$(native_path "$work/client")\",\"options\":{\"symlink\":false,\"versions\":{\"proofage/laravel-client\":\"999.0.0\"}}}"
    composer require "proofage/laravel-client:*" --no-interaction --no-progress --no-ansi --quiet
  else
    composer require proofage/laravel-client --no-interaction --no-progress --no-ansi 2>&1 | grep -E 'Using version|Problem|requires|conflict|Could not' || true
  fi

  printf '\nPROOFAGE_API_KEY=pk_test_runtime_smoke\nPROOFAGE_SECRET_KEY=sk_test_runtime_smoke\nPROOFAGE_BASE_URL=%s\nPROOFAGE_RETRY_ATTEMPTS=1\n' "$base" >>.env
  cp "$runtimes/smoke.php" smoke.php
  php smoke.php "$base" | node "$runtimes/check-report.mjs" "Laravel $major" "Laravel $major."
  cd "$root"
done
