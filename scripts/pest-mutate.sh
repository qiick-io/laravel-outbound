#!/usr/bin/env bash
# Runs pest --mutate with the given arguments, or first `--baseline`, and refuses a score that is not real.
#
# Pest counts every failed process as a killed mutant, whatever the reason:
# - a mutant that ran no test or never started. tests/mutant-process.php logs each mutant run.
# - a mutant that ran out of time. Here it counts as not killed, so --min is checked again below.
# - a test that fails in every mutant process, also on unchanged code. `--baseline [pest arguments]`
#   runs the tests in such a process once and must pass. It runs them in reverse order, because a mutant
#   starts with the last failed tests, and a test that needs another one before it would fail too.
# - a mutant that left files in Testbench's Laravel app, for example a mutated publish path. Every process
#   shares that app, so the mutants after it can fail for that reason alone.
set -euo pipefail

pest="${PEST_BINARY:-scripts/pest-with-bounded-filter.php}"

if [[ "${1:-}" == --baseline ]]; then
  shift
  unchanged="$(find "$PWD/src" -type f -name '*.php' | LC_ALL=C sort | sed -n 1p)"
  echo '==> mutation baseline: the tests must pass in a mutant process without a mutation'
  if ! IS_MUTATION_BASELINE=1 PEST_MUTATION_TESTING="$unchanged" PEST_MUTATION_FILE="$unchanged" "$pest" --compact --order-by=reverse "$@"; then
    echo '::error::A test fails in every mutant process, so it kills every mutant. Fix the test, or exclude it from mutation.' >&2
    exit 1
  fi
  exit 0
fi

run_log="$(mktemp)"
output="$(mktemp)"
trap 'rm -f "$run_log" "$output"' EXIT

list_shared_app_files() {
  (cd vendor/orchestra/testbench-core/laravel && find config database/migrations | LC_ALL=C sort) 2>/dev/null || true
}

shared_app_files="$(list_shared_app_files)"
status=0
MUTANT_RUN_LOG="$run_log" "$pest" "$@" | tee "$output" || status=$?

count_mutants() {
  sed $'s/\x1b\\[[0-9;]*m//g' "$output" | awk -v results="$1" '
    /^[[:space:]]*Mutations:/ { for (field = 2; field <= NF; field++) if ($field ~ "^(" results "),?$") sum += $(field - 1) }
    END { print sum + 0 }'
}

mutants="$(count_mutants 'tested|untested|timeout')"
started="$(grep -c '^started$' "$run_log" || true)"
empty="$(grep -c '^empty$' "$run_log" || true)"

if (( empty > 0 || started < mutants )); then
  echo "::error::Of ${mutants} mutants, ${empty} ran no test and $(( mutants > started ? mutants - started : 0 )) never started: the score is not real." >&2
  exit 1
fi

if [[ "$(list_shared_app_files)" != "$shared_app_files" ]]; then
  echo "::error::A mutant left files in Testbench's Laravel app, which breaks the mutants after it. Let the test publish to a directory of its own:" >&2
  diff <(printf '%s\n' "$shared_app_files") <(list_shared_app_files) >&2 || true
  exit 1
fi

minimum=0
for argument in "$@"; do
  if [[ "$argument" == --min=* ]]; then
    minimum="${argument#--min=}"
  fi
done

timeouts="$(count_mutants timeout)"
killed="$(count_mutants tested)"
total="$(count_mutants 'tested|untested|timeout|uncovered')"

if (( timeouts > 0 )) && awk -v killed="$killed" -v total="$total" -v minimum="$minimum" 'BEGIN { exit !(100 * killed < minimum * total) }'; then
  echo "::error::Only ${killed} of ${total} mutants were killed by a test, below ${minimum}%. ${timeouts} ran out of time, which Pest counts as killed." >&2
  exit 1
fi

exit "$status"
