#!/usr/bin/env bash
# CoreAI: TCI Interface 0.8.50 (#374): the task journal crash test against the real MariaDB of this host.
#   bash scripts/task-journal-crash-preflight.sh compose|native [worker]
# Both preflights call this. It creates a throwaway database coreai_crash_<hex>_selftest with its own
# user, applies every migration of this release to it, runs scripts/task-journal-crash-selftest.php
# (real worker processes are killed in the middle of a task) and always drops the database and the
# user again. The CoreAI database, its user and its data are never touched. The root password is used
# only inside the database container, as scripts/migrate.sh does (Compose), or not at all (native,
# MariaDB root over the local socket); the test password travels on stdin, never in a command line.
# 0.9.19: with "worker" (the browser worker is installed), scripts/task-jobs-mariadb-selftest.py also runs
# in the same throwaway database with the browser worker's own Python runtime: every fixed SQL statement
# of the Python workers and the task binding of browser and Deep Research jobs, on this MariaDB.
# 0.9.30: scripts/website-acceptance-selftest.php also runs in the same throwaway database: website tasks through
# the real chat endpoints on PHP's own server, with a stand-in Core, including a cancel and lost workers. With
# "worker" natively, its commands and preview go through the real sandbox worker with the browser worker's Python
# runtime (a stand-in container runtime, never Docker); without it, the parts that need the sandbox are skipped.
# 0.9.40: the website acceptance runs twice, in the lasting work environment of each workspace (the default) and
# with --throwaway in a fresh sandbox per command; with the sandbox worker both passes must have used it.
set -Eeuo pipefail
IFS=$'\n\t'

PROJECT_ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
MODE="${1:-}"
WORKER="${2:-}"
CRASH_TEST='scripts/task-journal-crash-selftest.php'
WORKER_TEST='scripts/task-jobs-mariadb-selftest.py'
WEBSITE_TEST='scripts/website-acceptance-selftest.php'
COMPOSE_PROJECT='ember-coreui'

say() {
  printf '[task journal crash test] %s\n' "$*" >&2
}

case "$MODE" in
  compose)
    if docker compose version >/dev/null 2>&1; then
      COMPOSE_CMD=(docker compose)
    elif command -v docker-compose >/dev/null 2>&1; then
      COMPOSE_CMD=(docker-compose)
    else
      say 'Docker Compose is missing.'
      exit 1
    fi
    compose() {
      "${COMPOSE_CMD[@]}" --project-name "$COMPOSE_PROJECT" --env-file "$PROJECT_ROOT/var/compose.env" \
        --file "$PROJECT_ROOT/compose.yaml" "$@"
    }
    # SQL arrives on stdin; the root password is expanded inside the database container only.
    root_sql() {
      compose exec -T database sh -ec \
        'exec mariadb --protocol=socket -N -B -uroot -p"$MARIADB_ROOT_PASSWORD" ${1:+"$1"}' -- "${1:-}"
    }
    run_test() {
      compose exec -T php env COREUI_SELFTEST_DB=1 COREUI_SELFTEST_DB_NAME="$DB_NAME" \
        COREUI_SELFTEST_DB_USER="$DB_USER" COREUI_SELFTEST_DB_PASS_STDIN=1 \
        php -d display_errors=stderr "$CRASH_TEST"
    }
    run_worker_test() {
      compose exec -T browse env COREUI_SELFTEST_DB=1 COREUI_SELFTEST_DB_NAME="$DB_NAME" \
        COREUI_SELFTEST_DB_USER="$DB_USER" COREUI_SELFTEST_DB_PASS_STDIN=1 \
        python3 "/var/www/coreui/$WORKER_TEST"
    }
    # The PHP container has no PyMySQL, so the sandbox parts of the website test are skipped there.
    run_website_test() {
      compose exec -T php env COREUI_SELFTEST_DB=1 COREUI_SELFTEST_DB_NAME="$DB_NAME" \
        COREUI_SELFTEST_DB_USER="$DB_USER" COREUI_SELFTEST_DB_PASS_STDIN=1 \
        php -d display_errors=stderr "$WEBSITE_TEST" "$@"
    }
    ;;
  native)
    root_sql() {
      mariadb --protocol=socket -N -B --user=root ${1:+"$1"}
    }
    run_test() {
      runuser -u www-data -- env COREUI_SELFTEST_DB=1 COREUI_SELFTEST_DB_NAME="$DB_NAME" \
        COREUI_SELFTEST_DB_USER="$DB_USER" COREUI_SELFTEST_DB_PASS_STDIN=1 \
        php -d display_errors=stderr "$PROJECT_ROOT/$CRASH_TEST"
    }
    run_worker_test() {
      runuser -u www-data -- env COREUI_SELFTEST_DB=1 COREUI_SELFTEST_DB_NAME="$DB_NAME" \
        COREUI_SELFTEST_DB_USER="$DB_USER" COREUI_SELFTEST_DB_PASS_STDIN=1 \
        "$PROJECT_ROOT/var/venv/bin/python" "$PROJECT_ROOT/$WORKER_TEST"
    }
    # With the browser worker, its Python runtime (with PyMySQL) runs the real sandbox worker for the website test.
    run_website_test() {
      local python=''
      [[ "$WORKER" == 'worker' ]] && python="$PROJECT_ROOT/var/venv/bin/python"
      runuser -u www-data -- env COREUI_SELFTEST_DB=1 COREUI_SELFTEST_DB_NAME="$DB_NAME" \
        COREUI_SELFTEST_DB_USER="$DB_USER" COREUI_SELFTEST_DB_PASS_STDIN=1 COREUI_SELFTEST_WORKER_PYTHON="$python" \
        php -d display_errors=stderr "$PROJECT_ROOT/$WEBSITE_TEST" "$@"
    }
    ;;
  *)
    say 'Usage: bash scripts/task-journal-crash-preflight.sh compose|native [worker]'
    exit 2
    ;;
esac
if [[ -n "$WORKER" && "$WORKER" != 'worker' ]]; then
  say 'Usage: bash scripts/task-journal-crash-preflight.sh compose|native [worker]'
  exit 2
fi

random_hex() {
  od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'
}

SUFFIX="$(random_hex 6)"
DB_NAME="coreai_crash_${SUFFIX}_selftest"
DB_USER="coreai_crash_${SUFFIX}"
DB_PASS="$(random_hex 24)"
[[ "$DB_NAME" =~ ^coreai_crash_[0-9a-f]{12}_selftest$ && "$DB_USER" =~ ^coreai_crash_[0-9a-f]{12}$ \
  && "$DB_PASS" =~ ^[0-9a-f]{48}$ ]] || { say 'Could not create random test names.'; exit 1; }

if ! printf 'SELECT 1;\n' | root_sql >/dev/null 2>&1; then
  if [[ "$MODE" == 'native' ]]; then
    say 'MariaDB root access over the local socket is required (run the preflight as root).'
  else
    say 'The MariaDB container is not reachable as root.'
  fi
  exit 1
fi

# Best effort: leftovers of an earlier run that was killed before it could clean up, only these exact test names.
sweep() {
  local name
  while IFS= read -r name; do
    [[ "$name" =~ ^coreai_crash_[0-9a-f]{12}_selftest$ ]] || continue
    printf 'DROP DATABASE IF EXISTS `%s`;\n' "$name" | root_sql >/dev/null
  done < <(printf "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE 'coreai\\\\_crash\\\\_%%\\\\_selftest';\n" | root_sql)
  while IFS= read -r name; do
    [[ "$name" =~ ^coreai_crash_[0-9a-f]{12}$ ]] || continue
    printf "DROP USER IF EXISTS '%s'@'127.0.0.1', '%s'@'localhost';\n" "$name" "$name" | root_sql >/dev/null
  done < <(printf "SELECT DISTINCT User FROM mysql.user WHERE User LIKE 'coreai\\\\_crash\\\\_%%';\n" | root_sql)
}

CLEANED=0
cleanup() {
  (( CLEANED == 0 )) || return 0
  CLEANED=1
  printf "DROP DATABASE IF EXISTS \`%s\`;\nDROP USER IF EXISTS '%s'@'127.0.0.1', '%s'@'localhost';\n" \
    "$DB_NAME" "$DB_USER" "$DB_USER" | root_sql >/dev/null 2>&1 || true
}
trap cleanup EXIT
trap 'cleanup; exit 130' INT TERM

sweep 2>/dev/null || true

if ! printf "CREATE DATABASE \`%s\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\nCREATE USER '%s'@'127.0.0.1' IDENTIFIED BY '%s';\nCREATE USER '%s'@'localhost' IDENTIFIED BY '%s';\nGRANT ALL PRIVILEGES ON \`%s\`.* TO '%s'@'127.0.0.1';\nGRANT ALL PRIVILEGES ON \`%s\`.* TO '%s'@'localhost';\n" \
    "$DB_NAME" "$DB_USER" "$DB_PASS" "$DB_USER" "$DB_PASS" "$DB_NAME" "$DB_USER" "$DB_NAME" "$DB_USER" \
    | root_sql >/dev/null 2>&1; then
  say 'The throwaway test database could not be created.'
  exit 1
fi

shopt -s nullglob
migrations=("$PROJECT_ROOT"/database/migrations/*.sql)
(( ${#migrations[@]} > 0 )) || { say 'No SQL migrations were found.'; exit 1; }
migration_output=''
if ! migration_output="$(for migration in "${migrations[@]}"; do cat -- "$migration"; printf '\n'; done | root_sql "$DB_NAME" 2>&1)"; then
  say 'The migrations of this release could not be applied to a fresh database:'
  printf '%s\n' "$migration_output" | tail -n 8 >&2
  exit 1
fi

test_output=''
test_status=0
test_output="$(printf '%s\n' "$DB_PASS" | run_test 2>&1)" || test_status=$?
if (( test_status != 0 )); then
  say "The crash test failed (exit $test_status):"
  printf '%s\n' "$test_output" | tail -n 12 >&2
  exit 1
fi
if [[ "$test_output" != *'isolated database)'* ]]; then
  say 'The crash test did not run against the isolated database.'
  exit 1
fi

website_output=''
website_status=0
website_output="$(printf '%s\n' "$DB_PASS" | run_website_test 2>&1)" || website_status=$?
if (( website_status != 0 )); then
  say "The website acceptance test failed (exit $website_status):"
  printf '%s\n' "$website_output" | tail -n 12 >&2
  exit 1
fi
if [[ "$website_output" != *'CoreAI website acceptance (lasting work environment): '*' OK (MariaDB '*', isolated database'* ]]; then
  say 'The website acceptance test did not run against the isolated database.'
  exit 1
fi
website_throwaway_output=''
website_status=0
website_throwaway_output="$(printf '%s\n' "$DB_PASS" | run_website_test --throwaway 2>&1)" || website_status=$?
if (( website_status != 0 )); then
  say "The website acceptance test with throwaway sandboxes failed (exit $website_status):"
  printf '%s\n' "$website_throwaway_output" | tail -n 12 >&2
  exit 1
fi
if [[ "$website_throwaway_output" != *'CoreAI website acceptance (throwaway sandboxes): '*' OK (MariaDB '*', isolated database'* ]]; then
  say 'The website acceptance test with throwaway sandboxes did not run against the isolated database.'
  exit 1
fi
website_sandbox=0
if [[ "$website_output" == *'lost worker during the sandbox check'*'; lasting work environment (a tool one command set up'*'; host restart during a long check'*', isolated database)'* \
      && "$website_throwaway_output" == *'lost worker during the sandbox check'*'; host restart during a long check'*', isolated database)'* ]]; then
  website_sandbox=1
fi

if [[ "$WORKER" == 'worker' ]]; then
  worker_output=''
  worker_status=0
  worker_output="$(printf '%s\n' "$DB_PASS" | run_worker_test 2>&1)" || worker_status=$?
  if (( worker_status != 0 )); then
    say "The browser worker SQL test failed (exit $worker_status):"
    printf '%s\n' "$worker_output" | tail -n 12 >&2
    exit 1
  fi
  if [[ "$worker_output" != *'CoreAI worker SQL: '*'(isolated database)'* ]]; then
    say 'The browser worker SQL test did not run against the isolated database.'
    exit 1
  fi
fi

cleanup
left="$(printf "SELECT (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='%s') + (SELECT COUNT(*) FROM mysql.user WHERE User='%s');\n" \
  "$DB_NAME" "$DB_USER" | root_sql 2>/dev/null | tr -d '[:space:]')"
if [[ "$left" != '0' ]]; then
  say "The throwaway test database or its user could not be removed: $DB_NAME"
  exit 1
fi
if [[ "$WORKER" == 'worker' ]]; then
  printf 'Browser worker SQL verified in the throwaway database.\n'
fi
if (( website_sandbox == 1 )); then
  printf 'Website acceptance verified in the throwaway database with the sandbox worker, in the lasting work environment and in throwaway sandboxes.\n'
else
  printf 'Website acceptance verified in the throwaway database without the sandbox worker.\n'
fi
exit 0
