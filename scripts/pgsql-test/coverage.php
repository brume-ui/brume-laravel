<?php

// Cross-check the actual data sets, including parameterized tests, across drivers.
function outcomes(string $path): array
{
    // Pest prints some HTML data sets with literal control bytes forbidden in XML 1.0.
    $xml = preg_replace_callback('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',
        fn ($m) => sprintf('[byte-%02x]', ord($m[0])), file_get_contents($path));
    $report = simplexml_load_string($xml, options: LIBXML_NONET);
    if (! $report) {
        throw new RuntimeException("Cannot read $path");
    }
    $tests = $seen = [];
    foreach ($report->xpath('//testcase') as $case) {
        $id = (string) $case['class'].'::'.(string) $case['name'];
        // Several parameterized cases share the same display name.
        $seen[$id] = ($seen[$id] ?? 0) + 1;
        $id .= '#'.$seen[$id];
        if (isset($case->failure) || isset($case->error)) {
            throw new RuntimeException("Failed test $id");
        }
        $tests[$id] = isset($case->skipped) ? 'skipped' : 'passed';
    }
    if (! $tests || count($tests) !== (int) $report->testsuite['tests']) {
        throw new RuntimeException("Incomplete report $path");
    }

    return $tests;
}

$sqlite = outcomes($argv[1]);
$pgsql = outcomes($argv[2]);
if (array_diff_key($sqlite, $pgsql) || array_diff_key($pgsql, $sqlite)) {
    throw new RuntimeException('The drivers ran different test sets.');
}
$covered = 0;
foreach ($pgsql as $id => $result) {
    if ($result === 'skipped') {
        if ($sqlite[$id] !== 'passed') {
            throw new RuntimeException("Skipped on both drivers: $id");
        }
        echo "SQLite only: $id\n";
        $covered++;
    }
}
printf("%d matching cases, %d PostgreSQL skips covered by SQLite.\n", count($pgsql), $covered);
