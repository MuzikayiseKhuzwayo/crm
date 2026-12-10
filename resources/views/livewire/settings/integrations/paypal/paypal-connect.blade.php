<div class="crm-content">
    <x-mary-header title="{{ ucwords(__('laravel-crm::lang.integrations')) }}" class="mb-5" progress-indicator></x-mary-header>
    <x-laravel-crm::integration-tabs>
        <div class="grid gap-y-5">
            <div>
                <h3 class="text-base font-semibold">PayPal Invoice Checkout &amp; Webhooks</h3>
                <p class="text-sm opacity-75 mt-1">
                    Credentials saved here are encrypted at rest in the CRM database and override environment (<code>.env</code>) values immediately — no server access needed to rotate secrets.
                </p>
            </div>

            @if($verified)
                <div role="alert" class="alert alert-success">
                    <div>
                        <div class="font-semibold">
                            PayPal Connected ({{ strtoupper($verified_mode ?? $mode) }})
                            @if($stored_in_db)
                                — Stored encrypted in CRM
                            @else
                                — Loaded from server environment
                            @endif
                        </div>
                        @if($webhook_url)
                            <div class="text-xs mt-1">
                                Webhook: <code>{{ $webhook_url }}</code>
                                @if(! empty($webhook_events))
                                    ({{ implode(', ', $webhook_events) }})
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            @elseif($errorMessage)
                <div role="alert" class="alert alert-warning">
                    <span>{{ $errorMessage }}</span>
                </div>
            @else
                <div role="alert" class="alert alert-info">
                    <span>Enter your PayPal REST API credentials below to enable dynamic invoice checkout and automatic webhook confirmation.</span>
                </div>
            @endif

            <div class="text-xs opacity-75">
                <strong>Webhook URL:</strong> <code>{{ url('/p/webhooks/paypal') }}</code>
                &nbsp;·&nbsp;
                <strong>Safe rotation:</strong> Create a new secret in PayPal, paste it below, click <strong>Save &amp; Test Connection</strong>, confirm the green badge, then disable the old secret in PayPal.
            </div>

            <hr />

            <form wire:submit="save" class="grid gap-5 max-w-2xl">
                <x-mary-select
                    wire:model="mode"
                    label="Environment Mode"
                    :options="[
                        ['id' => 'live', 'name' => 'Live (Production)'],
                        ['id' => 'sandbox', 'name' => 'Sandbox (Testing)'],
                    ]"
                />

                <x-mary-input
                    wire:model="client_id_input"
                    label="PayPal Client ID"
                    placeholder="{{ $client_id_mask ? $client_id_mask.' (leave blank to keep current)' : 'Enter PayPal Client ID' }}"
                    autocomplete="off"
                />

                <x-mary-input
                    wire:model="client_secret_input"
                    type="password"
                    label="PayPal Client Secret"
                    placeholder="{{ $client_secret_mask ? $client_secret_mask.' (leave blank to keep current)' : 'Enter PayPal Client Secret' }}"
                    hint="Encrypted before saving. Never displayed in plain text after saving."
                    autocomplete="new-password"
                />

                <x-mary-input
                    wire:model="webhook_id_input"
                    label="PayPal Webhook ID"
                    placeholder="{{ $webhook_id_mask ? $webhook_id_mask.' (leave blank to keep current)' : 'Enter PayPal Webhook ID' }}"
                    autocomplete="off"
                />

                <div class="flex flex-wrap gap-2">
                    <x-mary-button label="Save &amp; Test Connection" class="btn-primary text-white" type="submit" spinner="save" />
                    <x-mary-button label="Test Connection" wire:click="testConnection" class="btn-outline" spinner="testConnection" />
                    @if($verified)
                        <x-mary-button label="Sync PayPal Revenue (31d)" wire:click="syncTransactions" class="btn-outline btn-success" spinner="syncTransactions" />
                    @endif
                    @if($stored_in_db)
                        <x-mary-button
                            label="Clear Stored Credentials"
                            wire:click="clearStoredCredentials"
                            wire:confirm="Clear encrypted PayPal credentials from the CRM database?"
                            class="btn-outline btn-error"
                        />
                    @endif
                </div>
            </form>

            <hr />

            <div class="grid gap-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="text-base font-semibold">Recent PayPal Payments</h3>
                        <p class="text-xs opacity-75">
                            Settled incoming PayPal revenue synced into the CRM (bank withdrawals are excluded automatically).
                        </p>
                    </div>
                    <span class="badge badge-success badge-outline font-mono tabular-nums">
                        Total Synced: ${{ number_format(($totalIncomingCents ?? 0) / 100, 2) }}
                    </span>
                </div>

                @if($recentTransactions->isEmpty())
                    <p class="text-sm opacity-70">No settled incoming PayPal payments synced yet. Click <strong>Sync PayPal Revenue (31d)</strong> to pull recent transactions.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Payer</th>
                                    <th>Amount</th>
                                    <th>Invoice</th>
                                    <th>Source</th>
                                    <th>Transaction ID</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($recentTransactions as $tx)
                                    <tr>
                                        <td class="whitespace-nowrap tabular-nums">
                                            {{ $tx->transacted_at?->format('Y-m-d H:i') ?? '—' }}
                                        </td>
                                        <td>
                                            @if($tx->person)
                                                <a href="{{ route('laravel-crm.people.show', $tx->person) }}" class="link link-hover link-primary">
                                                    {{ $tx->person->name }}
                                                </a>
                                            @else
                                                {{ $tx->payer_name ?: '—' }}
                                            @endif
                                            @if($tx->payer_email)
                                                <div class="text-xs opacity-70">{{ $tx->payer_email }}</div>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap font-medium tabular-nums">
                                            {{ money($tx->gross_amount, $tx->currency) }} {{ $tx->currency }}
                                            @if($tx->fee_amount > 0)
                                                <div class="text-xs opacity-70">Net {{ money($tx->net_amount, $tx->currency) }}</div>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap">
                                            @if($tx->invoice)
                                                <a href="{{ route('laravel-crm.invoices.show', $tx->invoice) }}" class="badge badge-success badge-sm text-white">
                                                    {{ $tx->invoice->invoice_id }}
                                                </a>
                                            @else
                                                <span class="badge badge-neutral badge-sm">Direct PayPal</span>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap text-xs opacity-75">
                                            {{ ucfirst(str_replace('_', ' ', (string) $tx->source)) }}
                                        </td>
                                        <td class="font-mono text-xs whitespace-nowrap">
                                            {{ $tx->transaction_id }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </x-laravel-crm::integration-tabs>
</div>
