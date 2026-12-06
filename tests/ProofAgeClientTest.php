<?php

namespace ProofAge\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use ProofAge\Laravel\Exceptions\AuthenticationException;
use ProofAge\Laravel\Exceptions\ProofAgeException;
use ProofAge\Laravel\Exceptions\ValidationException;
use ProofAge\Laravel\ProofAgeClient;

class ProofAgeClientTest extends TestCase
{
    protected ProofAgeClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new ProofAgeClient([
            'api_key' => 'test-api-key',
            'secret_key' => 'test-secret-key',
            'base_url' => 'https://api.test.com',
            'version' => 'v1',
        ]);
    }

    private function makeFakedClient(array $fakeResponses): ProofAgeClient
    {
        Http::fake($fakeResponses);

        return new ProofAgeClient([
            'api_key' => 'test-api-key',
            'secret_key' => 'test-secret-key',
            'base_url' => 'https://api.test.com',
            'version' => 'v1',
        ]);
    }

    public function test_it_throws_exception_when_api_key_is_missing(): void
    {
        $this->expectException(ProofAgeException::class);
        $this->expectExceptionMessage('API key is required');

        new ProofAgeClient([
            'secret_key' => 'test-secret-key',
            'base_url' => 'https://api.test.com',
        ]);
    }

    public function test_it_throws_exception_when_secret_key_is_missing(): void
    {
        $this->expectException(ProofAgeException::class);
        $this->expectExceptionMessage('Secret key is required');

        new ProofAgeClient([
            'api_key' => 'test-api-key',
            'base_url' => 'https://api.test.com',
        ]);
    }

    public function test_it_can_get_workspace_information(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/workspace' => Http::response(['name' => 'Test Workspace', 'id' => 'ws_123']),
        ]);

        $result = $client->workspace()->get();

        $this->assertEquals('Test Workspace', $result['name']);
        $this->assertEquals('ws_123', $result['id']);
    }

    public function test_it_can_create_verification(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications' => Http::response(['id' => 'ver_123', 'status' => 'pending']),
        ]);

        $result = $client->verifications()->create([
            'callback_url' => 'https://example.com/webhook',
        ]);

        $this->assertEquals('ver_123', $result['id']);
        $this->assertEquals('pending', $result['status']);
    }

    public function test_it_throws_authentication_exception_on_401(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => Http::response(['error' => ['message' => 'Invalid API key']], 401),
        ]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid API key');

        $client->workspace()->get();
    }

    public function test_it_throws_validation_exception_on_422(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => Http::response([
                'error' => ['message' => 'Validation failed'],
                'errors' => ['callback_url' => ['The callback url field is required.']],
            ], 422),
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Validation failed');

        $client->verifications()->create([]);
    }

    public function test_it_generates_correct_hmac_signature_for_json_data(): void
    {
        $method = 'POST';
        $endpoint = 'verifications';
        $data = ['callback_url' => 'https://example.com/webhook'];
        $rawBody = json_encode($data);

        $reflection = new \ReflectionClass($this->client);
        $methodReflection = $reflection->getMethod('generateHmacSignature');
        $methodReflection->setAccessible(true);

        $signature = $methodReflection->invoke($this->client, $method, $endpoint, $rawBody);

        $expectedCanonical = 'POST/v1/verifications'.$rawBody;
        $expectedSignature = hash_hmac('sha256', $expectedCanonical, 'test-secret-key');

        $this->assertIsString($signature);
        $this->assertEquals(64, strlen($signature));
        $this->assertEquals($expectedSignature, $signature);
    }

    public function test_it_can_accept_consent_for_verification(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/consent' => Http::response(['accepted' => true]),
        ]);

        $result = $client->verifications('ver_123')->acceptConsent([
            'consent_version_id' => 1,
            'text_sha256' => 'abc123',
        ]);

        $this->assertTrue($result['accepted']);
    }

    public function test_it_can_submit_verification(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/submit' => Http::response(['id' => 'ver_123', 'status' => 'processing']),
        ]);

        $result = $client->verifications('ver_123')->submit();

        $this->assertEquals('processing', $result['status']);
    }

    public function test_from_response_returns_correct_subclass_for_authentication(): void
    {
        $response = Http::fake([
            '*' => Http::response(['error' => ['message' => 'Unauthorized']], 401),
        ])->get('https://example.com');

        $exception = AuthenticationException::fromResponse($response);

        $this->assertInstanceOf(AuthenticationException::class, $exception);
    }

    public function test_from_response_returns_correct_subclass_for_validation(): void
    {
        $response = Http::fake([
            '*' => Http::response(['error' => ['message' => 'Validation failed'], 'errors' => ['field' => ['required']]], 422),
        ])->get('https://example.com');

        $exception = ValidationException::fromResponse($response);

        $this->assertInstanceOf(ValidationException::class, $exception);
    }

    public function test_it_sends_file_upload_as_multipart(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => Http::response(['id' => 'media_123'], 200),
        ]);

        $file = UploadedFile::fake()->image('selfie.jpg', 640, 480);

        $client->makeRequest('POST', 'verifications/ver_123/media', ['type' => 'selfie'], ['file' => $file]);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'verifications/ver_123/media')
                && $request->hasHeader('X-HMAC-Signature')
                && $request->hasHeader('X-API-Key');
        });
    }

    /**
     * @return array{secret: string, json: array, multipart: array, timestamped: array}
     */
    private function vectors(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/Support/hmac-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function invokeProtected(string $method, array $arguments): mixed
    {
        $reflection = new \ReflectionMethod($this->client, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($this->client, ...$arguments);
    }

    public function test_the_timestamped_json_golden_vectors_match(): void
    {
        $client = new ProofAgeClient(['api_key' => 'k', 'secret_key' => $this->vectors()['secret'], 'base_url' => 'https://api.test.com', 'version' => 'v1']);
        $method = new \ReflectionMethod($client, 'generateHmacSignature');
        $method->setAccessible(true);
        $checked = 0;

        foreach ($this->vectors()['timestamped'] as $vector) {
            // This line has no query normalization (it is one of the things php-sdk added later).
            if ($vector['form'] !== 'json' || isset($vector['query'])) {
                continue;
            }

            $endpoint = substr($vector['path'], strlen('/v1/'));

            $this->assertSame(
                $vector['expected'],
                $method->invoke($client, $vector['method'], $endpoint, $vector['body'], $vector['timestamp']),
                $vector['name']
            );
            $checked++;
        }

        $this->assertSame(5, $checked);
    }

    public function test_the_timestamped_multipart_golden_vectors_match(): void
    {
        $client = new ProofAgeClient(['api_key' => 'k', 'secret_key' => $this->vectors()['secret'], 'base_url' => 'https://api.test.com', 'version' => 'v1']);
        $method = new \ReflectionMethod($client, 'generateHmacSignatureForFiles');
        $method->setAccessible(true);
        $checked = 0;

        foreach ($this->vectors()['timestamped'] as $vector) {
            if ($vector['form'] !== 'multipart') {
                continue;
            }

            $files = [];

            foreach ($vector['files'] as $file) {
                $path = tempnam(sys_get_temp_dir(), 'pa');
                file_put_contents($path, base64_decode($file['content_base64']));
                $files[$file['field']] = $path;
            }

            $signature = $method->invoke($client, $vector['method'], substr($vector['path'], strlen('/v1/')), $vector['fields'], $files, $vector['timestamp']);
            array_map('unlink', $files);

            $this->assertSame($vector['expected'], $signature, $vector['name']);
            $checked++;
        }

        $this->assertSame(6, $checked);
    }

    public function test_a_request_carries_a_timestamp_and_a_signature_over_it(): void
    {
        $client = $this->makeFakedClient(['api.test.com/*' => Http::response(['id' => 'ver_1'], 200)]);
        $before = time();

        $client->makeRequest('POST', 'verifications', ['callback_url' => 'https://example.com/hook']);
        $client->makeRequest('GET', 'workspace');
        $client->makeRequest('POST', 'verifications/ver_1/submit');

        $after = time();
        $canonical = [
            'POST/v1/verifications'.json_encode(['callback_url' => 'https://example.com/hook']),
            'GET/v1/workspace',
            'POST/v1/verifications/ver_1/submit',
        ];
        $seen = 0;

        foreach (Http::recorded() as [$request]) {
            $timestamp = $request->header('X-Timestamp')[0] ?? '';

            $this->assertMatchesRegularExpression('/^\d{10}$/', $timestamp);
            $this->assertGreaterThanOrEqual($before, (int) $timestamp);
            $this->assertLessThanOrEqual($after, (int) $timestamp);
            $this->assertSame(
                [hash_hmac('sha256', $timestamp.'.'.$canonical[$seen], 'test-secret-key')],
                $request->header('X-HMAC-Signature')
            );
            $seen++;
        }

        $this->assertSame(3, $seen);
    }

    public function test_a_multipart_request_and_a_download_are_signed_with_a_timestamp(): void
    {
        $client = $this->makeFakedClient(['api.test.com/*' => Http::response('bytes', 200)]);
        $path = tempnam(sys_get_temp_dir(), 'pa');
        file_put_contents($path, 'file-bytes');

        $client->makeRequest('POST', 'verifications/ver_1/media', ['type' => 'selfie'], ['file' => $path]);
        $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1');
        unlink($path);

        $expected = [
            "POST/v1/verifications/ver_1/media\ntype=selfie\n".hash('sha256', 'file-bytes'),
            'GET/v1/verifications/ver_1/media/med_1',
        ];

        foreach (Http::recorded() as $index => [$request]) {
            $timestamp = $request->header('X-Timestamp')[0] ?? '';

            $this->assertMatchesRegularExpression('/^\d{10}$/', $timestamp);
            $this->assertSame([hash_hmac('sha256', $timestamp.'.'.$expected[$index], 'test-secret-key')], $request->header('X-HMAC-Signature'));
        }
    }

    public function test_a_retry_is_signed_with_its_own_timestamp(): void
    {
        $attempts = [];
        Http::fake(function ($request) use (&$attempts) {
            $attempts[] = [$request->header('X-Timestamp')[0] ?? '', $request->header('X-HMAC-Signature')[0] ?? ''];

            if (count($attempts) === 1) {
                throw new ConnectionException('connection reset');
            }

            return Http::response(['id' => 'ver_1'], 200);
        });
        $client = new ProofAgeClient(['api_key' => 'k', 'secret_key' => 'test-secret-key', 'base_url' => 'https://api.test.com', 'version' => 'v1', 'retry_delay' => 1100]);

        $client->makeRequest('POST', 'verifications/ver_1/submit');

        $this->assertCount(2, $attempts);
        $this->assertNotSame($attempts[0][0], $attempts[1][0], 'The retry reused the first attempt\'s timestamp, which the API refuses as a replay.');

        foreach ($attempts as [$timestamp, $signature]) {
            $this->assertSame(hash_hmac('sha256', $timestamp.'.POST/v1/verifications/ver_1/submit', 'test-secret-key'), $signature);
        }
    }

    public function test_a_replayed_request_is_signed_again_and_sent_once_more(): void
    {
        $attempts = [];
        Http::fake(function ($request) use (&$attempts) {
            $attempts[] = $request->header('X-Timestamp')[0] ?? '';

            return count($attempts) === 1
                ? Http::response(['error' => ['code' => 'REPLAYED_REQUEST', 'message' => 'replayed']], 401)
                : Http::response(['id' => 'ver_1'], 200);
        });
        $client = new ProofAgeClient(['api_key' => 'k', 'secret_key' => 'test-secret-key', 'base_url' => 'https://api.test.com', 'version' => 'v1']);

        $response = $client->makeRequest('POST', 'verifications/ver_1/submit');

        $this->assertSame(200, $response->status());
        $this->assertCount(2, $attempts);
        $this->assertNotSame($attempts[0], $attempts[1]);
    }

    public function test_a_replayed_request_is_not_resent_for_a_get(): void
    {
        Http::fake(['api.test.com/*' => Http::response(['error' => ['code' => 'REPLAYED_REQUEST', 'message' => 'x']], 401)]);
        $client = new ProofAgeClient(['api_key' => 'k', 'secret_key' => 's', 'base_url' => 'https://api.test.com', 'version' => 'v1']);

        $this->expectException(AuthenticationException::class);

        try {
            $client->makeRequest('GET', 'workspace');
        } finally {
            Http::assertSentCount(1);
        }
    }
}
