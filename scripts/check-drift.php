<?php

/**
 * Compares this package with the newest PHP SDK and the newest ProofAge SDK standard. Run it after
 * `composer update`:
 *
 *   composer run check-drift
 *
 * - The SDK: `composer show --latest --direct --format=json` is read for the proofage/php-sdk row. It
 *   drifts when Packagist's `latest` is newer than the installed version and `latest-status` is
 *   `update-possible` (a release outside what composer.json allows). A missing row or key is exit 2.
 *   PROOFAGE_COMPOSER_SHOW_JSON=<file> replaces the Composer call (tests).
 * - The standard: ProofAge::STANDARD_VERSION against the highest `v<N>` tag of
 *   https://github.com/ProofAge/sdk-standard (never `main`, which may hold drafts), listed with
 *   `git ls-remote --tags`; PROOFAGE_STANDARD_REPO replaces the URL. With PROOFAGE_STANDARD_SRC=<directory>
 *   the latest is that directory's manifest.json `standard`. No tag yet: nothing to compare.
 *
 * Exit codes: 0 no drift, 1 drift (named), 2 a source cannot be read.
 */
$root = dirname(__DIR__);

/** @return array{int, string, string} exit code, stdout, stderr */
function run(string $command, array $env = []): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env === [] ? null : $env + getenv());

    if (! is_resource($process)) {
        return [127, '', "Could not start: {$command}"];
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);

    return [proc_close($process), $stdout, trim($stderr)];
}

function unreadable(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(2);
}

$failures = [];

// 1. The SDK.
$override = getenv('PROOFAGE_COMPOSER_SHOW_JSON');

if (is_string($override) && $override !== '') {
    $json = (string) @file_get_contents($override);
} else {
    [$code, $json, $stderr] = run('composer show --latest --direct --format=json');

    if ($code !== 0) {
        unreadable("Could not read the latest proofage/php-sdk from Composer: {$stderr}");
    }
}

$list = json_decode($json, true);
$row = null;

foreach (is_array($list) ? ($list['installed'] ?? []) : [] as $candidate) {
    if (($candidate['name'] ?? null) === 'proofage/php-sdk') {
        $row = $candidate;
    }
}

if ($row === null) {
    unreadable('composer show lists no proofage/php-sdk row (run `composer update` first).');
}

foreach (['version', 'latest', 'latest-status'] as $key) {
    if (! isset($row[$key]) || ! is_string($row[$key]) || $row[$key] === '') {
        unreadable("The proofage/php-sdk row has no `{$key}`: Composer could not look it up.");
    }
}

if ($row['latest-status'] === 'update-possible' && version_compare(ltrim($row['latest'], 'v'), ltrim($row['version'], 'v'), '>')) {
    $failures[] = "Packagist serves proofage/php-sdk {$row['latest']}, newer than composer.json allows (installed {$row['version']}): raise the constraint and run the suite.";
}

// 2. The standard.
$declared = null;

if (preg_match("/STANDARD_VERSION = '(\d+)'/", (string) file_get_contents($root.'/src/Facades/ProofAge.php'), $m) === 1) {
    $declared = $m[1];
}

if ($declared === null) {
    unreadable('Could not read ProofAge::STANDARD_VERSION.');
}

$source = getenv('PROOFAGE_STANDARD_SRC');

if (is_string($source) && $source !== '') {
    $manifest = json_decode((string) @file_get_contents(rtrim($source, '/').'/manifest.json'), true);

    if (! is_array($manifest) || ! isset($manifest['standard'])) {
        unreadable("Could not read {$source}/manifest.json.");
    }

    $latest = (string) $manifest['standard'];
} else {
    $repository = getenv('PROOFAGE_STANDARD_REPO') ?: 'https://github.com/ProofAge/sdk-standard.git';
    [$code, $output, $stderr] = run('git ls-remote --tags '.escapeshellarg($repository), ['GIT_TERMINAL_PROMPT' => '0']);

    if ($code !== 0) {
        unreadable("Could not list the tags of {$repository}: {$stderr}");
    }

    $versions = [];

    foreach (explode("\n", $output) as $line) {
        if (preg_match('#\trefs/tags/v(\d+)(\^\{\})?$#', $line, $m) === 1) {
            $versions[] = (int) $m[1];
        }
    }

    // No released standard yet: nothing to compare.
    $latest = $versions === [] ? null : (string) max($versions);
}

if ($latest === null) {
    echo "No released standard tag yet: the standard is not compared.\n";
} elseif ($latest !== $declared) {
    $failures[] = "The newest ProofAge SDK standard is v{$latest}; this package declares v{$declared}.";
}

if ($failures !== []) {
    fwrite(STDERR, 'DRIFT: '.implode("\nDRIFT: ", $failures)."\n");
    exit(1);
}

echo "No drift.\n";
