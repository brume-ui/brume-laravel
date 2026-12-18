#!/usr/bin/env bash
set -uo pipefail
mkdir -p .ci-test-results

run_suite() {
    local name=$1
    shift
    local report=".ci-test-results/$name.xml" log=".ci-test-results/$name.log"
    vendor/bin/pest --colors=never --log-junit "$report" "$@" 2>&1 | tee "$log"
    local result=${PIPESTATUS[0]}
    if ((result != 0)); then
        echo "::error::Pest $name exited with code $result"
        grep -Eo 'Allowed memory size of [0-9]+ bytes exhausted|SQLSTATE\[[A-Z0-9]+\]|Maximum execution time of [0-9]+ seconds exceeded' "$log" | sort -u | sed 's/^/::error::/' || true
        php scripts/ci-test-diagnostics.php "$report" || true
    fi
    return "$result"
}

if [[ ${BRUME_TEST_DB:-} != mysql ]]; then
    run_suite junit
    exit $?
fi

# Use fresh PHP processes and independent reports for the full MySQL suite.
# Each batch owns the same database in turn. Never run these in parallel.
files=()
while IFS= read -r file; do files+=("$file"); done < <(find tests -type f -name '*Test.php' | LC_ALL=C sort)
((${#files[@]} > 0)) || exit 1
status=0
for ((i=0; i<${#files[@]}; i+=32)); do
    run_suite "mysql-$i" "${files[@]:i:32}" || status=1
done
exit "$status"
