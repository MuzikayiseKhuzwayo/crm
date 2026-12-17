<?php

namespace VentureDrake\LaravelCrm\Livewire\EmailAccounts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Services\EmailAccountMailerService;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;

class EmailAccountIndex extends Component
{
    use AuthorizesRequests;
    use Toast;
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $driverFilter = '';

    public bool $showModal = false;

    public ?int $editingId = null;

    public string $name = '';

    public string $from_email = '';

    public ?string $from_name = null;

    public ?string $reply_to = null;

    public string $driver = 'smtp';

    public int $daily_limit = 50;

    public bool $is_active = true;

    public bool $is_default = false;

    // Warmup & throttling
    public bool $warmup_enabled = false;

    public int $warmup_start_limit = 5;

    public int $warmup_daily_increment = 5;

    public int $warmup_max_limit = 50;

    public int $min_delay_seconds = 30;

    public int $max_delay_seconds = 120;

    // SMTP credentials
    public string $smtp_host = '';

    public int $smtp_port = 587;

    public string $smtp_encryption = 'tls';

    public string $smtp_username = '';

    public string $smtp_password = '';

    // Transactional API credentials
    public string $api_key = '';

    public string $server_token = '';

    public string $message_stream = 'outbound';

    public string $domain = '';

    public string $region = 'us';

    public string $access_key_id = '';

    public string $secret_access_key = '';

    /** @var array<string, string> */
    public array $maskedSecrets = [];

    // Test email modal
    public bool $showTestModal = false;

    public ?int $testingAccountId = null;

    public string $testRecipientEmail = '';

    public function headers(): array
    {
        return [
            ['key' => 'name', 'label' => ucfirst(__('laravel-crm::lang.name'))],
            ['key' => 'driver', 'label' => ucfirst(__('laravel-crm::lang.provider'))],
            ['key' => 'daily_usage', 'label' => ucfirst(__('laravel-crm::lang.daily_usage')), 'sortable' => false],
            ['key' => 'status', 'label' => ucfirst(__('laravel-crm::lang.status')), 'sortable' => false],
            ['key' => 'last_verified_at', 'label' => ucfirst(__('laravel-crm::lang.verification'))],
        ];
    }

    public function accounts(): LengthAwarePaginator
    {
        return EmailAccount::query()
            ->when($this->search !== '', function (Builder $q) {
                $q->where(function (Builder $sub) {
                    $sub->where('name', 'like', "%{$this->search}%")
                        ->orWhere('from_email', 'like', "%{$this->search}%")
                        ->orWhere('from_name', 'like', "%{$this->search}%");
                });
            })
            ->when($this->driverFilter !== '', fn (Builder $q) => $q->where('driver', $this->driverFilter))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->paginate(25);
    }

    public function openCreateModal(): void
    {
        $this->authorize('create', EmailAccount::class);
        $this->resetForm();
        $this->showModal = true;
    }

    public function openEditModal(int $id): void
    {
        $account = EmailAccount::findOrFail($id);
        $this->authorize('update', $account);

        $this->resetForm();
        $this->editingId = $account->id;
        $this->name = $account->name;
        $this->from_email = $account->from_email;
        $this->from_name = $account->from_name;
        $this->reply_to = $account->reply_to;
        $this->driver = $account->driver;
        $this->daily_limit = (int) $account->daily_limit;
        $this->is_active = (bool) $account->is_active;
        $this->is_default = (bool) $account->is_default;
        $this->warmup_enabled = (bool) $account->warmup_enabled;
        $this->warmup_start_limit = (int) ($account->warmup_start_limit ?? 5);
        $this->warmup_daily_increment = (int) ($account->warmup_daily_increment ?? 5);
        $this->warmup_max_limit = (int) ($account->warmup_max_limit ?? 50);
        $this->min_delay_seconds = (int) ($account->min_delay_seconds ?? 30);
        $this->max_delay_seconds = (int) ($account->max_delay_seconds ?? 120);

        $creds = is_array($account->credentials) ? $account->credentials : [];
        $masked = $account->maskedCredentials();

        $this->smtp_host = (string) ($creds['host'] ?? '');
        $this->smtp_port = (int) ($creds['port'] ?? 587);
        $this->smtp_encryption = (string) ($creds['encryption'] ?? 'tls');
        $this->smtp_username = (string) ($creds['username'] ?? '');
        $this->message_stream = (string) ($creds['message_stream'] ?? 'outbound');
        $this->domain = (string) ($creds['domain'] ?? '');
        $this->region = (string) ($creds['region'] ?? ($account->driver === 'ses' ? 'us-east-1' : 'us'));
        $this->access_key_id = (string) ($creds['access_key_id'] ?? '');

        $this->maskedSecrets = [
            'password' => (string) ($masked['password'] ?? ''),
            'api_key' => (string) ($masked['api_key'] ?? ''),
            'server_token' => (string) ($masked['server_token'] ?? ''),
            'secret_access_key' => (string) ($masked['secret_access_key'] ?? ''),
        ];

        $this->showModal = true;
    }

    public function updatedDriver(string $value): void
    {
        if ($value === 'ses' && in_array($this->region, ['', 'us', 'eu'], true)) {
            $this->region = 'us-east-1';
        } elseif ($value === 'mailgun' && ! in_array($this->region, ['us', 'eu'], true)) {
            $this->region = 'us';
        }
    }

    protected function rules(): array
    {
        $isCreating = $this->editingId === null;

        $rules = [
            'name' => 'required|string|max:255',
            'from_email' => 'required|email|max:255',
            'from_name' => 'nullable|string|max:255',
            'reply_to' => 'nullable|email|max:255',
            'driver' => 'required|in:'.implode(',', EmailAccount::DRIVERS),
            'daily_limit' => 'required|integer|min:1|max:100000',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'warmup_enabled' => 'boolean',
            'warmup_start_limit' => 'required|integer|min:1|max:10000',
            'warmup_daily_increment' => 'required|integer|min:0|max:10000',
            'warmup_max_limit' => 'required|integer|min:1|max:100000|gte:warmup_start_limit',
            'min_delay_seconds' => 'required|integer|min:0|max:3600',
            'max_delay_seconds' => 'required|integer|min:0|max:3600|gte:min_delay_seconds',
        ];

        if ($this->driver === 'smtp') {
            $rules['smtp_host'] = 'required|string|max:255';
            $rules['smtp_port'] = 'required|integer|min:1|max:65535';
            $rules['smtp_encryption'] = 'required|in:tls,ssl,none';
            $rules['smtp_username'] = 'nullable|string|max:255';
            $rules['smtp_password'] = 'nullable|string|max:500';
        } elseif (in_array($this->driver, ['resend', 'brevo'], true)) {
            $rules['api_key'] = ($isCreating ? 'required' : 'nullable').'|string|max:500';
        } elseif ($this->driver === 'postmark') {
            $rules['server_token'] = ($isCreating ? 'required' : 'nullable').'|string|max:500';
            $rules['message_stream'] = 'nullable|string|max:100';
        } elseif ($this->driver === 'mailgun') {
            $rules['api_key'] = ($isCreating ? 'required' : 'nullable').'|string|max:500';
            $rules['domain'] = 'required|string|max:255';
            $rules['region'] = 'required|in:us,eu';
        } elseif ($this->driver === 'ses') {
            $rules['access_key_id'] = 'required|string|max:255';
            $rules['secret_access_key'] = ($isCreating ? 'required' : 'nullable').'|string|max:500';
            $rules['region'] = 'required|string|max:64';
        }

        return $rules;
    }

    public function save(): void
    {
        $existing = $this->editingId ? EmailAccount::findOrFail($this->editingId) : null;

        if ($existing) {
            $this->authorize('update', $existing);
        } else {
            $this->authorize('create', EmailAccount::class);

            $mailboxUsage = app(\VentureDrake\LaravelCrm\Services\PlanEntitlementService::class)->mailboxUsage();
            if (! $mailboxUsage['allowed']) {
                $this->error((string) $mailboxUsage['reason']);

                return;
            }
        }

        $this->validate();

        $existingCreds = ($existing && is_array($existing->credentials)) ? $existing->credentials : [];
        $credentials = $this->buildCredentialsPayload($existingCreds);

        $warmupStartedAt = $existing?->warmup_started_at;
        if ($this->warmup_enabled && ! $warmupStartedAt) {
            $warmupStartedAt = now();
        }

        $attributes = [
            'name' => trim($this->name),
            'from_email' => trim($this->from_email),
            'from_name' => $this->from_name ? trim($this->from_name) : null,
            'reply_to' => $this->reply_to ? trim($this->reply_to) : null,
            'driver' => $this->driver,
            'credentials' => $credentials,
            'daily_limit' => $this->daily_limit,
            'warmup_enabled' => $this->warmup_enabled,
            'warmup_started_at' => $warmupStartedAt,
            'warmup_start_limit' => $this->warmup_start_limit,
            'warmup_daily_increment' => $this->warmup_daily_increment,
            'warmup_max_limit' => $this->warmup_max_limit,
            'min_delay_seconds' => $this->min_delay_seconds,
            'max_delay_seconds' => $this->max_delay_seconds,
            'is_active' => $this->is_active,
            'is_default' => $this->is_default,
        ];

        if ($existing) {
            $existing->update($attributes);
            $this->success(ucfirst(__('laravel-crm::lang.email_account_updated')));
        } else {
            EmailAccount::create($attributes);
            $this->success(ucfirst(__('laravel-crm::lang.email_account_stored')));
        }

        $this->showModal = false;
        $this->resetForm();
    }

    public function verifyConnection(int $id, EmailAccountMailerService $mailer): void
    {
        $account = EmailAccount::findOrFail($id);
        $this->authorize('update', $account);

        $result = $mailer->verify($account);

        if ($result['ok']) {
            $this->success($result['message']);
        } else {
            $this->error($result['message']);
        }
    }

    public function openTestModal(int $id): void
    {
        $account = EmailAccount::findOrFail($id);
        $this->authorize('update', $account);

        $this->testingAccountId = $account->id;
        $this->testRecipientEmail = (string) (auth()->user()->email ?? $account->from_email);
        $this->showTestModal = true;
    }

    public function sendTestEmail(EmailAccountMailerService $mailer): void
    {
        $account = EmailAccount::findOrFail($this->testingAccountId);
        $this->authorize('update', $account);

        $this->validate([
            'testRecipientEmail' => 'required|email|max:255',
        ]);

        $result = $mailer->sendTest($account, trim($this->testRecipientEmail));

        if ($result['ok']) {
            $this->success($result['message']);
            $this->showTestModal = false;
        } else {
            $this->error($result['message']);
        }
    }

    public function toggleActive(int $id): void
    {
        $account = EmailAccount::findOrFail($id);
        $this->authorize('update', $account);

        $account->update(['is_active' => ! $account->is_active]);
        $this->success($account->is_active ? 'Account activated.' : 'Account paused.');
    }

    /**
     * @return Collection<int, EmailAccount>
     */
    public function circuitBrokenAccounts(): Collection
    {
        return EmailAccount::query()
            ->where('circuit_broken', true)
            ->orderByDesc('circuit_broken_at')
            ->get();
    }

    public function resetCircuitBreaker(?int $id = null): void
    {
        $governor = app(EmailWarmupGovernor::class);

        if ($id !== null) {
            $account = EmailAccount::findOrFail($id);
            $this->authorize('update', $account);
            $governor->resetCircuitBreaker($account);
            $this->success("Circuit breaker reset for {$account->name}.");

            return;
        }

        $tripped = $this->circuitBrokenAccounts();

        if ($tripped->isEmpty()) {
            return;
        }

        foreach ($tripped as $account) {
            $this->authorize('update', $account);
            $governor->resetCircuitBreaker($account);
        }

        $count = $tripped->count();
        $this->success("Circuit breaker cleared for {$count} mailbox(es).");
    }

    public function delete(int $id): void
    {
        if ($account = EmailAccount::find($id)) {
            $this->authorize('delete', $account);
            $account->delete();
            $this->success(ucfirst(__('laravel-crm::lang.email_account_deleted')));
        }
    }

    protected function buildCredentialsPayload(array $existingCreds): array
    {
        return match ($this->driver) {
            'smtp' => [
                'host' => trim($this->smtp_host),
                'port' => $this->smtp_port,
                'encryption' => $this->smtp_encryption,
                'username' => trim($this->smtp_username),
                'password' => $this->smtp_password !== '' ? $this->smtp_password : (string) ($existingCreds['password'] ?? ''),
            ],
            'resend', 'brevo' => [
                'api_key' => $this->api_key !== '' ? trim($this->api_key) : (string) ($existingCreds['api_key'] ?? ''),
            ],
            'postmark' => [
                'server_token' => $this->server_token !== '' ? trim($this->server_token) : (string) ($existingCreds['server_token'] ?? ''),
                'message_stream' => trim($this->message_stream) ?: 'outbound',
            ],
            'mailgun' => [
                'api_key' => $this->api_key !== '' ? trim($this->api_key) : (string) ($existingCreds['api_key'] ?? ''),
                'domain' => trim($this->domain),
                'region' => $this->region ?: 'us',
            ],
            'ses' => [
                'access_key_id' => trim($this->access_key_id),
                'secret_access_key' => $this->secret_access_key !== '' ? trim($this->secret_access_key) : (string) ($existingCreds['secret_access_key'] ?? ''),
                'region' => trim($this->region) ?: 'us-east-1',
            ],
            default => [],
        };
    }

    protected function resetForm(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->name = '';
        $this->from_email = '';
        $this->from_name = null;
        $this->reply_to = null;
        $this->driver = 'smtp';
        $this->daily_limit = 50;
        $this->is_active = true;
        $this->is_default = false;
        $this->warmup_enabled = false;
        $this->warmup_start_limit = 5;
        $this->warmup_daily_increment = 5;
        $this->warmup_max_limit = 50;
        $this->min_delay_seconds = 30;
        $this->max_delay_seconds = 120;
        $this->smtp_host = '';
        $this->smtp_port = 587;
        $this->smtp_encryption = 'tls';
        $this->smtp_username = '';
        $this->smtp_password = '';
        $this->api_key = '';
        $this->server_token = '';
        $this->message_stream = 'outbound';
        $this->domain = '';
        $this->region = 'us';
        $this->access_key_id = '';
        $this->secret_access_key = '';
        $this->maskedSecrets = [];
    }

    public function render()
    {
        return view('laravel-crm::livewire.email-accounts.email-account-index', [
            'headers' => $this->headers(),
            'accounts' => $this->accounts(),
            'drivers' => EmailAccount::driverOptions(),
            'circuitBrokenAccounts' => $this->circuitBrokenAccounts(),
        ]);
    }
}
