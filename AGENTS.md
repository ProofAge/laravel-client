# ProofAge Laravel Client — contract for agents

Implements ProofAge SDK standard v1 ([the standard](https://github.com/ProofAge/sdk-standard/tree/v1), also `ProofAge\Laravel\Facades\ProofAge::STANDARD_VERSION`). This package is a wrapper over `proofage/php-sdk`: it carries no fixtures of its own, re-exports the SDK's types and helpers, and requires an SDK that declares the same standard. The conformance fixtures run in the SDK.

This package is the Laravel integration layer over `proofage/php-sdk`. **The API contract lives in
the SDK**: every endpoint with its request and response shape, the HMAC canonical forms, the enums,
and the outbound webhook body are in `vendor/proofage/php-sdk/AGENTS.md`, with the machine-readable
spec at `vendor/proofage/php-sdk/resources/openapi.json` and the `@param`/`@return` PHPDoc on
`ProofAge\Sdk\Resources\*`. Nothing about that contract is duplicated here.

Methods on `ProofAge::workspace()` and `ProofAge::verifications($id)` return decoded JSON as
`array|null`; they are the SDK resources under this package's names. The API never wraps a body
in `data`. `uploadMedia()` and `submit()` return `null` (the API answers an empty `200`),
`blockFace()` returns `null` (`204`), `erasePersonalData()` the verification with its `erasure`
block, `downloadMedia()` a PSR-7 stream.

## Integration facts that are easy to get wrong

- `callback_url` on `create()` is where the person's **browser** is sent after the flow (echoed as
  `redirect_url`), not a webhook URL. Correlate with `external_id` / `external_metadata`, which
  come back in every response and webhook; `metadata` is stored but never returned.
- Face re-verification: pass `reference_verification_id` (an approved, document-based verification of
  the same workspace) to `create()`; the session is selfie-only, compared 1:1 with that face and not
  billed. Its responses and webhooks carry a `reauth` array; on other sessions the key is absent.
  Refusals and limits are in the PHP SDK's `AGENTS.md`.
- `acceptConsent()` takes exactly the `id` and `text_sha256` of `ProofAge::workspace()->getConsent()`
  (the active version); any other pair is rejected.
- `uploadMedia()`: `type` is `selfie` or `document`; a document also needs
  `side` (`front`|`back`) and `document` (`id`|`driver_license`|`passport`|`residence_permit`).
  Images only. `document_front` / `document_back` are media types in `document()`'s output, not
  inputs.
- `status` may be `documents_required` (`VerificationStatus::DOCUMENTS_REQUIRED`); map it with `tryFrom()` so a future status does not throw.
- Webhooks: one URL per workspace, set in the ProofAge console, not per verification. One body
  shape (`verification_id`, `event`, `status`, `external_id`, `external_metadata`, `reason`, `timestamp`,
  `document`, plus `duplicate_*`, `fingerprint_signals`, `manual_moderation` when present). Read
  `event` first: `status.updated` (or absent, a retry of an older delivery) is a status change;
  `data.updated` is a tenant's correction of document fields, with the current unchanged `status`, the
  corrected `document` and `changed_fields` (names only) — not a decision, so do not run the status
  handling on it. There is no `event_type`. The route
  needs no CSRF check: put it in `routes/api.php`, or exclude it in `validateCsrfTokens(except:)`.
  Webhooks are signed with the workspace's **active** secret key only. Behind `proofage.verify_webhook`
  the route reads the verified, typed event from the request:
  `$request->attributes->get(\ProofAge\Laravel\Middleware\VerifyWebhookSignature::DELIVERY)` is a
  `ProofAge\Sdk\Webhooks\WebhookDelivery` (`verificationId`, `event`, `status`, `reason`, `deliveryId`,
  `payload`, `eventCase()`, `statusCase()`, `reasonCase()`, `isDecision()`). A payload without `event` reads
  as `status.updated`; dispatch on `isDecision()` first, because `data.updated` is a document correction, not
  a decision.

<!-- sdk-standard:webhooks -->
The signature proves the request came from ProofAge and was not altered. The timestamp window (5 minutes by default) means a captured request cannot be sent again after it. Never skip the check.

Inside the window a captured request still verifies. Two things close that gap: apply status changes idempotently (a status you already hold changes nothing), and, if you want the gap closed completely, remember the signatures you accepted for the length of the window and refuse a repeat.

ProofAge retries a delivery your endpoint did not accept, and signs every retry again with a new timestamp, so a retry carries a different signature. The delivery ID stays the same across automatic retries (a manual resend gets a new one): de-duplicate ProofAge's retries on it. It is not covered by the signature, so it is no defence against a replay.
<!-- /sdk-standard:webhooks -->

## What this package adds

- **Service provider** (auto-discovered): binds `ProofAge\Laravel\ProofAgeClient` as a singleton,
  also reachable as `app('proofage')` and `app(\ProofAge\Sdk\Client::class)`; publishes
  `config/proofage.php` (tag `config`); registers the middleware alias and the artisan command.
- **Facade** `ProofAge\Laravel\Facades\ProofAge`: `workspace(): WorkspaceResource`,
  `verifications(?string $id = null): VerificationResource` (the `ProofAge\Laravel\Resources\*`
  subclasses of the SDK resources; `verifications()->list()` lists by status or `external_id`,
  `verifications($id)->setTestOutcome()` works in test workspaces and takes an optional `document`
  array of values the test document carries, see the SDK's AGENTS.md) and
  `webhookSubscriptions(): \ProofAge\Sdk\Resources\WebhookSubscriptionResource` (`create()`,
  `list()`, `delete()`). `verifications()->create($data, $idempotencyKey = null)` and
  `webhookSubscriptions()->create($data, $idempotencyKey = null)` send an `Idempotency-Key` (the SDK
  generates a UUID v4 per call, reused on its retries; see the SDK's AGENTS.md, *Idempotency*).
- **Signing**: every request carries `X-Timestamp` and is signed over `{timestamp}.{canonical}`, again on
  each retry (the API accepts a timestamped request once: a repeated signature is `401 REPLAYED_REQUEST`,
  a timestamp more than 300 seconds off is `401 TIMESTAMP_OUT_OF_RANGE`). The SDK does this; this package
  sends the headers untouched.
- **Client** `ProofAge\Laravel\ProofAgeClient extends ProofAge\Sdk\Client`: transport defaults to
  `ProofAge\Laravel\Http\IlluminateHttpClient` (sends through the `Http` facade, so `Http::fake()`
  intercepts; no retry or throw of its own) and exceptions default to
  `ProofAge\Laravel\Exceptions\LaravelExceptionFactory`. `makeRequest()` / `makeStreamedRequest()`
  return `ProofAge\Sdk\Http\Response`.
- **SDK identification**: every request sends `X-ProofAge-Sdk: laravel/{ProofAge::VERSION} php/{SDK version}`
  and, unless a middleware sets one, `User-Agent: ProofAge-Laravel/{v} ProofAge-PHP/{v} (PHP {PHP_VERSION})`;
  a wrapper passes `sdk_tokens` / `user_agent_prefix` to `new ProofAgeClient($config)` to go first.
- **Multiple workspaces**: `app(ProofAgeClientFactory::class)->make('services.proofage_seller')`
  reads `api_key`/`secret_key` under that prefix; `base_url`, `version`, `timeout`,
  `retry_attempts`, `retry_delay`, `retry_after_cap`, `download_retry_attempts`, `webhook_tolerance`,
  `webhook_max_body_bytes` fall back to
  `proofage.*` (`ProofAge\Laravel\Support\ConfigResolver`).
- **Config keys / env**: `api_key` (`PROOFAGE_API_KEY`), `secret_key` (`PROOFAGE_SECRET_KEY`),
  `base_url` (`PROOFAGE_BASE_URL`, default `https://api.proofage.net`), `version`
  (`PROOFAGE_VERSION`, `v1`), `timeout` (`PROOFAGE_TIMEOUT`, 30), `retry_attempts`
  (`PROOFAGE_RETRY_ATTEMPTS`, 3), `retry_delay` (`PROOFAGE_RETRY_DELAY`, 1000 ms),
  `retry_after_cap` (`PROOFAGE_RETRY_AFTER_CAP`, 60 s: a 429 whose `Retry-After` is within it is waited out
  through `Illuminate\Support\Sleep`, above it `RateLimitException` is raised at once with the wait in
  `retryAfter`; `0` raises a 429 that carries a `Retry-After` at once, while a 429 without one still backs off by
  `retry_delay` (`retry_attempts` 1 fails fast on every 429). The waits are cumulative: the default 3 attempts mean
  two waits of up to 60 s, about 120 s, plus request timeouts. With Laravel's defaults (`--tries=1`, `--timeout=60`)
  a job that runs past its timeout is failed into `failed_jobs` and the worker is killed, not retried: set the
  job's `$timeout` above the worst case, lower the cap, or catch `RateLimitException` and
  `release($e->retryAfter ?? 60)` with `$tries` above 1),
  `download_retry_attempts` (`PROOFAGE_DOWNLOAD_RETRY_ATTEMPTS`, 1), `webhook_tolerance`
  (`PROOFAGE_WEBHOOK_TOLERANCE`, 300 s), `webhook_max_body_bytes`
  (`PROOFAGE_WEBHOOK_MAX_BODY_BYTES`, 1048576).
- **Webhook middleware** alias `proofage.verify_webhook` (or `proofage.verify_webhook:{prefix}`):
  `ProofAge\Laravel\Middleware\VerifyWebhookSignature`. Reads `X-HMAC-Signature`, `X-Timestamp`,
  `X-Auth-Client`; throws `ProofAge\Laravel\Exceptions\WebhookVerificationException` with, in this
  order, `MISSING_SIGNATURE`, `MISSING_TIMESTAMP`, `MISSING_AUTH_CLIENT` (401),
  `CONFIGURATION_ERROR` (418, keys missing under the prefix), `PAYLOAD_TOO_LARGE` (413, a body or
  declared `Content-Length` over `webhook_max_body_bytes`, before any hashing), then the SDK
  `WebhookVerifier` sequence `INVALID_AUTH_CLIENT`, `TIMESTAMP_TOO_OLD`, `INVALID_SIGNATURE` (401;
  the JSON re-encoding fallback runs only for bodies up to 128 KiB), and `INVALID_PAYLOAD` (400: signed,
  but not a ProofAge webhook). Unhandled, it renders `{ "error": { "code", "message" } }` with that
  status. On success it stores the `WebhookDelivery` in the request attributes under
  `VerifyWebhookSignature::DELIVERY` (`'proofage.webhook'`); on a route without the middleware that
  attribute is null.
- **Artisan** `proofage:verify-setup [--config=prefix]`: checks config, calls `GET /workspace`,
  checks that the workspace's `webhook_url` has a POST route protected by the middleware with the
  matching prefix. Exit 0 on success (warns when webhooks are not configured), 1 on failure.
- **Exceptions**: the client and the middleware throw the SDK's own classes from
  `ProofAge\Sdk\Exceptions` (the table below; `catch` those names). The three pre-0.7 names
  `ProofAge\Laravel\Exceptions\ProofAgeException`, `AuthenticationException` and `ValidationException`
  are aliases of the SDK classes of the same name, registered when the autoloader loads
  (`src/Exceptions/aliases.php`), so every `catch`, `instanceof`, `extends` and `new` on them still works;
  they are deprecated through 1.x and removed in 2.0. `ProofAge\Laravel\Exceptions\WebhookVerificationException`
  is a real class, not deprecated: the SDK's, plus the `render()` Laravel's handler calls. Because the
  objects are the SDK's, `get_class()` and an error tracker's issue title show the SDK names (compare with
  `instanceof`), and a `catch` on the old base now also catches `TransportException`.

<!-- sdk-standard:errors -->
| Kind | When | Carries |
| --- | --- | --- |
| bad request | 400 | error code |
| authentication | 401 | error code |
| payment required | 402 | error code |
| permission | 403 | error code |
| not found | 404 | error code |
| conflict | 409 | error code |
| validation | 422 | field errors, and the error code when the body has one |
| rate limit | 429 | the wait from `Retry-After`, in seconds, or nothing when the API sent none; the error code when the body has one |
| server | 5xx | status, and the error code when the body has one |
| network / timeout | no HTTP response | the underlying error as its cause |
| webhook verification | rejected webhook | reason code |

Every kind, the webhook verification error included, descends from the SDK's one base error, so catching the base catches them all. A failure below HTTP is always wrapped in the network kind, with the original error kept as its cause.

The error code is the API's machine-readable `code`, for example `INVALID_SIGNATURE`. The API adds codes without an SDK release: branch on the ones you know and handle the rest by kind.

A 429 whose `Retry-After` is at most the cap (60 seconds by default, set in the client options) is waited out and retried by the SDK. Above the cap the rate-limit error is raised at once, carrying the wait. In code that serves a request, or in a job with a short timeout, lower the cap or catch the rate-limit error and use its wait.
<!-- /sdk-standard:errors -->

- **Dump redaction**: `ProofAge\Laravel\Support\DumpCasters` registers VarDumper casters when the
  autoloader loads (composer `files`), so `dd()` / `dump()` of the client, an SDK `Request`, a body
  part, a webhook verifier, or an exception carrying any of them show the SDK's `__debugInfo()`
  view: secret key `[redacted]`, API key and signature masked, bodies as size and sha256.
- **Enums**: `ProofAge\Sdk\Enums\VerificationStatus` (`isFinal()`, `isApproved()`, `needsResubmission()`,
  `filterable()`, `subscribable()`), `VerificationReason` (`outcome()`, `scope()`; look up with `tryFrom()`),
  `BlockFaceReasonCode`, `ErasureReasonCode`; `WebhookReason` is deprecated in the SDK. There is no
  `ProofAge\Laravel\Enums\*` since 0.7.0.
- **Pagination**: `ProofAge::verifications()->iterate($query)` is a generator over every verification, page
  after page; `LazyCollection::make(fn () => ProofAge::verifications()->iterate($query))` makes it a collection.
- **Testing a webhook handler**: `ProofAge\Sdk\Testing\SignedWebhook::make($payload, $apiKey, $secretKey)` gives
  the signed `->body` and `->headers`; send them with `$this->call('POST', $uri, [], [], [], $this->transformHeadersToServerVars($webhook->headers), $webhook->body)`
  (`postJson()` would re-encode the body and break the signature).

## Keeping this in sync

Endpoint or shape changes are made in the SDK first (`composer run sync-spec` and
`tests/ApiContractTest.php` there). This package only follows the SDK version constraint in
`composer.json`; see `CLAUDE.md` for the release rules.
