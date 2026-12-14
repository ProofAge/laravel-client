<?php

namespace ProofAge\Laravel\Exceptions;

use ProofAge\Sdk\Exceptions\WebhookVerificationException as SdkWebhookVerificationException;

/**
 * The SDK's webhook failure, plus the render() Laravel's exception handler calls to turn a
 * rejected webhook into a JSON response. The constructor and toArray() are the SDK's. This stays a
 * real class, not an alias, because the SDK's class has no render().
 */
class WebhookVerificationException extends SdkWebhookVerificationException
{
    public function render($request)
    {
        return response()->json($this->toArray(), $this->statusCode);
    }
}
