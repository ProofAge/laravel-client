<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use ProofAge\Laravel\Middleware\VerifyWebhookSignature;
use ProofAge\Sdk\Enums\VerificationStatus;
use ProofAge\Sdk\Webhooks\WebhookDelivery;

/**
 * Receives ProofAge's decision webhook.
 *
 * A workspace has one webhook URL, set in the workspace settings of the ProofAge console, and
 * ProofAge POSTs a JSON body to it whenever a verification reaches a decision status. Route it
 * through the signature middleware (see routes-example.php):
 *
 *     Route::post('/webhooks/proofage', [ProofAgeWebhookController::class, 'handle'])
 *         ->middleware('proofage.verify_webhook');
 *
 * The body, as sent by ProofAge:
 *
 *     {
 *         "verification_id": "019d...",
 *         "event": "status.updated",         // or data.updated; absent means status.updated
 *         "status": "approved",              // approved | declined | resubmission_requested | review | abandoned | expired
 *         "external_id": "123",              // what you passed to create(), or null
 *         "external_metadata": {"plan": "pro"}, // what you passed to create(), or null
 *         "reason": null,                    // a dotted reason code on declined / resubmission_requested
 *         "timestamp": "2026-09-27T12:00:00+00:00",
 *         // only when a matching face was found on another account:
 *         "duplicate_detected": true, "duplicate_count": 1,
 *         "duplicate_of": {"verification_id": "019c...", "external_id": "77"},
 *         // only when present: "fingerprint_signals": {...}, "manual_moderation": {...}
 *     }
 *
 * `data.updated` is not a decision: a tenant corrected document fields the reader got wrong. It has the
 * same body, with the CURRENT status (unchanged), the corrected "document" and "changed_fields":
 * ["date_of_birth"] (names only). Read `event` before `status`.
 *
 * The middleware has already verified the signature and parsed the body: the route reads the typed
 * delivery from the request. `$delivery->payload` is the decoded body, `$delivery->status` and
 * `$delivery->reason` are its strings, and `statusCase()` / `reasonCase()` give the enums (null for a
 * value this SDK version does not know yet). A body that is signed but is not a ProofAge webhook
 * never gets here: the middleware answers 400 INVALID_PAYLOAD.
 *
 * Answer 2xx quickly; anything else (or a timeout) makes ProofAge retry the same delivery.
 */
class ProofAgeWebhookController
{
    public function handle(Request $request): JsonResponse
    {
        /** @var WebhookDelivery $delivery */
        $delivery = $request->attributes->get(VerifyWebhookSignature::DELIVERY);

        // A retried delivery carries the same id, so it is processed once. (Resending from the
        // console creates a new delivery with a new id; the handlers below are idempotent for
        // that case.)
        $deliveryId = (string) $delivery->deliveryId;
        $seenKey = "proofage-webhook-delivery:{$deliveryId}";

        if ($deliveryId !== '' && Cache::has($seenKey)) {
            return response()->json(['status' => 'duplicate']);
        }

        $payload = $delivery->payload;

        $user = isset($payload['external_id'])
            ? User::find($payload['external_id'])
            : null;

        if ($user === null) {
            Log::warning('ProofAge webhook for an unknown user', [
                'verification_id' => $delivery->verificationId,
                'external_id' => $payload['external_id'] ?? null,
            ]);
        } elseif (! $delivery->isDecision()) {
            // data.updated: a correction of document fields. The status is unchanged and nothing
            // was decided, so keep the decision as it is and refresh only what you store from `document`.
            $this->refreshDocumentFields($user, $payload);
        } else {
            $this->apply($user, $delivery);
        }

        if ($deliveryId !== '') {
            Cache::put($seenKey, true, now()->addDays(7));
        }

        return response()->json(['status' => 'received']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function refreshDocumentFields(User $user, array $payload): void
    {
        $fields = $payload['document']['fields'] ?? [];

        // Store only what you need, and only the names listed in `changed_fields` if you want to
        // touch just those. The body carries the person's name and birth date: do not log it.
        $user->forceFill([
            'proofage_document_number' => $fields['document_number'] ?? $user->proofage_document_number,
            'proofage_date_of_birth' => $fields['date_of_birth'] ?? $user->proofage_date_of_birth,
        ])->save();
    }

    private function apply(User $user, WebhookDelivery $delivery): void
    {
        $payload = $delivery->payload;

        // Deliveries can arrive out of order (a retry of an older one after a newer one):
        // never let an older decision overwrite a newer one.
        $decidedAt = Carbon::parse($payload['timestamp']);

        if ($user->proofage_decided_at !== null && $user->proofage_decided_at->gt($decidedAt)) {
            return;
        }

        $reason = $delivery->reasonCase();

        match ($delivery->statusCase()) {
            VerificationStatus::APPROVED => $user->markAgeVerified(),
            // $reason->scope() is 'aml' for a blocklist match; $reason->outcome() says declined or resubmission.
            // A reason this SDK version does not know has no case: fall back to the code's prefix.
            VerificationStatus::DECLINED => ($reason?->scope() === 'aml' || str_starts_with((string) $delivery->reason, 'aml.'))
                ? $user->blockForBlocklistMatch($delivery->reason)
                : $user->markAgeVerificationFailed($delivery->reason),
            // The person can try again on the same verification link.
            VerificationStatus::RESUBMISSION_REQUESTED => $user->askToRetryVerification($delivery->reason),
            // A person at ProofAge will decide; another webhook follows.
            VerificationStatus::REVIEW => $user->markAgeVerificationPending(),
            VerificationStatus::ABANDONED, VerificationStatus::EXPIRED => $user->clearAgeVerification(),
            default => Log::warning('Unhandled ProofAge status', ['status' => $delivery->status]),
        };

        if (($payload['duplicate_detected'] ?? false) === true) {
            Log::notice('ProofAge found the same face on another account', [
                'verification_id' => $delivery->verificationId,
                'duplicate_count' => $payload['duplicate_count'],
                'duplicate_of_external_id' => $payload['duplicate_of']['external_id'] ?? null,
            ]);
        }

        $user->forceFill([
            'proofage_verification_id' => $delivery->verificationId,
            'proofage_status' => $delivery->status,
            'proofage_decided_at' => $decidedAt,
        ])->save();
    }
}
