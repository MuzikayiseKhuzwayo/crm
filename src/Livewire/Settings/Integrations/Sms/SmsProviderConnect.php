<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Integrations\Sms;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Crypt;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\AndroidGatewayDriver;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;

class SmsProviderConnect extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $driver = SmsManager::DRIVER_ANDROID;

    // Android SMS Gateway / TextBee
    public string $android_mode = AndroidGatewayDriver::MODE_TEXTBEE;

    public ?string $android_base_url = null;

    public ?string $android_device_id = null;

    public ?string $android_api_key_input = null;

    public ?string $android_username = null;

    public ?string $android_password_input = null;

    public ?string $android_default_from = null;

    // Telnyx
    public ?string $telnyx_api_key_input = null;

    public ?string $telnyx_messaging_profile_id = null;

    public ?string $telnyx_default_from = null;

    // Twilio
    public ?string $twilio_account_sid = null;

    public ?string $twilio_auth_token_input = null;

    public ?string $twilio_default_from = null;

    public ?string $twilio_messaging_service_sid = null;

    // Custom HTTP / Webhook
    public ?string $custom_http_url = null;

    public string $custom_http_method = 'POST';

    public ?string $custom_http_headers_input = null;

    public ?string $custom_http_payload_template = null;

    public ?string $custom_http_message_id_path = null;

    public ?string $custom_http_verify_url = null;

    public ?string $custom_http_default_from = null;

    // ClickSend
    public ?string $clicksend_username_input = null;

    public ?string $clicksend_api_key_input = null;

    public ?string $clicksend_default_from = null;

    // WhatsApp Cloud API (Meta)
    public ?string $whatsapp_cloud_phone_number_id = null;

    public ?string $whatsapp_cloud_access_token_input = null;

    public ?string $whatsapp_cloud_template_name = null;

    public string $whatsapp_cloud_template_language = 'en_US';

    public ?string $whatsapp_cloud_default_from = null;

    // Twilio WhatsApp
    public ?string $twilio_whatsapp_account_sid = null;

    public ?string $twilio_whatsapp_auth_token_input = null;

    public ?string $twilio_whatsapp_default_from = null;

    public ?string $twilio_whatsapp_content_sid = null;

    // Test SMS form
    public ?string $test_to = null;

    public ?string $test_message = 'Test SMS from Laravel CRM.';

    /**
     * Read-only masked credential state — never seeded with raw secrets so
     * Livewire snapshots cannot leak stored credentials to the client.
     */
    #[Locked]
    public bool $has_android_api_key = false;

    #[Locked]
    public ?string $android_api_key_mask = null;

    #[Locked]
    public bool $has_android_password = false;

    #[Locked]
    public ?string $android_password_mask = null;

    #[Locked]
    public bool $has_telnyx_api_key = false;

    #[Locked]
    public ?string $telnyx_api_key_mask = null;

    #[Locked]
    public bool $has_twilio_auth_token = false;

    #[Locked]
    public ?string $twilio_auth_token_mask = null;

    #[Locked]
    public bool $has_custom_http_headers = false;

    #[Locked]
    public ?string $custom_http_headers_mask = null;

    #[Locked]
    public bool $has_clicksend_username = false;

    #[Locked]
    public ?string $clicksend_username_mask = null;

    #[Locked]
    public bool $has_clicksend_api_key = false;

    #[Locked]
    public ?string $clicksend_api_key_mask = null;

    #[Locked]
    public bool $has_whatsapp_cloud_access_token = false;

    #[Locked]
    public ?string $whatsapp_cloud_access_token_mask = null;

    #[Locked]
    public bool $has_twilio_whatsapp_auth_token = false;

    #[Locked]
    public ?string $twilio_whatsapp_auth_token_mask = null;

    #[Locked]
    public ?string $activeDriver = null;

    #[Locked]
    public bool $isConfigured = false;

    #[Locked]
    public bool $verified = false;

    #[Locked]
    public ?float $balance = null;

    #[Locked]
    public ?string $verifyMessage = null;

    #[Locked]
    public ?string $errorMessage = null;

    /** @var array{ok: bool, message: string, message_id: ?string}|null */
    #[Locked]
    public ?array $testResult = null;

    public function mount(SmsManager $smsManager, SettingService $settings): void
    {
        $active = $smsManager->activeDriverKey();
        $this->driver = $active ?? SmsManager::DRIVER_ANDROID;

        $this->loadStoredState($smsManager, $settings);
    }

    public function updatedDriver(): void
    {
        $this->resetValidation();
        $this->verified = false;
        $this->balance = null;
        $this->verifyMessage = null;
        $this->errorMessage = null;
        $this->testResult = null;
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function providerOptions(): array
    {
        return [
            ['id' => SmsManager::DRIVER_ANDROID, 'name' => 'Android SMS Gateway / TextBee'],
            ['id' => SmsManager::DRIVER_TELNYX, 'name' => 'Telnyx'],
            ['id' => SmsManager::DRIVER_TWILIO, 'name' => 'Twilio'],
            ['id' => SmsManager::DRIVER_CUSTOM_HTTP, 'name' => 'Custom HTTP / Webhook (Evolution API / WAHA / n8n)'],
            ['id' => SmsManager::DRIVER_CLICKSEND, 'name' => 'ClickSend'],
            ['id' => SmsManager::DRIVER_WHATSAPP_CLOUD, 'name' => 'WhatsApp Cloud API (Meta)'],
            ['id' => SmsManager::DRIVER_TWILIO_WHATSAPP, 'name' => 'Twilio WhatsApp'],
        ];
    }

    public function applyWhatsAppWebhookPreset(string $preset): void
    {
        $this->driver = SmsManager::DRIVER_CUSTOM_HTTP;
        $this->custom_http_method = 'POST';

        if ($preset === 'evolution') {
            $this->custom_http_url = 'https://evolution.example.com/message/sendText/default';
            $this->custom_http_payload_template = '{"number": "{{to}}", "text": "{{body}}"}';
            $this->custom_http_message_id_path = 'key.id';
            $this->custom_http_headers_input = '{"apikey": "YOUR_EVOLUTION_API_KEY"}';
        } elseif ($preset === 'waha') {
            $this->custom_http_url = 'https://waha.example.com/api/sendText';
            $this->custom_http_payload_template = '{"chatId": "{{to}}", "text": "{{body}}", "session": "default"}';
            $this->custom_http_message_id_path = 'id';
            $this->custom_http_headers_input = '{"X-Api-Key": "YOUR_WAHA_API_KEY"}';
        }
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function androidModeOptions(): array
    {
        return [
            ['id' => AndroidGatewayDriver::MODE_TEXTBEE, 'name' => 'TextBee Cloud (api.textbee.dev)'],
            ['id' => AndroidGatewayDriver::MODE_SELF_HOSTED, 'name' => 'Self-Hosted Android SMS Gateway'],
            ['id' => AndroidGatewayDriver::MODE_TRACCAR, 'name' => 'Traccar SMS Gateway'],
        ];
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function httpMethodOptions(): array
    {
        return [
            ['id' => 'POST', 'name' => 'POST'],
            ['id' => 'PUT', 'name' => 'PUT'],
            ['id' => 'PATCH', 'name' => 'PATCH'],
        ];
    }

    protected function rules(): array
    {
        $rules = [
            'driver' => 'required|in:android,telnyx,twilio,custom_http,clicksend,whatsapp_cloud,twilio_whatsapp',
        ];

        return match ($this->driver) {
            SmsManager::DRIVER_ANDROID => array_merge($rules, [
                'android_mode' => 'required|in:textbee,self_hosted,traccar',
                'android_base_url' => $this->android_mode === AndroidGatewayDriver::MODE_TEXTBEE
                    ? 'nullable|url|max:500'
                    : 'required|url|max:500',
                'android_device_id' => $this->android_mode === AndroidGatewayDriver::MODE_TEXTBEE
                    ? 'required|string|max:255'
                    : 'nullable|string|max:255',
                'android_api_key_input' => ($this->android_mode !== AndroidGatewayDriver::MODE_SELF_HOSTED && ! $this->has_android_api_key)
                    ? 'required|string|max:500'
                    : 'nullable|string|max:500',
                'android_username' => 'nullable|string|max:255',
                'android_password_input' => 'nullable|string|max:500',
                'android_default_from' => 'nullable|string|max:32',
            ]),
            SmsManager::DRIVER_TELNYX => array_merge($rules, [
                'telnyx_api_key_input' => $this->has_telnyx_api_key ? 'nullable|string|max:500' : 'required|string|max:500',
                'telnyx_messaging_profile_id' => 'nullable|string|max:255',
                'telnyx_default_from' => filled($this->telnyx_messaging_profile_id)
                    ? 'nullable|string|max:32'
                    : 'required|string|max:32',
            ]),
            SmsManager::DRIVER_TWILIO => array_merge($rules, [
                'twilio_account_sid' => 'required|string|max:255',
                'twilio_auth_token_input' => $this->has_twilio_auth_token ? 'nullable|string|max:500' : 'required|string|max:500',
                'twilio_default_from' => 'nullable|string|max:32',
                'twilio_messaging_service_sid' => 'nullable|string|max:255',
            ]),
            SmsManager::DRIVER_CUSTOM_HTTP => array_merge($rules, [
                'custom_http_url' => 'required|url|max:500',
                'custom_http_method' => 'required|in:POST,PUT,PATCH',
                'custom_http_headers_input' => 'nullable|json|max:4000',
                'custom_http_payload_template' => 'nullable|json|max:4000',
                'custom_http_message_id_path' => 'nullable|string|max:255',
                'custom_http_verify_url' => 'nullable|url|max:500',
                'custom_http_default_from' => 'nullable|string|max:32',
            ]),
            SmsManager::DRIVER_CLICKSEND => array_merge($rules, [
                'clicksend_username_input' => $this->has_clicksend_username ? 'nullable|string|max:255' : 'required|string|max:255',
                'clicksend_api_key_input' => $this->has_clicksend_api_key ? 'nullable|string|max:255' : 'required|string|max:255',
                'clicksend_default_from' => 'nullable|string|max:32',
            ]),
            SmsManager::DRIVER_WHATSAPP_CLOUD => array_merge($rules, [
                'whatsapp_cloud_phone_number_id' => 'required|string|max:128',
                'whatsapp_cloud_access_token_input' => $this->has_whatsapp_cloud_access_token ? 'nullable|string|max:1000' : 'required|string|max:1000',
                'whatsapp_cloud_template_name' => 'nullable|string|max:255',
                'whatsapp_cloud_template_language' => 'required|string|max:32',
                'whatsapp_cloud_default_from' => 'nullable|string|max:64',
            ]),
            SmsManager::DRIVER_TWILIO_WHATSAPP => array_merge($rules, [
                'twilio_whatsapp_account_sid' => 'nullable|string|max:255',
                'twilio_whatsapp_auth_token_input' => 'nullable|string|max:500',
                'twilio_whatsapp_default_from' => 'required|string|max:64',
                'twilio_whatsapp_content_sid' => 'nullable|string|max:255',
            ]),
            default => $rules,
        };
    }

    public function save(SmsManager $smsManager, SettingService $settings): void
    {
        $this->authorize('update', Setting::class);

        $this->validate();

        Setting::updateOrCreate(['name' => 'sms_driver'], ['value' => $this->driver]);

        match ($this->driver) {
            SmsManager::DRIVER_ANDROID => $this->saveAndroidSettings(),
            SmsManager::DRIVER_TELNYX => $this->saveTelnyxSettings(),
            SmsManager::DRIVER_TWILIO => $this->saveTwilioSettings(),
            SmsManager::DRIVER_CUSTOM_HTTP => $this->saveCustomHttpSettings(),
            SmsManager::DRIVER_CLICKSEND => $this->saveClickSendSettings(),
            SmsManager::DRIVER_WHATSAPP_CLOUD => $this->saveWhatsAppCloudSettings(),
            SmsManager::DRIVER_TWILIO_WHATSAPP => $this->saveTwilioWhatsAppSettings(),
            default => null,
        };

        $this->clearSecretInputs();

        $smsManager->refresh();
        $this->loadStoredState($smsManager, $settings);
        $this->runVerification($smsManager);

        if ($this->verified) {
            $this->success($this->verifyMessage ?: __('laravel-crm::lang.sms_provider_connected'));
        } else {
            $this->warning(__('laravel-crm::lang.sms_provider_saved_verify_failed').($this->errorMessage ? ': '.$this->errorMessage : ''));
        }
    }

    public function verifyConnection(SmsManager $smsManager): void
    {
        $this->authorize('update', Setting::class);

        $smsManager->refresh();
        $this->runVerification($smsManager, $this->driver);

        if ($this->verified) {
            $this->success($this->verifyMessage ?: __('laravel-crm::lang.sms_provider_connected'));
        } else {
            $this->error($this->errorMessage ?? __('laravel-crm::lang.connection_failed'));
        }
    }

    public function sendTestSms(SmsManager $smsManager): void
    {
        $this->authorize('update', Setting::class);

        $this->validate([
            'test_to' => 'required|string|max:32',
            'test_message' => 'required|string|max:480',
        ]);

        $smsManager->refresh();
        $result = $smsManager->send(
            trim((string) $this->test_to),
            trim((string) $this->test_message),
            driver: $this->driver,
        );

        if ($result->ok) {
            $message = __('laravel-crm::lang.sms_test_sent').($result->messageId ? " (ID: {$result->messageId})" : '');
            $this->testResult = [
                'ok' => true,
                'message' => $message,
                'message_id' => $result->messageId,
            ];
            $this->success($message);
        } else {
            $error = $result->error ?? __('laravel-crm::lang.sms_test_failed');
            $this->testResult = [
                'ok' => false,
                'message' => $error,
                'message_id' => $result->messageId,
            ];
            $this->error($error);
        }
    }

    public function disconnect(SmsManager $smsManager, SettingService $settings): void
    {
        $this->authorize('update', Setting::class);

        $keys = array_merge(['sms_driver'], $this->settingKeysForDriver($this->driver));

        Setting::whereIn('name', $keys)->delete();

        $this->clearSecretInputs();
        $this->resetNonSecretFieldsForDriver($this->driver);

        $this->verified = false;
        $this->balance = null;
        $this->verifyMessage = null;
        $this->errorMessage = null;
        $this->testResult = null;

        $smsManager->refresh();
        $this->loadStoredState($smsManager, $settings);

        $this->success(__('laravel-crm::lang.sms_provider_disconnected'));
    }

    private function saveAndroidSettings(): void
    {
        Setting::updateOrCreate(['name' => 'sms_android_mode'], ['value' => $this->android_mode]);
        Setting::updateOrCreate(['name' => 'sms_android_base_url'], ['value' => $this->nullableTrim($this->android_base_url)]);
        Setting::updateOrCreate(['name' => 'sms_android_device_id'], ['value' => $this->nullableTrim($this->android_device_id)]);
        Setting::updateOrCreate(['name' => 'sms_android_username'], ['value' => $this->nullableTrim($this->android_username)]);
        Setting::updateOrCreate(['name' => 'sms_android_default_from'], ['value' => $this->nullableTrim($this->android_default_from)]);

        if (filled($this->android_api_key_input)) {
            $this->persistEncryptedSecret('sms_android_api_key', (string) $this->android_api_key_input);
        }

        if (filled($this->android_password_input)) {
            $this->persistEncryptedSecret('sms_android_password', (string) $this->android_password_input);
        }
    }

    private function saveTelnyxSettings(): void
    {
        if (filled($this->telnyx_api_key_input)) {
            $this->persistEncryptedSecret('sms_telnyx_api_key', (string) $this->telnyx_api_key_input);
        }

        Setting::updateOrCreate(['name' => 'sms_telnyx_messaging_profile_id'], ['value' => $this->nullableTrim($this->telnyx_messaging_profile_id)]);
        Setting::updateOrCreate(['name' => 'sms_telnyx_default_from'], ['value' => $this->nullableTrim($this->telnyx_default_from)]);
    }

    private function saveTwilioSettings(): void
    {
        Setting::updateOrCreate(['name' => 'sms_twilio_account_sid'], ['value' => $this->nullableTrim($this->twilio_account_sid)]);
        Setting::updateOrCreate(['name' => 'sms_twilio_default_from'], ['value' => $this->nullableTrim($this->twilio_default_from)]);
        Setting::updateOrCreate(['name' => 'sms_twilio_messaging_service_sid'], ['value' => $this->nullableTrim($this->twilio_messaging_service_sid)]);

        if (filled($this->twilio_auth_token_input)) {
            $this->persistEncryptedSecret('sms_twilio_auth_token', (string) $this->twilio_auth_token_input);
        }
    }

    private function saveCustomHttpSettings(): void
    {
        Setting::updateOrCreate(['name' => 'sms_custom_http_url'], ['value' => $this->nullableTrim($this->custom_http_url)]);
        Setting::updateOrCreate(['name' => 'sms_custom_http_method'], ['value' => $this->custom_http_method]);
        Setting::updateOrCreate(['name' => 'sms_custom_http_payload_template'], ['value' => $this->nullableTrim($this->custom_http_payload_template)]);
        Setting::updateOrCreate(['name' => 'sms_custom_http_message_id_path'], ['value' => $this->nullableTrim($this->custom_http_message_id_path)]);
        Setting::updateOrCreate(['name' => 'sms_custom_http_verify_url'], ['value' => $this->nullableTrim($this->custom_http_verify_url)]);
        Setting::updateOrCreate(['name' => 'sms_custom_http_default_from'], ['value' => $this->nullableTrim($this->custom_http_default_from)]);

        if (filled($this->custom_http_headers_input)) {
            $this->persistEncryptedSecret('sms_custom_http_headers', trim((string) $this->custom_http_headers_input));
        }
    }

    private function saveClickSendSettings(): void
    {
        if (filled($this->clicksend_username_input)) {
            $this->persistEncryptedSecret('clicksend_username', trim((string) $this->clicksend_username_input));
        }

        if (filled($this->clicksend_api_key_input)) {
            $this->persistEncryptedSecret('clicksend_api_key', trim((string) $this->clicksend_api_key_input));
        }

        Setting::updateOrCreate(['name' => 'clicksend_default_from'], ['value' => $this->nullableTrim($this->clicksend_default_from)]);
    }

    private function saveWhatsAppCloudSettings(): void
    {
        Setting::updateOrCreate(['name' => 'sms_whatsapp_cloud_phone_number_id'], ['value' => $this->nullableTrim($this->whatsapp_cloud_phone_number_id)]);
        Setting::updateOrCreate(['name' => 'sms_whatsapp_cloud_template_name'], ['value' => $this->nullableTrim($this->whatsapp_cloud_template_name)]);
        Setting::updateOrCreate(['name' => 'sms_whatsapp_cloud_template_language'], ['value' => $this->nullableTrim($this->whatsapp_cloud_template_language) ?? 'en_US']);
        Setting::updateOrCreate(['name' => 'sms_whatsapp_cloud_default_from'], ['value' => $this->nullableTrim($this->whatsapp_cloud_default_from)]);

        if (filled($this->whatsapp_cloud_access_token_input)) {
            $this->persistEncryptedSecret('sms_whatsapp_cloud_access_token', trim((string) $this->whatsapp_cloud_access_token_input));
        }
    }

    private function saveTwilioWhatsAppSettings(): void
    {
        Setting::updateOrCreate(['name' => 'sms_twilio_whatsapp_account_sid'], ['value' => $this->nullableTrim($this->twilio_whatsapp_account_sid)]);
        Setting::updateOrCreate(['name' => 'sms_twilio_whatsapp_default_from'], ['value' => $this->nullableTrim($this->twilio_whatsapp_default_from)]);
        Setting::updateOrCreate(['name' => 'sms_twilio_whatsapp_content_sid'], ['value' => $this->nullableTrim($this->twilio_whatsapp_content_sid)]);

        if (filled($this->twilio_whatsapp_auth_token_input)) {
            $this->persistEncryptedSecret('sms_twilio_whatsapp_auth_token', trim((string) $this->twilio_whatsapp_auth_token_input));
        }
    }

    private function persistEncryptedSecret(string $name, string $plainValue): void
    {
        Setting::updateOrCreate(
            ['name' => $name],
            ['value' => SettingService::ENCRYPTED_PREFIX.Crypt::encryptString($plainValue)]
        );
    }

    private function loadStoredState(SmsManager $smsManager, SettingService $settings): void
    {
        $this->activeDriver = $smsManager->activeDriverKey();
        $this->isConfigured = $smsManager->isConfigured();

        // Android
        $this->android_mode = (string) ($settings->get('sms_android_mode') ?: AndroidGatewayDriver::MODE_TEXTBEE);
        $this->android_base_url = $settings->get('sms_android_base_url') ?: null;
        $this->android_device_id = $settings->get('sms_android_device_id') ?: null;
        $this->android_username = $settings->get('sms_android_username') ?: null;
        $this->android_default_from = $settings->get('sms_android_default_from') ?: null;

        $androidApiKey = $settings->get('sms_android_api_key');
        $this->has_android_api_key = filled($androidApiKey);
        $this->android_api_key_mask = $this->has_android_api_key ? $this->mask($androidApiKey) : null;

        $androidPassword = $settings->get('sms_android_password');
        $this->has_android_password = filled($androidPassword);
        $this->android_password_mask = $this->has_android_password ? $this->mask($androidPassword) : null;

        // Telnyx
        $telnyxApiKey = $settings->get('sms_telnyx_api_key');
        $this->has_telnyx_api_key = filled($telnyxApiKey);
        $this->telnyx_api_key_mask = $this->has_telnyx_api_key ? $this->mask($telnyxApiKey) : null;
        $this->telnyx_messaging_profile_id = $settings->get('sms_telnyx_messaging_profile_id') ?: null;
        $this->telnyx_default_from = $settings->get('sms_telnyx_default_from') ?: null;

        // Twilio
        $this->twilio_account_sid = $settings->get('sms_twilio_account_sid') ?: null;
        $twilioToken = $settings->get('sms_twilio_auth_token');
        $this->has_twilio_auth_token = filled($twilioToken);
        $this->twilio_auth_token_mask = $this->has_twilio_auth_token ? $this->mask($twilioToken) : null;
        $this->twilio_default_from = $settings->get('sms_twilio_default_from') ?: null;
        $this->twilio_messaging_service_sid = $settings->get('sms_twilio_messaging_service_sid') ?: null;

        // Custom HTTP
        $this->custom_http_url = $settings->get('sms_custom_http_url') ?: null;
        $this->custom_http_method = (string) ($settings->get('sms_custom_http_method') ?: 'POST');
        $customHeaders = $settings->get('sms_custom_http_headers');
        $this->has_custom_http_headers = filled($customHeaders);
        $this->custom_http_headers_mask = $this->has_custom_http_headers ? '•••••••• (stored JSON headers)' : null;
        $this->custom_http_payload_template = $settings->get('sms_custom_http_payload_template') ?: null;
        $this->custom_http_message_id_path = $settings->get('sms_custom_http_message_id_path') ?: null;
        $this->custom_http_verify_url = $settings->get('sms_custom_http_verify_url') ?: null;
        $this->custom_http_default_from = $settings->get('sms_custom_http_default_from') ?: null;

        // ClickSend
        $csUser = $settings->get('clicksend_username');
        $this->has_clicksend_username = filled($csUser);
        $this->clicksend_username_mask = $this->has_clicksend_username ? $this->mask($csUser) : null;

        $csKey = $settings->get('clicksend_api_key');
        $this->has_clicksend_api_key = filled($csKey);
        $this->clicksend_api_key_mask = $this->has_clicksend_api_key ? $this->mask($csKey) : null;

        $this->clicksend_default_from = $settings->get('clicksend_default_from') ?: null;

        // WhatsApp Cloud API
        $this->whatsapp_cloud_phone_number_id = $settings->get('sms_whatsapp_cloud_phone_number_id') ?: null;
        $waToken = $settings->get('sms_whatsapp_cloud_access_token');
        $this->has_whatsapp_cloud_access_token = filled($waToken);
        $this->whatsapp_cloud_access_token_mask = $this->has_whatsapp_cloud_access_token ? $this->mask($waToken) : null;
        $this->whatsapp_cloud_template_name = $settings->get('sms_whatsapp_cloud_template_name') ?: null;
        $this->whatsapp_cloud_template_language = (string) ($settings->get('sms_whatsapp_cloud_template_language') ?: 'en_US');
        $this->whatsapp_cloud_default_from = $settings->get('sms_whatsapp_cloud_default_from') ?: null;

        // Twilio WhatsApp
        $this->twilio_whatsapp_account_sid = $settings->get('sms_twilio_whatsapp_account_sid') ?: null;
        $twWaToken = $settings->get('sms_twilio_whatsapp_auth_token');
        $this->has_twilio_whatsapp_auth_token = filled($twWaToken);
        $this->twilio_whatsapp_auth_token_mask = $this->has_twilio_whatsapp_auth_token ? $this->mask($twWaToken) : null;
        $this->twilio_whatsapp_default_from = $settings->get('sms_twilio_whatsapp_default_from') ?: null;
        $this->twilio_whatsapp_content_sid = $settings->get('sms_twilio_whatsapp_content_sid') ?: null;
    }

    private function runVerification(SmsManager $smsManager, ?string $driver = null): void
    {
        $result = $smsManager->verify($driver);

        $this->verified = $result->ok;
        $this->balance = $result->balance;
        $this->verifyMessage = $result->message;
        $this->errorMessage = $result->error;
    }

    private function clearSecretInputs(): void
    {
        $this->android_api_key_input = null;
        $this->android_password_input = null;
        $this->telnyx_api_key_input = null;
        $this->twilio_auth_token_input = null;
        $this->custom_http_headers_input = null;
        $this->clicksend_username_input = null;
        $this->clicksend_api_key_input = null;
        $this->whatsapp_cloud_access_token_input = null;
        $this->twilio_whatsapp_auth_token_input = null;
    }

    /**
     * @return array<int, string>
     */
    private function settingKeysForDriver(string $driver): array
    {
        return match ($driver) {
            SmsManager::DRIVER_ANDROID => [
                'sms_android_mode',
                'sms_android_base_url',
                'sms_android_device_id',
                'sms_android_api_key',
                'sms_android_username',
                'sms_android_password',
                'sms_android_default_from',
            ],
            SmsManager::DRIVER_TELNYX => [
                'sms_telnyx_api_key',
                'sms_telnyx_messaging_profile_id',
                'sms_telnyx_default_from',
            ],
            SmsManager::DRIVER_TWILIO => [
                'sms_twilio_account_sid',
                'sms_twilio_auth_token',
                'sms_twilio_default_from',
                'sms_twilio_messaging_service_sid',
            ],
            SmsManager::DRIVER_CUSTOM_HTTP => [
                'sms_custom_http_url',
                'sms_custom_http_method',
                'sms_custom_http_headers',
                'sms_custom_http_payload_template',
                'sms_custom_http_message_id_path',
                'sms_custom_http_verify_url',
                'sms_custom_http_default_from',
            ],
            SmsManager::DRIVER_CLICKSEND => [
                'clicksend_username',
                'clicksend_api_key',
                'clicksend_default_from',
            ],
            SmsManager::DRIVER_WHATSAPP_CLOUD => [
                'sms_whatsapp_cloud_phone_number_id',
                'sms_whatsapp_cloud_access_token',
                'sms_whatsapp_cloud_template_name',
                'sms_whatsapp_cloud_template_language',
                'sms_whatsapp_cloud_default_from',
            ],
            SmsManager::DRIVER_TWILIO_WHATSAPP => [
                'sms_twilio_whatsapp_account_sid',
                'sms_twilio_whatsapp_auth_token',
                'sms_twilio_whatsapp_default_from',
                'sms_twilio_whatsapp_content_sid',
            ],
            default => [],
        };
    }

    private function resetNonSecretFieldsForDriver(string $driver): void
    {
        match ($driver) {
            SmsManager::DRIVER_ANDROID => [
                $this->android_mode = AndroidGatewayDriver::MODE_TEXTBEE,
                $this->android_base_url = null,
                $this->android_device_id = null,
                $this->android_username = null,
                $this->android_default_from = null,
            ],
            SmsManager::DRIVER_TELNYX => [
                $this->telnyx_messaging_profile_id = null,
                $this->telnyx_default_from = null,
            ],
            SmsManager::DRIVER_TWILIO => [
                $this->twilio_account_sid = null,
                $this->twilio_default_from = null,
                $this->twilio_messaging_service_sid = null,
            ],
            SmsManager::DRIVER_CUSTOM_HTTP => [
                $this->custom_http_url = null,
                $this->custom_http_method = 'POST',
                $this->custom_http_payload_template = null,
                $this->custom_http_message_id_path = null,
                $this->custom_http_verify_url = null,
                $this->custom_http_default_from = null,
            ],
            SmsManager::DRIVER_CLICKSEND => [
                $this->clicksend_default_from = null,
            ],
            SmsManager::DRIVER_WHATSAPP_CLOUD => [
                $this->whatsapp_cloud_phone_number_id = null,
                $this->whatsapp_cloud_template_name = null,
                $this->whatsapp_cloud_template_language = 'en_US',
                $this->whatsapp_cloud_default_from = null,
            ],
            SmsManager::DRIVER_TWILIO_WHATSAPP => [
                $this->twilio_whatsapp_account_sid = null,
                $this->twilio_whatsapp_default_from = null,
                $this->twilio_whatsapp_content_sid = null,
            ],
            default => null,
        };
    }

    private function mask(?string $value): string
    {
        $value = (string) $value;

        if (mb_strlen($value) <= 4) {
            return str_repeat('•', max(4, mb_strlen($value)));
        }

        return str_repeat('•', 8).mb_substr($value, -4);
    }

    private function nullableTrim(?string $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }

    public function render()
    {
        return view('laravel-crm::livewire.settings.integrations.sms.sms-provider-connect', [
            'providerOptions' => $this->providerOptions(),
            'androidModeOptions' => $this->androidModeOptions(),
            'httpMethodOptions' => $this->httpMethodOptions(),
        ])->layout('laravel-crm::layouts.app');
    }
}
