<?php

namespace ProofAge\Laravel\Tests;

use Illuminate\Support\Facades\Http;
use ProofAge\Laravel\Facades\ProofAge;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Enums\VerificationReason;
use ProofAge\Sdk\Enums\VerificationStatus;

/*
 * ProofAge SDK standard v1 (https://github.com/ProofAge/sdk-standard/tree/v1). This package is a
 * wrapper: it carries no fixtures and no generated types. It re-exports the PHP SDK's, declares the
 * standard, and requires an SDK that declares the same one. Nothing here reads the SDK's
 * tests/sdk-standard/, which a Packagist dist does not ship.
 */
class StandardTest extends TestCase
{
    public function test_the_installed_sdk_declares_the_standard_this_package_declares(): void
    {
        $this->assertTrue(
            defined(Client::class.'::STANDARD_VERSION'),
            'composer.json allows a proofage/php-sdk that declares no standard: raise the constraint',
        );
        $this->assertSame(Client::STANDARD_VERSION, ProofAge::STANDARD_VERSION);
    }

    public function test_readme_agents_md_and_claude_md_declare_that_version(): void
    {
        foreach (['README.md', 'AGENTS.md', 'CLAUDE.md'] as $file) {
            $text = (string) file_get_contents(__DIR__.'/../'.$file);

            $this->assertSame(1, preg_match('/Implements ProofAge SDK standard v(\d+)\b/', $text, $match), "{$file} must say \"Implements ProofAge SDK standard v…\".");
            $this->assertSame(ProofAge::STANDARD_VERSION, $match[1], "{$file} declares a different version.");
            $this->assertStringContainsString('https://github.com/ProofAge/sdk-standard/tree/v'.ProofAge::STANDARD_VERSION, $text, "{$file} must link the standard at its tag.");
        }
    }

    public function test_agents_md_carries_the_sdks_shared_paragraphs_verbatim(): void
    {
        $agents = (string) file_get_contents(__DIR__.'/../AGENTS.md');
        $sdkAgents = (string) file_get_contents(dirname((new \ReflectionClass(Client::class))->getFileName(), 2).'/AGENTS.md');

        foreach (['webhooks', 'errors'] as $name) {
            $this->assertSame(1, preg_match('/<!-- sdk-standard:'.$name.' -->(.*?)<!-- \/sdk-standard:'.$name.' -->/s', $agents, $match), "AGENTS.md has no sdk-standard:{$name} block.");

            $text = trim($match[1]);

            $this->assertNotSame('', $text);
            $this->assertStringContainsString($text, $sdkAgents, "The {$name} paragraphs in AGENTS.md differ from the SDK's: copy them again.");
        }
    }

    public function test_the_sdks_reason_and_status_types_are_the_ones_this_package_uses(): void
    {
        $this->assertTrue(enum_exists(VerificationReason::class));
        $this->assertTrue(enum_exists(VerificationStatus::class));

        foreach (['VerificationReason', 'VerificationStatus'] as $enum) {
            $this->assertFalse(enum_exists("ProofAge\\Laravel\\Enums\\{$enum}"), "ProofAge\\Laravel\\Enums\\{$enum} must not exist: the SDK's is the type.");
        }

        $this->assertTrue(VerificationStatus::APPROVED->isFinal());
        $this->assertSame('aml', VerificationReason::tryFrom('aml.blocklist.face_match')?->scope());
        $this->assertNull(VerificationReason::tryFrom('a.code.from.the.future'));
    }

    public function test_the_facade_resource_has_the_sdks_iterator(): void
    {
        Http::fake(fn ($request) => Http::response(
            str_contains($request->url(), 'cursor=c2')
                ? ['data' => [['id' => 'ver_2']], 'next_cursor' => null]
                : ['data' => [['id' => 'ver_1']], 'next_cursor' => 'c2']
        ));

        $ids = array_column(iterator_to_array(ProofAge::verifications()->iterate(['limit' => 1])), 'id');

        $this->assertSame(['ver_1', 'ver_2'], $ids);
    }
}
