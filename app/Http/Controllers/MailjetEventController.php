<?php

namespace App\Http\Controllers;

use App\Models\EmailDelivery;
use App\Models\EmailDeliveryAttempt;
use App\Services\Email\ReportEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MailjetEventController extends Controller
{
    public function __invoke(Request $request)
    {
        $secret = config('email_delivery.mailjet_webhook_password');
        abort_unless(is_string($secret) && $secret !== '', 404);
        abort_unless(hash_equals(config('email_delivery.mailjet_webhook_user'), (string) $request->getUser()) &&
            hash_equals($secret, (string) $request->getPassword()), 401);

        $events = json_decode($request->getContent(), true, 32, JSON_BIGINT_AS_STRING);
        abort_unless(is_array($events), 422);
        if (! array_is_list($events)) {
            $events = [$events];
        }

        foreach ($events as $event) {
            if (is_array($event)) {
                $this->handleEvent($event);
            }
        }

        return response()->json(['received' => true]);
    }

    private function handleEvent(array $event): void
    {
        $statuses = ['sent' => 'delivered', 'bounce' => 'bounced', 'blocked' => 'blocked'];
        $status = is_string($event['event'] ?? null) ? ($statuses[$event['event']] ?? null) : null;
        $attemptId = $event['CustomID'] ?? null;
        $recipient = $event['email'] ?? null;
        $timestamp = filter_var($event['time'] ?? null, FILTER_VALIDATE_INT);
        if (! $status || ! is_string($attemptId) || ! Str::isUuid($attemptId) || ! is_string($recipient) || ! $timestamp) {
            return;
        }

        $deliveryId = EmailDeliveryAttempt::whereKey($attemptId)->where('provider', 'mailjet')->value('email_delivery_id');
        if (! $deliveryId) {
            return;
        }

        DB::transaction(function () use ($event, $attemptId, $deliveryId, $timestamp, $status, $recipient) {
            $delivery = EmailDelivery::query()->lockForUpdate()->findOrFail($deliveryId);
            $attempt = EmailDeliveryAttempt::query()->lockForUpdate()->findOrFail($attemptId);
            $eventAt = Carbon::createFromTimestamp($timestamp);
            if (strcasecmp($attempt->recipient, $recipient) !== 0 ||
                ($attempt->provider_event_at && ($attempt->provider_event_at->gt($eventAt) ||
                ($attempt->provider_event_at->eq($eventAt) && $status === 'delivered')))) {
                return;
            }

            $providerMessageId = $event['MessageID'] ?? null;
            $attempt->update([
                'status' => $status,
                'provider_event_at' => $eventAt,
                'provider_message_id' => is_int($providerMessageId) || is_string($providerMessageId) ? substr((string) $providerMessageId, 0, 255) : null,
                'error_code' => $status === 'bounced' ? (($event['hard_bounce'] ?? false) === true ? 'hard_bounce' : 'soft_bounce') : null,
                'error' => match ($status) {
                    'bounced' => 'Mailjet ha segnalato un mancato recapito.',
                    'blocked' => 'Mailjet ha bloccato l’invio.',
                    default => null,
                },
            ]);

            $lateSuccess = ! $delivery->current_attempt_id && $delivery->status === 'pending' &&
                $status === 'delivered' && strcasecmp($recipient, $delivery->recipient) === 0;
            if ($delivery->current_attempt_id === $attempt->id || $lateSuccess) {
                $delivery->update(['status' => $status, 'available_at' => null, 'current_attempt_id' => $attempt->id]);
                ReportEmail::updateLegacyStatus($delivery);
            }
        });
    }
}
