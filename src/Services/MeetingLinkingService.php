<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;

class MeetingLinkingService
{
    public const TYPE_LEAD = 'lead';

    public const TYPE_PERSON = 'person';

    /**
     * Search team-scoped Leads and People (Leads first) for linking to a Meeting.
     * When $query is empty and $meeting is provided, ranks attendee/title matches first.
     *
     * @return array<int, array{type: string, id: int, label: string, subtitle: string, suggested: bool, url: string}>
     */
    public function searchCandidates(
        string $query = '',
        ?Meeting $meeting = null,
        ?int $teamId = null,
        int $limit = 10
    ): array {
        $needle = mb_strtolower(trim($query));
        $resolvedTeamId = $this->resolveTeamId($teamId, $meeting);

        $leads = Lead::query()
            ->with(['person.emails', 'organization'])
            ->when($resolvedTeamId !== null, fn ($q) => $q->where('team_id', $resolvedTeamId))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $people = Person::query()
            ->with(['emails', 'organization'])
            ->when($resolvedTeamId !== null, fn ($q) => $q->where('team_id', $resolvedTeamId))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $signals = $meeting ? $this->extractMeetingHints($meeting) : ['emails' => [], 'tokens' => []];

        $leadResults = [];
        foreach ($leads as $lead) {
            $personName = trim((string) ($lead->person?->name ?? ''));
            $orgName = trim((string) ($lead->organization?->name ?? ''));
            $emails = $lead->person?->emails?->pluck('address')->filter()->map(fn ($e) => mb_strtolower(trim((string) $e)))->values()->all() ?? [];
            $title = trim((string) ($lead->title ?? ''));

            $haystack = mb_strtolower(trim(implode(' ', array_filter([
                $title,
                (string) ($lead->lead_id ?? ''),
                $personName,
                $orgName,
                implode(' ', $emails),
            ]))));

            $suggested = $this->matchesHints($signals, $emails, $haystack);

            if ($needle !== '' && ! str_contains($haystack, $needle)) {
                continue;
            }

            $subtitleParts = array_filter([
                $personName !== '' && mb_strtolower($personName) !== mb_strtolower($title) ? $personName : null,
                $orgName !== '' && ! str_contains(mb_strtolower($title), mb_strtolower($orgName)) ? $orgName : null,
                $emails[0] ?? null,
            ]);

            $leadResults[] = [
                'type' => self::TYPE_LEAD,
                'id' => (int) $lead->id,
                'label' => $title !== '' ? $title : ($personName !== '' ? $personName : 'Lead #'.$lead->id),
                'subtitle' => implode(' · ', $subtitleParts),
                'suggested' => $suggested,
                'url' => route('laravel-crm.leads.show', $lead),
                '_score' => ($suggested ? 100 : 0) + ($needle !== '' && str_starts_with(mb_strtolower($title), $needle) ? 20 : 0),
            ];
        }

        $personResults = [];
        foreach ($people as $person) {
            $name = trim((string) ($person->name ?? ''));
            $orgName = trim((string) ($person->organization?->name ?? ''));
            $emails = $person->emails?->pluck('address')->filter()->map(fn ($e) => mb_strtolower(trim((string) $e)))->values()->all() ?? [];

            $haystack = mb_strtolower(trim(implode(' ', array_filter([
                $name,
                $orgName,
                implode(' ', $emails),
            ]))));

            $suggested = $this->matchesHints($signals, $emails, $haystack);

            if ($needle !== '' && ! str_contains($haystack, $needle)) {
                continue;
            }

            $subtitleParts = array_filter([
                $orgName !== '' ? $orgName : null,
                $emails[0] ?? null,
            ]);

            $personResults[] = [
                'type' => self::TYPE_PERSON,
                'id' => (int) $person->id,
                'label' => $name !== '' ? $name : ($emails[0] ?? 'Person #'.$person->id),
                'subtitle' => implode(' · ', $subtitleParts),
                'suggested' => $suggested,
                'url' => route('laravel-crm.people.show', $person),
                '_score' => ($suggested ? 90 : 0) + ($needle !== '' && str_starts_with(mb_strtolower($name), $needle) ? 20 : 0),
            ];
        }

        usort($leadResults, fn (array $a, array $b) => $b['_score'] <=> $a['_score']);
        usort($personResults, fn (array $a, array $b) => $b['_score'] <=> $a['_score']);

        // Suggested matches first (Leads before People), then remaining Leads, then remaining People.
        $suggestedLeads = array_values(array_filter($leadResults, fn (array $r) => $r['suggested']));
        $suggestedPeople = array_values(array_filter($personResults, fn (array $r) => $r['suggested']));
        $otherLeads = array_values(array_filter($leadResults, fn (array $r) => ! $r['suggested']));
        $otherPeople = array_values(array_filter($personResults, fn (array $r) => ! $r['suggested']));

        $merged = array_merge($suggestedLeads, $suggestedPeople, $otherLeads, $otherPeople);
        $sliced = array_slice($merged, 0, max(1, $limit));

        return array_map(static function (array $row): array {
            unset($row['_score']);

            return $row;
        }, $sliced);
    }

    public function linkMeeting(
        Meeting $meeting,
        string $targetType,
        int $targetId,
        ?int $actorUserId = null
    ): Meeting {
        $normalizedType = strtolower(trim($targetType));
        if (! in_array($normalizedType, [self::TYPE_LEAD, self::TYPE_PERSON], true)) {
            throw new InvalidArgumentException("Unsupported meeting link target type: {$targetType}");
        }

        $teamId = $this->resolveTeamId(null, $meeting);

        /** @var Lead|Person $target */
        $target = match ($normalizedType) {
            self::TYPE_LEAD => Lead::query()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->findOrFail($targetId),
            self::TYPE_PERSON => Person::query()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->findOrFail($targetId),
        };

        $now = now();
        $updates = [
            'meetingable_type' => $target->getMorphClass(),
            'meetingable_id' => $target->id,
            'user_updated_id' => $actorUserId ?? auth()->id() ?? $meeting->user_updated_id,
        ];

        if ($this->hasManualLinkColumn($meeting)) {
            $updates['meetingable_manually_linked_at'] = $now;
        }

        $meeting->forceFill($updates)->save();

        $this->syncMeetingActivity($meeting, $target, $actorUserId);
        $this->syncMeetingOutcomeLead($meeting, $target, $teamId);

        return $meeting->fresh(['meetingable', 'outcome']);
    }

    public function unlinkMeeting(Meeting $meeting, ?int $actorUserId = null): Meeting
    {
        $updates = [
            'meetingable_type' => null,
            'meetingable_id' => null,
            'user_updated_id' => $actorUserId ?? auth()->id() ?? $meeting->user_updated_id,
        ];

        if ($this->hasManualLinkColumn($meeting)) {
            $updates['meetingable_manually_linked_at'] = now();
        }

        $meeting->forceFill($updates)->save();

        if ($meeting->activity) {
            $meeting->activity->delete();
        }

        MeetingOutcome::query()
            ->where('meeting_id', $meeting->id)
            ->update(['lead_id' => null]);

        return $meeting->fresh(['meetingable', 'outcome']);
    }

    /**
     * @return array{type: ?string, id: ?int, label: ?string, url: ?string}
     */
    public function resolveLinkSummary(?Model $entity): array
    {
        if ($entity instanceof Lead) {
            return [
                'type' => self::TYPE_LEAD,
                'id' => (int) $entity->id,
                'label' => 'Lead: '.($entity->title ?: '#'.$entity->id),
                'url' => route('laravel-crm.leads.show', $entity),
            ];
        }

        if ($entity instanceof Person) {
            return [
                'type' => self::TYPE_PERSON,
                'id' => (int) $entity->id,
                'label' => 'Contact: '.($entity->name ?: '#'.$entity->id),
                'url' => route('laravel-crm.people.show', $entity),
            ];
        }

        if ($entity instanceof Organization) {
            return [
                'type' => 'organization',
                'id' => (int) $entity->id,
                'label' => 'Company: '.($entity->name ?: '#'.$entity->id),
                'url' => route('laravel-crm.organizations.show', $entity),
            ];
        }

        return ['type' => null, 'id' => null, 'label' => null, 'url' => null];
    }

    protected function syncMeetingActivity(Meeting $meeting, Model $target, ?int $actorUserId = null): void
    {
        $activity = $meeting->activity()->first();
        if ($activity) {
            $activity->forceFill([
                'timelineable_type' => $target->getMorphClass(),
                'timelineable_id' => $target->id,
            ])->save();

            return;
        }

        $causeableType = auth()->user()
            ? auth()->user()->getMorphClass()
            : (config('auth.providers.users.model')
                ?? (class_exists('VentureDrake\LaravelCrm\Tests\Stubs\User')
                    ? 'VentureDrake\LaravelCrm\Tests\Stubs\User'
                    : 'App\Models\User'));

        $causeableId = $actorUserId ?: (auth()->id() ?: ($meeting->user_owner_id ?: 1));

        Activity::create([
            'causeable_type' => $causeableType,
            'causeable_id' => $causeableId,
            'timelineable_type' => $target->getMorphClass(),
            'timelineable_id' => $target->id,
            'recordable_type' => $meeting->getMorphClass(),
            'recordable_id' => $meeting->id,
            'team_id' => $meeting->team_id,
        ]);
    }

    protected function syncMeetingOutcomeLead(Meeting $meeting, Model $target, ?int $teamId): void
    {
        $leadId = null;
        if ($target instanceof Lead) {
            $leadId = (int) $target->id;
        } elseif ($target instanceof Person) {
            $leadId = Lead::query()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->where('person_id', $target->id)
                ->orderByDesc('updated_at')
                ->value('id');
            $leadId = $leadId !== null ? (int) $leadId : null;
        }

        MeetingOutcome::query()
            ->where('meeting_id', $meeting->id)
            ->update(['lead_id' => $leadId]);
    }

    /**
     * @return array{emails: array<int, string>, tokens: array<int, string>}
     */
    protected function extractMeetingHints(Meeting $meeting): array
    {
        $emails = [];
        $tokens = [];

        $attendees = is_array($meeting->attendees) ? $meeting->attendees : [];
        foreach ($attendees as $attendee) {
            if (is_string($attendee)) {
                $val = mb_strtolower(trim($attendee));
                if (filter_var($val, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = $val;
                }
            } elseif (is_array($attendee)) {
                $email = mb_strtolower(trim((string) ($attendee['email'] ?? '')));
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = $email;
                }
                $name = trim((string) ($attendee['name'] ?? ''));
                if ($name !== '') {
                    foreach (preg_split('/[\s,;|\/\-]+/', mb_strtolower($name)) ?: [] as $part) {
                        if (mb_strlen($part) >= 3) {
                            $tokens[] = $part;
                        }
                    }
                }
            }
        }

        $stopWords = [
            'call', 'meeting', 'sync', 'intro', 'demo', 'discovery', 'chat', 'follow', 'followup',
            'quick', 'with', 'and', 'the', 'for', 'from', 'weekly', 'monthly', 'check', 'review',
            'session', 'catchup', 'update', 'onboarding', 'kickoff', 'zoom', 'google', 'meet',
        ];
        foreach (preg_split('/[\s,;|\/\-:()]+/', mb_strtolower((string) ($meeting->name ?? ''))) ?: [] as $word) {
            if (mb_strlen($word) >= 3 && ! in_array($word, $stopWords, true)) {
                $tokens[] = $word;
            }
        }

        return [
            'emails' => array_values(array_unique($emails)),
            'tokens' => array_values(array_unique($tokens)),
        ];
    }

    /**
     * @param  array{emails: array<int, string>, tokens: array<int, string>}  $signals
     * @param  array<int, string>  $recordEmails
     */
    protected function matchesHints(array $signals, array $recordEmails, string $haystack): bool
    {
        if (! empty($signals['emails']) && ! empty($recordEmails)) {
            if (count(array_intersect($signals['emails'], $recordEmails)) > 0) {
                return true;
            }
        }

        foreach ($signals['tokens'] as $token) {
            if ($token !== '' && str_contains($haystack, $token)) {
                return true;
            }
        }

        return false;
    }

    protected function resolveTeamId(?int $explicitTeamId, ?Meeting $meeting): ?int
    {
        if ($explicitTeamId !== null) {
            return $explicitTeamId;
        }
        if ($meeting && $meeting->team_id !== null) {
            return (int) $meeting->team_id;
        }

        return config('laravel-crm.teams') ? (auth()->user()?->currentTeam?->id ? (int) auth()->user()->currentTeam->id : null) : null;
    }

    protected function hasManualLinkColumn(Meeting $meeting): bool
    {
        return Schema::hasColumn($meeting->getTable(), 'meetingable_manually_linked_at');
    }
}
