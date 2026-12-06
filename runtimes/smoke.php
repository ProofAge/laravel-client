<?php

declare(strict_types=1);

/*
 * Runs inside a fresh laravel/laravel skeleton that has proofage/laravel-client installed the
 * way a customer installs it (the packed dist, or whatever Packagist resolves), and sends signed
 * requests through the package's own facade to runtimes/stand-in.mjs, which re-checks every
 * signature with its own code (Node's crypto): a package that signs without X-Timestamp is refused
 * with 401 exactly as the API refuses it for a workspace that requires the timestamp.
 *
 *   php smoke.php <base-url>
 *
 * Prints one JSON report line; check-report.mjs turns it into the verdict.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use ProofAge\Laravel\Exceptions\AuthenticationException;
use ProofAge\Laravel\Facades\ProofAge;
use ProofAge\Laravel\ProofAgeClientFactory;

const VERIFICATION_ID = '550e8400-e29b-41d4-a716-446655440000';

$base = $argv[1] ?? throw new InvalidArgumentException('usage: php smoke.php <base-url>');

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$installed = json_decode((string) file_get_contents(__DIR__.'/vendor/composer/installed.json'), true)['packages'] ?? [];
$version = '?';

foreach ($installed as $package) {
    if ($package['name'] === 'proofage/laravel-client') {
        $version = $package['version'];
    }
}

$report = [
    'ok' => true,
    'package' => $version,
    'runtime' => sprintf('Laravel %s on PHP %s', Application::VERSION, PHP_VERSION),
    'checks' => [],
];

function step(array &$report, string $name, callable $fn): void
{
    try {
        $detail = $fn();
        $report['checks'][] = ['name' => $name, 'ok' => true] + ($detail === null ? [] : ['detail' => $detail]);
    } catch (Throwable $e) {
        $report['ok'] = false;
        $report['checks'][] = ['name' => $name, 'ok' => false, 'error' => get_class($e).': '.$e->getMessage()];
    }
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

step($report, 'the provider is discovered and the config comes from .env', function () use ($base) {
    check(config('proofage.base_url') === $base, 'base_url is '.var_export(config('proofage.base_url'), true));
    check(config('proofage.api_key') === 'pk_test_runtime_smoke', 'api_key is not from .env');
});

step($report, 'workspace (signed GET with X-Timestamp)', function () {
    check((ProofAge::workspace()->get()['mode'] ?? null) === 'test', 'unexpected workspace');
});

step($report, 'create (signed JSON body)', function () {
    $created = ProofAge::verifications()->create(['external_id' => 'runtime-smoke', 'external_metadata' => ['name' => 'Jürgen 🙂']]);
    check(str_starts_with((string) ($created['url'] ?? ''), 'https://'), 'no url in the response');

    return $created['id'];
});

step($report, 'get', function () {
    check((ProofAge::verifications(VERIFICATION_ID)->get()['status'] ?? null) === 'created', 'unexpected status');
});

$bytes = "fake-jpeg-bytes \xC3\xBF\0 end";
$file = tempnam(sys_get_temp_dir(), 'pa-smoke');
file_put_contents($file, $bytes);

step($report, 'uploadMedia (signed multipart, file hash in the signature)', function () use ($file) {
    ProofAge::verifications(VERIFICATION_ID)->uploadMedia(['type' => 'document', 'side' => 'front', 'document' => 'passport', 'file' => $file]);
});

step($report, 'downloadMedia (stream)', function () use ($bytes) {
    check((string) ProofAge::verifications(VERIFICATION_ID)->downloadMedia('media-1') === $bytes, 'streamed bytes differ');
});

@unlink($file);

step($report, 'a wrong secret is refused (AuthenticationException)', function () {
    config(['proofage.secret_key' => 'sk_test_runtime_smoke-wrong']);
    $wrong = (new ProofAgeClientFactory)->make();

    try {
        $wrong->workspace()->get();
    } catch (AuthenticationException) {
        return;
    }

    throw new RuntimeException('the stand-in accepted a wrong signature');
});

echo json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
exit($report['ok'] ? 0 : 1);
