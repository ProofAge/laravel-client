<?php

namespace ProofAge\Laravel\Exceptions;

use ProofAge\Sdk\Exceptions\DefaultExceptionFactory;
use ProofAge\Sdk\Exceptions\ExceptionFactory;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Http\Response;

/**
 * Hands the SDK client the SDK's own exception classes. Since the three pre-0.7 Laravel names are
 * aliases of SDK classes (src/Exceptions/aliases.php), nothing here maps a status to a Laravel
 * class any more: the mapping, including every kind added later, is DefaultExceptionFactory's.
 */
final class LaravelExceptionFactory implements ExceptionFactory
{
    private readonly DefaultExceptionFactory $sdk;

    public function __construct()
    {
        $this->sdk = new DefaultExceptionFactory;
    }

    public function fromResponse(Response $response): ProofAgeException
    {
        return $this->sdk->fromResponse($response);
    }

    public function configuration(string $message, ?\Throwable $previous = null): ProofAgeException
    {
        return $this->sdk->configuration($message, $previous);
    }
}
