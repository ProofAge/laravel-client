<?php

return [
    /*
    |--------------------------------------------------------------------------
    | ProofAge API Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the ProofAge API client including authentication
    | credentials and endpoint settings.
    |
    */

    'api_key' => env('PROOFAGE_API_KEY'),

    'secret_key' => env('PROOFAGE_SECRET_KEY'),

    'base_url' => env('PROOFAGE_BASE_URL', 'https://api.proofage.net'),

    'version' => env('PROOFAGE_VERSION', 'v1'),

    'timeout' => (int) env('PROOFAGE_TIMEOUT', 30),

    'retry_attempts' => (int) env('PROOFAGE_RETRY_ATTEMPTS', 3),

    'retry_delay' => (int) env('PROOFAGE_RETRY_DELAY', 1000), // milliseconds

    /*
     * The longest Retry-After, in seconds, that a 429 is waited out for. Within it the client sleeps
     * and tries again; above it, or with 0, a 429 that carries a Retry-After raises
     * ProofAge\Sdk\Exceptions\RateLimitException at once with the wait in `retryAfter`. A 429 without
     * a Retry-After still backs off by retry_delay; retry_attempts 1 fails fast on every 429.
     * The waits add up: with 3 attempts, two waits of up to 60 s. Under Laravel's default queue
     * settings (--tries=1, --timeout=60) a job that runs past its timeout is failed, not retried:
     * see "Rate limits and queues" in the README.
     */
    'retry_after_cap' => (int) env('PROOFAGE_RETRY_AFTER_CAP', 60),

    /*
     * Attempts for media downloads, which run from a queue whose backoff owns
     * the wait. 1 means no in-process retry. Raising it retries only failures
     * before the request left (DNS, refused connection, TLS handshake); a timeout or a dropped
     * connection is not retried, and neither is an HTTP status, 429 included.
     */
    'download_retry_attempts' => (int) env('PROOFAGE_DOWNLOAD_RETRY_ATTEMPTS', 1),

    'webhook_tolerance' => (int) env('PROOFAGE_WEBHOOK_TOLERANCE', 300), // seconds

    /*
     * The webhook middleware refuses a larger body with 413 PAYLOAD_TOO_LARGE before any hashing.
     */
    'webhook_max_body_bytes' => (int) env('PROOFAGE_WEBHOOK_MAX_BODY_BYTES', 1024 * 1024),
];
