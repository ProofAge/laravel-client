<?php

namespace ProofAge\Laravel\Middleware;

use Closure;
use Illuminate\Http\Request;
use ProofAge\Laravel\Exceptions\WebhookVerificationException;
use ProofAge\Laravel\Support\ConfigResolver;
use ProofAge\Sdk\Exceptions\WebhookVerificationException as SdkWebhookVerificationException;
use ProofAge\Sdk\Webhooks\WebhookVerifier;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects an inbound ProofAge webhook that is not signed with the workspace's keys.
 *
 * The check sequence and its codes (MISSING_SIGNATURE, MISSING_TIMESTAMP, MISSING_AUTH_CLIENT,
 * INVALID_AUTH_CLIENT, TIMESTAMP_TOO_OLD, INVALID_SIGNATURE) are the SDK's WebhookVerifier, and so is
 * the last step: a correctly signed body that is not a ProofAge webhook is 400 INVALID_PAYLOAD, and
 * a good one reaches the route as a typed WebhookDelivery in the request attributes. A body
 * over `webhook_max_body_bytes` (default 1 MiB) is 413 PAYLOAD_TOO_LARGE, before any hashing.
 * What stays here is config resolution and its CONFIGURATION_ERROR, and the choice of
 * exception class: the SDK's is re-thrown as this package's subclass so Laravel's exception
 * handler renders it and pre-0.7 `catch` blocks keep matching.
 */
class VerifyWebhookSignature
{
    /**
     * The request attribute that holds the verified ProofAge\Sdk\Webhooks\WebhookDelivery:
     * `$request->attributes->get(VerifyWebhookSignature::DELIVERY)`. Null on a route without this middleware.
     */
    public const DELIVERY = 'proofage.webhook';

    public function handle(Request $request, Closure $next, string $configPrefix = 'proofage'): Response
    {
        $signature = $request->header('X-HMAC-Signature');
        $timestamp = $request->header('X-Timestamp');
        $authClient = $request->header('X-Auth-Client');

        // Header presence is reported before configuration, as it always was, so an unsigned
        // request is rejected as unsigned even on a misconfigured app. The SDK verifier repeats
        // these three checks; here they only fix their place in the order.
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

        // A declared length over the limit is refused without reading the body; the SDK verifier
        // checks the length of the body it is given.
        $declaredLength = (string) $request->server('CONTENT_LENGTH', '');

        // A length too long for an int is over any limit.
        if (preg_match('/^[0-9]+$/', $declaredLength) === 1
            && (strlen($declaredLength) > 18 || (int) $declaredLength > $maxBodyBytes)) {
            throw new WebhookVerificationException('PAYLOAD_TOO_LARGE', 'The webhook body is too large', 413);
        }

        try {
            $delivery = (new WebhookVerifier($apiKey, $secretKey, $tolerance, $maxBodyBytes))
                ->parse($request->headers->all(), (string) $request->getContent());
        } catch (SdkWebhookVerificationException $e) {
            throw new WebhookVerificationException($e->errorCode, $e->getMessage(), $e->statusCode);
        }

        $request->attributes->set(self::DELIVERY, $delivery);

        return $next($request);
    }
}
