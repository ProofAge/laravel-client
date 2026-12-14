<?php

/**
 * Compares this package with the newest PHP SDK and the newest ProofAge SDK standard. Run it after
 * `composer update`:
 *
 *   composer run check-drift
 *
 * Exits 1, naming the cause, when either holds:
 *   - Packagist serves a proofage/php-sdk newer than composer.json allows (`composer show --latest`
 *     reports `latest-status` `update-possible` for a release outside the allowed range);
 *   - the newest standard is not ProofAge::STANDARD_VERSION. The newest is the highest `v<N>` tag of
 *     https://github.com/ProofAge/sdk-standard (never `main`, which may hold drafts), or, with
 *     PROOFAGE_STANDARD_SRC=<directory>, the `standard` of that directory's manifest.json.
 *
 * Exits 2 when a source cannot be read.
 */
$root = dirname(__DIR__);

/** @return array{string, int} output and exit code */
function run(string $command): array
{
    exec($command.' 2>&1', $lines, $code);

    return [implode("\n", $lines), $code];
}

$failures = [];

// 1. The SDK.
[$output, $code] = run('composer show proofage/php-sdk --latest --format=json');
$show = json_decode($output, true);

if ($code !== 0 || ! is_array($show)) {
    fwrite(STDERR, "Could not read the latest proofage/php-sdk from Composer:\n{$output}\n");
    exit(2);
}

$status = $show['latest-status'] ?? null;

if ($status === 'update-possible') {
    $failures[] = "Packagist serves proofage/php-sdk {$show['latest']}, newer than composer.json allows (installed {$show['versions'][0]}): raise the constraint and run the suite.";
}

// 2. The standard.
$declared = null;

if (preg_match("/STANDARD_VERSION = '(\d+)'/", (string) file_get_contents($root.'/src/Facades/ProofAge.php'), $m) === 1) {
    $declared = $m[1];
}

if ($declared === null) {
    fwrite(STDERR, "Could not read ProofAge::STANDARD_VERSION.\n");
    exit(2);
}

$source = getenv('PROOFAGE_STANDARD_SRC');

if (is_string($source) && $source !== '') {
    $manifest = json_decode((string) @file_get_contents(rtrim($source, '/').'/manifest.json'), true);

    if (! is_array($manifest) || ! isset($manifest['standard'])) {
        fwrite(STDERR, "Could not read {$source}/manifest.json.\n");
        exit(2);
    }

    $latest = (string) $manifest['standard'];
} else {
    [$output, $code] = run('git ls-remote --tags https://github.com/ProofAge/sdk-standard.git');

    if ($code !== 0) {
        fwrite(STDERR, "Could not list the tags of ProofAge/sdk-standard:\n{$output}\n");
        exit(2);
    }

    $versions = [];

    foreach (explode("\n", $output) as $line) {
        if (preg_match('#refs/tags/v(\d+)$#', $line, $m) === 1) {
            $versions[] = (int) $m[1];
        }
    }

    // No released standard yet: nothing to compare.
    $latest = $versions === [] ? null : (string) max($versions);
}

if ($latest === null) {
    echo "No released standard tag yet: nothing to compare.\n";
} elseif ($latest !== $declared) {
    $failures[] = "The newest ProofAge SDK standard is v{$latest}; this package declares v{$declared}.";
}

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures)."\n");
    exit(1);
}

echo "No drift: no proofage/php-sdk newer than composer.json allows, and standard v{$declared} is the newest.\n";
