<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Portal;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Throwable;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Services\PayPalService;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Support\InvoiceActivityLogger;
use VentureDrake\LaravelCrm\Support\PdfContactDetails;
use VentureDrake\LaravelCrm\Support\PdfLogo;
use VentureDrake\LaravelCrm\Support\PdfTemplateRegistry;
use VentureDrake\LaravelCrm\Support\PortalDocument;
use VentureDrake\LaravelCrm\Support\PortalLink;
use VentureDrake\LaravelCrm\Support\PortalTeam;

class InvoiceController extends Controller
{
    /**
     * @var SettingService
     */
    private $settingService;

    private PayPalService $payPalService;

    public function __construct(SettingService $settingService, PayPalService $payPalService)
    {
        $this->settingService = $settingService;
        $this->payPalService = $payPalService;
    }

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function show(Request $request, Invoice $invoice)
    {
        if (! $request->hasValidSignatureWhileIgnoring(['payment_cancelled', 'token', 'PayerID'])) {
            abort(401);
        }

        // Before any settings read. The portal is anonymous, so without this
        // the team scope stands down and the From block, ABN and logo come
        // from whichever tenant the database happened to list last. Pinning
        // the shared scoped service here corrects every reader below it,
        // PdfContactDetails and PdfLogo included.
        $this->settingService->forTeam(PortalTeam::forDocument($invoice));

        if ($invoice->person) {
            $email = $invoice->person->getPrimaryEmail();
            $phone = $invoice->person->getPrimaryPhone();
            $address = $invoice->person->getPrimaryAddress();
        }

        if ($invoice->organization) {
            $organization_address = $invoice->organization->getPrimaryAddress();
        }

        return view('laravel-crm::portal.invoices.show', [
            'invoice' => $invoice,
            // The page renders the record's chosen template, so the web view
            // and the Download button produce the same document. Kept as an
            // inline literal array — PdfViewDataContractTest statically reads
            // these keys and diffs them against the blades, and hiding them
            // behind a shared helper would drop that guardrail.
            'documentHtml' => PortalDocument::html(PdfTemplateRegistry::viewForModel('invoice', $invoice), [
                'invoice' => $invoice,
                'dateFormat' => app('laravel-crm.settings')->get('date_format', config('laravel-crm.date_format')),
                'taxName' => app('laravel-crm.settings')->get('tax_name', 'Tax'),
                'contactDetails' => PdfContactDetails::for('invoice'),
                'paymentInstructions' => app('laravel-crm.settings')->get('invoice_payment_instructions', null),
                'email' => $email ?? null,
                'phone' => $phone ?? null,
                'address' => $address ?? null,
                'organization_address' => $organization_address ?? null,
                'fromName' => app('laravel-crm.settings')->get('organization_name', null),
                // The raw `logo_file` setting rather than PdfLogo::fromSettings():
                // the templates fall back to asset('storage/'.$logo) for a
                // non-data URI, which is what a browser wants. The base64 form
                // exists for DomPDF, which cannot fetch it.
                'logo' => app('laravel-crm.settings')->get('logo_file', null),
            ]),
            'contactDetails' => PdfContactDetails::for('invoice'),
            'paymentInstructions' => app('laravel-crm.settings')->get('invoice_payment_instructions', null),
            'email' => $email ?? null,
            'phone' => $phone ?? null,
            'address' => $address ?? null,
            'organization_address' => $organization_address ?? null,
            'fromName' => app('laravel-crm.settings')->get('organization_name', null),
            'logo' => app('laravel-crm.settings')->get('logo_file', null),
            'timezone' => $this->settingService->get('timezone', config('laravel-crm.timezone')),
            'dateFormat' => $this->settingService->get('date_format', config('laravel-crm.date_format')),
            'taxName' => $this->settingService->get('tax_name', 'Tax'),
            'paypalConfigured' => $this->payPalService->isConfigured(),
            'payActionUrl' => URL::temporarySignedRoute(
                'laravel-crm.portal.invoices.pay',
                now()->addDays(PortalLink::DAYS),
                ['invoice' => $invoice]
            ),
        ]);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function process(Invoice $invoice, Request $request)
    {
        if (! $request->hasValidSignature()) {
            abort(401);
        }

        // Same reason as show(): the downloaded PDF has to carry the same
        // branding the page did.
        $this->settingService->forTeam(PortalTeam::forDocument($invoice));

        switch ($request->action) {
            case 'download':
                if ($invoice->person) {
                    $email = $invoice->person->getPrimaryEmail();
                    $phone = $invoice->person->getPrimaryPhone();
                    $address = $invoice->person->getPrimaryAddress();
                }

                if ($invoice->organization) {
                    $organization_address = $invoice->organization->getPrimaryAddress();
                }

                return Pdf::setOption([
                    'fontDir' => public_path('vendor/laravel-crm/fonts'),
                ])
                    ->loadView(PdfTemplateRegistry::viewForModel('invoice', $invoice), [
                        'invoice' => $invoice,
                        'dateFormat' => app('laravel-crm.settings')->get('date_format', config('laravel-crm.date_format')),
                        'taxName' => app('laravel-crm.settings')->get('tax_name', 'Tax'),
                        'contactDetails' => PdfContactDetails::for('invoice'),
                        'paymentInstructions' => app('laravel-crm.settings')->get('invoice_payment_instructions', null),
                        'email' => $email ?? null,
                        'phone' => $phone ?? null,
                        'address' => $address ?? null,
                        'organization_address' => $organization_address ?? null,
                        'fromName' => app('laravel-crm.settings')->get('organization_name', null),
                        'logo' => PdfLogo::fromSettings(),
                    ])->download('invoice-'.strtolower($invoice->invoice_id).'.pdf');

                break;
        }

        return back();
    }

    public function pay(Invoice $invoice, Request $request)
    {
        if (! $request->hasValidSignature()) {
            abort(401);
        }

        $portalUrl = PortalLink::for($invoice);

        if ($invoice->fully_paid_at || ($invoice->amount_due ?? 0) <= 0) {
            return redirect()->to($portalUrl);
        }

        if (filled($invoice->payment_url)) {
            return redirect()->away($invoice->payment_url);
        }

        if (! $this->payPalService->isConfigured()) {
            return redirect()->to($portalUrl)->with('payment_status', 'unavailable');
        }

        $this->settingService->forTeam(PortalTeam::forDocument($invoice));

        $returnUrl = URL::temporarySignedRoute(
            'laravel-crm.portal.invoices.paypal-return',
            now()->addHours(2),
            ['invoice' => $invoice]
        );

        $cancelUrl = $portalUrl.'&payment_cancelled=1';

        try {
            $order = $this->payPalService->createOrder($invoice, $returnUrl, $cancelUrl);

            $invoice->update([
                'payment_provider' => 'paypal',
                'paypal_order_id' => $order['id'],
            ]);

            InvoiceActivityLogger::logCheckoutStarted($invoice, $order['id'], 'paypal');

            return redirect()->away($order['approve_url']);
        } catch (Throwable $e) {
            Log::error('PayPal checkout order creation failed for invoice '.$invoice->invoice_id, [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->to($portalUrl)->with('payment_status', 'error');
        }
    }

    public function paypalReturn(Invoice $invoice, Request $request)
    {
        if (! $request->hasValidSignatureWhileIgnoring(['token', 'PayerID'])) {
            abort(401);
        }

        $portalUrl = PortalLink::for($invoice);
        $orderId = (string) ($request->query('token') ?: $invoice->paypal_order_id);

        if ($orderId === '') {
            return redirect()->to($portalUrl)->with('payment_status', 'error');
        }

        $this->settingService->forTeam(PortalTeam::forDocument($invoice));

        try {
            $captureResponse = $this->payPalService->captureOrder($orderId);
            $capture = $captureResponse['purchase_units'][0]['payments']['captures'][0] ?? [];
            $payer = $captureResponse['payer'] ?? [];
            $payerName = trim((string) (($payer['name']['given_name'] ?? '').' '.($payer['name']['surname'] ?? ''))) ?: null;

            $this->payPalService->recordPayment($invoice, [
                'amount_major' => isset($capture['amount']['value']) ? (float) $capture['amount']['value'] : null,
                'currency' => $capture['amount']['currency_code'] ?? $invoice->currency,
                'order_id' => $captureResponse['id'] ?? $orderId,
                'capture_id' => $capture['id'] ?? null,
                'payer_email' => $payer['email_address'] ?? null,
                'payer_name' => $payerName,
                'source' => 'portal_return',
            ]);

            return redirect()->to($portalUrl)->with('payment_status', 'paid');
        } catch (Throwable $e) {
            Log::error('PayPal order capture failed on return for invoice '.$invoice->invoice_id, [
                'invoice_id' => $invoice->id,
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);

            return redirect()->to($portalUrl)->with('payment_status', 'error');
        }
    }
}
