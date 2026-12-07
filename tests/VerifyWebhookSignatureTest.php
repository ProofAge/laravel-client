<?php

namespace ProofAge\Laravel\Tests;

use Illuminate\Http\Request;
use ProofAge\Laravel\Exceptions\WebhookVerificationException;
use ProofAge\Laravel\Middleware\VerifyWebhookSignature;

class VerifyWebhookSignatureTest extends TestCase
{
    protected VerifyWebhookSignature $middleware;

    protected function setUp(): void
    {
        parent::setUp();
        $this->middleware = new VerifyWebhookSignature;
    }

    public function test_missing_signature_header_throws_exception(): void
    {
        $request = $this->makeRequest(body: '{"test": "data"}');
        $request->headers->set('X-Timestamp', (string) now()->timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $this->expectExceptionObject(
            new WebhookVerificationException('MISSING_SIGNATURE', 'X-HMAC-Signature header is required')
        );

        $this->middleware->handle($request, $this->passthrough());
    }

    public function test_missing_timestamp_header_throws_exception(): void
    {
        $request = $this->makeRequest(body: '{"test": "data"}');
        $request->headers->set('X-HMAC-Signature', 'some-signature');
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $this->expectExceptionObject(
            new WebhookVerificationException('MISSING_TIMESTAMP', 'X-Timestamp header is required')
        );

        $this->middleware->handle($request, $this->passthrough());
    }

    public function test_missing_auth_client_header_throws_exception(): void
    {
        $request = $this->makeRequest(body: '{"test": "data"}');
        $request->headers->set('X-HMAC-Signature', 'some-signature');
        $request->headers->set('X-Timestamp', (string) now()->timestamp);

        $this->expectExceptionObject(
            new WebhookVerificationException('MISSING_AUTH_CLIENT', 'X-Auth-Client header is required')
        );

        $this->middleware->handle($request, $this->passthrough());
    }

    public function test_missing_config_throws_configuration_error(): void
    {
        config(['proofage.secret_key' => null]);

        $request = $this->makeRequest(body: '{"test": "data"}');
        $request->headers->set('X-HMAC-Signature', 'some-signature');
        $request->headers->set('X-Timestamp', (string) now()->timestamp);
        $request->headers->set('X-Auth-Client', 'test-client');

        try {
            $this->middleware->handle($request, $this->passthrough());
            $this->fail('Expected WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            $this->assertSame('CONFIGURATION_ERROR', $e->errorCode);
            $this->assertSame(418, $e->statusCode);
        }
    }

    public function test_invalid_auth_client_throws_exception(): void
    {
        $request = $this->makeRequest(body: '{"test": "data"}');
        $request->headers->set('X-HMAC-Signature', 'some-signature');
        $request->headers->set('X-Timestamp', (string) now()->timestamp);
        $request->headers->set('X-Auth-Client', 'wrong-client');

        $this->expectExceptionObject(
            new WebhookVerificationException('INVALID_AUTH_CLIENT', 'X-Auth-Client header is invalid')
        );

        $this->middleware->handle($request, $this->passthrough());
    }

    public function test_timestamp_too_old_throws_exception(): void
    {
        $timestamp = now()->timestamp - 600;
        $request = $this->makeRequest(body: '{"test": "data"}');
        $request->headers->set('X-HMAC-Signature', 'some-signature');
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $this->expectExceptionObject(
            new WebhookVerificationException('TIMESTAMP_TOO_OLD', 'Timestamp is too old')
        );

        $this->middleware->handle($request, $this->passthrough());
    }

    public function test_invalid_signature_throws_exception(): void
    {
        $request = $this->makeRequest(body: '{"test": "data"}');
        $request->headers->set('X-HMAC-Signature', 'invalid-signature');
        $request->headers->set('X-Timestamp', (string) now()->timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $this->expectExceptionObject(
            new WebhookVerificationException('INVALID_SIGNATURE', 'HMAC signature is invalid')
        );

        $this->middleware->handle($request, $this->passthrough());
    }

    public function test_valid_signature_allows_request(): void
    {
        $secret = 'test-secret-key';
        $timestamp = now()->timestamp;
        $body = '{"test": "data"}';
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        $request = $this->makeRequest(body: $body);
        $request->headers->set('X-HMAC-Signature', $signature);
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $response = $this->middleware->handle($request, $this->passthrough());

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_valid_signature_allows_equivalent_json_with_unicode_escaping(): void
    {
        $secret = 'test-secret-key';
        $timestamp = now()->timestamp;
        $payload = $this->proofAgeWebhookPayload();
        $signedBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $receivedBody = json_encode($payload);
        $signature = hash_hmac('sha256', $timestamp.'.'.$signedBody, $secret);

        $request = $this->makeRequest(body: $receivedBody);
        $request->headers->set('X-HMAC-Signature', $signature);
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $response = $this->middleware->handle($request, $this->passthrough());

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_valid_signature_with_empty_body(): void
    {
        $secret = 'test-secret-key';
        $timestamp = now()->timestamp;
        $body = '';
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        $request = $this->makeRequest(body: $body);
        $request->headers->set('X-HMAC-Signature', $signature);
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $response = $this->middleware->handle($request, $this->passthrough());

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_config_prefix_reads_custom_config(): void
    {
        $sellerSecret = 'seller-secret-key';
        $sellerApiKey = 'seller-api-key';

        config([
            'services.proofage_seller.api_key' => $sellerApiKey,
            'services.proofage_seller.secret_key' => $sellerSecret,
        ]);

        $timestamp = now()->timestamp;
        $body = '{"verification_id": "ver_123"}';
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $sellerSecret);

        $request = $this->makeRequest(body: $body);
        $request->headers->set('X-HMAC-Signature', $signature);
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', $sellerApiKey);

        $response = $this->middleware->handle(
            $request,
            $this->passthrough(),
            'services.proofage_seller'
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_config_prefix_rejects_default_creds_on_custom_prefix(): void
    {
        $sellerSecret = 'seller-secret-key';
        $sellerApiKey = 'seller-api-key';

        config([
            'services.proofage_seller.api_key' => $sellerApiKey,
            'services.proofage_seller.secret_key' => $sellerSecret,
        ]);

        $timestamp = now()->timestamp;
        $body = '{"test": true}';
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret-key');

        $request = $this->makeRequest(body: $body);
        $request->headers->set('X-HMAC-Signature', $signature);
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $this->expectExceptionObject(
            new WebhookVerificationException('INVALID_AUTH_CLIENT', 'X-Auth-Client header is invalid')
        );

        $this->middleware->handle($request, $this->passthrough(), 'services.proofage_seller');
    }

    public function test_custom_webhook_tolerance(): void
    {
        config(['proofage.webhook_tolerance' => 60]);

        $timestamp = now()->timestamp - 90;
        $body = '{"test": true}';
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret-key');

        $request = $this->makeRequest(body: $body);
        $request->headers->set('X-HMAC-Signature', $signature);
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $this->expectExceptionObject(
            new WebhookVerificationException('TIMESTAMP_TOO_OLD', 'Timestamp is too old')
        );

        $this->middleware->handle($request, $this->passthrough());
    }

    public function test_custom_prefix_inherits_webhook_tolerance_from_default(): void
    {
        config(['proofage.webhook_tolerance' => 60]);
        config([
            'services.proofage_seller.api_key' => 'seller-api-key',
            'services.proofage_seller.secret_key' => 'seller-secret-key',
        ]);

        $timestamp = now()->timestamp - 90;
        $body = '{"test": true}';
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'seller-secret-key');

        $request = $this->makeRequest(body: $body);
        $request->headers->set('X-HMAC-Signature', $signature);
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'seller-api-key');

        $this->expectExceptionObject(
            new WebhookVerificationException('TIMESTAMP_TOO_OLD', 'Timestamp is too old')
        );

        $this->middleware->handle($request, $this->passthrough(), 'services.proofage_seller');
    }

    public function test_middleware_throws_webhook_verification_exception(): void
    {
        $this->app['router']->post('/test-webhook', function () {
            return response()->json(['success' => true]);
        })->middleware('proofage.verify_webhook');

        $this->withoutExceptionHandling();

        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('HMAC signature is invalid');

        $this->postJson('/test-webhook', ['test' => 'data'], [
            'X-HMAC-Signature' => 'bad',
            'X-Timestamp' => (string) now()->timestamp,
            'X-Auth-Client' => 'test-api-key',
        ]);
    }

    public function test_invalid_signature_returns_json_error_response(): void
    {
        $this->app['router']->post('/test-webhook-json-error', function () {
            return response()->json(['success' => true]);
        })->middleware('proofage.verify_webhook');

        $response = $this->postJson('/test-webhook-json-error', ['test' => 'data'], [
            'X-HMAC-Signature' => 'bad',
            'X-Timestamp' => (string) now()->timestamp,
            'X-Auth-Client' => 'test-api-key',
        ]);

        $response
            ->assertStatus(401)
            ->assertJson([
                'error' => [
                    'code' => 'INVALID_SIGNATURE',
                    'message' => 'HMAC signature is invalid',
                ],
            ]);
    }

    public function test_a_body_over_the_limit_is_refused_with_413(): void
    {
        config(['proofage.webhook_max_body_bytes' => 10]);

        $timestamp = now()->timestamp;
        $body = '{"test": true}';
        $request = Request::create('/webhook', 'POST', [], [], [], [], $body);
        $request->headers->set('X-HMAC-Signature', hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret-key'));
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        try {
            $this->middleware->handle($request, $this->passthrough());
            $this->fail('Expected WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            $this->assertSame('PAYLOAD_TOO_LARGE', $e->errorCode);
            $this->assertSame(413, $e->statusCode);
        }
    }

    public function test_a_declared_content_length_over_the_limit_is_refused_before_the_body_is_read(): void
    {
        $timestamp = now()->timestamp;
        $body = '{"test": true}';
        $request = Request::create('/webhook', 'POST', [], [], [], ['CONTENT_LENGTH' => (string) (2 * 1024 * 1024)], $body);
        $request->headers->set('X-HMAC-Signature', hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret-key'));
        $request->headers->set('X-Timestamp', (string) $timestamp);
        $request->headers->set('X-Auth-Client', 'test-api-key');

        $this->expectExceptionObject(new WebhookVerificationException('PAYLOAD_TOO_LARGE', 'The webhook body is too large', 413));

        $this->middleware->handle($request, $this->passthrough());
    }

    public function test_the_default_limit_admits_a_real_delivery_and_answers_413_over_1_mib(): void
    {
        $this->app['router']->post('/test-webhook-size', fn () => response()->json(['success' => true]))
            ->middleware('proofage.verify_webhook');
        $timestamp = now()->timestamp;
        $send = function (array $payload) use ($timestamp) {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return $this->call('POST', '/test-webhook-size', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret-key'),
                'HTTP_X_TIMESTAMP' => (string) $timestamp,
                'HTTP_X_AUTH_CLIENT' => 'test-api-key',
            ], $body);
        };

        $send($this->proofAgeWebhookPayload())->assertOk();
        $send(['note' => str_repeat('x', 1024 * 1024)])
            ->assertStatus(413)
            ->assertJson(['error' => ['code' => 'PAYLOAD_TOO_LARGE']]);
    }

    protected function makeRequest(string $body = ''): Request
    {
        return Request::create('/webhook', 'POST', [], [], [], [], $body);
    }

    protected function passthrough(): \Closure
    {
        return fn () => response()->json(['success' => true]);
    }

    protected function proofAgeWebhookPayload(): array
    {
        return [
            'verification_id' => '019de271-84a8-72e4-8225-f1db29a36058',
            'status' => 'approved',
            'external_id' => '1354976',
            'external_metadata' => [
                'name' => 'Sample profile 👸 with curly apostrophe I’d like to keep intact',
                'email' => 'webhook-sample@example.test',
                'country_code' => 'NL',
            ],
            'reason' => null,
            'timestamp' => '2026-05-01T07:32:27+00:00',
        ];
    }
}
