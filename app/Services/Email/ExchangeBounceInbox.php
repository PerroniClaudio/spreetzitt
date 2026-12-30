<?php

namespace App\Services\Email;

use App\Models\EmailDelivery;
use App\Models\EmailDeliveryAttempt;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class ExchangeBounceInbox
{
    private const UNCONFIRMED = ['sending', 'accepted', 'uncertain'];

    private const SMTP_PROVIDERS = ['smtp', 'exchange', 'outlook'];

    private const MIME_LIMIT = 1024 * 1024;

    private const MAX_PAGES = 6;

    public static function isConfigured(): bool
    {
        $settings = config('email_delivery.exchange_bounce');
        $mailbox = (string) ($settings['mailbox'] ?? '');

        return Str::isUuid((string) ($settings['tenant_id'] ?? '')) &&
            Str::isUuid((string) ($settings['client_id'] ?? '')) &&
            trim((string) ($settings['client_secret'] ?? '')) !== '' &&
            (Str::isUuid($mailbox) || filter_var($mailbox, FILTER_VALIDATE_EMAIL) !== false);
    }

    public function sync(): int
    {
        if (! self::isConfigured()) {
            return 0;
        }

        $settings = config('email_delivery.exchange_bounce');
        $tenant = strtolower($settings['tenant_id']);
        $mailbox = strtolower($settings['mailbox']);
        $inboxKey = hash('sha256', "$tenant:".strtolower($settings['client_id']).":$mailbox");
        $key = 'exchange-bounce:'.$inboxKey;
        $cache = Cache::store(config('email_delivery.cache_store'));
        $lock = $cache->lock($key.':sync', 180);

        if ($cache->has($key.':pause') || ! $lock->get()) {
            return 0;
        }

        $updated = 0;
        try {
            $response = $this->request()->asForm()->post("https://login.microsoftonline.com/$tenant/oauth2/v2.0/token", [
                'client_id' => $settings['client_id'],
                'client_secret' => $settings['client_secret'],
                'grant_type' => 'client_credentials',
                'scope' => 'https://graph.microsoft.com/.default',
            ]);
            $token = $response->json('access_token');
            if (! $response->ok() || ! is_string($token) || $token === '') {
                $this->pause($key, $response);

                return 0;
            }

            $deadline = microtime(true) + 35;
            for ($page = 0; $page < self::MAX_PAGES && microtime(true) < $deadline; $page++) {
                [$count, $more] = $this->readPage($inboxKey, $key, $mailbox, $token);
                $updated += $count;
                if (! $more) {
                    break;
                }
            }
        } catch (ConnectionException) {
            $this->pause($key);
        } finally {
            $lock->release();
        }

        return $updated;
    }

    /** @return array{int, bool} Number of recorded bounces and whether another page is waiting. */
    private function readPage(string $inboxKey, string $key, string $mailbox, string $token): array
    {
        $mailboxUrl = 'https://graph.microsoft.com/v1.0/users/'.rawurlencode($mailbox);
        $endpoint = $mailboxUrl.'/mailFolders/inbox/messages/delta';
        $cursor = DB::table('exchange_bounce_inboxes')->where('inbox_key', $inboxKey)->value('cursor');

        $request = $this->request()->withToken($token)->withHeaders([
            'Prefer' => 'odata.maxpagesize=5, IdType="ImmutableId"',
        ]);
        if ($this->isCursor($cursor, $endpoint)) {
            $response = $request->get($cursor);
        } else {
            $response = $request->get($endpoint, [
                '$select' => 'id,receivedDateTime',
                '$filter' => 'receivedDateTime ge '.now()->subDays(7)->utc()->toIso8601ZuluString(),
                'changeType' => 'created',
            ]);
        }

        $body = $response->json();
        $errorCode = $body['error']['code'] ?? null;
        if ($cursor !== null && ($response->status() === 410 ||
            ($response->clientError() && is_string($errorCode) && strcasecmp($errorCode, 'SyncStateNotFound') === 0))) {
            DB::table('exchange_bounce_inboxes')->where('inbox_key', $inboxKey)->delete();

            return [0, false];
        }

        $more = isset($body['@odata.nextLink']);
        $next = $body['@odata.nextLink'] ?? $body['@odata.deltaLink'] ?? null;
        if (! $response->ok() || ! is_array($body['value'] ?? null) || ! $this->isCursor($next, $endpoint)) {
            $this->pause($key, $response);

            return [0, false];
        }

        $updated = 0;
        foreach ($body['value'] as $entry) {
            if (! is_string($entry['id'] ?? null) || $entry['id'] === '' || isset($entry['@removed'])) {
                continue;
            }

            $received = $this->receivedAt($entry['receivedDateTime'] ?? null);
            if ($received === null) {
                continue;
            }

            $response = $this->request()->withToken($token)->accept('*/*')
                ->withHeaders(['Prefer' => 'IdType="ImmutableId"'])
                ->withOptions(['stream' => true, 'read_timeout' => 3])
                ->get($mailboxUrl.'/messages/'.rawurlencode($entry['id']).'/$value');

            $stream = $response->toPsrResponse()->getBody();
            try {
                if ($response->status() === 404) {
                    continue;
                }
                if (! $response->ok()) {
                    $this->pause($key, $response);

                    return [$updated, false];
                }

                $mime = '';
                $deadline = microtime(true) + 5;
                while (! $stream->eof() && strlen($mime) < self::MIME_LIMIT) {
                    $chunk = $stream->read(min(8192, self::MIME_LIMIT - strlen($mime)));
                    if ($chunk === '' || microtime(true) >= $deadline) {
                        throw new RuntimeException('Incomplete Exchange MIME response.');
                    }
                    $mime .= $chunk;
                }
            } catch (RuntimeException) {
                $this->pause($key);

                return [$updated, false];
            } finally {
                $stream->close();
            }

            $report = DeliveryStatusNotification::parse($mime);
            if ($report !== null) {
                foreach ($report['failures'] as $recipient => $status) {
                    $updated += (int) $this->recordBounce($report['message_id'], $recipient, $status, $received);
                }
            }
        }

        DB::table('exchange_bounce_inboxes')->updateOrInsert(['inbox_key' => $inboxKey], ['cursor' => $next]);

        return [$updated, $more];
    }

    private function isCursor(mixed $url, string $endpoint): bool
    {
        if (! is_string($url) || strlen($url) > 16000) {
            return false;
        }

        $parts = parse_url($url);

        return ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === 'graph.microsoft.com' &&
            ! isset($parts['port']) && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment']) &&
            isset($parts['query']) && isset($parts['path']) &&
            strcasecmp(rawurldecode($parts['path']), rawurldecode(parse_url($endpoint, PHP_URL_PATH))) === 0;
    }

    private function receivedAt(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z$/D', $value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function recordBounce(string $messageId, string $recipient, string $status, Carbon $received): bool
    {
        $ids = [$messageId, '<'.$messageId.'>'];
        $candidate = EmailDeliveryAttempt::query()->whereIn('message_id', $ids)
            ->whereIn('provider', self::SMTP_PROVIDERS)->whereIn('status', self::UNCONFIRMED)
            ->whereNull('resolved_at')->whereRaw('LOWER(recipient) = ?', [$recipient])
            ->get()->first(fn (EmailDeliveryAttempt $attempt) => in_array($attempt->message_id, $ids, true) &&
                strcasecmp($attempt->recipient, $recipient) === 0);

        if (! $candidate) {
            return false;
        }

        return DB::transaction(function () use ($candidate, $status, $received) {
            $delivery = EmailDelivery::query()->lockForUpdate()->find($candidate->email_delivery_id);
            if (! $delivery || $delivery->current_attempt_id !== $candidate->id ||
                ! in_array($delivery->status, self::UNCONFIRMED, true) || $delivery->recipient !== $candidate->recipient) {
                return false;
            }

            $attempt = $delivery->attempts()->lockForUpdate()->find($candidate->id);
            if (! $attempt || $attempt->resolved_at || ! in_array($attempt->status, self::UNCONFIRMED, true) ||
                $attempt->provider !== $candidate->provider || $attempt->message_id !== $candidate->message_id ||
                $attempt->recipient !== $candidate->recipient || $received->lt($attempt->created_at->copy()->subMinute())) {
                return false;
            }

            $hardBounce = in_array($status, ['5.1.1', '5.1.10'], true);
            $attempt->update([
                'status' => 'bounced',
                'error_code' => $hardBounce ? 'hard_bounce' : 'exchange_ndr_'.$status,
                'error' => $hardBounce
                    ? "La notifica di mancato recapito segnala che l’indirizzo non esiste ($status)."
                    : "La notifica di mancato recapito segnala un errore definitivo ($status).",
                'provider_event_at' => $received->copy()->setTimezone(config('app.timezone')),
            ]);
            $delivery->update(['status' => 'bounced', 'available_at' => null] +
                (in_array($delivery->kind, ['password_reset', 'verification'], true) ? ['payload' => null] : []));
            ReportEmail::updateLegacyStatus($delivery);

            return true;
        });
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(3)->timeout(5)->withoutRedirecting();
    }

    private function pause(string $key, ?Response $response = null): void
    {
        $retryAfter = $response?->header('Retry-After');
        $delay = is_numeric($retryAfter) ? (int) $retryAfter : 300;
        if ($retryAfter && ! is_numeric($retryAfter) && ($timestamp = strtotime($retryAfter)) !== false) {
            $delay = $timestamp - time();
        }

        Cache::store(config('email_delivery.cache_store'))->put($key.':pause', true, max(60, $delay));
        Log::warning('Exchange bounce inbox temporarily unavailable', ['http_status' => $response?->status()]);
    }
}
