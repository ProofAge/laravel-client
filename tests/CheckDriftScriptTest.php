<?php

namespace ProofAge\Laravel\Tests;

use PHPUnit\Framework\TestCase;

/*
 * scripts/check-drift.php run as a process, with Composer's answer and the standard's tags supplied
 * through the environment so that no network is needed.
 */
class CheckDriftScriptTest extends TestCase
{
    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            exec('rm -rf '.escapeshellarg($path));
        }
    }

    public function test_no_drift_when_the_sdk_is_current_and_the_standard_matches(): void
    {
        [$code, , $stderr] = $this->drift($this->composer(['version' => 'v0.19.0', 'latest' => 'v0.19.0', 'latest-status' => 'up-to-date']), $this->repo(['v1']));

        $this->assertSame(0, $code, $stderr);
    }

    public function test_a_path_installed_sdk_ahead_of_packagist_is_not_drift(): void
    {
        [$code, , $stderr] = $this->drift($this->composer(['version' => '0.18.99', 'latest' => 'v0.18.0', 'latest-status' => 'update-possible']), $this->repo(['v1']));

        $this->assertSame(0, $code, $stderr);
    }

    public function test_a_newer_sdk_outside_the_constraint_is_drift(): void
    {
        [$code, , $stderr] = $this->drift($this->composer(['version' => 'v0.18.0', 'latest' => 'v0.19.0', 'latest-status' => 'update-possible']), $this->repo(['v1']));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('proofage/php-sdk v0.19.0', $stderr);
    }

    public function test_a_row_without_latest_status_is_unreadable_not_ok(): void
    {
        [$code, , $stderr] = $this->drift($this->composer(['version' => 'v0.18.0', 'latest' => 'v0.18.0']), $this->repo(['v1']));

        $this->assertSame(2, $code);
        $this->assertStringContainsString('latest-status', $stderr);
    }

    public function test_a_missing_sdk_row_is_unreadable(): void
    {
        $file = $this->file(json_encode(['installed' => [['name' => 'other/package']]]));

        [$code] = $this->drift($file, $this->repo(['v1']));

        $this->assertSame(2, $code);
    }

    public function test_a_newer_standard_tag_is_drift_and_compares_as_a_number(): void
    {
        $sdk = $this->composer(['version' => 'v0.19.0', 'latest' => 'v0.19.0', 'latest-status' => 'up-to-date']);

        [$code, , $stderr] = $this->drift($sdk, $this->repo(['v1', 'v2', 'v10']));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('standard is v10', $stderr);
    }

    public function test_no_standard_tag_yet_is_not_drift(): void
    {
        [$code, $stdout] = $this->drift($this->composer(['version' => 'v0.19.0', 'latest' => 'v0.19.0', 'latest-status' => 'up-to-date']), $this->repo([]));

        $this->assertSame(0, $code);
        $this->assertStringContainsString('No released standard tag yet', $stdout);
    }

    public function test_an_unreachable_standard_repository_is_unreadable(): void
    {
        [$code] = $this->drift($this->composer(['version' => 'v0.19.0', 'latest' => 'v0.19.0', 'latest-status' => 'up-to-date']), '/nonexistent/repo');

        $this->assertSame(2, $code);
    }

    /** @return array{int, string, string} */
    private function drift(string $composerJson, string $repository): array
    {
        $env = ['PROOFAGE_COMPOSER_SHOW_JSON' => $composerJson, 'PROOFAGE_STANDARD_REPO' => $repository, 'PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')];
        $process = proc_open([PHP_BINARY, __DIR__.'/../scripts/check-drift.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__.'/..', $env);
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @param array<string, string> $row */
    private function composer(array $row): string
    {
        return $this->file(json_encode(['installed' => [['name' => 'proofage/php-sdk'] + $row]]));
    }

    private function file(string $contents): string
    {
        $path = sys_get_temp_dir().'/proofage-drift-'.bin2hex(random_bytes(5)).'.json';
        file_put_contents($path, $contents);
        $this->cleanup[] = $path;

        return $path;
    }

    /** @param list<string> $tags */
    private function repo(array $tags): string
    {
        $repo = sys_get_temp_dir().'/proofage-drift-repo-'.bin2hex(random_bytes(5));
        mkdir($repo);
        $this->cleanup[] = $repo;
        $git = 'git -C '.escapeshellarg($repo).' -c user.email=t@t -c user.name=t';
        exec("git init -q {$repo} && {$git} commit -q --allow-empty -m x");

        foreach ($tags as $tag) {
            exec("{$git} tag {$tag}");
        }

        return $repo;
    }
}
