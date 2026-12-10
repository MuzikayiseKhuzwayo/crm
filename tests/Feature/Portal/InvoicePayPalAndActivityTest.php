<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceSend;
use VentureDrake\LaravelCrm\Livewire\Settings\Integrations\PayPal\PayPalConnect;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\PayPalService;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    config([
        'laravel-crm.paypal.mode' => 'live',
        'laravel-crm.paypal.client_id' => 'test-client-id',
        'laravel-crm.paypal.client_secret' => 'test-client-secret',
        'laravel-crm.paypal.webhook_id' => 'WH-TEST-123',
    ]);
});

test('portal invoice with assigned payment_url links directly without creating a new PayPal order', function () {
    Http::fake();

    $invoice = Invoice::create([
        'invoice_id' => 'TFA-INV1006',
        'subtotal' => 550,
        'tax' => 0,
        'total' => 550,
        'amount_due' => 550,
        'currency' => 'USD',
        'payment_url' => 'https://www.paypal.com/ncp/payment/Q3UCE3EK575KC',
    ]);

    $showUrl = URL::temporarySignedRoute(
        'laravel-crm.portal.invoices.show',
        now()->addDays(7),
        ['invoice' => $invoice->external_id]
    );

    $this->get($showUrl)
        ->assertOk()
        ->assertSee('https://www.paypal.com/ncp/payment/Q3UCE3EK575KC', false)
        ->assertSee('Pay Now', false);

    $payUrl = URL::temporarySignedRoute(
        'laravel-crm.portal.invoices.pay',
        now()->addDays(7),
        ['invoice' => $invoice->external_id]
    );

    $this->post($payUrl)
        ->assertRedirect('https://www.paypal.com/ncp/payment/Q3UCE3EK575KC');

    Http::assertNothingSent();
});

test('portal invoice without payment_url creates a dynamic PayPal order and redirects to approve url', function () {
    Http::fake([
        'https://api-m.paypal.com/v1/oauth2/token' => Http::response([
            'access_token' => 'fake-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://api-m.paypal.com/v2/checkout/orders' => Http::response([
            'id' => 'ORDER-99999',
            'status' => 'CREATED',
            'links' => [
                ['rel' => 'approve', 'href' => 'https://www.paypal.com/checkoutnow?token=ORDER-99999'],
            ],
        ], 201),
    ]);

    $invoice = Invoice::create([
        'invoice_id' => 'TFA-INV2001',
        'reference' => 'Dynamic Retainer',
        'subtotal' => 450,
        'tax' => 0,
        'total' => 450,
        'amount_due' => 450,
        'currency' => 'USD',
    ]);

    $payUrl = URL::temporarySignedRoute(
        'laravel-crm.portal.invoices.pay',
        now()->addDays(7),
        ['invoice' => $invoice->external_id]
    );

    $this->post($payUrl)
        ->assertRedirect('https://www.paypal.com/checkoutnow?token=ORDER-99999');

    $invoice->refresh();
    expect($invoice->paypal_order_id)->toBe('ORDER-99999')
        ->and($invoice->payment_provider)->toBe('paypal');

    expect($invoice->notes()->count())->toBe(1);
    expect($invoice->activities()->count())->toBe(1);
});

test('paypal return captures order, marks invoice paid, and logs activity on invoice and person', function () {
    Http::fake([
        'https://api-m.paypal.com/v1/oauth2/token' => Http::response([
            'access_token' => 'fake-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://api-m.paypal.com/v2/checkout/orders/ORDER-12345/capture' => Http::response([
            'id' => 'ORDER-12345',
            'status' => 'COMPLETED',
            'payer' => [
                'email_address' => 'client@example.com',
                'name' => ['given_name' => 'Walid', 'surname' => 'Namro'],
            ],
            'purchase_units' => [
                [
                    'payments' => [
                        'captures' => [
                            [
                                'id' => 'CAP-77777',
                                'status' => 'COMPLETED',
                                'amount' => ['currency_code' => 'USD', 'value' => '550.00'],
                            ],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    $person = Person::create([
        'first_name' => 'Walid',
        'last_name' => 'Namro',
    ]);

    $invoice = Invoice::create([
        'invoice_id' => 'TFA-INV2002',
        'person_id' => $person->id,
        'subtotal' => 550,
        'tax' => 0,
        'total' => 550,
        'amount_due' => 550,
        'amount_paid' => 0,
        'currency' => 'USD',
        'paypal_order_id' => 'ORDER-12345',
    ]);

    $returnUrl = URL::temporarySignedRoute(
        'laravel-crm.portal.invoices.paypal-return',
        now()->addHours(2),
        ['invoice' => $invoice->external_id]
    ).'&token=ORDER-12345';

    $this->get($returnUrl)
        ->assertRedirect()
        ->assertSessionHas('payment_status', 'paid');

    $invoice->refresh();
    expect($invoice->fully_paid_at)->not->toBeNull()
        ->and($invoice->amount_due)->toBe(0)
        ->and($invoice->amount_paid)->toBe(55000)
        ->and($invoice->paypal_capture_id)->toBe('CAP-77777')
        ->and($invoice->payment_provider)->toBe('paypal');

    expect($invoice->notes()->count())->toBe(1);
    expect($invoice->notes()->first()->content)->toContain('CAP-77777')->toContain('client@example.com');
    expect($invoice->activities()->count())->toBe(1);
    expect($person->activities()->count())->toBe(1);
});

test('paypal webhook rejects invalid signature and idempotently marks invoice paid on valid capture', function () {
    Http::fake([
        'https://api-m.paypal.com/v1/oauth2/token' => Http::response([
            'access_token' => 'fake-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://api-m.paypal.com/v1/notifications/verify-webhook-signature' => Http::sequence()
            ->push(['verification_status' => 'FAILURE'], 200)
            ->push(['verification_status' => 'SUCCESS'], 200)
            ->push(['verification_status' => 'SUCCESS'], 200),
    ]);

    $invoice = Invoice::create([
        'invoice_id' => 'TFA-INV1006',
        'subtotal' => 550,
        'tax' => 0,
        'total' => 550,
        'amount_due' => 550,
        'amount_paid' => 0,
        'currency' => 'USD',
        'payment_url' => 'https://www.paypal.com/ncp/payment/Q3UCE3EK575KC',
    ]);

    $payload = [
        'id' => 'WH-EVENT-1',
        'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
        'resource' => [
            'id' => 'CAP-NCP-001',
            'amount' => ['currency_code' => 'USD', 'value' => '550.00'],
            'payer' => [
                'email_address' => 'walid.namro@gmail.com',
                'name' => ['given_name' => 'Walid', 'surname' => 'Namro'],
            ],
        ],
    ];

    $headers = [
        'PAYPAL-TRANSMISSION-ID' => 'trans-1',
        'PAYPAL-TRANSMISSION-TIME' => now()->toIso8601String(),
        'PAYPAL-CERT-URL' => 'https://api.paypal.com/cert.pem',
        'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
        'PAYPAL-TRANSMISSION-SIG' => 'sig-1',
    ];

    $this->postJson('/p/webhooks/paypal', $payload, $headers)->assertStatus(401);
    expect($invoice->fresh()->fully_paid_at)->toBeNull();

    $this->postJson('/p/webhooks/paypal', $payload, $headers)
        ->assertOk()
        ->assertJson(['status' => 'processed', 'invoice_id' => $invoice->invoice_id]);

    $invoice->refresh();
    expect($invoice->fully_paid_at)->not->toBeNull()
        ->and($invoice->amount_paid)->toBe(55000)
        ->and($invoice->amount_due)->toBe(0)
        ->and($invoice->paypal_capture_id)->toBe('CAP-NCP-001');

    // Duplicate webhook delivery must be idempotent
    $this->postJson('/p/webhooks/paypal', $payload, $headers)->assertOk();
    expect($invoice->fresh()->amount_paid)->toBe(55000);
    expect(Note::where('noteable_id', $invoice->id)->count())->toBe(1);
    expect(Activity::where('timelineable_id', $invoice->id)->count())->toBe(1);
});

test('sending an invoice records sent metadata and logs an activity on invoice and person', function () {
    Mail::fake();

    $fakePdf = new class
    {
        public function setOption(array $options): self
        {
            return $this;
        }

        public function loadView(string $view, array $data = []): self
        {
            return $this;
        }

        public function save(string $path): self
        {
            file_put_contents($path, '%PDF-1.4 fake');

            return $this;
        }
    };
    app()->instance('dompdf.wrapper', $fakePdf);

    $user = User::create([
        'name' => 'Muzi',
        'email' => 'muzi@techfusion-ventures.xyz',
        'password' => bcrypt('secret'),
        'crm_access' => 1,
    ]);
    $this->actingAs($user);

    Gate::before(fn () => true);

    $person = Person::create([
        'first_name' => 'Walid',
        'last_name' => 'Namro',
    ]);

    $invoice = Invoice::create([
        'invoice_id' => 'TFA-INV1007',
        'person_id' => $person->id,
        'subtotal' => 750,
        'tax' => 0,
        'total' => 750,
        'amount_due' => 750,
        'currency' => 'USD',
        'payment_url' => 'https://www.paypal.com/ncp/payment/XP84DPH2MYCT2',
    ]);

    Livewire::test(InvoiceSend::class, ['invoice' => $invoice])
        ->set('to', 'walid.namro@gmail.com')
        ->set('subject', 'Invoice TFA-INV1007')
        ->set('message', 'Please see attached [Online Invoice Link]')
        ->set('cc', true)
        ->call('send')
        ->assertDispatched('activity-logged')
        ->assertDispatched('refreshInvoice');

    $invoice->refresh();
    expect((int) $invoice->sent)->toBe(1)
        ->and($invoice->sent_to)->toBe('walid.namro@gmail.com')
        ->and($invoice->sent_cc)->toBe('muzi@techfusion-ventures.xyz')
        ->and($invoice->sent_by_user_id)->toBe($user->id)
        ->and($invoice->sent_at)->not->toBeNull();

    expect($invoice->notes()->count())->toBe(1);
    expect($invoice->notes()->first()->content)
        ->toContain('walid.namro@gmail.com')
        ->toContain('https://www.paypal.com/ncp/payment/XP84DPH2MYCT2');
    expect($invoice->activities()->count())->toBe(1);
    expect($person->activities()->count())->toBe(1);
});

test('paypal settings form encrypts secrets, overrides env config, and supports rotating secret alone', function () {
    Http::fake([
        'https://api-m.paypal.com/v1/oauth2/token' => Http::response([
            'access_token' => 'fresh-token',
            'expires_in' => 3600,
        ], 200),
        'https://api-m.paypal.com/v1/notifications/webhooks/*' => Http::response([
            'id' => 'WH-NEW-999',
            'url' => 'https://crm.techfusion-alchemy.xyz/p/webhooks/paypal',
            'event_types' => [['name' => 'PAYMENT.CAPTURE.COMPLETED']],
        ], 200),
    ]);

    $user = User::create([
        'name' => 'Muzi',
        'email' => 'admin@techfusion-ventures.xyz',
        'password' => bcrypt('secret'),
        'crm_access' => 1,
    ]);
    $this->actingAs($user);
    Gate::before(fn () => true);

    Livewire::test(PayPalConnect::class)
        ->set('mode', 'live')
        ->set('client_id_input', 'NEW-CLIENT-ID-1234')
        ->set('client_secret_input', 'NEW-SECRET-5678')
        ->set('webhook_id_input', 'WH-NEW-999')
        ->call('save')
        ->assertSet('client_id_input', null)
        ->assertSet('client_secret_input', null)
        ->assertSet('webhook_id_input', null)
        ->assertSet('verified', true)
        ->assertSet('stored_in_db', true)
        ->assertSet('client_secret_mask', '••••••••5678');

    $rawSecret = Setting::where('name', 'paypal_client_secret')->value('value');
    expect($rawSecret)->toStartWith(SettingService::ENCRYPTED_PREFIX)
        ->and($rawSecret)->not->toContain('NEW-SECRET-5678');

    $service = app(PayPalService::class);
    expect($service->clientId())->toBe('NEW-CLIENT-ID-1234')
        ->and($service->clientSecret())->toBe('NEW-SECRET-5678')
        ->and($service->webhookId())->toBe('WH-NEW-999');

    // Rotate only the client secret while leaving client ID & webhook ID blank
    Livewire::test(PayPalConnect::class)
        ->set('client_secret_input', 'ROTATED-SECRET-9999')
        ->call('save')
        ->assertSet('verified', true)
        ->assertSet('client_secret_mask', '••••••••9999');

    expect($service->clientId())->toBe('NEW-CLIENT-ID-1234')
        ->and($service->clientSecret())->toBe('ROTATED-SECRET-9999')
        ->and($service->webhookId())->toBe('WH-NEW-999');
});
