<div class="crm-content">
    <x-mary-header title="{{ ucwords(__('laravel-crm::lang.integrations')) }}" class="mb-5" progress-indicator>
        <x-slot:actions>
            @hassmsmarketingenabled
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.sms_campaigns')) }}" link="{{ route('laravel-crm.sms-campaigns.index') }}" icon="o-chat-bubble-left-right" class="btn-outline" responsive />
            @endhassmsmarketingenabled
        </x-slot:actions>
    </x-mary-header>

    <x-laravel-crm::integration-tabs>
        <div class="grid gap-y-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-medium">{{ ucwords(__('laravel-crm::lang.sms_provider')) }}</h2>
                    <p class="text-sm text-base-content/70 mt-0.5">{{ __('laravel-crm::lang.sms_provider_connect_intro') }}</p>
                </div>
                <div class="flex items-center gap-2">
                    @if($isConfigured)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.connected')) }}" class="badge-success text-white" />
                    @else
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.not_configured')) }}" class="badge-warning" />
                    @endif
                </div>
            </div>

            @if($verified)
                <div role="alert" class="alert alert-success">
                    <x-mary-icon name="o-check-circle" class="w-5 h-5 shrink-0" />
                    <span>
                        {{ $verifyMessage ?: __('laravel-crm::lang.sms_provider_connected') }}
                        @if($balance !== null)
                            — {{ ucfirst(__('laravel-crm::lang.balance')) }}: <span class="tabular-nums font-medium">${{ number_format($balance, 2) }}</span>
                        @endif
                    </span>
                </div>
            @elseif($errorMessage)
                <div role="alert" class="alert alert-warning">
                    <x-mary-icon name="o-exclamation-triangle" class="w-5 h-5 shrink-0" />
                    <span>{{ $errorMessage }}</span>
                </div>
            @endif

            <form wire:submit="save" class="grid gap-5">
                <div class="grid md:grid-cols-2 gap-4">
                    <x-mary-select
                        wire:model.live="driver"
                        :options="$providerOptions"
                        label="{{ ucwords(__('laravel-crm::lang.sms_provider')) }}"
                    />
                </div>

                <div class="border-t border-base-300 pt-5 grid gap-4">
                    @if($driver === 'android')
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-select
                                wire:model.live="android_mode"
                                :options="$androidModeOptions"
                                label="{{ ucfirst(__('laravel-crm::lang.gateway_mode')) }}"
                            />
                            <x-mary-input
                                wire:model="android_base_url"
                                label="{{ ucfirst(__('laravel-crm::lang.base_url')) }}"
                                placeholder="{{ $android_mode === 'textbee' ? 'https://api.textbee.dev' : 'https://sms.yourdomain.com' }}"
                            />
                        </div>

                        <div class="grid md:grid-cols-2 gap-4">
                            @if($android_mode === 'textbee')
                                <x-mary-input
                                    wire:model="android_device_id"
                                    label="{{ ucfirst(__('laravel-crm::lang.device_id')) }}"
                                    placeholder="66f1a2b3c4d5e6f7..."
                                />
                            @endif

                            <x-mary-input
                                wire:model="android_api_key_input"
                                type="password"
                                data-agent-secret="true"
                                label="{{ ucfirst(__('laravel-crm::lang.api_key')) }}"
                                placeholder="{{ $android_api_key_mask ? $android_api_key_mask.' (leave blank to keep current)' : 'Enter API key / token' }}"
                            />
                        </div>

                        @if($android_mode === 'self_hosted')
                            <div class="grid md:grid-cols-2 gap-4">
                                <x-mary-input
                                    wire:model="android_username"
                                    label="{{ ucfirst(__('laravel-crm::lang.username')) }}"
                                    placeholder="Optional Basic Auth username"
                                />
                                <x-mary-input
                                    wire:model="android_password_input"
                                    type="password"
                                    data-agent-secret="true"
                                    label="{{ ucfirst(__('laravel-crm::lang.password')) }}"
                                    placeholder="{{ $android_password_mask ? $android_password_mask.' (leave blank to keep current)' : 'Optional Basic Auth password' }}"
                                />
                            </div>
                        @endif

                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="android_default_from"
                                label="{{ ucfirst(__('laravel-crm::lang.default_sender_or_sim')) }}"
                                placeholder="e.g. 1 (SIM slot) or +15551234567"
                            />
                        </div>
                    @elseif($driver === 'telnyx')
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="telnyx_api_key_input"
                                type="password"
                                data-agent-secret="true"
                                label="Telnyx API Key"
                                placeholder="{{ $telnyx_api_key_mask ? $telnyx_api_key_mask.' (leave blank to keep current)' : 'KEY01...' }}"
                            />
                            <x-mary-input
                                wire:model="telnyx_default_from"
                                label="{{ ucfirst(__('laravel-crm::lang.default_from_number')) }}"
                                placeholder="+15551234567"
                            />
                        </div>
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="telnyx_messaging_profile_id"
                                label="Messaging Profile ID"
                                placeholder="Optional Telnyx Messaging Profile UUID"
                            />
                        </div>
                    @elseif($driver === 'twilio')
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="twilio_account_sid"
                                label="Twilio Account SID"
                                placeholder="ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"
                            />
                            <x-mary-input
                                wire:model="twilio_auth_token_input"
                                type="password"
                                data-agent-secret="true"
                                label="Twilio Auth Token"
                                placeholder="{{ $twilio_auth_token_mask ? $twilio_auth_token_mask.' (leave blank to keep current)' : 'Enter Auth Token' }}"
                            />
                        </div>
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="twilio_default_from"
                                label="{{ ucfirst(__('laravel-crm::lang.default_from_number')) }}"
                                placeholder="+15551234567"
                            />
                            <x-mary-input
                                wire:model="twilio_messaging_service_sid"
                                label="Messaging Service SID"
                                placeholder="Optional MGxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"
                            />
                        </div>
                    @elseif($driver === 'custom_http')
                        <div class="grid md:grid-cols-3 gap-4">
                            <div class="md:col-span-2">
                                <x-mary-input
                                    wire:model="custom_http_url"
                                    label="Webhook Endpoint URL"
                                    placeholder="https://gateway.example.com/v1/sms"
                                />
                            </div>
                            <x-mary-select
                                wire:model="custom_http_method"
                                :options="$httpMethodOptions"
                                label="HTTP Method"
                            />
                        </div>
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-textarea
                                wire:model="custom_http_headers_input"
                                rows="3"
                                data-agent-secret="true"
                                label="Custom Headers (JSON)"
                                placeholder='{{ $custom_http_headers_mask ?: "{\"Authorization\": \"Bearer token\"}" }}'
                                hint="Stored encrypted. Leave blank to keep existing headers."
                            />
                            <x-mary-textarea
                                wire:model="custom_http_payload_template"
                                rows="3"
                                label="JSON Payload Template"
                                placeholder='{"to": "@{{to}}", "body": "@{{body}}", "from": "@{{from}}"}'
                                hint="Supports @{{to}}, @{{body}}, and @{{from}} placeholders."
                            />
                        </div>
                        <div class="grid md:grid-cols-3 gap-4">
                            <x-mary-input
                                wire:model="custom_http_message_id_path"
                                label="Message ID JSON Path"
                                placeholder="data.id"
                            />
                            <x-mary-input
                                wire:model="custom_http_verify_url"
                                label="Health / Verify URL"
                                placeholder="https://gateway.example.com/health"
                            />
                            <x-mary-input
                                wire:model="custom_http_default_from"
                                label="{{ ucfirst(__('laravel-crm::lang.default_from_number')) }}"
                                placeholder="+15551234567"
                            />
                        </div>
                    @elseif($driver === 'clicksend')
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="clicksend_username_input"
                                data-agent-secret="true"
                                label="{{ ucfirst(__('laravel-crm::lang.clicksend_username')) }}"
                                placeholder="{{ $clicksend_username_mask ? $clicksend_username_mask.' (leave blank to keep current)' : 'Enter ClickSend username' }}"
                            />
                            <x-mary-input
                                wire:model="clicksend_api_key_input"
                                type="password"
                                data-agent-secret="true"
                                label="{{ ucfirst(__('laravel-crm::lang.clicksend_api_key')) }}"
                                placeholder="{{ $clicksend_api_key_mask ? $clicksend_api_key_mask.' (leave blank to keep current)' : 'Enter ClickSend API key' }}"
                            />
                        </div>
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="clicksend_default_from"
                                label="{{ ucfirst(__('laravel-crm::lang.clicksend_default_from')) }}"
                                hint="{{ __('laravel-crm::lang.sender_id_hint') }}"
                            />
                        </div>
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-2 pt-2">
                    <x-mary-button
                        label="{{ ucfirst(__('laravel-crm::lang.save_changes')) }}"
                        class="btn-primary text-white"
                        type="submit"
                        spinner="save"
                    />
                    <x-mary-button
                        label="{{ ucfirst(__('laravel-crm::lang.verify_connection')) }}"
                        wire:click="verifyConnection"
                        icon="o-shield-check"
                        class="btn-outline"
                        spinner="verifyConnection"
                    />
                    @if($isConfigured || $activeDriver === $driver)
                        <x-mary-button
                            label="{{ ucfirst(__('laravel-crm::lang.disconnect')) }}"
                            wire:click="disconnect"
                            wire:confirm="Disconnect the active SMS provider and remove its stored credentials?"
                            data-agent-confirm="Disconnect the active SMS provider and remove its stored credentials"
                            class="btn-outline btn-error"
                            spinner="disconnect"
                        />
                    @endif
                </div>
            </form>

            <div class="border-t border-base-300 pt-6 grid gap-4">
                <div>
                    <h3 class="text-sm font-semibold">{{ ucfirst(__('laravel-crm::lang.send_test_sms')) }}</h3>
                    <p class="text-xs text-base-content/70 mt-0.5">{{ __('laravel-crm::lang.send_test_sms_hint') }}</p>
                </div>

                @if($testResult)
                    <div role="alert" class="alert {{ $testResult['ok'] ? 'alert-success' : 'alert-error' }}">
                        <x-mary-icon name="{{ $testResult['ok'] ? 'o-check-circle' : 'o-x-circle' }}" class="w-5 h-5 shrink-0" />
                        <span>{{ $testResult['message'] }}</span>
                    </div>
                @endif

                <form wire:submit="sendTestSms" class="grid md:grid-cols-3 gap-4 items-end">
                    <x-mary-input
                        wire:model="test_to"
                        label="{{ ucfirst(__('laravel-crm::lang.recipient_phone')) }}"
                        placeholder="+15551234567"
                    />
                    <x-mary-input
                        wire:model="test_message"
                        label="{{ ucfirst(__('laravel-crm::lang.message')) }}"
                        placeholder="Test SMS from Laravel CRM."
                    />
                    <div>
                        <x-mary-button
                            label="{{ ucfirst(__('laravel-crm::lang.send_test_sms')) }}"
                            icon="o-paper-airplane"
                            type="submit"
                            class="btn-outline w-full md:w-auto"
                            spinner="sendTestSms"
                        />
                    </div>
                </form>
            </div>
        </div>
    </x-laravel-crm::integration-tabs>
</div>
