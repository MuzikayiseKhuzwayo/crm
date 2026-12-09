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
                        <div class="flex flex-wrap items-center gap-2 pb-1">
                            <span class="text-xs text-base-content/70">WhatsApp bridge quick presets:</span>
                            <x-mary-button label="Evolution API Preset" wire:click="applyWhatsAppWebhookPreset('evolution')" class="btn-xs btn-outline" type="button" />
                            <x-mary-button label="WAHA Preset" wire:click="applyWhatsAppWebhookPreset('waha')" class="btn-xs btn-outline" type="button" />
                        </div>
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
                    @elseif($driver === 'whatsapp_cloud')
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="whatsapp_cloud_phone_number_id"
                                label="Phone Number ID"
                                placeholder="e.g. 123456789012345"
                                hint="Found in Meta WhatsApp Manager → API Setup"
                            />
                            <x-mary-input
                                wire:model="whatsapp_cloud_access_token_input"
                                type="password"
                                data-agent-secret="true"
                                label="Permanent Access Token"
                                placeholder="{{ $whatsapp_cloud_access_token_mask ? $whatsapp_cloud_access_token_mask.' (leave blank to keep current)' : 'Enter Meta System User Access Token' }}"
                            />
                        </div>
                        <div class="grid md:grid-cols-3 gap-4">
                            <x-mary-input
                                wire:model="whatsapp_cloud_template_name"
                                label="Default Approved Template (optional)"
                                placeholder="e.g. outreach_intro"
                                hint="Required by Meta for cold messages outside the 24h reply window; leave blank for free-form text"
                            />
                            <x-mary-input
                                wire:model="whatsapp_cloud_template_language"
                                label="Template Language Code"
                                placeholder="en_US"
                            />
                            <x-mary-input
                                wire:model="whatsapp_cloud_default_from"
                                label="Display From Number (optional)"
                                placeholder="+27821234567"
                            />
                        </div>
                    @elseif($driver === 'twilio_whatsapp')
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="twilio_whatsapp_account_sid"
                                label="Twilio Account SID (optional)"
                                placeholder="Leave blank to reuse Twilio SMS Account SID"
                            />
                            <x-mary-input
                                wire:model="twilio_whatsapp_auth_token_input"
                                type="password"
                                data-agent-secret="true"
                                label="Twilio Auth Token (optional)"
                                placeholder="{{ $twilio_whatsapp_auth_token_mask ? $twilio_whatsapp_auth_token_mask.' (leave blank to keep current)' : 'Leave blank to reuse Twilio SMS Auth Token' }}"
                            />
                        </div>
                        <div class="grid md:grid-cols-2 gap-4">
                            <x-mary-input
                                wire:model="twilio_whatsapp_default_from"
                                label="WhatsApp Sender Number"
                                placeholder="+14155238886 or whatsapp:+14155238886"
                                hint="whatsapp: prefix is added automatically if omitted"
                            />
                            <x-mary-input
                                wire:model="twilio_whatsapp_content_sid"
                                label="Twilio Content Template SID (optional)"
                                placeholder="HXxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"
                                hint="Required for cold WhatsApp outreach outside the 24h reply window"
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
