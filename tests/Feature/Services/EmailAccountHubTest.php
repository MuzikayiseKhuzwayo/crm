<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use VentureDrake\LaravelCrm\Jobs\SendEmailCampaignRecipient;
use VentureDrake\LaravelCrm\Mail\EmailCampaignMessage;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Services\EmailAccountMailerService;
use VentureDrake\LaravelCrm\Services\EmailAccountSelectorService;
use VentureDrake\LaravelCrm\Services\EmailCrossWarmupService;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;

beforeEach(function () {
    Cache::flush();
});

test('selector rotates round-robin across active under-cap accounts and skips capped or inactive ones', function () {
    $a = EmailAccount::create([
        'name' => 'Inbox A',
        'from_email' => 'a@example.com',
        'driver' => 'resend',
        'daily_limit' => 2,
        'is_active' => true,
    ]);
    $b = EmailAccount::create([
        'name' => 'Inbox B',
        'from_email' => 'b@example.com',
        'driver' => 'resend',
        'daily_limit' => 1,
        'sent_today' => 1,
        'sent_today_date' => now()->toDateString(),
        'is_active' => true,
    ]);
    $c = EmailAccount::create([
        'name' => 'Inbox C',
        'from_email' => 'c@example.com',
        'driver' => 'resend',
        'daily_limit' => 2,
        'is_active' => true,
    ]);
    EmailAccount::create([
        'name' => 'Inbox Paused',
        'from_email' => 'paused@example.com',
        'driver' => 'resend',
        'daily_limit' => 50,
        'is_active' => false,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Rotated Campaign',
        'subject' => 'Hello',
        'body' => '<p>Body</p>',
        'rotation_enabled' => true,
    ]);

    $selector = new EmailAccountSelectorService;

    $pick1 = $selector->selectForCampaign($campaign);
    $pick2 = $selector->selectForCampaign($campaign);
    $pick3 = $selector->selectForCampaign($campaign);

    expect($pick1->id)->toBe($a->id)
        ->and($pick2->id)->toBe($c->id)
        ->and($pick3->id)->toBe($a->id);
});

test('selector returns pinned account until daily cap is reached', function () {
    $pinned = EmailAccount::create([
        'name' => 'Pinned',
        'from_email' => 'pinned@example.com',
        'driver' => 'resend',
        'daily_limit' => 1,
        'is_active' => true,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Pinned Campaign',
        'subject' => 'Hello',
        'body' => '<p>Body</p>',
        'email_account_id' => $pinned->id,
        'rotation_enabled' => false,
    ]);

    $selector = new EmailAccountSelectorService;

    expect($selector->selectForCampaign($campaign)?->id)->toBe($pinned->id);

    $pinned->recordSend();

    expect($selector->selectForCampaign($campaign))->toBeNull();
});

test('mailer service dispatches via resend, postmark, mailgun, brevo, and ses without mutating global mail config', function () {
    config(['mail.default' => 'log', 'mail.from.address' => 'global@example.com']);

    Http::fake([
        'https://api.resend.com/emails' => Http::response(['id' => 're_123'], 200),
        'https://api.postmarkapp.com/email' => Http::response(['MessageID' => 'pm_123'], 200),
        'https://api.eu.mailgun.net/v3/mg.example.com/messages' => Http::response(['id' => 'mg_123'], 200),
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => 'br_123'], 200),
        'https://email.us-west-2.amazonaws.com/v2/email/outbound-emails' => Http::response(['MessageId' => 'ses_123'], 200),
    ]);

    $mailer = new EmailAccountMailerService;

    $accounts = [
        EmailAccount::create([
            'name' => 'Resend',
            'from_email' => 'resend@example.com',
            'from_name' => 'Resend Sender',
            'reply_to' => 'reply@example.com',
            'driver' => 'resend',
            'credentials' => ['api_key' => 're_test_1234'],
        ]),
        EmailAccount::create([
            'name' => 'Postmark',
            'from_email' => 'postmark@example.com',
            'driver' => 'postmark',
            'credentials' => ['server_token' => 'pm_test_1234', 'message_stream' => 'outbound'],
        ]),
        EmailAccount::create([
            'name' => 'Mailgun',
            'from_email' => 'mailgun@example.com',
            'driver' => 'mailgun',
            'credentials' => ['api_key' => 'mg_test_1234', 'domain' => 'mg.example.com', 'region' => 'eu'],
        ]),
        EmailAccount::create([
            'name' => 'Brevo',
            'from_email' => 'brevo@example.com',
            'driver' => 'brevo',
            'credentials' => ['api_key' => 'xkeysib-1234'],
        ]),
        EmailAccount::create([
            'name' => 'SES',
            'from_email' => 'ses@example.com',
            'driver' => 'ses',
            'credentials' => [
                'access_key_id' => 'AKIAEXAMPLE1234',
                'secret_access_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
                'region' => 'us-west-2',
            ],
        ]),
    ];

    foreach ($accounts as $account) {
        $result = $mailer->sendTest($account, 'target@example.com');
        expect($result['ok'])->toBeTrue();
        expect($account->fresh()->last_verified_at)->not->toBeNull();
        expect($account->fresh()->last_error)->toBeNull();
    }

    Http::assertSentCount(5);
    expect(config('mail.default'))->toBe('log')
        ->and(config('mail.from.address'))->toBe('global@example.com');
});

test('mailer service verify records success and errors cleanly', function () {
    Http::fake([
        'https://api.resend.com/domains' => Http::sequence()
            ->push(['data' => []], 200)
            ->push(['message' => 'Invalid API key'], 401),
    ]);

    $account = EmailAccount::create([
        'name' => 'Resend Verify',
        'from_email' => 'verify@example.com',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_key_1234'],
    ]);

    $mailer = new EmailAccountMailerService;

    $ok = $mailer->verify($account);
    expect($ok['ok'])->toBeTrue()
        ->and($account->fresh()->last_verified_at)->not->toBeNull()
        ->and($account->fresh()->last_error)->toBeNull();

    $fail = $mailer->verify($account);
    expect($fail['ok'])->toBeFalse()
        ->and($account->fresh()->last_error)->toContain('401');
});

test('mailer service sends via isolated smtp transport without touching global mail config', function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'global@example.com']);

    $captured = [];
    $fakeTransport = new class($captured) implements TransportInterface
    {
        public array $messages;

        public function __construct(array &$captured)
        {
            $this->messages = &$captured;
        }

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            $this->messages[] = $message->toString();

            return new SentMessage($message, $envelope ?? Envelope::create($message));
        }

        public function __toString(): string
        {
            return 'fake-smtp';
        }
    };

    $account = EmailAccount::create([
        'name' => 'Isolated SMTP',
        'from_email' => 'smtp@example.com',
        'from_name' => 'SMTP Sender',
        'reply_to' => 'reply-smtp@example.com',
        'driver' => 'smtp',
        'credentials' => [
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'smtp@example.com',
            'password' => 'secret-pass',
        ],
    ]);

    $mailer = (new EmailAccountMailerService)->setSmtpTransportFactory(fn () => $fakeTransport);
    $result = $mailer->sendTest($account, 'dest@example.com');

    expect($result['ok'])->toBeTrue()
        ->and($captured)->toHaveCount(1)
        ->and($captured[0])->toContain('smtp@example.com')
        ->and($captured[0])->toContain('reply-smtp@example.com')
        ->and(config('mail.default'))->toBe('array')
        ->and(config('mail.from.address'))->toBe('global@example.com');
});

test('send job dispatches via connected account, rotates, records email_account_id, and increments sent_today', function () {
    Http::fake([
        'https://api.resend.com/emails' => Http::response(['id' => 're_ok'], 200),
    ]);

    $a = EmailAccount::create([
        'name' => 'Inbox 1',
        'from_email' => 'one@example.com',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_one_1111'],
        'daily_limit' => 5,
        'is_active' => true,
    ]);

    $b = EmailAccount::create([
        'name' => 'Inbox 2',
        'from_email' => 'two@example.com',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_two_2222'],
        'daily_limit' => 5,
        'is_active' => true,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Rotated Launch',
        'subject' => 'Launch Day',
        'body' => '<p>Hello {email}</p>',
        'rotation_enabled' => true,
    ]);

    $r1 = EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'address' => 'first@prospect.test',
        'tracking_token' => 'tok1',
        'status' => 'pending',
    ]);
    $r2 = EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'address' => 'second@prospect.test',
        'tracking_token' => 'tok2',
        'status' => 'pending',
    ]);

    (new SendEmailCampaignRecipient($r1))->handle();
    (new SendEmailCampaignRecipient($r2))->handle();

    expect($r1->fresh()->status)->toBe('sent')
        ->and($r1->fresh()->email_account_id)->toBe($a->id)
        ->and($r2->fresh()->status)->toBe('sent')
        ->and($r2->fresh()->email_account_id)->toBe($b->id)
        ->and($a->fresh()->sent_today)->toBe(1)
        ->and($b->fresh()->sent_today)->toBe(1);

    Http::assertSentCount(2);
});

test('send job respects daily cap exhaustion without falling back to global mail when account is explicitly configured', function () {
    Mail::fake();
    Http::fake();

    $account = EmailAccount::create([
        'name' => 'Full Inbox',
        'from_email' => 'full@example.com',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_full_1111'],
        'daily_limit' => 1,
        'sent_today' => 1,
        'sent_today_date' => now()->toDateString(),
        'is_active' => true,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Capped Campaign',
        'subject' => 'Subject',
        'body' => '<p>Body</p>',
        'email_account_id' => $account->id,
    ]);

    $recipient = EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'address' => 'blocked@prospect.test',
        'tracking_token' => 'tok-cap',
        'status' => 'pending',
    ]);

    (new SendEmailCampaignRecipient($recipient))->handle();

    expect($recipient->fresh()->status)->toBe('pending')
        ->and($recipient->fresh()->email_account_id)->toBeNull()
        ->and($recipient->fresh()->error)->toContain('Daily sending limit');

    Mail::assertNothingSent();
    Http::assertNothingSent();
});

test('send job falls back to default Laravel Mail when no EmailAccount exists', function () {
    Mail::fake();

    $campaign = EmailCampaign::create([
        'name' => 'Legacy Campaign',
        'subject' => 'Legacy Subject',
        'body' => '<p>Body</p>',
    ]);

    $recipient = EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'address' => 'legacy@prospect.test',
        'tracking_token' => 'tok-legacy',
        'status' => 'pending',
    ]);

    (new SendEmailCampaignRecipient($recipient))->handle();

    expect($recipient->fresh()->status)->toBe('sent')
        ->and($recipient->fresh()->email_account_id)->toBeNull();

    Mail::assertSent(EmailCampaignMessage::class, function ($mail) {
        return $mail->hasTo('legacy@prospect.test');
    });
});

test('sendRaw over smtp attaches RFC-5322 Message-ID, In-Reply-To, and References as IdentificationHeaders', function () {
    $captured = [];
    $fakeTransport = new class($captured) implements TransportInterface
    {
        public array $messages;

        public function __construct(array &$captured)
        {
            $this->messages = &$captured;
        }

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            $this->messages[] = $message->toString();

            return new SentMessage($message, $envelope ?? Envelope::create($message));
        }

        public function __toString(): string
        {
            return 'fake-smtp';
        }
    };

    $account = EmailAccount::create([
        'name' => 'SMTP Headers',
        'from_email' => 'sender@techfusion-alchemy.xyz',
        'driver' => 'smtp',
        'credentials' => ['host' => 'smtp.example.com', 'port' => 587],
        'is_active' => true,
    ]);

    $mailer = (new EmailAccountMailerService)->setSmtpTransportFactory(fn () => $fakeTransport);

    $mailer->sendRaw(
        $account,
        'peer@dubstrata.com',
        'Re: Warmup check',
        '<p>Works well.</p>',
        'Works well.',
        [
            'X-CRM-Warmup' => '1',
            'Message-ID' => '<crm-warmup-reply-1@techfusion-alchemy.xyz>',
            'In-Reply-To' => '<crm-warmup-orig-1@dubstrata.com>',
            'References' => '<crm-warmup-root@dubstrata.com> <crm-warmup-orig-1@dubstrata.com>',
        ]
    );

    $unfolded = preg_replace("/\r\n[ \t]+/", ' ', $captured[0]);

    expect($captured)->toHaveCount(1)
        ->and($unfolded)->toContain('Message-ID: <crm-warmup-reply-1@techfusion-alchemy.xyz>')
        ->and($unfolded)->toContain('In-Reply-To: <crm-warmup-orig-1@dubstrata.com>')
        ->and($unfolded)->toContain('References: <crm-warmup-root@dubstrata.com> <crm-warmup-orig-1@dubstrata.com>')
        ->and($unfolded)->toContain('X-CRM-Warmup: 1');
});

test('cross-inbox warmup over smtp sends and replies without tripping the circuit breaker', function () {
    $captured = [];
    $fakeTransport = new class($captured) implements TransportInterface
    {
        public array $messages;

        public function __construct(array &$captured)
        {
            $this->messages = &$captured;
        }

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            $this->messages[] = $message->toString();

            return new SentMessage($message, $envelope ?? Envelope::create($message));
        }

        public function __toString(): string
        {
            return 'fake-smtp';
        }
    };

    $inboxA = EmailAccount::create([
        'name' => 'SMTP Inbox A',
        'from_email' => 'muzi@techfusion-alchemy.xyz',
        'driver' => 'smtp',
        'credentials' => ['host' => 'smtp.example.com', 'port' => 587],
        'daily_limit' => 50,
        'is_active' => true,
        'cross_warmup_enabled' => true,
        'cross_warmup_daily_target' => 5,
    ]);

    $inboxB = EmailAccount::create([
        'name' => 'SMTP Inbox B',
        'from_email' => 'muzi@dubstrata.com',
        'driver' => 'smtp',
        'credentials' => ['host' => 'smtp.example.com', 'port' => 587],
        'daily_limit' => 50,
        'is_active' => true,
        'cross_warmup_enabled' => true,
        'cross_warmup_daily_target' => 5,
    ]);

    $mailer = (new EmailAccountMailerService)->setSmtpTransportFactory(fn () => $fakeTransport);
    $warmup = new EmailCrossWarmupService($mailer, new EmailWarmupGovernor);

    $now = Carbon::parse('2026-12-12 08:00:00', 'UTC');
    $first = $warmup->runCycle(null, $now);

    expect($first['sent'])->toBe(2)
        ->and($first['failed'])->toBe(0);

    $second = $warmup->runCycle(null, $now->copy()->addHour());

    expect($second['replies_sent'])->toBe(2)
        ->and($second['failed'])->toBe(0)
        ->and($inboxA->fresh()->circuit_broken)->toBeFalse()
        ->and($inboxB->fresh()->circuit_broken)->toBeFalse()
        ->and($inboxA->fresh()->consecutive_failures)->toBe(0)
        ->and($inboxB->fresh()->consecutive_failures)->toBe(0)
        ->and(count($captured))->toBeGreaterThanOrEqual(4);
});
