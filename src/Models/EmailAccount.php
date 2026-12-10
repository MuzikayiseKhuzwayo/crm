<?php

namespace VentureDrake\LaravelCrm\Models;

use App\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class EmailAccount extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const DRIVERS = [
        'smtp',
        'resend',
        'postmark',
        'mailgun',
        'ses',
        'brevo',
    ];

    public const SECRET_KEYS = [
        'password',
        'api_key',
        'server_token',
        'secret',
        'secret_access_key',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['credentials'];

    protected $attributes = [
        'daily_limit' => 50,
        'sent_today' => 0,
        'warmup_enabled' => false,
        'warmup_start_limit' => 5,
        'warmup_daily_increment' => 5,
        'warmup_max_limit' => 50,
        'cross_warmup_enabled' => false,
        'cross_warmup_daily_target' => 5,
        'cross_warmup_sent_today' => 0,
        'min_delay_seconds' => 30,
        'max_delay_seconds' => 120,
        'consecutive_failures' => 0,
        'circuit_broken' => false,
        'is_active' => true,
        'is_default' => false,
    ];

    protected $casts = [
        'credentials' => 'encrypted:array',
        'daily_limit' => 'integer',
        'sent_today' => 'integer',
        'sent_today_date' => 'date',
        'warmup_enabled' => 'boolean',
        'warmup_started_at' => 'datetime',
        'warmup_start_limit' => 'integer',
        'warmup_daily_increment' => 'integer',
        'warmup_max_limit' => 'integer',
        'cross_warmup_enabled' => 'boolean',
        'cross_warmup_daily_target' => 'integer',
        'cross_warmup_sent_today' => 'integer',
        'cross_warmup_sent_date' => 'date',
        'min_delay_seconds' => 'integer',
        'max_delay_seconds' => 'integer',
        'consecutive_failures' => 'integer',
        'circuit_broken' => 'boolean',
        'circuit_broken_at' => 'datetime',
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'last_verified_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'email_accounts';
    }

    public function ownerUser()
    {
        return $this->belongsTo(User::class, 'user_owner_id');
    }

    public function channelIdentity()
    {
        return $this->belongsTo(ChannelIdentity::class, 'channel_identity_id');
    }

    public function campaigns()
    {
        return $this->hasMany(EmailCampaign::class, 'email_account_id');
    }

    public function recipients()
    {
        return $this->hasMany(EmailCampaignRecipient::class, 'email_account_id');
    }

    public function effectiveSentToday(?CarbonInterface $now = null): int
    {
        $today = ($now ?? now())->toDateString();

        if (! $this->sent_today_date || $this->sent_today_date->toDateString() !== $today) {
            return 0;
        }

        return (int) $this->sent_today;
    }

    public function remainingToday(?CarbonInterface $now = null): int
    {
        return app(EmailWarmupGovernor::class)->remainingCapacity($this, $now);
    }

    public function hasDailyCapacity(?CarbonInterface $now = null): bool
    {
        return app(EmailWarmupGovernor::class)->canSend($this, $now);
    }

    public function recordSend(?CarbonInterface $now = null): void
    {
        $timestamp = $now ?? now();
        $todayStr = $timestamp->toDateString();

        $updated = static::withoutGlobalScopes()
            ->where('id', $this->id)
            ->whereDate('sent_today_date', $todayStr)
            ->update([
                'sent_today' => DB::raw('sent_today + 1'),
                'updated_at' => $timestamp,
            ]);

        if ($updated === 0) {
            $reset = static::withoutGlobalScopes()
                ->where('id', $this->id)
                ->where(function ($q) use ($todayStr) {
                    $q->whereNull('sent_today_date')
                        ->orWhereDate('sent_today_date', '!=', $todayStr);
                })
                ->update([
                    'sent_today' => 1,
                    'sent_today_date' => $todayStr,
                    'updated_at' => $timestamp,
                ]);

            if ($reset === 0) {
                static::withoutGlobalScopes()
                    ->where('id', $this->id)
                    ->whereDate('sent_today_date', $todayStr)
                    ->update([
                        'sent_today' => DB::raw('sent_today + 1'),
                        'updated_at' => $timestamp,
                    ]);
            }
        }

        $this->refresh();
    }

    public function maskedCredentials(): array
    {
        $creds = is_array($this->credentials) ? $this->credentials : [];
        $masked = [];

        foreach ($creds as $key => $value) {
            if (in_array($key, self::SECRET_KEYS, true)) {
                $masked[$key] = self::maskSecret(is_scalar($value) ? (string) $value : '');
            } else {
                $masked[$key] = $value;
            }
        }

        return $masked;
    }

    public static function maskSecret(?string $value): string
    {
        $value = (string) ($value ?? '');

        if ($value === '') {
            return '';
        }

        $len = mb_strlen($value);

        if ($len <= 4) {
            return str_repeat('•', max(4, $len));
        }

        return '••••'.mb_substr($value, -4);
    }

    public static function driverOptions(): array
    {
        return [
            ['id' => 'smtp', 'name' => 'SMTP'],
            ['id' => 'resend', 'name' => 'Resend'],
            ['id' => 'postmark', 'name' => 'Postmark'],
            ['id' => 'mailgun', 'name' => 'Mailgun'],
            ['id' => 'ses', 'name' => 'Amazon SES'],
            ['id' => 'brevo', 'name' => 'Brevo'],
        ];
    }

    public function driverLabel(): string
    {
        foreach (self::driverOptions() as $option) {
            if ($option['id'] === $this->driver) {
                return $option['name'];
            }
        }

        return strtoupper((string) $this->driver);
    }
}
