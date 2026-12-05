<?php
/**
 * Compares a PHPUnit JUnit report against the tracked allow-list of known failures.
 *
 * Usage: php check-known-failures.php <junit.xml> <known-failures.txt>
 *
 * Exit codes: 0 = only allow-listed tests fail; 1 = a NEW failure (or the report is unreadable);
 *             2 = an allow-listed test now passes (remove it from the list: the list must only shrink).
 */
$junit = $argv[1] ?? '';
$list = $argv[2] ?? '';
if (! is_file($junit) || ! is_file($list)) {
    fwrite(STDERR, "usage: check-known-failures.php <junit.xml> <known-failures.txt>\n");
    exit(1);
}

$known = [];
foreach (file($list, FILE_IGNORE_NEW_LINES) as $line) {
    $line = trim($line);
    if ($line !== '' && $line[0] !== '#') {
        $known[$line] = true;
    }
}

$xml = simplexml_load_file($junit);
if ($xml === false) {
    fwrite(STDERR, "cannot parse $junit\n");
    exit(1);
}

$failed = [];
$seen = [];
foreach ($xml->xpath('//testcase') as $case) {
    $id = (string) $case['class'].'::'.(string) $case['name'];
    $seen[$id] = true;
    if (isset($case->failure) || isset($case->error)) {
        $failed[$id] = true;
    }
}

$new = array_diff_key($failed, $known);
$fixed = [];
foreach ($known as $id => $_) {
    if (isset($seen[$id]) && ! isset($failed[$id])) {
        $fixed[] = $id;
    }
}

printf("tests: %d, failing: %d, allow-listed: %d\n", count($seen), count($failed), count($known));
if ($new) {
    fwrite(STDERR, "NEW failures (not in allow-list):\n  ".implode("\n  ", array_keys($new))."\n");
    exit(1);
}
if ($fixed) {
    fwrite(STDERR, "Allow-listed tests now PASS; remove them from $list:\n  ".implode("\n  ", $fixed)."\n");
    exit(2);
}
echo "OK: only known failures remain.\n";
exit(0);
