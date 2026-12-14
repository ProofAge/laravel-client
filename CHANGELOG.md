# Changelog

## 0.21.0 - 2026-12-14

### Changed

- Requires `proofage/php-sdk` ^0.19.0, which implements ProofAge SDK standard v1.
- The client and the `proofage.verify_webhook` middleware throw the PHP SDK's exception classes. The three old names
  (`ProofAge\Laravel\Exceptions\ProofAgeException`, `AuthenticationException`, `ValidationException`) are aliases of the SDK
  classes, registered when the autoloader loads, so every `catch`, `instanceof`, `extends` and `new` on them still works.
  `WebhookVerificationException` stays a real class (the SDK's plus `render()`).
- `get_class()`, `$e::class` and Sentry issue titles show the SDK names. `catch (ProofAge\Laravel\Exceptions\ProofAgeException)` now also
  catches `TransportException`.
- A 429 is waited out for its `Retry-After` up to `retry_after_cap` (60 seconds by default), where it used to wait `retry_delay`.
  Above the cap, or with `0`, a 429 that carries a `Retry-After` raises `RateLimitException` at once with the wait in
  `retryAfter`; a 429 without one still backs off by `retry_delay`. The waits are cumulative, and under Laravel's queue
  defaults (`--tries=1`, `--timeout=60`) a job that outruns its timeout is failed, not retried: see the README's
  "Rate limits and queues".
- Inherited from the SDK: a `GET` is retried after a 408; a `POST` whose 429 has no `Retry-After` is retried; a
  `409 IDEMPOTENCY_KEY_IN_PROGRESS` waits up to the cap (it was up to 10 seconds); an id that is empty, `.`, `..` or contains
  `/`, `?` or `#` throws `\InvalidArgumentException` before the request. A `POST` is retried up to `retry_attempts` after a never-sent connection failure (DNS, refused connection, TLS handshake), so with the API unreachable it fails after three connect attempts and two `retry_delay` sleeps instead of at once. With `download_retry_attempts` above 1 a download is retried only after a failure before the request left (cURL errno 6, 7, 35), no longer after a timeout or a dropped connection.
- `webhookSubscriptions()->delete()` is not retried after a 5xx or a timeout.
- The middleware answers a correctly signed body that is not a ProofAge webhook with 400 `INVALID_PAYLOAD`; a payload without
  `event` reads as `status.updated`.
- The deprecated exception names are removed in 2.0, not 1.0.

### Added

- The seven new kinds of error arrive from the SDK without Laravel names: `BadRequestException`, `PaymentRequiredException`,
  `PermissionException`, `NotFoundException`, `ConflictException`, `RateLimitException` and `ServerException`.
- The middleware stores the typed `ProofAge\Sdk\Webhooks\WebhookDelivery` in the request attributes under
  `VerifyWebhookSignature::DELIVERY`.
- Config key `retry_after_cap` (`PROOFAGE_RETRY_AFTER_CAP`, default 60), also resolved per workspace prefix.
- From the SDK: `VerificationReason`, the status helpers, `verifications()->iterate()` and `ProofAge\Sdk\Testing\SignedWebhook`.
- `ProofAge::STANDARD_VERSION`; the package declares ProofAge SDK standard v1.

## 0.20.0 - 2026-12-11

### Added

- `verifications($id)->setTestOutcome()` takes an optional `document` array: the document values a test outcome carries
  instead of made-up ones (test workspaces only; not with `review`).
- Requires `proofage/php-sdk` ^0.18.0.

## 0.19.0 - 2026-12-07

### Security

- The `proofage.verify_webhook` middleware refuses a body over `webhook_max_body_bytes` (default 1 MiB,
  `PROOFAGE_WEBHOOK_MAX_BODY_BYTES`) with 413 `PAYLOAD_TOO_LARGE` before any hashing, and a declared `Content-Length`
  over the limit without reading the body.
- Requires `proofage/php-sdk` ^0.17.0, whose webhook verifier re-encodes the body's JSON only for bodies up to 128 KiB.

## 0.18.0 - 2026-12-06

### Changed

- Requires `proofage/php-sdk` ^0.16.0, which fixes runtime failures on Alpine PHP without ext-ctype, 32-bit PHP, hosts that disable
  `curl_exec`, and PHP on Windows without a CA bundle, and lets a named middleware or listener replace an earlier one.
- Requires `illuminate/console` and `illuminate/routing`, which the service provider and `proofage:verify-setup` already used.
  Any Laravel app has both; a trimmed-down install that did not now gets a clear dependency error instead of a missing class.

### Fixed

- The README's middleware example now shows where to register it (a service provider's `boot()`) and why once is enough: under
  a queue worker or Octane the client lives across requests, and per-request registration stacks copies. Give the middleware a name
  and registering again replaces it.

### Added

- `runtimes/`: boots a fresh `laravel/laravel` skeleton per supported major with the packed client and sends signed requests to a
  stand-in API that re-checks every signature. CI runs it for Laravel 12 and 13, and a guard job fails if
  `composer require proofage/laravel-client` in a Laravel 10 or 11 app resolves to a version that does not sign with `X-Timestamp`.

## 0.17.0 - 2026-11-21

### Changed

- Requires `proofage/php-sdk` ^0.15.0. Every request now carries `X-Timestamp` and is signed over
  `{timestamp}.{canonical}`, read and signed again on every retry, so keep the server clock right
  (the API refuses a timestamp more than 300 seconds off with `TIMESTAMP_OUT_OF_RANGE`, and a repeated
  signature with `REPLAYED_REQUEST`). A middleware that copies a signed request's headers and re-sends
  it later must copy `X-Timestamp` with them. See the PHP SDK's 0.15.0 changelog.

### Added

- `ProofAge::verifications()->create($data, $idempotencyKey = null)` and
  `ProofAge::webhookSubscriptions()->create($data, $idempotencyKey = null)` send an `Idempotency-Key`:
  your own, or a UUID v4 the SDK generates per call and reuses on its retries. A create that carries one
  is retried after a timeout or a 5xx without creating twice, and a `409 IDEMPOTENCY_KEY_IN_PROGRESS` is
  retried after its `Retry-After`. The same key with a different request throws `409 IDEMPOTENCY_KEY_REUSED`.

## 0.16.0 - 2026-11-19

### Changed

- Requires `proofage/php-sdk` ^0.14.0. A `PROOFAGE_BASE_URL` (or `base_url`) that ends in `/v1`,
  the address the API reference prints, no longer makes every call go to `/v1/v1/...` and fail with
  404: the SDK drops the trailing version. The default stays `https://api.proofage.net`. See the
  PHP SDK's 0.14.0 changelog.

## 0.15.0 - 2026-11-18

### Changed

- Requires `proofage/php-sdk` ^0.13.0. `ProofAge::workspace()->get()` now includes
  `webhook_include_document_data`. When it is `false`, webhooks to the workspace's `webhook_url`
  carry no `document`, `fingerprint_signals` or `manual_moderation.performed_by`, and no
  `data.updated` is sent there. See the PHP SDK's 0.13.0 changelog.

## 0.14.0 - 2026-11-14

### Changed

- Requires `proofage/php-sdk` ^0.12.0. **Breaking for 0.x:** the `reauth` array of a face
  re-verification no longer carries `similarity`; it holds `reference_verification_id` and
  `reference_verified_at`. The decision (`approved`, or `declined` with reason
  `reference.face.mismatch`) is the answer. See the PHP SDK's 0.12.0 changelog.

## 0.13.0 - 2026-11-14

### Added

- Requires `proofage/php-sdk` ^0.11.0. Face re-verification: `ProofAge::verifications()->create([...])`
  takes `reference_verification_id`, the id of an approved, document-based verification of the same
  workspace. The person takes a selfie only; it is compared 1:1 with that verification's face and
  decided automatically, and it is not billed. Responses and webhooks of a re-verification carry a
  `reauth` array (`reference_verification_id`, `reference_verified_at`, `similarity`). See the PHP
  SDK's 0.11.0 changelog and https://docs.proofage.net/integration/face-reverification.

## 0.12.0 - 2026-11-06

### Added

- Requires `proofage/php-sdk` ^0.10.0. `ProofAge::verifications($id)->erasePersonalData(['reason_code' => …, 'reason' => …])`
  erases a verification's personal data through `DELETE /v1/verifications/{id}/personal-data` and
  returns the verification with its `erasure` block; `ProofAge\Sdk\Enums\ErasureReasonCode` lists the
  reason codes. Only `approved`, `declined`, `abandoned` and `expired` verifications can be erased.
  See the PHP SDK's 0.10.0 changelog.

## 0.11.1 - 2026-11-02

### Changed

- The README, `INSTALLATION.md`, `LICENSE.md` and the `composer.json` author e-mail point at
  `proofage.net`. No code changes.

## 0.11.0 - 2026-10-09

### Changed

- Requires `proofage/php-sdk` ^0.9.0. The default `base_url` (`PROOFAGE_BASE_URL`) is now
  `https://api.proofage.net`, where the API has moved. `https://api.proofage.xyz` keeps answering with
  the same keys and signatures, so a `PROOFAGE_BASE_URL` that names it needs no change. The README,
  `AGENTS.md`, the examples and the docs links name the new hosts.

## 0.10.0 - 2026-10-09

### Added

- Requires `proofage/php-sdk` ^0.8.0. `ProofAge::verifications()->list()` lists verifications
  (filter by `status` or `external_id`, newest first, cursor paging),
  `ProofAge::verifications($id)->setTestOutcome()` sets an outcome in a test workspace, and
  `ProofAge::webhookSubscriptions()` creates, lists and deletes webhook subscriptions. See the PHP
  SDK's 0.8.0 changelog; `manual_moderation.performed_by` is optional in subscription deliveries.

## 0.9.7 - 2026-10-08

### Changed

- Requires `proofage/php-sdk` ^0.7.0, which adds `ProofAge\Sdk\Enums\WebhookEvent`
  (`status.updated`, `data.updated`). Webhook bodies now carry `event`: `data.updated` is sent when a
  tenant corrected document fields the reader got wrong, with the current status unchanged, the
  corrected `document` and `changed_fields`. `examples/webhook-controller.php`, `AGENTS.md` and the
  README read `event` before `status`. See the PHP SDK's 0.7.0 changelog.

## 0.9.6 - 2026-10-02

### Changed

- Requires `proofage/php-sdk` ^0.6.0. `ProofAge::verifications($id)->document()` describes
  `document.issuing_subdivision`: the state or province that issued the document as a bare code
  beside `issuing_country` (e.g. `FL` with `US`), or null. See the PHP SDK's 0.6.0 changelog.

## 0.9.5 - 2026-10-01

### Changed

- Requires `proofage/php-sdk` ^0.5.0. `ProofAge::verifications($id)->document()` describes
  `address` on identity (KYC) workspaces (the printed text as read, not parsed, possibly with
  line breaks), and decision webhooks now carry the same `document` object as `document()`,
  without media. See the PHP SDK's 0.5.0 changelog.

## 0.9.4 - 2026-09-30

### Changed

- Requires `proofage/php-sdk` ^0.4.0. `ProofAge::verifications($id)->document()` now describes
  `document.type` and `document.issuing_country` on every workspace, and six more `fields` on
  identity (KYC) workspaces (`middle_name`, `gender`, `nationality`, `place_of_birth`,
  `issue_date`, `expiry_date`). Age workspaces receive only the four base fields. See the PHP
  SDK's 0.4.0 changelog.

## 0.9.3 - 2026-09-30

### Fixed

- 0.7.0 through 0.9.2 were a fatal error on every request, artisan command and queue job of a
  Laravel 12 application on `symfony/var-dumper` below 7.4 — any whose lock file predates
  2025-10-27 or that updated only this package: `Call to undefined method
  Symfony\Component\VarDumper\Cloner\AbstractCloner::addDefaultCasters()`. The dump casters are
  registered when Composer's autoloader loads, and that method only exists from 7.4, while
  Laravel 12 allows `^7.2`. On older versions they are now appended to
  `AbstractCloner::$defaultCasters`, the public property the method writes, so `dd()` stays
  redacted there too. Laravel 13, which requires 7.4, was never affected.
- A nested multipart field goes out as `name[key]` parts built here instead of a nested
  `contents` array, which `guzzlehttp/psr7` only expands from 2.9.0 and before that rejected with
  `Invalid resource type: array`. The wire format is unchanged: it is what 2.9.0 produces and what
  the SDK's own transports send. No documented `uploadMedia()` field is an array.

### Changed

- CI installs the oldest dependencies the constraints allow in two more cells (Laravel 12 on
  PHP 8.2, Laravel 13 on PHP 8.3); every other cell installs the newest, which is how both
  failures above went unseen.

## 0.9.2 - 2026-09-29

Requires `proofage/php-sdk` ^0.3.2.

### Deprecated

- The fields only the ProofAge widget sends are deprecated in `php-sdk` 0.3.2: `fingerprint` and
  `page_url` on `create()`, the browser fields of `acceptConsent()`, and the capture fields and
  the `liveness_selfie` type of `uploadMedia()`. The API still accepts them, so nothing changes for
  code that sends them. The README and AGENTS.md no longer offer `liveness_selfie`.

## 0.9.1 - 2026-09-28

Requires `proofage/php-sdk` ^0.3.1.

### Fixed

- `getConsent()` is documented as returning `version: int`, the type the API has always sent
  (`php-sdk` 0.3.1 corrects the `@return` shape and AGENTS.md; the API's own documentation said
  string until 2026-09-28). The value your code receives is unchanged.

## 0.9.0 - 2026-09-28

Requires `proofage/php-sdk` ^0.3.0, which identifies itself on every request (`X-ProofAge-Sdk`,
`User-Agent`) and lets a wrapping package prepend its own token.

### Added

- Every request carries `X-ProofAge-Sdk: laravel/{version} php/{sdk version}` and, unless a
  middleware sets one, `User-Agent: ProofAge-Laravel/{version} ProofAge-PHP/{sdk version} (PHP {PHP_VERSION})`,
  whether it goes through the facade, the container singleton or a `ProofAgeClientFactory` client.
  Neither header is signed.
- `ProofAge\Laravel\Facades\ProofAge::VERSION`, the version those headers report, pinned to this
  changelog by a test.
- `new ProofAgeClient($config)` accepts the SDK's `sdk_tokens` and `user_agent_prefix` options; a
  package wrapping this one goes in front of `laravel/...`.

## 0.8.0 - 2026-09-27

Requires `proofage/php-sdk` ^0.2.0, which normalizes multipart fields so null and boolean values
no longer break the upload signature, stops retrying a `POST` the server may already have acted
on, reads every error body shape the API sends, knows the `documents_required` status and
bundles an OpenAPI spec pointing at `api.proofage.xyz`. See its changelog for the full list.

### Fixed

- `IlluminateHttpClient` sends a `FilePart`'s `contentType` as the part's `Content-Type`; it was
  dropped, so Guzzle guessed the type from the filename. Multipart fields are passed to Illuminate
  as pre-built parts, exactly as the SDK signed them, so a nested field value holding `name` and
  `contents` keys can no longer be mistaken for a part.
- The documentation and examples described an API that does not exist. They now match it:
  - `callback_url` is the page the person's browser returns to, not a webhook URL; webhooks go to
    the one URL set in the workspace's console settings.
  - Correlation uses `external_id` / `external_metadata`, which are echoed back; `metadata` is
    never returned.
  - `acceptConsent()` takes the `id` and `text_sha256` from `workspace()->getConsent()`.
  - `uploadMedia()` takes `type` `selfie`|`liveness_selfie`|`document`, with `side` and
    `document` for a document, images only; `document_front` / `document_back` are not inputs.
  - `uploadMedia()` and `submit()` return `null` (the API answers an empty `200`).
  - The webhook example handles the real body (`status`, `external_id`, `reason`,
    `duplicate_detected`, …, no `event_type`) and dedupes on `X-ProofAge-Webhook-Delivery-Id`;
    the routes example registers one webhook route, in `routes/api.php`, instead of invented
    decision/track/status/notification routes, and shows the CSRF exclusion `routes/web.php` needs.
  - The README's "How It Works" lists the middleware's real checks (the three headers, the
    `X-Auth-Client` match, `webhook_tolerance`, HMAC over `timestamp.rawBody`) and notes that
    webhooks are signed with the workspace's active secret key only.
  - `download_retry_attempts` and `webhook_tolerance` are documented; the claim that
    `LOG_LEVEL=debug` shows HTTP traffic (the package logs nothing) and the Laravel 10 exception
    handler section (the package requires Laravel 12 or 13) are gone.
  - `status` can be `documents_required`, which is not a `VerificationStatus` case: map it with
    `tryFrom()`.
- The facade's docblock lists every method it proxies, and the README lists `get()`,
  `downloadMedia()` and `downloadMediaTo()`.

## 0.7.0 - 2026-09-03

The package is now a Laravel integration layer over [`proofage/php-sdk`](https://github.com/ProofAge/php-sdk):
the service provider, the facade, the webhook middleware, the `proofage:verify-setup` command, and a
transport over the `Http` facade. Signing, retries, the resources, the enums, the exceptions and
the webhook verifier are the SDK's. See `UPGRADE.md` for what a consumer has to do (one edit).

### Added

- `proofage/php-sdk ^0.1.2` as a dependency.
- `ProofAge\Laravel\Http\IlluminateHttpClient`, the SDK transport that sends through the `Http`
  facade, resolved at send time, so `Http::fake()` in your tests keeps intercepting every request —
  including those made by a client singleton built before the fake was registered.
- `ProofAge\Laravel\Exceptions\LaravelExceptionFactory`: the SDK client throws this package's
  exception classes, so every pre-0.7 `catch` keeps matching, and so does a `catch` on the SDK
  base `ProofAge\Sdk\Exceptions\ProofAgeException`.
- `app(\ProofAge\Sdk\Client::class)` resolves the same singleton as `app(ProofAgeClient::class)`.
- The wait between retry attempts goes through `Illuminate\Support\Sleep::usleep()`, so
  `Sleep::fake()` covers it in your tests; `ProofAgeClient::__construct()` takes the sleeper as its
  fourth argument, as the SDK's `Client` does.
- Casters for Symfony's VarDumper, registered when Composer's autoloader loads, so `dd()` and
  `dump()` of the client, a request, a webhook verifier or a caught exception show the SDK's
  redacted view (secret key `[redacted]`, API key and signature masked, bodies as size and sha256)
  instead of the real properties VarDumper reads by reflection. `ProofAgeClient::__construct()`
  marks its `$config` `#[\SensitiveParameter]`, as the SDK's does, so a constructor failure's
  trace does not carry the keys either.
- Everything the SDK client offers is available on `ProofAgeClient`: `pushMiddleware()`,
  `removeMiddleware()`, `onRequest()`, `onResponse()`, `onError()`, `transport()`.
- `ProofAge\Sdk\Exceptions\TransportException` for failures below HTTP (connection refused, DNS,
  TLS, timeout), replacing the `Illuminate\Http\Client\ConnectionException` that used to escape.
- `scripts/check-release.php` refuses to release while `proofage/php-sdk` is not resolvable from
  Packagist for the constraint in `composer.json`.

### Changed

- `ProofAgeClient` is a subclass of `ProofAge\Sdk\Client`. `new ProofAgeClient($config)`, the
  facade, the container binding, `ProofAgeClientFactory` and every resource method are unchanged.
- **Declared break:** `ProofAgeClient::makeRequest()` and `makeStreamedRequest()` return
  `ProofAge\Sdk\Http\Response` instead of `Illuminate\Http\Client\Response`; the same object
  reaches `ProofAgeException::getResponse()` and `fromResponse()`. `status()`, `body()`, `json()`
  (dot path included), `header()`, `headers()`, `successful()`, `failed()` and `ok()` carry over,
  so code that reads a response needs no change beyond two details: `header()` returns `null`
  rather than `''` for a missing header (and the first value rather than a comma-joined line), and
  `json($key)` takes no `*` wildcard. The rest of Illuminate's surface does not exist — the status
  helpers (`clientError()`, `notFound()`, …), `object()`, `collect()`, `ArrayAccess`,
  `__toString`, `throw()` and its variants, `toPsrResponse()`, `dd()` — and a test double of
  `makeRequest()` typed on the Illuminate response fails with a `TypeError`. `UPGRADE.md` lists
  every method.
- `ProofAge\Laravel\Resources\VerificationResource` and `WorkspaceResource` are one-line
  subclasses of the SDK resources; `ProofAgeClient` still returns them, so a hint on either name
  is satisfied. `VerificationResource::GENDER_FEMALE` / `GENDER_MALE` are inherited.
- `ProofAge\Laravel\Exceptions\ProofAgeException` extends the SDK base;
  `AuthenticationException`, `ValidationException` and `WebhookVerificationException` extend the
  Laravel base, as before. A `catch` on the Laravel base therefore still sees a 401 and a 422,
  and a `catch` on the SDK base sees everything. Single inheritance is why they descend from the
  Laravel base and not from the SDK's own 401/422/webhook classes — which also means a `catch` on
  `ProofAge\Sdk\Exceptions\AuthenticationException`, `ValidationException` or
  `WebhookVerificationException` never matches inside a Laravel application; `getErrors()` and
  `toArray()` come from traits shared with the SDK, so the two sides cannot drift.
- `WebhookVerificationException::render()` stays on the Laravel class and now renders the SDK's
  `toArray()`; the JSON body and status are unchanged.
- The `proofage.verify_webhook` middleware delegates the check sequence to
  `ProofAge\Sdk\Webhooks\WebhookVerifier`. Codes, messages, order and `CONFIGURATION_ERROR` (418)
  are unchanged.
- `ProofAge\Laravel\Services\WebhookSignatureVerifier` is a subclass of
  `ProofAge\Sdk\Webhooks\WebhookSignatureVerifier`.
- Behaviour inherited from the SDK (see its changelog): a multipart file path that does not exist
  throws `\InvalidArgumentException("File not found: …")` instead of being dropped silently; a
  request body `json_encode` cannot produce throws `ProofAgeException('Request body is not
  JSON-encodable')` instead of sending `false`; a query string on an endpoint is signed and sent in
  normalized form (no current endpoint takes one); multipart file contents are read once so the
  hash signed is the hash of the bytes sent; `timeout` and the retry settings must be integers
  (`timeout => 0.5` throws at construction where 0.6 passed it to Guzzle); endpoint path segments
  are percent-encoded and a `.`/`..` segment, `#`, whitespace or control character throws
  `\InvalidArgumentException`; `downloadMediaTo()` never leaves an error body or a partial file at
  the destination. `UPGRADE.md` has the details.
- `psr/http-message` is no longer a direct requirement; it arrives through the SDK.

### Deprecated

- `ProofAge\Laravel\Exceptions\ProofAgeException`, `AuthenticationException`, `ValidationException`
  and `WebhookVerificationException` as names to catch. They are still what the client and the
  middleware throw, and are removed in 1.0, when the SDK's own classes become what is thrown.
  (Changed later: they stay through 1.x and are removed in 2.0.)
  Until then, catch the Laravel name for a specific status, or `ProofAge\Sdk\Exceptions\ProofAgeException`
  for everything; the SDK's 401, 422 and webhook classes do not match inside a Laravel application.

### Removed

- `ProofAge\Laravel\Enums\VerificationStatus`, `WebhookReason` and `BlockFaceReasonCode`. Import
  `ProofAge\Sdk\Enums\*` instead — the only edit a consumer must make.
- `resources/openapi.json`, `scripts/sync-spec.php` and the API contract tests; they live in the
  SDK, which is the source of truth for endpoint paths and request shapes.
