<?php

namespace App\Services\Email;

use App\Mail\AccountNotificationMail;
use App\Mail\WelcomeEmail;
use App\Models\ActivationToken;
use App\Models\EmailDelivery;
use App\Models\EmailDeliveryAttempt;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

class EmailSender
{
    private const RETRY_DELAYS = [30, 60, 120, 300];

    public function processNext(): ?int
    {
        if (! EmailDelivery::ready()->exists()) {
            return $this->nextPendingDelay();
        }

        $mailerName = config('mail.default');
        $settings = config("mail.mailers.$mailerName", []);
        $provider = config('email_delivery.provider') ?: ($settings['transport'] ?? $mailerName);
        $smtp = ($settings['transport'] ?? null) === 'smtp';
        $account = config('email_delivery.smtp_account') ?: ($settings['username'] ?? $mailerName);
        $key = 'email-delivery:'.hash('sha256', strtolower($account));
        $cache = Cache::store(config('email_delivery.cache_store'));
        $lock = $cache->lock($key.':session', 75);

        if (! $lock->get()) {
            return 3;
        }

        try {
            $next = (float) $cache->get($key.':next', 0);
            if ($next > microtime(true)) {
                return (int) ceil($next - microtime(true));
            }

            $work = $this->claim($provider);
            if ($work) {
                [$delivery, $attempt] = $work;
                $limit = config('email_delivery.smtp_per_minute');
                $spacing = $smtp && $limit > 0 ? 60 / $limit : 0;
                if ($spacing) {
                    $cache->put($key.':next', microtime(true) + $spacing, 120);
                }

                $cooldown = $this->send($delivery, $attempt, $mailerName);
                $pause = max($spacing, $cooldown ?? 0);
                if ($pause) {
                    // Space sends from the end of the session as rendering and SMTP duration can vary.
                    $cache->put($key.':next', microtime(true) + $pause, (int) ceil($pause) + 60);
                }
            }

            return EmailDelivery::ready()->exists()
                ? max(0, (int) ceil($cache->get($key.':next', 0) - microtime(true)))
                : $this->nextPendingDelay();
        } finally {
            $lock->release();
        }
    }

    private function nextPendingDelay(): ?int
    {
        $at = EmailDelivery::whereIn('status', EmailDelivery::WAITING)->min('available_at');

        return $at ? max(0, \Illuminate\Support\Carbon::parse($at)->timestamp - time()) : null;
    }

    private function claim(string $provider): ?array
    {
        return DB::transaction(function () use ($provider) {
            $delivery = EmailDelivery::ready()
                ->orderBy('priority')->orderBy('available_at')->orderBy('id')
                ->lockForUpdate()->first();

            if (! $delivery) {
                return null;
            }

            if ($delivery->expires_at?->isPast()) {
                $delivery->update(['status' => 'cancelled', 'available_at' => null, 'payload' => null]);

                return null;
            }

            $attempt = $delivery->attempts()->create([
                'recipient' => $delivery->recipient,
                'provider' => $provider,
                'status' => 'sending',
                'requested_by' => $delivery->requested_by,
            ]);
            $delivery->update([
                'status' => 'sending',
                'current_attempt_id' => $attempt->id,
                'automatic_attempts' => $delivery->automatic_attempts + 1,
                'available_at' => null,
            ]);

            return [$delivery, $attempt];
        });
    }

    private function send(EmailDelivery $delivery, EmailDeliveryAttempt $attempt, string $mailerName): ?int
    {
        $transport = null;
        $status = 'accepted';
        $error = $code = $messageId = $retryDelay = $cooldown = null;
        $sending = false;

        try {
            $message = $this->message($delivery);
            $previousDelivery = $delivery->attempts()->where('status', 'delivered')
                ->where('recipient', $delivery->recipient)->first();
            if ($previousDelivery) {
                $status = 'delivered';
                $messageId = $previousDelivery->message_id;
            } elseif (! $message) {
                $status = 'cancelled';
                $error = 'Il messaggio o il destinatario non sono più disponibili.';
            } else {
                if (in_array(config("mail.mailers.$mailerName.transport"), ['failover', 'roundrobin'], true)) {
                    throw new \LogicException('Configure a direct mail transport for tracked email.');
                }

                $mailer = Mail::mailer($mailerName);
                $transport = $mailer->getSymfonyTransport();
                if ($transport instanceof SmtpTransport) {
                    $transport->getStream()->setTimeout(min(20, max(1, config('email_delivery.smtp_timeout'))));
                }

                $host = parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost';
                $messageId = $attempt->id.'@'.$host;
                $message->to($delivery->recipient)->withSymfonyMessage(function ($email) use ($attempt, $messageId) {
                    $email->getHeaders()->addIdHeader('Message-ID', $messageId);
                    if ($attempt->provider === 'mailjet') {
                        $email->getHeaders()->addTextHeader('X-MJ-CustomID', $attempt->id);
                    }
                });

                $attempt->update(['message_id' => $messageId]);
                $sending = true;
                $sent = $message->send($mailer);
                $messageId = $sent?->getMessageId() ?: $messageId;
                if (! $sent) {
                    $status = 'cancelled';
                    $error = 'Invio annullato dal mailer.';
                } elseif (in_array(config("mail.mailers.$mailerName.transport"), ['log', 'array'], true)) {
                    $status = 'simulated';
                }
            }
        } catch (ModelNotFoundException) {
            $status = 'cancelled';
            $error = 'Il contenuto originale non è più disponibile.';
        } catch (UnexpectedResponseException $exception) {
            $responseCode = (int) $exception->getCode();
            preg_match('/\b[245]\.\d{1,3}\.\d{1,3}\b/', $exception->getMessage(), $enhanced);
            $code = trim($responseCode.' '.($enhanced[0] ?? ''));
            if ($responseCode >= 400 && $responseCode < 500) {
                $error = $responseCode === 432 ? 'Limite di connessioni SMTP raggiunto.' : 'Rifiuto temporaneo del server SMTP.';
                $delay = self::RETRY_DELAYS[$delivery->automatic_attempts - 1] ?? null;
                if ($delay !== null) {
                    $retryDelay = $delay + random_int(0, 10);
                }
                $cooldown = $responseCode === 432 ? ($retryDelay ?? 60) : null;
                $status = $retryDelay ? 'retrying' : 'failed';
            } elseif ($responseCode >= 500 && $responseCode < 600) {
                $status = 'failed';
                $error = 'Rifiuto del server SMTP. Verificare destinatario e configurazione.';
            } else {
                $status = 'uncertain';
                $error = 'Risposta SMTP non riconosciuta. Verificare l’esito prima di reinviare.';
            }
        } catch (TransportExceptionInterface) {
            $status = 'uncertain';
            $error = 'Connessione interrotta o risposta incompleta. Verificare l’esito prima di reinviare.';
        } catch (Throwable $exception) {
            $status = $sending ? 'uncertain' : 'failed';
            $error = $sending ? 'Esito non rilevato. Verificare con il provider.' : 'Errore nella preparazione del messaggio.';
            logger()->error('Email preparation failed', ['delivery_id' => $delivery->id, 'exception_type' => $exception::class]);
        } finally {
            if ($transport instanceof SmtpTransport) {
                try {
                    $transport->stop();
                } finally {
                    Mail::purge($mailerName);
                }
            }
        }

        DB::transaction(function () use ($delivery, $attempt, $status, $error, $code, $messageId, $retryDelay) {
            $current = EmailDelivery::query()->lockForUpdate()->findOrFail($delivery->id);
            $result = EmailDeliveryAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            $result->message_id = $messageId;
            if ($result->status === 'sending') {
                $result->fill(['status' => $status, 'error' => $error, 'error_code' => $code]);
            }
            $result->save();

            if ($current->current_attempt_id === $result->id && $current->status === 'sending') {
                $current->update([
                    'status' => $result->status,
                    'available_at' => $result->status === 'retrying' ? now()->addSeconds($retryDelay) : null,
                ] + (in_array($current->kind, ['password_reset', 'verification'], true) &&
                    $result->status !== 'retrying' ? ['payload' => null] : []));
                ReportEmail::updateLegacyStatus($current);
            }
        });

        return $cooldown;
    }

    private function message(EmailDelivery $delivery): ?Mailable
    {

        if ($delivery->kind === 'welcome' && $delivery->activation_token_id) {
            $user = User::find($delivery->user_id);
            $token = ActivationToken::find($delivery->activation_token_id);
            if (! $user || $user->is_deleted || $user->email_verified_at || ! $token || $token->used ||
                (int) $token->uid !== $user->id || strcasecmp(trim($user->email), $delivery->recipient) !== 0) {
                return null;
            }

            return new WelcomeEmail($user, rtrim(config('app.frontend_url'), '/').'/support/set-password/'.$token->token);
        }

        if (isset(ReportEmail::MODELS[$delivery->kind]) && ! ReportEmail::canDeliver($delivery)) {
            return null;
        }

        $message = $delivery->payload ? unserialize($delivery->payload) : null;
        if ($message instanceof AccountNotificationMail &&
            ($message->user->is_deleted || strcasecmp($message->user->email, $delivery->recipient) !== 0 ||
            ($message->resetToken ? ! Password::tokenExists($message->user, $message->resetToken) : $message->user->hasVerifiedEmail()))) {
            return null;
        }

        return $message;
    }

    public function recover(): void
    {
        EmailDelivery::where('status', 'sending')->where('updated_at', '<', now()->subMinutes(3))
            ->eachById(function (EmailDelivery $delivery) {
                DB::transaction(function () use ($delivery) {
                    $delivery = EmailDelivery::where('status', 'sending')
                        ->where('updated_at', '<', now()->subMinutes(3))->lockForUpdate()->find($delivery->id);
                    if ($delivery) {
                        $delivery->attempts()->whereKey($delivery->current_attempt_id)->where('status', 'sending')
                            ->update(['status' => 'uncertain', 'error' => 'Il worker si è interrotto durante l’invio.']);
                        $delivery->update(['status' => 'uncertain']);
                        ReportEmail::updateLegacyStatus($delivery);
                    }
                });
            });

        if (EmailDelivery::ready()->exists()) {
            TrackedEmail::wake();
        }
    }
}
