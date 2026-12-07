<?php

namespace ProofAge\Laravel\Middleware;

use Closure;
use Illuminate\Http\Request;
use ProofAge\Laravel\Exceptions\WebhookVerificationException;
use ProofAge\Laravel\Services\WebhookSignatureVerifier;
use ProofAge\Laravel\Support\ConfigResolver;
use Symfony\Component\HttpFoundation\Response;

class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next, string $configPrefix = 'proofage'): Response
    {
        $signature = $request->header('X-HMAC-Signature');
        $timestamp = $request->header('X-Timestamp');
        $authClient = $request->header('X-Auth-Client');

        if (! $signature) {
            throw new WebhookVerificationException('MISSING_SIGNATURE', 'X-HMAC-Signature header is required');
        }

        if (! $timestamp) {
            throw new WebhookVerificationException('MISSING_TIMESTAMP', 'X-Timestamp header is required');
        }

        if (! $authClient) {
            throw new WebhookVerificationException('MISSING_AUTH_CLIENT', 'X-Auth-Client header is required');
        }

        $config = ConfigResolver::resolve($configPrefix);
        $secretKey = $config['secret_key'];
        $apiKey = $config['api_key'];
        $tolerance = (int) ($config['webhook_tolerance'] ?? 300);
        $maxBodyBytes = max(1, (int) $config['webhook_max_body_bytes']);

        if (! $secretKey || ! $apiKey) {
            throw new WebhookVerificationException('CONFIGURATION_ERROR', 'Middleware configuration is incomplete', 418);
        }

        // A declared length over the limit is refused without reading the body; a length too long
        // for an int is over any limit.
        $declaredLength = (string) $request->server('CONTENT_LENGTH', '');

        if (preg_match('/^[0-9]+$/', $declaredLength) === 1
            && (strlen($declaredLength) > 18 || (int) $declaredLength > $maxBodyBytes)) {
            throw new WebhookVerificationException('PAYLOAD_TOO_LARGE', 'The webhook body is too large', 413);
        }

        $body = (string) $request->getContent();

        if (strlen($body) > $maxBodyBytes) {
            throw new WebhookVerificationException('PAYLOAD_TOO_LARGE', 'The webhook body is too large', 413);
        }

        // The API key is a credential: compared in constant time, like the signature.
        if (! hash_equals($apiKey, $authClient)) {
            throw new WebhookVerificationException('INVALID_AUTH_CLIENT', 'X-Auth-Client header is invalid');
        }

        $verifier = new WebhookSignatureVerifier($secretKey, $tolerance);
        $timestampInt = (int) $timestamp;

        if (! $verifier->isTimestampValid($timestampInt)) {
            throw new WebhookVerificationException('TIMESTAMP_TOO_OLD', 'Timestamp is too old');
        }

        if (! $verifier->verify($body, $timestampInt, $signature)) {
            throw new WebhookVerificationException('INVALID_SIGNATURE', 'HMAC signature is invalid');
        }

        return $next($request);
    }
}
