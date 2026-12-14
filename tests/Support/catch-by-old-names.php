<?php

use ProofAge\Laravel\Exceptions\AuthenticationException;
use ProofAge\Laravel\Exceptions\ProofAgeException;
use ProofAge\Laravel\Exceptions\ValidationException;

/*
 * Run by SdkCatchContractTest in a process that loads only Composer's autoloader: no application,
 * no test case, and no old class named before its `catch`. `catch` never autoloads, so this is
 * the process where an alias that is created lazily instead of eagerly would not match.
 *
 * Usage: php catch-by-old-names.php /path/to/vendor/autoload.php
 */

require $argv[1];

function caughtAsOldProofAgeException(Throwable $thrown): bool
{
    try {
        throw $thrown;
    } catch (ProofAgeException) {
        return true;
    } catch (Throwable) {
        return false;
    }
}

function caughtAsOldAuthenticationException(Throwable $thrown): bool
{
    try {
        throw $thrown;
    } catch (AuthenticationException) {
        return true;
    } catch (Throwable) {
        return false;
    }
}

function caughtAsOldValidationException(Throwable $thrown): bool
{
    try {
        throw $thrown;
    } catch (ValidationException) {
        return true;
    } catch (Throwable) {
        return false;
    }
}

$sdk = 'ProofAge\\Sdk\\Exceptions\\';

$results = [
    'ProofAge\\Laravel\\Exceptions\\AuthenticationException' => caughtAsOldAuthenticationException(new ($sdk.'AuthenticationException')('x', 401)),
    'ProofAge\\Laravel\\Exceptions\\ValidationException' => caughtAsOldValidationException(new ($sdk.'ValidationException')('x', 422)),
];

foreach ([
    'ProofAgeException' => new ($sdk.'ProofAgeException')('x'),
    'AuthenticationException' => new ($sdk.'AuthenticationException')('x', 401),
    'ValidationException' => new ($sdk.'ValidationException')('x', 422),
    'NotFoundException' => new ($sdk.'NotFoundException')('x', 404),
    'RateLimitException' => new ($sdk.'RateLimitException')('x', 429),
    'ServerException' => new ($sdk.'ServerException')('x', 500),
    'TransportException' => new ($sdk.'TransportException')('x'),
    'WebhookVerificationException' => new ($sdk.'WebhookVerificationException')('INVALID_SIGNATURE', 'x'),
] as $thrownName => $exception) {
    $results["ProofAge\\Laravel\\Exceptions\\ProofAgeException (thrown: {$thrownName})"] = caughtAsOldProofAgeException($exception);
}

$missed = 0;

foreach ($results as $oldName => $caught) {
    echo ($caught ? 'ok ' : 'MISSED ').$oldName.PHP_EOL;
    $missed += $caught ? 0 : 1;
}

exit($missed === 0 ? 0 : 1);
