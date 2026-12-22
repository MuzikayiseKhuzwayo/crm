<?php

namespace VentureDrake\LaravelCrm\Models;

use App\User;
use Illuminate\Database\Eloquent\SoftDeletes;
use VentureDrake\LaravelCrm\Support\Money;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;
use VentureDrake\LaravelCrm\Traits\HasCrmActivities;
use VentureDrake\LaravelCrm\Traits\HasCrmFields;
use VentureDrake\LaravelCrm\Traits\HasPrimaryContactDetails;
use VentureDrake\LaravelCrm\Traits\SearchFilters;

class Lead extends Model
{
    use BelongsToTeams;
    use HasCrmActivities;
    use HasCrmFields;
    use HasPrimaryContactDetails;
    use SearchFilters;
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'converted_at' => 'datetime',
        'relay_activated_at' => 'datetime',
        'relay_fallen_off_at' => 'datetime',
        'conversation_intelligence' => 'array',
        'conversation_intelligence_synced_at' => 'datetime',
        'channel_reachability' => 'array',
    ];

    public function isChannelBlocked(string $platform): bool
    {
        $key = strtolower(trim($platform));
        $reachability = is_array($this->channel_reachability) ? $this->channel_reachability : [];
        $entry = $reachability[$key] ?? null;

        return is_array($entry) && ($entry['status'] ?? null) === 'blocked';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function blockedChannels(): array
    {
        $reachability = is_array($this->channel_reachability) ? $this->channel_reachability : [];

        return array_filter(
            $reachability,
            static fn ($entry): bool => is_array($entry) && ($entry['status'] ?? null) === 'blocked'
        );
    }

    public function getRelayBadgeAttribute(): array
    {
        return match ($this->relay_status) {
            'active' => ['label' => 'Relay Active #'.($this->relay_order ?: 1), 'class' => 'badge-success text-white'],
            'standby' => ['label' => 'Standby #'.($this->relay_order ?: 2), 'class' => 'badge-neutral text-white'],
            'engaged' => ['label' => 'Engaged / In Talks', 'class' => 'badge-info text-white'],
            'fallen_off' => ['label' => 'Relay Fallen Off', 'class' => 'badge-error text-white'],
            'disqualified' => ['label' => 'Disqualified', 'class' => 'badge-error text-white'],
            default => ['label' => 'Relay Active #'.($this->relay_order ?: 1), 'class' => 'badge-success text-white'],
        };
    }

    protected $searchable = [
        'lead_id',
        'title',
        'person.first_name',
        'person.middle_name',
        'person.last_name',
        'person.maiden_name',
        'organization.name',
    ];

    protected $filterable = [
        'user_owner_id',
        'labels.id',
    ];

    public function getSearchable()
    {
        return $this->searchable;
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'leads';
    }

    public function setAmountAttribute($value)
    {
        $this->attributes['amount'] = Money::toInteger($value);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function person()
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * Get all of the lead's emails.
     */
    public function emails()
    {
        return $this->morphMany(Email::class, 'emailable');
    }

    /**
     * A lead's contact details are the person's where there is one, so this
     * keeps its override of the HasPrimaryContactDetails getter. The fallback
     * still goes through the trait, so a `with('primaryEmail')` on a lead
     * without a person is honoured.
     */
    public function getPrimaryEmail()
    {
        if ($this->person) {
            return $this->person->getPrimaryEmail();
        }

        return $this->primaryContactDetail('primaryEmail', 'emails');
    }

    /**
     * Get all of the lead's phone numbers.
     */
    public function phones()
    {
        return $this->morphMany(Phone::class, 'phoneable');
    }

    public function getPrimaryPhone()
    {
        if ($this->person) {
            return $this->person->getPrimaryPhone();
        }

        return $this->primaryContactDetail('primaryPhone', 'phones');
    }

    /**
     * Get all of the leads addresses.
     */
    public function addresses()
    {
        return $this->morphMany(Address::class, 'addressable');
    }

    public function getPrimaryAddress()
    {
        if ($this->organization) {
            return $this->organization->getPrimaryAddress();
        }

        return $this->primaryContactDetail('primaryAddress', 'addresses');
    }

    public function leadStatus()
    {
        return $this->belongsTo(LeadStatus::class, 'lead_status_id');
    }

    public function leadSource()
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * Get all of the lead's custom field values.
     */
    public function customFieldValues()
    {
        return $this->morphMany(FieldValue::class, 'field_valueable');
    }

    public function createdByUser()
    {
        return $this->belongsTo(User::class, 'user_created_id');
    }

    public function updatedByUser()
    {
        return $this->belongsTo(User::class, 'user_updated_id');
    }

    public function deletedByUser()
    {
        return $this->belongsTo(User::class, 'user_deleted_id');
    }

    public function restoredByUser()
    {
        return $this->belongsTo(User::class, 'user_restored_id');
    }

    public function ownerUser()
    {
        return $this->belongsTo(User::class, 'user_owner_id');
    }

    public function assignedToUser()
    {
        return $this->belongsTo(User::class, 'user_assigned_id');
    }

    /**
     * Get all of the labels for the lead.
     */
    public function labels()
    {
        return $this->morphToMany(Label::class, config('laravel-crm.db_table_prefix').'labelable');
    }

    public function pipeline()
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function pipelineStage()
    {
        return $this->belongsTo(PipelineStage::class);
    }

    public function preCallBookings()
    {
        return $this->hasMany(PreCallBooking::class, 'lead_id')->orderByDesc('meeting_at');
    }

    public function outreachActivities()
    {
        return $this->hasMany(OutreachActivity::class, 'lead_id')->orderBy('occurred_at', 'asc')->orderBy('id', 'asc');
    }

    /**
     * Get the company-level outreach intelligence summary for this lead.
     */
    public function getCompanyOutreachSummaryAttribute(): ?array
    {
        return $this->organization?->outreachSummary($this->id);
    }

    /**
     * Get the resolved LinkedIn URL for the lead or associated contact person.
     */
    public function getLinkedinUrlAttribute(): ?string
    {
        if ($this->linkedin) {
            return str_starts_with($this->linkedin, 'http') ? $this->linkedin : 'https://'.$this->linkedin;
        }

        return $this->person?->linkedin_url;
    }

    public function getInstagramUrlAttribute(): ?string
    {
        if ($this->instagram) {
            return self::formatSocialUrl($this->instagram, 'https://instagram.com/');
        }

        return $this->person?->instagram_url;
    }

    public function getFacebookUrlAttribute(): ?string
    {
        if ($this->facebook) {
            return self::formatSocialUrl($this->facebook, 'https://facebook.com/');
        }

        return $this->person?->facebook_url;
    }

    public function getXUrlAttribute(): ?string
    {
        $raw = $this->x_handle ?: ($this->twitter ?? null);

        if ($raw) {
            return self::formatSocialUrl($raw, 'https://x.com/');
        }

        return $this->person?->x_url;
    }

    public function getSkoolUrlAttribute(): ?string
    {
        if ($this->skool) {
            return self::formatSocialUrl($this->skool, 'https://www.skool.com/@');
        }

        return $this->person?->skool_url;
    }

    public function profileUrlForPlatform(string $platform): ?string
    {
        return match (strtolower(trim($platform))) {
            LinkedinCampaign::PLATFORM_INSTAGRAM => $this->instagram_url,
            LinkedinCampaign::PLATFORM_FACEBOOK => $this->facebook_url,
            LinkedinCampaign::PLATFORM_X => $this->x_url,
            LinkedinCampaign::PLATFORM_SKOOL => $this->skool_url,
            LinkedinCampaign::PLATFORM_EMAIL => $this->primarySubscribedEmailAddress(),
            default => $this->linkedin_url,
        };
    }

    public function primarySubscribedEmailAddress(): ?string
    {
        $this->loadMissing('person.emails');

        $emails = $this->person?->emails;
        if (! $emails || $emails->isEmpty()) {
            return null;
        }

        $subscribed = $emails
            ->filter(fn ($email) => (bool) ($email->subscribed ?? true) && trim((string) $email->address) !== '')
            ->sortByDesc(fn ($email) => (int) ($email->primary ?? 0));

        $first = $subscribed->first();

        return $first ? trim((string) $first->address) : null;
    }

    protected static function formatSocialUrl(?string $value, string $baseUrl): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $trimmed)) {
            return $trimmed;
        }

        if (str_contains($trimmed, '.com/') || str_contains($trimmed, '.me/')) {
            return 'https://'.ltrim($trimmed, '/');
        }

        $handle = ltrim($trimmed, '@/');

        return $handle !== '' ? $baseUrl.$handle : null;
    }

    /**
     * Retrieve the model for a bound value supporting ID, lead_id (e.g. TFA-L4711), LD- prefix, or external_id.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field) {
            return $this->where($field, $value)->first();
        }

        if (is_numeric($value)) {
            $lead = $this->where('id', $value)->first();
            if ($lead) {
                return $lead;
            }
        }

        // Match on lead_id or external_id
        $lead = $this->where('lead_id', $value)->orWhere('external_id', $value)->first();
        if ($lead) {
            return $lead;
        }

        // Match with stripped LD- prefix
        $stripped = preg_replace('/^LD-/i', '', (string) $value);
        $lead = $this->where('lead_id', $stripped)->first();
        if ($lead) {
            return $lead;
        }

        // Match on numeric portion
        if (preg_match('/(\d+)/', (string) $value, $matches)) {
            $lead = $this->where('number', (int) $matches[1])->first();
            if ($lead) {
                return $lead;
            }
        }

        return parent::resolveRouteBinding($value, $field);
    }
}
