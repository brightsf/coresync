<?php

if ($argc !== 4 && $argc !== 6) {
    fwrite(STDERR, "usage: report.php <junit.xml> <expected-classes> <skip-count> [<host-version> <host-skip-list.txt>]\n");
    exit(2);
}

$junit = $argv[1];
$expectedClasses = filter_var($argv[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$skipCount = filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

if ($expectedClasses === false || $skipCount === false || !is_file($junit)) {
    fwrite(STDERR, "php74-suite: invalid report inputs\n");
    exit(2);
}

$document = new DOMDocument();
if (!$document->load($junit)) {
    fwrite(STDERR, "php74-suite: cannot parse JUnit report {$junit}\n");
    exit(2);
}

// host-skip-list.txt: "<test file>\t<required Okay version>\t<reason>". A listed test may skip itself
// only on a host of another Okay version (for example the 4.2.1 container test on a 4.5.2 host).
$hostVersion = $argv[4] ?? '';
$hostSkipFiles = [];
if (isset($argv[5]) && is_readable($argv[5])) {
    foreach (file($argv[5], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $fields = explode("\t", $line);
        if ($line[0] !== '#' && count($fields) >= 3 && trim($fields[2]) !== '') {
            $hostSkipFiles[trim($fields[0])] = trim($fields[1]);
        }
    }
}

$xpath = new DOMXPath($document);
$classes = [];
$tests = 0;
$unexpectedSkippedTests = 0;
$hostSkips = 0;

foreach ($xpath->query('//testcase') as $testcase) {
    $class = $testcase->attributes->getNamedItem('class');
    if ($class !== null && $class->nodeValue !== '') {
        $classes[$class->nodeValue] = true;
    }
    $tests++;
    $skipped = $xpath->query('./skipped', $testcase);
    if ($skipped->length > 0) {
        $file = (string) $testcase->getAttribute('file');
        $required = null;
        foreach ($hostSkipFiles as $path => $version) {
            if ($file !== '' && substr($file, -strlen(basename($path))) === basename($path)) {
                $required = $version;
            }
        }
        if ($required !== null && $hostVersion !== '' && $hostVersion !== $required) {
            $hostSkips++;
        } else {
            $unexpectedSkippedTests++;
        }
    }
}

$executedClasses = count($classes);
if ($executedClasses !== $expectedClasses) {
    fwrite(
        STDERR,
        "php74-suite: executed {$executedClasses} classes, expected {$expectedClasses}; JUnit coverage is incomplete\n"
    );
    exit(1);
}

if ($unexpectedSkippedTests !== 0) {
    fwrite(STDERR, "php74-suite: PHPUnit skipped {$unexpectedSkippedTests} test methods outside skip-list.txt\n");
    exit(1);
}

printf(
    "CORESYNC-SUITE runtime=%s classes_executed=%d classes_skipped=%d tests=%d unexpected_skips=0 host_skips=%d\n",
    PHP_VERSION,
    $executedClasses,
    $skipCount,
    $tests,
    $hostSkips
);
