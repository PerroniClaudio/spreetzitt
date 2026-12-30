<?php

use App\Jobs\ProcessEmailDeliveries;
use App\Mail\PlainTrackedEmail;
use App\Models\ActivationToken;
use App\Models\EmailDelivery;
use App\Models\EmailDeliveryAttempt;
use App\Models\User;
use App\Services\Email\EmailSender;
use App\Services\Email\ExchangeBounceInbox;
use App\Services\Email\TrackedEmail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\TestCase;

uses(TestCase::class);

class RecordingEmailTransport extends SmtpTransport
{
    public array $recipients = [];

    public ?int $failure = null;

    public bool $closed = false;

    protected function doSend(SentMessage $message): void
    {
        $this->closed = false;
        $this->recipients[] = $message->getEnvelope()->getRecipients()[0]->getAddress();

        if ($this->failure) {
            throw new UnexpectedResponseException('Temporary test failure', $this->failure);
        }
    }

    public function stop(): void
    {
        $this->closed = true;
        parent::stop();
    }
}

beforeEach(function () {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'email_delivery.cache_store' => 'array',
        'email_delivery.smtp_account' => 'smtp-test',
        'mail.default' => 'smtp',
        'mail.from.address' => 'sender@example.test',
    ]);

    foreach ([
        '2014_10_12_000000_create_users_table',
        '2014_10_12_100000_create_password_reset_tokens_table',
        '2023_10_04_135739_create_companies_table',
        '2023_12_19_104608_create_activation_tokens',
        '2025_06_25_000000_create_company_user_table',
        '2026_12_29_120000_create_email_deliveries',
        '2026_12_30_120000_create_exchange_bounce_inboxes',
    ] as $migration) {
        (require database_path("migrations/$migration.php"))->up();
    }

    Schema::table('users', function (Blueprint $table) {
        foreach (['is_admin', 'is_company_admin', 'is_deleted'] as $column) {
            $table->boolean($column)->default(false);
        }
        foreach (['surname', 'phone', 'city', 'zip_code', 'address'] as $column) {
            $table->string($column)->nullable();
        }
    });

    Queue::fake();
    $this->transport = new RecordingEmailTransport;
    Mail::extend('smtp', fn () => $this->transport);
});

function trackedEmailTestUser(string $email, array $attributes = []): User
{
    return User::create(['name' => 'Test', 'email' => $email, 'password' => 'password'] + $attributes);
}

function trackedEmailTestCompany(string $name): int
{
    return DB::table('companies')->insertGetId(['name' => $name, 'sla' => 'test']);
}

it('records each import invitation and wakes the existing queue once after commit', function () {
    Sanctum::actingAs(trackedEmailTestUser('admin@example.test', ['is_admin' => true]));
    $company = trackedEmailTestCompany('Test');
    $workbook = new Spreadsheet;
    $workbook->getActiveSheet()->fromArray([
        ['Nome', 'Cognome', 'Email *', 'Ruolo', 'Azienda'],
        ['A', 'Test', 'a@example.test', 'utente', $company],
        ['B', 'Test', 'b@example.test', 'utente', $company],
        ['A', 'Test', 'a@example.test', 'utente', $company],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'email-import-');
    try {
        (new Xlsx($workbook))->save($path);
        $batch = $this->postJson('/api/user/import', [
            'file' => new UploadedFile($path, 'users.xlsx', null, null, true),
        ])->assertOk()->assertJsonPath('import.created_count', 2)
            ->assertJsonPath('import.skipped_count', 1)->json('import.id');
    } finally {
        unlink($path);
    }

    $this->assertDatabaseCount('email_deliveries', 2);
    $this->getJson("/api/email-deliveries?import_id=$batch")->assertOk()
        ->assertJsonPath('counts.pending', 2)->assertJsonMissingPath('deliveries.data.0.payload');
    Queue::assertPushed(ProcessEmailDeliveries::class, 1);
});

it('applies the shared SMTP connection and pacing limits before sending', function () {
    $message = new PlainTrackedEmail('Test', 'Content');
    TrackedEmail::enqueue('bulk@example.test', $message, 'welcome', ['priority' => 20]);
    TrackedEmail::enqueue('urgent@example.test', $message, 'security_alert', ['priority' => 0]);

    $sender = app(EmailSender::class);
    $cache = Cache::store('array');
    $key = 'email-delivery:'.hash('sha256', 'smtp-test');
    $lock = $cache->lock($key.':session', 75);
    expect($lock->get())->toBeTrue();
    expect($sender->processNext())->toBeGreaterThan(0);
    expect($this->transport->recipients)->toBe([]);
    $lock->release();

    expect($sender->processNext())->toBeGreaterThan(0);
    expect($this->transport->recipients)->toBe(['urgent@example.test']);
    expect($this->transport->closed)->toBeTrue();
    expect($sender->processNext())->toBeGreaterThan(0);
    expect($this->transport->recipients)->toHaveCount(1);

    $cache->forget($key.':next');
    expect($sender->processNext())->toBeNull();
    expect($this->transport->recipients)->toBe(['urgent@example.test', 'bulk@example.test']);
    expect(EmailDelivery::where('status', 'accepted')->count())->toBe(2);
});

it('records a transient 432 and applies a shared cooldown before another recipient is attempted', function () {
    $first = TrackedEmail::enqueue('first@example.test', new PlainTrackedEmail('Q', 'A'), 'security_alert');
    $second = TrackedEmail::enqueue('second@example.test', new PlainTrackedEmail('Q', 'A'), 'security_alert');
    $this->transport->failure = 432;
    $sender = app(EmailSender::class);

    expect($sender->processNext())->toBeGreaterThan(25);
    expect($first->fresh()->status)->toBe('retrying');
    expect($first->attempts()->sole()->error_code)->toBe('432');
    expect($second->fresh()->status)->toBe('pending');
    $sender->processNext();
    expect($this->transport->recipients)->toBe(['first@example.test']);
});

it('retries only failed recipients and scopes the operation to the selected company', function () {
    $company = trackedEmailTestCompany('One');
    $other = trackedEmailTestCompany('Two');
    $actor = trackedEmailTestUser('company-admin@example.test', ['is_company_admin' => true]);
    $actor->companies()->attach($company);
    Sanctum::actingAs($actor);
    $message = new PlainTrackedEmail('Messaggio', 'Contenuto');
    $context = ['source_id' => 9, 'company_id' => $company, 'company_visible' => true];
    $accepted = TrackedEmail::enqueue('accepted@example.test', $message, 'ticket_message', $context);
    $failed = TrackedEmail::enqueue('failed@example.test', $message, 'ticket_message', $context);
    $waiting = TrackedEmail::enqueue('waiting@example.test', $message, 'ticket_message', $context);
    $foreign = TrackedEmail::enqueue('outside@example.test', $message, 'ticket_message', array_replace($context, ['company_id' => $other]));
    $accepted->update(['status' => 'accepted']);
    $failed->update(['status' => 'failed']);
    $foreign->update(['status' => 'failed']);

    $this->getJson("/api/email-deliveries/{$foreign->id}")->assertNotFound();
    $this->postJson('/api/email-deliveries/retry', ['kind' => 'ticket_message', 'source_id' => 9])
        ->assertAccepted()->assertJsonPath('queued', 1);
    $this->postJson('/api/email-deliveries/retry', ['ids' => [$accepted->id, $failed->id, $waiting->id, $foreign->id]])
        ->assertAccepted()->assertJsonPath('queued', 0);
    expect($accepted->fresh()->status)->toBe('accepted')
        ->and($failed->fresh()->status)->toBe('pending')
        ->and($waiting->fresh()->status)->toBe('pending')
        ->and($foreign->fresh()->status)->toBe('failed');
});

it('reissues an invitation to the corrected address and keeps the failed attempt', function () {
    $company = trackedEmailTestCompany('One');
    $user = trackedEmailTestUser('previous@example.test');
    $admin = trackedEmailTestUser('admin@example.test', ['is_admin' => true]);
    Sanctum::actingAs($admin);
    $token = ActivationToken::create(['token' => 'old-test-token', 'uid' => $user->id]);
    $invite = TrackedEmail::invitation($user, $token, $company);
    $attempt = $invite->attempts()->create([
        'recipient' => $user->email, 'provider' => 'mailjet', 'status' => 'bounced', 'error_code' => 'hard_bounce',
    ]);
    $invite->update(['status' => 'bounced', 'current_attempt_id' => $attempt->id]);
    $this->postJson('/api/email-deliveries/retry', ['ids' => [$invite->id]])
        ->assertAccepted()->assertJsonPath('queued', 0);

    $user->update(['email' => 'corrected@example.test']);
    $this->postJson('/api/email-deliveries/retry', ['ids' => [$invite->id]])
        ->assertAccepted()->assertJsonPath('queued', 1);
    app(EmailSender::class)->processNext();
    expect($this->transport->recipients)->toBe(['corrected@example.test'])
        ->and($token->fresh()->used)->toBeTruthy()
        ->and($invite->attempts()->count())->toBe(2);
});

it('correlates authenticated Mailjet delivery events without replacing a newer result', function () {
    config(['email_delivery.provider' => 'mailjet', 'email_delivery.mailjet_webhook_password' => 'test-webhook-key']);
    $delivery = TrackedEmail::enqueue('a@example.test', new PlainTrackedEmail('Test', 'Content'), 'security_alert');
    app(EmailSender::class)->processNext();
    $event = [
        'event' => 'sent',
        'time' => time(),
        'email' => $delivery->recipient,
        'CustomID' => $delivery->fresh()->current_attempt_id,
        'MessageID' => '19421777835146490',
    ];

    $this->postJson('/api/mailjet/events', [$event])->assertUnauthorized();
    $this->withBasicAuth('mailjet', 'test-webhook-key')->postJson('/api/mailjet/events', [$event])->assertOk();
    $event['event'] = 'bounce';
    $event['time']--;
    $this->withBasicAuth('mailjet', 'test-webhook-key')->postJson('/api/mailjet/events', [$event])->assertOk();
    expect($delivery->fresh()->status)->toBe('delivered')
        ->and($delivery->attempts()->sole()->provider_message_id)->toBe('19421777835146490');
});

it('does not enqueue email from a rolled-back operation', function () {
    DB::beginTransaction();
    TrackedEmail::enqueue('rolledback@example.test', new PlainTrackedEmail('Test', 'Content'), 'security_alert');
    Queue::assertNothingPushed();
    DB::rollBack();

    Queue::assertNothingPushed();
    $this->assertDatabaseCount('email_deliveries', 0);
});

it('sends a password notification through the same gate and removes its encrypted payload after sending', function () {
    $user = trackedEmailTestUser('reset@example.test');
    $token = Password::createToken($user);
    $user->sendPasswordResetNotification($token);
    $record = EmailDelivery::where('kind', 'password_reset')->sole();

    expect($record->getRawOriginal('payload'))->not->toContain($token)
        ->and(TrackedEmail::canResend($record))->toBeFalse();
    app(EmailSender::class)->processNext();

    expect($this->transport->recipients)->toBe(['reset@example.test'])
        ->and($record->fresh()->status)->toBe('accepted')
        ->and($record->fresh()->getRawOriginal('payload'))->toBeNull();
});

it('combines multiple origins and states with the ticket and company filters', function () {
    Sanctum::actingAs(trackedEmailTestUser('admin@example.test', ['is_admin' => true]));
    $company = trackedEmailTestCompany('One');
    $other = trackedEmailTestCompany('Two');
    $context = ['ticket_id' => 28, 'source_id' => 15, 'company_id' => $company];
    $message = new PlainTrackedEmail('Test', 'Content');

    $failed = TrackedEmail::enqueue('failed@example.test', $message, 'ticket_message', $context);
    $bounced = TrackedEmail::enqueue('bounced@example.test', $message, 'ticket_closed', $context);
    $accepted = TrackedEmail::enqueue('accepted@example.test', $message, 'ticket_message', $context);
    $update = TrackedEmail::enqueue('update@example.test', $message, 'ticket_update', $context);
    $otherTicket = TrackedEmail::enqueue('other-ticket@example.test', $message, 'ticket_message', array_replace($context, ['ticket_id' => 29]));
    $otherCompany = TrackedEmail::enqueue('other-company@example.test', $message, 'ticket_message', array_replace($context, ['company_id' => $other]));
    $failed->update(['status' => 'failed']);
    $bounced->update(['status' => 'bounced']);
    $accepted->update(['status' => 'accepted']);
    $update->update(['status' => 'failed']);
    $otherTicket->update(['status' => 'failed']);
    $otherCompany->update(['status' => 'failed']);

    $filters = [
        'kind' => ['ticket_message', 'ticket_closed'],
        'status' => ['failed', 'bounced'],
        'ticket_id' => 28,
        'company_id' => $company,
    ];

    $this->getJson('/api/email-deliveries?'.http_build_query($filters))
        ->assertOk()->assertJsonCount(2, 'deliveries.data')
        ->assertJsonPath('deliveries.data.0.id', $bounced->id)
        ->assertJsonPath('deliveries.data.1.id', $failed->id);
    $this->getJson('/api/email-deliveries?kind=ticket_update&status=failed&ticket_id=28')
        ->assertOk()->assertJsonCount(1, 'deliveries.data')->assertJsonPath('deliveries.data.0.id', $update->id);

    $this->postJson('/api/email-deliveries/retry', $filters + ['source_id' => 15])
        ->assertAccepted()->assertJsonPath('queued', 2);
    expect($accepted->fresh()->status)->toBe('accepted')
        ->and($update->fresh()->status)->toBe('failed')
        ->and($otherTicket->fresh()->status)->toBe('failed')
        ->and($otherCompany->fresh()->status)->toBe('failed');
});

function exchangeBounceTestAttempt(array $attributes = []): EmailDeliveryAttempt
{
    $attributes += [
        'message_id' => 'tracked@example.test',
        'recipient' => 'first@example.test',
        'status' => 'accepted',
        'provider' => 'smtp',
        'created_at' => now()->subMinutes(20),
    ];
    $delivery = EmailDelivery::create([
        'kind' => 'security_alert',
        'recipient' => $attributes['recipient'],
        'status' => $attributes['status'],
    ]);
    $attempt = $delivery->attempts()->create($attributes);
    $delivery->update(['current_attempt_id' => $attempt->id]);

    return $attempt;
}

function configureExchangeBounceTest(): string
{
    $mailbox = '685c527b-649d-4c7a-8fd5-49c19b3a5dbb';
    config(['email_delivery.exchange_bounce' => [
        'tenant_id' => 'debf8691-0602-4402-92e1-4f34b749dd65',
        'client_id' => '9c976671-f7a6-48f0-acad-7d04ab39c702',
        'client_secret' => 'test-only-secret',
        'mailbox' => $mailbox,
    ]]);

    return 'https://graph.microsoft.com/v1.0/users/'.$mailbox;
}

function exchangeBounceTestMime(string $messageId): string
{
    return str_replace("\n", "\r\n", <<<MIME
        Return-Path: <>
        Message-ID: <the-report@example.test>
        Content-Type: multipart/report; boundary="test-boundary";
          report-type=delivery-status

        --test-boundary
        Content-Type: text/plain

        Il recapito non è riuscito. Message-ID: <unrelated@example.test>
        --test-boundary
        Content-Type: message/delivery-status

        Reporting-MTA: dns; mail.example.test

        Original-Recipient: rfc822; FIRST@example.test
        Final-Recipient: rfc822; forwarded@example.test
        Action: failed
        Status: 5.1.10
        Diagnostic-Code: smtp; test-raw-diagnostic

        Final-Recipient: rfc822; second@example.test
        Action: delayed
        Status: 4.4.1

        Final-Recipient: rfc822; confirmed@example.test
        Action: failed
        Status: 5.1.1
        --test-boundary
        Content-Type: text/rfc822-headers

        Subject: Original message
        Message-ID: <$messageId>
        --test-boundary--
        MIME);
}

it('does not contact Graph for mailbox bounces when any setting is missing', function () {
    configureExchangeBounceTest();
    config(['email_delivery.exchange_bounce.mailbox' => '']);

    Http::fake();

    expect(app(ExchangeBounceInbox::class)->sync())->toBe(0);
    Http::assertNothingSent();
});

it('records only the exact pending SMTP recipient in an NDR and follows the mailbox cursor', function () {
    $mailbox = configureExchangeBounceTest();
    $delta = $mailbox.'/mailFolders/inbox/messages/delta';
    $attempt = exchangeBounceTestAttempt(['recipient' => 'First@example.test']);
    $other = exchangeBounceTestAttempt(['recipient' => 'second@example.test']);
    $forwarded = exchangeBounceTestAttempt(['recipient' => 'forwarded@example.test']);
    $manual = exchangeBounceTestAttempt(['recipient' => 'confirmed@example.test', 'status' => 'delivered', 'resolved_at' => now()]);
    $otherMessage = exchangeBounceTestAttempt(['message_id' => 'unrelated@example.test']);
    $mailjet = exchangeBounceTestAttempt(['provider' => 'mailjet']);

    Http::preventStrayRequests();
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-graph-token']),
        $delta.'?*' => fn (HttpRequest $request) => Http::response([
            'value' => [['id' => 'ndr-1', 'receivedDateTime' => now()->utc()->toIso8601ZuluString()]],
        ] + ($request->url() === $delta.'?$skiptoken=page2'
            ? ['@odata.deltaLink' => $delta.'?$deltatoken=next-run']
            : ['@odata.nextLink' => $delta.'?$skiptoken=page2'])),
        $mailbox.'/messages/ndr-1/$value' => fn () => Http::response(exchangeBounceTestMime($attempt->message_id)),
    ]);

    expect(app(ExchangeBounceInbox::class)->sync())->toBe(1);

    expect($attempt->fresh()->status)->toBe('bounced')
        ->and($attempt->fresh()->error_code)->toBe('hard_bounce')
        ->and($attempt->fresh()->error)->toContain('5.1.10')
        ->and($attempt->fresh()->error)->not->toContain('test-raw-diagnostic');
    $this->assertDatabaseHas('email_deliveries', ['id' => $attempt->email_delivery_id, 'status' => 'bounced']);
    expect($manual->fresh()->status)->toBe('delivered');
    foreach ([$other, $forwarded, $otherMessage, $mailjet] as $untouched) {
        expect($untouched->fresh()->status)->toBe('accepted');
    }

    expect(DB::table('exchange_bounce_inboxes')->value('cursor'))->toBe($delta.'?$deltatoken=next-run');
    Http::assertSent(fn (HttpRequest $request) => $request->url() === $delta.'?$skiptoken=page2');
    Http::assertSentCount(5);
});

it('keeps the previous cursor when Graph throttles a MIME request and resets an expired cursor', function (int $status, array $error) {
    $mailbox = configureExchangeBounceTest();
    $delta = $mailbox.'/mailFolders/inbox/messages/delta';
    $attempt = exchangeBounceTestAttempt();
    $cursor = $delta.'?$deltatoken=initial';

    Http::preventStrayRequests();
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-graph-token']),
        $cursor => Http::sequence()->push([
            'value' => [['id' => 'ndr-1', 'receivedDateTime' => now()->utc()->toIso8601ZuluString()]],
            '@odata.deltaLink' => $delta.'?$deltatoken=next',
        ])->push($error, $status),
        $delta.'?*' => Http::response(['value' => [], '@odata.deltaLink' => $cursor]),
        $mailbox.'/messages/ndr-1/$value' => Http::response([], 429, ['Retry-After' => '180']),
    ]);

    expect(app(ExchangeBounceInbox::class)->sync())->toBe(0)
        ->and(app(ExchangeBounceInbox::class)->sync())->toBe(0)
        ->and(DB::table('exchange_bounce_inboxes')->value('cursor'))->toBe($cursor)
        ->and($attempt->fresh()->status)->toBe('accepted');
    $this->travel(2)->minutes();
    expect(app(ExchangeBounceInbox::class)->sync())->toBe(0);
    Http::assertSentCount(5);

    $this->travel(2)->minutes();
    expect(app(ExchangeBounceInbox::class)->sync())->toBe(0)
        ->and(DB::table('exchange_bounce_inboxes')->value('cursor'))->toBeNull();
})->with([
    'expired with a 410' => [410, []],
    'expired with SyncStateNotFound' => [404, ['error' => ['code' => 'SyncStateNotFound']]],
]);

it('rejects a Graph cursor leading to a different mailbox', function () {
    $mailbox = configureExchangeBounceTest();
    $delta = $mailbox.'/mailFolders/inbox/messages/delta';
    $other = 'https://graph.microsoft.com/v1.0/users/another@example.test/mailFolders/inbox/messages/delta';

    Http::preventStrayRequests();
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-graph-token']),
        $delta.'?*' => Http::response(['value' => [], '@odata.nextLink' => $other.'?$skiptoken=page2']),
    ]);

    expect(app(ExchangeBounceInbox::class)->sync())->toBe(0)
        ->and(DB::table('exchange_bounce_inboxes')->value('cursor'))->toBeNull();
    Http::assertSentCount(2);
});

it('ignores normal mail and an NDR for a superseded SMTP attempt', function () {
    $mailbox = configureExchangeBounceTest();
    $delta = $mailbox.'/mailFolders/inbox/messages/delta';
    $old = exchangeBounceTestAttempt();
    $delivery = EmailDelivery::findOrFail($old->email_delivery_id);
    $current = $delivery->attempts()->create([
        'message_id' => 'current@example.test', 'recipient' => $old->recipient, 'provider' => 'smtp', 'status' => 'accepted',
    ]);
    $delivery->update(['current_attempt_id' => $current->id]);
    $received = now()->utc()->toIso8601ZuluString();

    Http::preventStrayRequests();
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-graph-token']),
        $delta.'?*' => Http::response([
            'value' => [
                ['id' => 'old', 'receivedDateTime' => $received],
                ['id' => 'forwarded', 'receivedDateTime' => $received],
            ],
            '@odata.deltaLink' => $delta.'?$deltatoken=next-run',
        ]),
        $mailbox.'/messages/old/$value' => Http::response(exchangeBounceTestMime($old->message_id)),
        $mailbox.'/messages/forwarded/$value' => Http::response("Content-Type: text/plain\r\n\r\n".exchangeBounceTestMime($current->message_id)),
    ]);

    expect(app(ExchangeBounceInbox::class)->sync())->toBe(0)
        ->and($old->fresh()->status)->toBe('accepted')
        ->and($current->fresh()->status)->toBe('accepted')
        ->and($delivery->fresh()->status)->toBe('accepted');
});
