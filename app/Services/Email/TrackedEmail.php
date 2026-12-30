<?php

namespace App\Services\Email;

use App\Jobs\ProcessEmailDeliveries;
use App\Models\ActivationToken;
use App\Models\EmailDelivery;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;

class TrackedEmail
{
    public static function enqueue(string $recipient, ?Mailable $message, string $kind, array $context = []): EmailDelivery
    {
        $recipient = trim($recipient);
        $valid = filter_var($recipient, FILTER_VALIDATE_EMAIL) && strlen($recipient) <= 254;
        $eventKey = $context['event_key'] ?? null;
        unset($context['event_key']);

        $data = $context + [
            'kind' => $kind,
            'recipient' => substr($recipient, 0, 254),
            'payload' => $message ? serialize($message) : null,
            'status' => $valid ? 'pending' : 'failed',
            'available_at' => $valid ? now() : null,
        ];

        $delivery = $eventKey
            ? EmailDelivery::firstOrCreate([
                'deduplication_key' => hash('sha256', $kind.'|'.$eventKey.'|'.strtolower($recipient)),
            ], $data)
            : EmailDelivery::create($data);

        if ($delivery->wasRecentlyCreated) {
            if (! $valid) {
                $delivery->attempts()->create([
                    'recipient' => $delivery->recipient,
                    'provider' => 'local',
                    'status' => 'failed',
                    'error' => 'Indirizzo email non valido.',
                ]);
            } elseif (! $delivery->import_id) {
                self::wake();
            }
        }

        return $delivery;
    }

    public static function ticket(string $recipient, Mailable $message, \App\Models\Ticket $ticket, string $kind, ?int $sourceId, bool $companyVisible = false, ?string $eventKey = null): EmailDelivery
    {
        return self::enqueue($recipient, $message, $kind, [
            'ticket_id' => $ticket->id,
            'company_id' => $ticket->company_id,
            'source_id' => $sourceId,
            'company_visible' => $companyVisible,
            'event_key' => $eventKey ?? $sourceId,
        ]);
    }

    public static function invitation(User $user, ActivationToken $token, ?int $companyId, ?string $importId = null, ?int $actorId = null): EmailDelivery
    {
        return self::enqueue($user->email, null, 'welcome', [
            'source_id' => $user->id,
            'user_id' => $user->id,
            'company_id' => $companyId,
            'company_visible' => ! $user->is_admin,
            'activation_token_id' => $token->id,
            'import_id' => $importId,
            'requested_by' => $actorId,
            'priority' => $importId ? 20 : 10,
            'event_key' => $token->id,
        ]);
    }

    public static function wake(): void
    {
        // The durable record is the source of truth if Redis or the queue is temporarily unavailable.
        DB::afterCommit(function () {
            rescue(function () {
                ProcessEmailDeliveries::dispatch();
            });
        });
    }

    public static function canResend(EmailDelivery $delivery): bool
    {
        if (! in_array($delivery->status, EmailDelivery::FAILED, true) ||
            in_array($delivery->kind, ['password_reset', 'verification'], true) ||
            ($delivery->expires_at && $delivery->expires_at->isPast())) {
            return false;
        }

        return $delivery->kind === 'welcome' || $delivery->getRawOriginal('payload') !== null;
    }

    public function resend(EmailDelivery $delivery, User $actor, bool $wake = true): bool
    {
        return DB::transaction(function () use ($delivery, $actor, $wake) {
            $delivery = EmailDelivery::visibleTo($actor)->lockForUpdate()->findOrFail($delivery->id);
            if (! self::canResend($delivery)) {
                return false;
            }

            $recipient = $delivery->recipient;
            if ($delivery->kind === 'welcome') {
                $user = User::query()->lockForUpdate()->find($delivery->user_id);
                if (! $user || $user->is_deleted || $user->email_verified_at ||
                    (! $actor->is_admin && ($user->is_admin || ! $user->hasCompany($delivery->company_id)))) {
                    return false;
                }

                $recipient = trim($user->email);
                if (! filter_var($recipient, FILTER_VALIDATE_EMAIL) || strlen($recipient) > 254) {
                    return false;
                }

            } elseif (isset(ReportEmail::MODELS[$delivery->kind])) {
                $recipient = ReportEmail::currentRecipient($delivery);
                if (! $recipient || ! filter_var($recipient, FILTER_VALIDATE_EMAIL) || strlen($recipient) > 254) {
                    return false;
                }
            }

            if ($delivery->status === 'bounced' && strcasecmp($recipient, $delivery->recipient) === 0 &&
                $delivery->attempts()->whereKey($delivery->current_attempt_id)->first()?->error_code === 'hard_bounce') {
                return false;
            }

            if ($delivery->kind === 'welcome') {
                $token = ActivationToken::find($delivery->activation_token_id);
                if (! $token || $token->used || strcasecmp($recipient, $delivery->recipient) !== 0) {
                    $delivery->activation_token_id = ActivationToken::create([
                        'uid' => $user->id,
                        'token' => \Illuminate\Support\Str::random(48),
                    ])->id;
                    ActivationToken::where('uid', $user->id)->where('id', '!=', $delivery->activation_token_id)->update(['used' => true]);
                }
            }

            $delivery->update([
                'recipient' => $recipient,
                'status' => 'pending',
                'available_at' => now(),
                'automatic_attempts' => 0,
                'current_attempt_id' => null,
                'requested_by' => $actor->id,
            ]);

            if ($wake) {
                self::wake();
            }

            return true;
        });
    }
}
