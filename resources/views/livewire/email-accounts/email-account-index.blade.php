<div class="crm-content">
    <x-mary-header title="{{ ucfirst(__('laravel-crm::lang.email_accounts')) }}" subtitle="{{ __('laravel-crm::lang.email_accounts_subtitle') }}" progress-indicator>
        <x-slot:middle class="justify-end!">
            <x-mary-input placeholder="{{ ucfirst(__('laravel-crm::lang.search')) }}..." wire:model.live.debounce="search" icon="o-magnifying-glass" clearable />
        </x-slot:middle>
        <x-slot:actions>
            <x-mary-select wire:model.live="driverFilter" :options="$drivers" placeholder="{{ ucfirst(__('laravel-crm::lang.provider')) }}" placeholder-value="" />
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.email_campaigns')) }}" link="{{ route('laravel-crm.email-campaigns.index') }}" icon="o-envelope" class="btn-outline" responsive />
            @can('create crm email-campaigns')
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.add_email_account')) }}" wire:click="openCreateModal" icon="o-plus" class="btn-primary text-white" responsive />
            @endcan
        </x-slot:actions>
    </x-mary-header>

    {{-- Circuit Breaker Alert Banner --}}
    @if($circuitBrokenAccounts->isNotEmpty())
        @php
            $latestTripped = $circuitBrokenAccounts->first();
            $trippedCount = $circuitBrokenAccounts->count();
        @endphp
        <div role="alert" class="alert alert-error mb-5 shadow">
            <x-mary-icon name="o-shield-exclamation" class="w-6 h-6 shrink-0" />
            <div class="flex-1">
                <h3 class="font-bold">
                    Circuit Breaker Tripped ({{ $trippedCount }} {{ \Illuminate\Support\Str::plural('mailbox', $trippedCount) }})
                </h3>
                <div class="text-xs">
                    <span class="font-semibold">{{ $circuitBrokenAccounts->pluck('name')->join(', ') }}</span>
                    · Reason: <span class="font-mono font-semibold">{{ $latestTripped->circuit_broken_reason ?? 'consecutive delivery failures' }}</span>
                    @if($latestTripped->circuit_broken_at)
                        · Tripped {{ $latestTripped->circuit_broken_at->diffForHumans() }}
                    @endif
                    — Outbound sending has been paused on tripped mailboxes to protect sender reputation.
                </div>
            </div>
            @can('edit crm email-campaigns')
                <div class="flex flex-wrap gap-2">
                    <x-mary-button
                        label="Reset Circuit Breaker"
                        wire:click="resetCircuitBreaker"
                        icon="o-arrow-path"
                        class="btn-sm btn-neutral text-white"
                        spinner="resetCircuitBreaker"
                    />
                </div>
            @endcan
        </div>
    @endif

    <x-mary-card shadow>
        <x-mary-table :headers="$headers" :rows="$accounts" with-pagination class="whitespace-nowrap">
            @scope('cell_name', $account)
                <div class="flex flex-col">
                    <div class="flex items-center gap-2 font-medium">
                        <span>{{ $account->name }}</span>
                        @if($account->is_default)
                            <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.default')) }}" class="badge-primary badge-sm text-white" />
                        @endif
                    </div>
                    <div class="text-xs text-base-content/60">
                        {{ $account->from_name ? $account->from_name.' <'.$account->from_email.'>' : $account->from_email }}
                    </div>
                </div>
            @endscope

            @scope('cell_driver', $account)
                <x-mary-badge :value="$account->driverLabel()" class="badge-outline badge-sm" />
            @endscope

            @scope('cell_daily_usage', $account)
                @php
                    $warmupGovernor = app(\VentureDrake\LaravelCrm\Services\EmailWarmupGovernor::class);
                    $sent = $account->effectiveSentToday();
                    $limit = max(1, $warmupGovernor->effectiveDailyLimit($account));
                    $atCap = $sent >= $limit;
                    $warmupDay = $warmupGovernor->warmupDayNumber($account);
                @endphp
                <div class="flex flex-col">
                    <div class="tabular-nums text-sm {{ $atCap ? 'text-warning font-semibold' : '' }}">
                        {{ $sent }} / {{ $limit }}
                    </div>
                    @if($account->warmup_enabled)
                        <div class="text-xs text-info tabular-nums">
                            Day {{ $warmupDay }} · {{ $sent }}/{{ $limit }} cap
                        </div>
                    @endif
                </div>
            @endscope

            @scope('cell_status', $account)
                @if($account->circuit_broken)
                    <x-mary-badge value="Circuit Broken" class="badge-error badge-sm text-white" />
                @elseif($account->is_active)
                    <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.active')) }}" class="badge-success badge-sm text-white" />
                @else
                    <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.paused')) }}" class="badge-ghost badge-sm" />
                @endif
            @endscope

            @scope('cell_last_verified_at', $account)
                @if($account->last_error)
                    <div class="text-xs text-error max-w-xs truncate" title="{{ $account->last_error }}">
                        {{ $account->last_error }}
                    </div>
                @elseif($account->last_verified_at)
                    <div class="text-xs text-success">
                        {{ $account->last_verified_at->diffForHumans() }}
                    </div>
                @else
                    <span class="text-xs text-base-content/50">—</span>
                @endif
            @endscope

            @scope('actions', $account)
                <div class="flex gap-1 justify-end">
                    @can('edit crm email-campaigns')
                        @if($account->circuit_broken)
                            <x-mary-button
                                icon="o-arrow-path"
                                wire:click="resetCircuitBreaker({{ $account->id }})"
                                spinner="resetCircuitBreaker({{ $account->id }})"
                                tooltip="Reset Circuit Breaker"
                                aria-label="Reset circuit breaker for {{ $account->name }}"
                                class="btn-sm btn-square btn-warning text-white"
                            />
                        @endif
                        <x-mary-button
                            icon="o-shield-check"
                            wire:click="verifyConnection({{ $account->id }})"
                            spinner="verifyConnection({{ $account->id }})"
                            tooltip="{{ ucfirst(__('laravel-crm::lang.verify_connection')) }}"
                            aria-label="Verify {{ $account->name }}"
                            class="btn-sm btn-square btn-outline"
                        />
                        <x-mary-button
                            icon="o-paper-airplane"
                            wire:click="openTestModal({{ $account->id }})"
                            tooltip="{{ ucfirst(__('laravel-crm::lang.send_test_email')) }}"
                            aria-label="Send test email from {{ $account->name }}"
                            class="btn-sm btn-square btn-outline"
                        />
                        <x-mary-button
                            icon="o-pencil-square"
                            wire:click="openEditModal({{ $account->id }})"
                            tooltip="{{ ucfirst(__('laravel-crm::lang.edit')) }}"
                            aria-label="Edit {{ $account->name }}"
                            class="btn-sm btn-square btn-outline"
                        />
                        <x-mary-button
                            icon="{{ $account->is_active ? 'o-pause' : 'o-play' }}"
                            wire:click="toggleActive({{ $account->id }})"
                            tooltip="{{ $account->is_active ? 'Pause' : 'Activate' }}"
                            aria-label="Toggle active for {{ $account->name }}"
                            class="btn-sm btn-square btn-outline"
                        />
                    @endcan
                    @can('delete crm email-campaigns')
                        <x-mary-button
                            onclick="modalDeleteEmailAccount{{ $account->id }}.showModal()"
                            icon="o-trash"
                            aria-label="Delete {{ $account->name }}"
                            class="btn-sm btn-square btn-error text-white"
                        />
                        <x-crm-delete-confirm model="emailAccount" id="{{ $account->id }}" deleting="email account" />
                    @endcan
                </div>
            @endscope
        </x-mary-table>
    </x-mary-card>

    {{-- Create / Edit Account Modal --}}
    <x-mary-modal wire:model="showModal" title="{{ $editingId ? ucfirst(__('laravel-crm::lang.edit_email_account')) : ucfirst(__('laravel-crm::lang.add_email_account')) }}" box-class="max-w-2xl">
        <x-mary-form wire:submit="save">
            <div class="grid md:grid-cols-2 gap-4">
                <x-mary-input wire:model="name" label="{{ ucfirst(__('laravel-crm::lang.name')) }}" placeholder="Outreach Inbox #1" />
                <x-mary-select wire:model.live="driver" :options="$drivers" label="{{ ucfirst(__('laravel-crm::lang.provider')) }}" />

                <x-mary-input wire:model="from_email" type="email" label="{{ ucfirst(__('laravel-crm::lang.from_email')) }}" placeholder="alex@company.com" />
                <x-mary-input wire:model="from_name" label="{{ ucfirst(__('laravel-crm::lang.from_name')) }}" placeholder="Alex Rivera" />

                <x-mary-input wire:model="reply_to" type="email" label="{{ ucfirst(__('laravel-crm::lang.reply_to')) }}" placeholder="replies@company.com" />
                <x-mary-input wire:model="daily_limit" type="number" min="1" max="100000" label="{{ ucfirst(__('laravel-crm::lang.daily_limit')) }}" />
            </div>

            <div class="border-t border-base-300 pt-4 mt-2">
                <div class="text-sm font-semibold mb-3">{{ ucfirst(__('laravel-crm::lang.credentials')) }}</div>

                @if($driver === 'smtp')
                    <div class="grid md:grid-cols-3 gap-4">
                        <div class="md:col-span-2">
                            <x-mary-input wire:model="smtp_host" label="SMTP Host" placeholder="smtp.gmail.com" />
                        </div>
                        <x-mary-input wire:model="smtp_port" type="number" label="Port" placeholder="587" />
                    </div>
                    <div class="grid md:grid-cols-3 gap-4 mt-3">
                        <x-mary-select
                            wire:model="smtp_encryption"
                            label="Encryption"
                            :options="[
                                ['id' => 'tls', 'name' => 'STARTTLS (TLS)'],
                                ['id' => 'ssl', 'name' => 'SSL / SMTPS'],
                                ['id' => 'none', 'name' => 'None'],
                            ]"
                        />
                        <x-mary-input wire:model="smtp_username" label="Username" placeholder="user@domain.com" />
                        <x-mary-input
                            wire:model="smtp_password"
                            type="password"
                            label="Password / App Password"
                            placeholder="{{ ! empty($maskedSecrets['password']) ? $maskedSecrets['password'].' (keep current)' : 'Enter password' }}"
                        />
                    </div>
                @elseif(in_array($driver, ['resend', 'brevo'], true))
                    <x-mary-input
                        wire:model="api_key"
                        type="password"
                        label="{{ strtoupper($driver) }} API Key"
                        placeholder="{{ ! empty($maskedSecrets['api_key']) ? $maskedSecrets['api_key'].' (leave blank to keep current)' : 'Enter API key' }}"
                    />
                @elseif($driver === 'postmark')
                    <div class="grid md:grid-cols-2 gap-4">
                        <x-mary-input
                            wire:model="server_token"
                            type="password"
                            label="Postmark Server Token"
                            placeholder="{{ ! empty($maskedSecrets['server_token']) ? $maskedSecrets['server_token'].' (leave blank to keep current)' : 'Enter server token' }}"
                        />
                        <x-mary-input wire:model="message_stream" label="Message Stream" placeholder="outbound" />
                    </div>
                @elseif($driver === 'mailgun')
                    <div class="grid md:grid-cols-3 gap-4">
                        <x-mary-input
                            wire:model="api_key"
                            type="password"
                            label="Mailgun API Key"
                            placeholder="{{ ! empty($maskedSecrets['api_key']) ? $maskedSecrets['api_key'].' (keep current)' : 'key-...' }}"
                        />
                        <x-mary-input wire:model="domain" label="Sending Domain" placeholder="mg.company.com" />
                        <x-mary-select
                            wire:model="region"
                            label="Region"
                            :options="[
                                ['id' => 'us', 'name' => 'US (api.mailgun.net)'],
                                ['id' => 'eu', 'name' => 'EU (api.eu.mailgun.net)'],
                            ]"
                        />
                    </div>
                @elseif($driver === 'ses')
                    <div class="grid md:grid-cols-3 gap-4">
                        <x-mary-input wire:model="access_key_id" label="AWS Access Key ID" placeholder="AKIA..." />
                        <x-mary-input
                            wire:model="secret_access_key"
                            type="password"
                            label="AWS Secret Access Key"
                            placeholder="{{ ! empty($maskedSecrets['secret_access_key']) ? $maskedSecrets['secret_access_key'].' (keep current)' : 'Enter secret key' }}"
                        />
                        <x-mary-input wire:model="region" label="AWS Region" placeholder="us-east-1" />
                    </div>
                @endif
            </div>

            <div class="border-t border-base-300 pt-4 mt-2">
                <div class="flex items-center justify-between mb-3">
                    <div class="text-sm font-semibold">Warmup &amp; Throttling</div>
                    <x-mary-toggle wire:model.live="warmup_enabled" label="Enable progressive warmup" />
                </div>

                @if($warmup_enabled)
                    <div class="grid md:grid-cols-3 gap-4 mb-3">
                        <x-mary-input wire:model="warmup_start_limit" type="number" min="1" max="10000" label="Start Limit (Day 1)" />
                        <x-mary-input wire:model="warmup_daily_increment" type="number" min="0" max="10000" label="Daily Increment" />
                        <x-mary-input wire:model="warmup_max_limit" type="number" min="1" max="100000" label="Warmup Max Cap" />
                    </div>
                @endif

                <div class="grid md:grid-cols-2 gap-4">
                    <x-mary-input wire:model="min_delay_seconds" type="number" min="0" max="3600" label="Min Delay Between Sends (sec)" />
                    <x-mary-input wire:model="max_delay_seconds" type="number" min="0" max="3600" label="Max Delay Between Sends (sec)" />
                </div>
            </div>

            <div class="flex flex-wrap gap-6 pt-3">
                <x-mary-toggle wire:model="is_active" label="{{ ucfirst(__('laravel-crm::lang.active')) }}" />
                <x-mary-toggle wire:model="is_default" label="{{ ucfirst(__('laravel-crm::lang.set_as_default')) }}" />
            </div>

            <x-slot:actions>
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" wire:click="$set('showModal', false)" />
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.save')) }}" type="submit" class="btn-primary text-white" spinner="save" />
            </x-slot:actions>
        </x-mary-form>
    </x-mary-modal>

    {{-- Send Test Email Modal --}}
    <x-mary-modal wire:model="showTestModal" title="{{ ucfirst(__('laravel-crm::lang.send_test_email')) }}">
        <x-mary-form wire:submit="sendTestEmail">
            <x-mary-input
                wire:model="testRecipientEmail"
                type="email"
                label="{{ ucfirst(__('laravel-crm::lang.recipient_email')) }}"
                placeholder="you@company.com"
            />
            <x-slot:actions>
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" wire:click="$set('showTestModal', false)" />
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.send_test_email')) }}" type="submit" class="btn-primary text-white" spinner="sendTestEmail" />
            </x-slot:actions>
        </x-mary-form>
    </x-mary-modal>
</div>
