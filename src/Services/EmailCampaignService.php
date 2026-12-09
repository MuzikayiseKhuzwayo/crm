<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Person;

class EmailCampaignService
{
    private SettingService $settingService;

    public function __construct(SettingService $settingService)
    {
        $this->settingService = $settingService;
    }

    public function create(array $data): EmailCampaign
    {
        return EmailCampaign::create([
            'name' => $data['name'],
            'subject' => $data['subject'],
            'preview_text' => $data['preview_text'] ?? null,
            'body' => $data['body'],
            'email_template_id' => $data['email_template_id'] ?? null,
            'audience_filters' => $this->normalizeAudienceFilters($data['audience_filters'] ?? null),
            'email_account_id' => ! empty($data['rotation_enabled']) ? null : ($data['email_account_id'] ?? null),
            'rotation_enabled' => (bool) ($data['rotation_enabled'] ?? false),
            'status' => 'draft',
            'user_owner_id' => auth()->user()->id ?? null,
        ]);
    }

    public function update(array $data, EmailCampaign $campaign): EmailCampaign
    {
        if (! $campaign->isEditable()) {
            throw new \RuntimeException('Email campaign cannot be edited in its current status.');
        }

        $campaign->update([
            'name' => $data['name'],
            'subject' => $data['subject'],
            'preview_text' => $data['preview_text'] ?? null,
            'body' => $data['body'],
            'email_template_id' => $data['email_template_id'] ?? null,
            'audience_filters' => $this->normalizeAudienceFilters($data['audience_filters'] ?? null),
            'email_account_id' => ! empty($data['rotation_enabled']) ? null : ($data['email_account_id'] ?? null),
            'rotation_enabled' => (bool) ($data['rotation_enabled'] ?? false),
        ]);

        return $campaign;
    }

    public function schedule(EmailCampaign $campaign, ?string $localScheduledAt): EmailCampaign
    {
        $timezone = $this->resolveTimezone();

        if ($localScheduledAt) {
            $scheduledAt = Carbon::parse($localScheduledAt, $timezone)->setTimezone('UTC');
        } else {
            $scheduledAt = Carbon::now('UTC');
        }

        $campaign->update([
            'status' => 'scheduled',
            'scheduled_at' => $scheduledAt,
            'timezone' => $timezone,
        ]);

        $this->materialiseRecipients($campaign);

        return $campaign->fresh();
    }

    public function cancel(EmailCampaign $campaign): EmailCampaign
    {
        if (! $campaign->isCancellable()) {
            return $campaign;
        }

        $campaign->update(['status' => 'cancelled']);

        return $campaign;
    }

    /**
     * Normalize audience filter payload. Returns null when targeting all subscribed contacts.
     *
     * @param  array<string, mixed>|null  $filters
     * @return array{label_ids: array<int, int>, lead_source_ids: array<int, int>, pipeline_stage_ids: array<int, int>, organization_ids: array<int, int>, outreach_campaign_ids: array<int, int>}|null
     */
    public function normalizeAudienceFilters(?array $filters): ?array
    {
        if (! is_array($filters) || ($filters['mode'] ?? null) === 'all') {
            return null;
        }

        $normalizeIds = static fn ($ids): array => array_values(array_unique(array_filter(
            array_map('intval', is_array($ids) ? $ids : []),
            static fn (int $id): bool => $id > 0
        )));

        $labelIds = $normalizeIds($filters['label_ids'] ?? []);
        $leadSourceIds = $normalizeIds($filters['lead_source_ids'] ?? []);
        $pipelineStageIds = $normalizeIds($filters['pipeline_stage_ids'] ?? []);
        $organizationIds = $normalizeIds($filters['organization_ids'] ?? []);
        $outreachCampaignIds = $normalizeIds($filters['outreach_campaign_ids'] ?? []);

        if ($labelIds === [] && $leadSourceIds === [] && $pipelineStageIds === [] && $organizationIds === [] && $outreachCampaignIds === []) {
            return null;
        }

        return [
            'label_ids' => $labelIds,
            'lead_source_ids' => $leadSourceIds,
            'pipeline_stage_ids' => $pipelineStageIds,
            'organization_ids' => $organizationIds,
            'outreach_campaign_ids' => $outreachCampaignIds,
        ];
    }

    /**
     * Build the base query for subscribed person emails matching optional audience filters.
     *
     * @param  array<string, mixed>|null  $filters
     */
    public function eligibleEmailsQuery(?array $filters = null): Builder
    {
        $query = Email::query()
            ->where('subscribed', true)
            ->where('emailable_type', Person::class)
            ->whereNotNull('address');

        $normalized = $this->normalizeAudienceFilters($filters);

        if ($normalized === null) {
            return $query;
        }

        $labelTable = (new Label)->getTable();
        $personQuery = Person::query()->select('id');

        if ($normalized['label_ids'] !== []) {
            $labelIds = $normalized['label_ids'];
            $personQuery->where(function (Builder $q) use ($labelIds, $labelTable) {
                $q->whereHas('labels', fn (Builder $lq) => $lq->whereIn($labelTable.'.id', $labelIds))
                    ->orWhereHas('leads.labels', fn (Builder $lq) => $lq->whereIn($labelTable.'.id', $labelIds));
            });
        }

        if ($normalized['lead_source_ids'] !== []) {
            $leadSourceIds = $normalized['lead_source_ids'];
            $personQuery->whereHas('leads', fn (Builder $lq) => $lq->whereIn('lead_source_id', $leadSourceIds));
        }

        if ($normalized['pipeline_stage_ids'] !== []) {
            $pipelineStageIds = $normalized['pipeline_stage_ids'];
            $personQuery->where(function (Builder $q) use ($pipelineStageIds) {
                $q->whereHas('leads', fn (Builder $lq) => $lq->whereIn('pipeline_stage_id', $pipelineStageIds))
                    ->orWhereHas('deals', fn (Builder $dq) => $dq->whereIn('pipeline_stage_id', $pipelineStageIds));
            });
        }

        if ($normalized['organization_ids'] !== []) {
            $organizationIds = $normalized['organization_ids'];
            $personQuery->where(function (Builder $q) use ($organizationIds) {
                $q->whereIn('organization_id', $organizationIds)
                    ->orWhereHas('leads', fn (Builder $lq) => $lq->whereIn('organization_id', $organizationIds));
            });
        }

        if ($normalized['outreach_campaign_ids'] !== []) {
            $outreachCampaignIds = $normalized['outreach_campaign_ids'];
            $recipientPersonIds = LinkedinCampaignRecipient::query()
                ->whereIn('linkedin_campaign_id', $outreachCampaignIds)
                ->whereNotNull('person_id')
                ->pluck('person_id');
            $recipientLeadIds = LinkedinCampaignRecipient::query()
                ->whereIn('linkedin_campaign_id', $outreachCampaignIds)
                ->whereNotNull('lead_id')
                ->pluck('lead_id');
            $leadPersonIds = $recipientLeadIds->isNotEmpty()
                ? Lead::query()->whereIn('id', $recipientLeadIds)->whereNotNull('person_id')->pluck('person_id')
                : collect();

            $matchedPersonIds = $recipientPersonIds->merge($leadPersonIds)->unique()->values()->all();
            if ($matchedPersonIds === []) {
                return $query->whereRaw('1 = 0');
            }

            $personQuery->whereIn('id', $matchedPersonIds);
        }

        return $query->whereIn('emailable_id', $personQuery);
    }

    /**
     * Count unique lowercased subscribed email addresses matching the given audience filters.
     *
     * @param  array<string, mixed>|null  $filters
     */
    public function countMatchingRecipients(?array $filters = null): int
    {
        $seen = [];

        $this->eligibleEmailsQuery($filters)
            ->chunkById(500, function ($emails) use (&$seen) {
                foreach ($emails as $email) {
                    $address = strtolower(trim((string) $email->address));

                    if ($address !== '') {
                        $seen[$address] = true;
                    }
                }
            });

        return count($seen);
    }

    public function materialiseRecipients(EmailCampaign $campaign): int
    {
        $count = 0;
        $seen = [];

        $this->eligibleEmailsQuery($campaign->audience_filters)
            ->chunkById(200, function ($emails) use ($campaign, &$count, &$seen) {
                foreach ($emails as $email) {
                    $address = strtolower(trim((string) $email->address));

                    if ($address === '' || isset($seen[$address])) {
                        continue;
                    }

                    $seen[$address] = true;

                    $exists = EmailCampaignRecipient::where('email_campaign_id', $campaign->id)
                        ->where('email_id', $email->id)
                        ->exists();

                    if ($exists) {
                        continue;
                    }

                    EmailCampaignRecipient::create([
                        'email_campaign_id' => $campaign->id,
                        'email_id' => $email->id,
                        'person_id' => $email->emailable_id,
                        'address' => $email->address,
                        'team_id' => $campaign->team_id,
                        'status' => 'pending',
                    ]);

                    $count++;
                }
            });

        $campaign->update([
            'total_recipients' => $campaign->recipients()->count(),
        ]);

        return $count;
    }

    private function resolveTimezone(): string
    {
        $setting = $this->settingService->get('timezone');

        return $setting ?: 'UTC';
    }
}
