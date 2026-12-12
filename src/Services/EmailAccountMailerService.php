<?php

namespace VentureDrake\LaravelCrm\Services;

use Closure;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Header\Headers;
use Throwable;
use VentureDrake\LaravelCrm\Models\EmailAccount;

class EmailAccountMailerService
{
    private ?Closure $smtpTransportFactory = null;

    public function setSmtpTransportFactory(?Closure $factory): self
    {
        $this->smtpTransportFactory = $factory;

        return $this;
    }

    public function buildSmtpTransport(EmailAccount $account): TransportInterface
    {
        if ($this->smtpTransportFactory) {
            return ($this->smtpTransportFactory)($account);
        }

        $creds = is_array($account->credentials) ? $account->credentials : [];
        $host = trim((string) ($creds['host'] ?? ''));
        $port = (int) ($creds['port'] ?? 587);
        $encryption = strtolower(trim((string) ($creds['encryption'] ?? 'tls')));

        if ($host === '') {
            throw new RuntimeException('SMTP host is required.');
        }

        $implicitTls = in_array($encryption, ['ssl', 'smtps'], true);
        $transport = new EsmtpTransport($host, $port > 0 ? $port : 587, $implicitTls);

        if ($encryption === 'none' && method_exists($transport, 'setAutoTls')) {
            $transport->setAutoTls(false);
        }

        if (! empty($creds['username'])) {
            $transport->setUsername((string) $creds['username']);
        }

        if (! empty($creds['password'])) {
            $transport->setPassword((string) $creds['password']);
        }

        return $transport;
    }

    public function buildIsolatedMailer(EmailAccount $account, ?TransportInterface $transport = null): Mailer
    {
        $mailer = new Mailer(
            'crm-email-account-'.$account->id,
            app('view'),
            $transport ?? $this->buildSmtpTransport($account),
            app('events')
        );

        $mailer->alwaysFrom($account->from_email, $account->from_name ?: null);

        if (! empty($account->reply_to)) {
            $mailer->alwaysReplyTo($account->reply_to);
        }

        return $mailer;
    }

    public function sendMailable(EmailAccount $account, string $to, Mailable $mailable): void
    {
        if ($account->driver === 'smtp') {
            $this->buildIsolatedMailer($account)->to($to)->send($mailable);

            return;
        }

        $html = $mailable->render();
        $subject = $mailable->subject ?? '';

        $this->sendViaHttpDriver($account, $to, $subject, $html);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function sendRaw(EmailAccount $account, string $to, string $subject, string $html, ?string $text = null, array $headers = []): void
    {
        if ($account->driver === 'smtp') {
            $mailer = $this->buildIsolatedMailer($account);

            $mailer->html($html, function ($message) use ($account, $to, $subject, $headers) {
                $message->to($to)
                    ->subject($subject)
                    ->from($account->from_email, $account->from_name ?: null);

                if (! empty($account->reply_to)) {
                    $message->replyTo($account->reply_to);
                }

                foreach ($headers as $headerName => $headerValue) {
                    $this->applySymfonyHeader($message->getHeaders(), (string) $headerName, (string) $headerValue);
                }
            });

            return;
        }

        $this->sendViaHttpDriver($account, $to, $subject, $html, $text, $headers);
    }

    /**
     * Symfony Mime requires RFC-5322 identification headers (Message-ID, In-Reply-To, References)
     * to be IdentificationHeader instances rather than UnstructuredHeader.
     */
    protected function applySymfonyHeader(Headers $messageHeaders, string $headerName, string $headerValue): void
    {
        $normalized = strtolower(trim($headerName));

        if (in_array($normalized, ['message-id', 'in-reply-to', 'references', 'content-id', 'resent-message-id'], true)) {
            $ids = array_values(array_filter(array_map(
                static fn (string $token): string => trim($token, " \t\r\n<>"),
                preg_split('/\s+/', trim($headerValue)) ?: []
            )));

            if ($ids === []) {
                return;
            }

            $messageHeaders->remove($headerName);
            $messageHeaders->addIdHeader($headerName, count($ids) === 1 ? $ids[0] : $ids);

            return;
        }

        $messageHeaders->addTextHeader($headerName, $headerValue);
    }

    public function verify(EmailAccount $account): array
    {
        try {
            $creds = is_array($account->credentials) ? $account->credentials : [];

            match ($account->driver) {
                'smtp' => $this->verifySmtp($account),
                'resend' => $this->verifyResend($creds),
                'postmark' => $this->verifyPostmark($creds),
                'mailgun' => $this->verifyMailgun($creds),
                'brevo' => $this->verifyBrevo($creds),
                'ses' => $this->verifySes($creds),
                default => throw new RuntimeException("Unsupported email driver [{$account->driver}]."),
            };

            $account->update([
                'last_verified_at' => now(),
                'last_error' => null,
            ]);

            return [
                'ok' => true,
                'message' => 'Connection verified successfully.',
            ];
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 1000);

            $account->update([
                'last_error' => $error,
            ]);

            return [
                'ok' => false,
                'message' => $error,
            ];
        }
    }

    public function sendTest(EmailAccount $account, string $to): array
    {
        try {
            $subject = 'Laravel CRM — Test email from '.$account->name;
            $html = '<p>This is a test email sent from <strong>'.e($account->name).'</strong> ('.e($account->driverLabel()).') via Laravel CRM.</p>'
                .'<p>From: '.e($this->formatFromHeader($account)).'</p>';

            $this->sendRaw($account, $to, $subject, $html);

            $account->update([
                'last_verified_at' => now(),
                'last_error' => null,
            ]);

            return [
                'ok' => true,
                'message' => "Test email sent to {$to}.",
            ];
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 1000);

            $account->update([
                'last_error' => $error,
            ]);

            return [
                'ok' => false,
                'message' => $error,
            ];
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function sendViaHttpDriver(EmailAccount $account, string $to, string $subject, string $html, ?string $text = null, array $headers = []): void
    {
        $creds = is_array($account->credentials) ? $account->credentials : [];

        match ($account->driver) {
            'resend' => $this->sendViaResend($account, $creds, $to, $subject, $html, $text, $headers),
            'postmark' => $this->sendViaPostmark($account, $creds, $to, $subject, $html, $text, $headers),
            'mailgun' => $this->sendViaMailgun($account, $creds, $to, $subject, $html, $text, $headers),
            'brevo' => $this->sendViaBrevo($account, $creds, $to, $subject, $html, $text, $headers),
            'ses' => $this->sendViaSes($account, $creds, $to, $subject, $html, $text, $headers),
            default => throw new RuntimeException("Unsupported email driver [{$account->driver}]."),
        };
    }

    protected function verifySmtp(EmailAccount $account): void
    {
        $transport = $this->buildSmtpTransport($account);

        if ($transport instanceof EsmtpTransport) {
            $transport->start();
            $transport->stop();
        }
    }

    protected function sendViaResend(EmailAccount $account, array $creds, string $to, string $subject, string $html, ?string $text, array $headers = []): void
    {
        $apiKey = trim((string) ($creds['api_key'] ?? ''));

        if ($apiKey === '') {
            throw new RuntimeException('Resend API key is required.');
        }

        $payload = [
            'from' => $this->formatFromHeader($account),
            'to' => [$to],
            'subject' => $subject,
            'html' => $html,
        ];

        if ($text !== null) {
            $payload['text'] = $text;
        }

        if (! empty($account->reply_to)) {
            $payload['reply_to'] = $account->reply_to;
        }

        if ($headers !== []) {
            $payload['headers'] = $headers;
        }

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout(15)
            ->post('https://api.resend.com/emails', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('Resend error ('.$response->status().'): '.$response->body());
        }
    }

    protected function verifyResend(array $creds): void
    {
        $apiKey = trim((string) ($creds['api_key'] ?? ''));

        if ($apiKey === '') {
            throw new RuntimeException('Resend API key is required.');
        }

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout(15)
            ->get('https://api.resend.com/domains');

        if (! $response->successful()) {
            throw new RuntimeException('Resend verification failed ('.$response->status().'): '.$response->body());
        }
    }

    protected function sendViaPostmark(EmailAccount $account, array $creds, string $to, string $subject, string $html, ?string $text, array $headers = []): void
    {
        $token = trim((string) ($creds['server_token'] ?? $creds['api_key'] ?? ''));

        if ($token === '') {
            throw new RuntimeException('Postmark server token is required.');
        }

        $payload = [
            'From' => $this->formatFromHeader($account),
            'To' => $to,
            'Subject' => $subject,
            'HtmlBody' => $html,
            'MessageStream' => $creds['message_stream'] ?? 'outbound',
        ];

        if ($text !== null) {
            $payload['TextBody'] = $text;
        }

        if (! empty($account->reply_to)) {
            $payload['ReplyTo'] = $account->reply_to;
        }

        if ($headers !== []) {
            $payload['Headers'] = array_values(array_map(
                static fn ($k, $v) => ['Name' => (string) $k, 'Value' => (string) $v],
                array_keys($headers),
                array_values($headers)
            ));
        }

        $response = Http::withHeaders(['X-Postmark-Server-Token' => $token])
            ->acceptJson()
            ->timeout(15)
            ->post('https://api.postmarkapp.com/email', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('Postmark error ('.$response->status().'): '.$response->body());
        }
    }

    protected function verifyPostmark(array $creds): void
    {
        $token = trim((string) ($creds['server_token'] ?? $creds['api_key'] ?? ''));

        if ($token === '') {
            throw new RuntimeException('Postmark server token is required.');
        }

        $response = Http::withHeaders(['X-Postmark-Server-Token' => $token])
            ->acceptJson()
            ->timeout(15)
            ->get('https://api.postmarkapp.com/server');

        if (! $response->successful()) {
            throw new RuntimeException('Postmark verification failed ('.$response->status().'): '.$response->body());
        }
    }

    protected function sendViaMailgun(EmailAccount $account, array $creds, string $to, string $subject, string $html, ?string $text, array $headers = []): void
    {
        $apiKey = trim((string) ($creds['api_key'] ?? $creds['secret'] ?? ''));
        $domain = trim((string) ($creds['domain'] ?? ''));

        if ($apiKey === '' || $domain === '') {
            throw new RuntimeException('Mailgun API key and domain are required.');
        }

        $endpoint = $this->resolveMailgunEndpoint($creds);

        $payload = [
            'from' => $this->formatFromHeader($account),
            'to' => $to,
            'subject' => $subject,
            'html' => $html,
        ];

        if ($text !== null) {
            $payload['text'] = $text;
        }

        if (! empty($account->reply_to)) {
            $payload['h:Reply-To'] = $account->reply_to;
        }

        foreach ($headers as $headerName => $headerValue) {
            $payload['h:'.$headerName] = (string) $headerValue;
        }

        $response = Http::withBasicAuth('api', $apiKey)
            ->asForm()
            ->timeout(15)
            ->post("https://{$endpoint}/v3/{$domain}/messages", $payload);

        if (! $response->successful()) {
            throw new RuntimeException('Mailgun error ('.$response->status().'): '.$response->body());
        }
    }

    protected function verifyMailgun(array $creds): void
    {
        $apiKey = trim((string) ($creds['api_key'] ?? $creds['secret'] ?? ''));
        $domain = trim((string) ($creds['domain'] ?? ''));

        if ($apiKey === '' || $domain === '') {
            throw new RuntimeException('Mailgun API key and domain are required.');
        }

        $endpoint = $this->resolveMailgunEndpoint($creds);

        $response = Http::withBasicAuth('api', $apiKey)
            ->acceptJson()
            ->timeout(15)
            ->get("https://{$endpoint}/v3/domains/{$domain}");

        if (! $response->successful()) {
            throw new RuntimeException('Mailgun verification failed ('.$response->status().'): '.$response->body());
        }
    }

    protected function sendViaBrevo(EmailAccount $account, array $creds, string $to, string $subject, string $html, ?string $text, array $headers = []): void
    {
        $apiKey = trim((string) ($creds['api_key'] ?? ''));

        if ($apiKey === '') {
            throw new RuntimeException('Brevo API key is required.');
        }

        $sender = ['email' => $account->from_email];
        if (! empty($account->from_name)) {
            $sender['name'] = $account->from_name;
        }

        $payload = [
            'sender' => $sender,
            'to' => [['email' => $to]],
            'subject' => $subject,
            'htmlContent' => $html,
        ];

        if ($text !== null) {
            $payload['textContent'] = $text;
        }

        if (! empty($account->reply_to)) {
            $payload['replyTo'] = ['email' => $account->reply_to];
        }

        if ($headers !== []) {
            $payload['headers'] = $headers;
        }

        $response = Http::withHeaders(['api-key' => $apiKey])
            ->acceptJson()
            ->timeout(15)
            ->post('https://api.brevo.com/v3/smtp/email', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('Brevo error ('.$response->status().'): '.$response->body());
        }
    }

    protected function verifyBrevo(array $creds): void
    {
        $apiKey = trim((string) ($creds['api_key'] ?? ''));

        if ($apiKey === '') {
            throw new RuntimeException('Brevo API key is required.');
        }

        $response = Http::withHeaders(['api-key' => $apiKey])
            ->acceptJson()
            ->timeout(15)
            ->get('https://api.brevo.com/v3/account');

        if (! $response->successful()) {
            throw new RuntimeException('Brevo verification failed ('.$response->status().'): '.$response->body());
        }
    }

    protected function sendViaSes(EmailAccount $account, array $creds, string $to, string $subject, string $html, ?string $text, array $headers = []): void
    {
        $body = [
            'Html' => ['Data' => $html, 'Charset' => 'UTF-8'],
        ];

        if ($text !== null) {
            $body['Text'] = ['Data' => $text, 'Charset' => 'UTF-8'];
        }

        $simple = [
            'Subject' => ['Data' => $subject, 'Charset' => 'UTF-8'],
            'Body' => $body,
        ];

        if ($headers !== []) {
            $simple['Headers'] = array_values(array_map(
                static fn ($k, $v) => ['Name' => (string) $k, 'Value' => (string) $v],
                array_keys($headers),
                array_values($headers)
            ));
        }

        $payload = [
            'FromEmailAddress' => $this->formatFromHeader($account),
            'Destination' => [
                'ToAddresses' => [$to],
            ],
            'Content' => [
                'Simple' => $simple,
            ],
        ];

        if (! empty($account->reply_to)) {
            $payload['ReplyToAddresses'] = [$account->reply_to];
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response = $this->sesSignedRequest('POST', '/v2/email/outbound-emails', $creds, $json);

        if (! $response->successful()) {
            throw new RuntimeException('Amazon SES error ('.$response->status().'): '.$response->body());
        }
    }

    protected function verifySes(array $creds): void
    {
        $response = $this->sesSignedRequest('GET', '/v2/email/account', $creds, '');

        if (! $response->successful()) {
            throw new RuntimeException('Amazon SES verification failed ('.$response->status().'): '.$response->body());
        }
    }

    protected function sesSignedRequest(string $method, string $path, array $creds, string $body)
    {
        $accessKey = trim((string) ($creds['access_key_id'] ?? $creds['key'] ?? ''));
        $secretKey = trim((string) ($creds['secret_access_key'] ?? $creds['secret'] ?? ''));
        $region = trim((string) ($creds['region'] ?? 'us-east-1')) ?: 'us-east-1';

        if ($accessKey === '' || $secretKey === '') {
            throw new RuntimeException('Amazon SES access key ID and secret access key are required.');
        }

        $service = 'ses';
        $host = "email.{$region}.amazonaws.com";
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $payloadHash = hash('sha256', $body);

        $canonicalHeaders = "host:{$host}\nx-amz-date:{$amzDate}\n";
        $signedHeaders = 'host;x-amz-date';

        $canonicalRequest = implode("\n", [
            $method,
            $path,
            '',
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $credentialScope = "{$dateStamp}/{$region}/{$service}/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $headers = [
            'Host' => $host,
            'X-Amz-Date' => $amzDate,
            'Authorization' => $authorization,
            'Content-Type' => 'application/json',
        ];

        $url = "https://{$host}{$path}";

        if ($method === 'GET') {
            return Http::withHeaders($headers)->timeout(15)->get($url);
        }

        return Http::withHeaders($headers)->timeout(15)->withBody($body, 'application/json')->post($url);
    }

    protected function resolveMailgunEndpoint(array $creds): string
    {
        if (! empty($creds['endpoint'])) {
            return preg_replace('#^https?://#i', '', trim((string) $creds['endpoint']));
        }

        return strtolower((string) ($creds['region'] ?? 'us')) === 'eu'
            ? 'api.eu.mailgun.net'
            : 'api.mailgun.net';
    }

    protected function formatFromHeader(EmailAccount $account): string
    {
        if (! empty($account->from_name)) {
            $safeName = str_replace(['"', "\r", "\n"], '', $account->from_name);

            return "\"{$safeName}\" <{$account->from_email}>";
        }

        return $account->from_email;
    }
}
