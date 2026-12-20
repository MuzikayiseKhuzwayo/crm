<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Integrations\Calendar;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Mary\Traits\Toast;
use Ramsey\Uuid\Uuid;
use Throwable;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\CalendarMeetingClassifier;
use VentureDrake\LaravelCrm\Services\CalendarSyncService;
use VentureDrake\LaravelCrm\Services\SettingService;

class CalendarConnect extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $feed_label = '';

    /**
     * Plain-text input for entering a new Secret iCal (.ics) URL.
     * Cleared immediately after saving so raw secret URLs are never exposed in Livewire snapshots.
     */
    public string $feed_url_input = '';

    public string $timezone = 'Africa/Johannesburg';

    public bool $skip_routine_recurring = true;

    public bool $precall_auto_arm = false;

    public bool $precall_require_link = false;

    public bool $precall_notify_non_calls = true;

    public bool $precall_use_llm = false;

    public string $precall_exclude_keywords = '';

    /**
     * @var array<int, array{id: string, label: string, masked_url: string, source: string, enabled: bool, last_synced_at: ?string, last_error: ?string}>
     */
    #[Locked]
    public array $feeds = [];

    #[Locked]
    public ?string $statusMessage = null;

    #[Locked]
    public ?string $errorMessage = null;

    public function mount(CalendarSyncService $calendarSync, SettingService $settings, CalendarMeetingClassifier $classifier): void
    {
        $this->authorize('viewAny', Setting::class);

        $this->timezone = (string) ($settings->get(CalendarSyncService::TIMEZONE_SETTING_KEY)
            ?: config('laravel-crm.calendar_sync.default_timezone', 'Africa/Johannesburg'));

        $storedSkip = $settings->get(CalendarSyncService::SKIP_ROUTINE_SETTING_KEY);
        $this->skip_routine_recurring = $storedSkip !== null
            ? filter_var($storedSkip, FILTER_VALIDATE_BOOLEAN)
            : (bool) config('laravel-crm.calendar_sync.skip_routine_recurring', true);

        $filterCfg = $classifier->filterConfig($this->currentTeamId());
        $this->precall_auto_arm = $filterCfg['auto_arm'];
        $this->precall_require_link = $filterCfg['require_meeting_link'];
        $this->precall_notify_non_calls = $filterCfg['notify_non_calls'];
        $this->precall_use_llm = $filterCfg['use_llm_polish'];
        $this->precall_exclude_keywords = implode(', ', $filterCfg['exclude_keywords']);

        $this->loadFeeds($calendarSync);
    }

    public function addFeed(CalendarSyncService $calendarSync): void
    {
        $this->authorize('update', Setting::class);

        $this->validate([
            'feed_label' => 'nullable|string|max:120',
            'feed_url_input' => 'required|url|max:2048',
        ]);

        $url = trim($this->feed_url_input);
        $test = $calendarSync->testIcsFeed($url, $this->timezone);

        if (! $test['ok']) {
            $this->errorMessage = $test['error'] ?? 'Could not connect to that iCal feed.';
            $this->error($this->errorMessage);

            return;
        }

        $teamId = $this->currentTeamId();
        $stored = $calendarSync->storedTeamFeeds($teamId);

        foreach ($stored as $existing) {
            if ($existing['url'] === $url) {
                $this->errorMessage = 'That calendar feed is already connected.';
                $this->error($this->errorMessage);

                return;
            }
        }

        $label = trim($this->feed_label);
        if ($label === '') {
            $label = $test['calendar_name'] ?: 'Google Calendar';
        }

        $stored[] = [
            'id' => Uuid::uuid4()->toString(),
            'label' => $label,
            'url' => $url,
            'source' => $calendarSync->detectIcsSource($url),
            'enabled' => true,
            'last_synced_at' => null,
            'last_error' => null,
        ];

        $calendarSync->saveTeamFeeds($stored, $teamId);

        $this->feed_label = '';
        $this->feed_url_input = '';
        $this->errorMessage = null;

        $stats = $calendarSync->sync([
            'team_id' => $teamId,
            'owner_id' => auth()->id(),
            'days_back' => 7,
            'days_ahead' => 60,
            'timezone' => $this->timezone,
            'include_recurring' => ! $this->skip_routine_recurring,
        ]);

        $this->loadFeeds($calendarSync);
        $this->statusMessage = sprintf(
            'Connected "%s" (%d events in feed). Synced: %d created, %d updated, %d linked.',
            $label,
            $test['event_count'],
            $stats['created'],
            $stats['updated'],
            $stats['linked']
        );
        $this->success($this->statusMessage);
    }

    public function toggleFeed(string $feedId, CalendarSyncService $calendarSync): void
    {
        $this->authorize('update', Setting::class);

        $teamId = $this->currentTeamId();
        $stored = $calendarSync->storedTeamFeeds($teamId);

        foreach ($stored as &$feed) {
            if ($feed['id'] === $feedId) {
                $feed['enabled'] = ! $feed['enabled'];
                break;
            }
        }
        unset($feed);

        $calendarSync->saveTeamFeeds($stored, $teamId);
        $this->loadFeeds($calendarSync);
        $this->success('Calendar feed status updated.');
    }

    public function removeFeed(string $feedId, CalendarSyncService $calendarSync): void
    {
        $this->authorize('update', Setting::class);

        $teamId = $this->currentTeamId();
        $stored = array_values(array_filter(
            $calendarSync->storedTeamFeeds($teamId),
            fn (array $feed) => $feed['id'] !== $feedId
        ));

        $calendarSync->saveTeamFeeds($stored, $teamId);
        $this->loadFeeds($calendarSync);
        $this->success('Calendar feed removed.');
    }

    public function savePreferences(SettingService $settings): void
    {
        $this->authorize('update', Setting::class);

        $this->validate([
            'timezone' => 'required|timezone:all',
            'skip_routine_recurring' => 'boolean',
        ]);

        $settings->set(CalendarSyncService::TIMEZONE_SETTING_KEY, $this->timezone, 'Calendar Sync Timezone');
        $settings->set(CalendarSyncService::SKIP_ROUTINE_SETTING_KEY, $this->skip_routine_recurring ? '1' : '0', 'Calendar Sync Skip Routine Recurring');

        $this->success('Calendar sync preferences saved.');
    }

    public function saveFilterSettings(CalendarMeetingClassifier $classifier): void
    {
        $this->authorize('update', Setting::class);

        $this->validate([
            'precall_auto_arm' => 'boolean',
            'precall_require_link' => 'boolean',
            'precall_notify_non_calls' => 'boolean',
            'precall_use_llm' => 'boolean',
            'precall_exclude_keywords' => 'nullable|string|max:2000',
        ]);

        $classifier->saveFilterConfig([
            'auto_arm' => $this->precall_auto_arm,
            'require_meeting_link' => $this->precall_require_link,
            'notify_non_calls' => $this->precall_notify_non_calls,
            'use_llm_polish' => $this->precall_use_llm,
            'exclude_keywords' => $this->precall_exclude_keywords,
        ], $this->currentTeamId());

        $this->success('Pre-call warmup filter and notification rules saved.');
    }

    public function syncNow(CalendarSyncService $calendarSync): void
    {
        $this->authorize('update', Setting::class);

        try {
            $stats = $calendarSync->sync([
                'team_id' => $this->currentTeamId(),
                'owner_id' => auth()->id(),
                'days_back' => 7,
                'days_ahead' => 60,
                'timezone' => $this->timezone,
                'include_recurring' => ! $this->skip_routine_recurring,
            ]);

            $this->loadFeeds($calendarSync);

            if (! empty($stats['errors'])) {
                $this->errorMessage = implode(' | ', array_slice($stats['errors'], 0, 3));
                $this->error($this->errorMessage);
            } else {
                $this->errorMessage = null;
                $this->statusMessage = sprintf(
                    'Synced %d mailbox(es) and %d ICS feed(s): %d fetched, %d created, %d updated, %d linked.',
                    $stats['accounts_processed'],
                    $stats['ics_feeds_processed'],
                    $stats['fetched'],
                    $stats['created'],
                    $stats['updated'],
                    $stats['linked']
                );
                $this->success($this->statusMessage);
            }
        } catch (Throwable $e) {
            $this->errorMessage = 'Calendar sync failed: '.$e->getMessage();
            $this->error($this->errorMessage);
        }
    }

    private function loadFeeds(CalendarSyncService $calendarSync): void
    {
        $stored = $calendarSync->storedTeamFeeds($this->currentTeamId());

        $this->feeds = array_map(fn (array $feed) => [
            'id' => $feed['id'],
            'label' => $feed['label'],
            'masked_url' => $calendarSync->maskIcsUrl($feed['url']),
            'source' => $feed['source'],
            'enabled' => $feed['enabled'],
            'last_synced_at' => $feed['last_synced_at'],
            'last_error' => $feed['last_error'],
        ], $stored);
    }

    private function currentTeamId(): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $teamId = auth()->user()?->currentTeam?->id;

        return $teamId ? (int) $teamId : null;
    }

    public function render()
    {
        $caldavAccounts = EmailAccount::query()
            ->where('is_active', true)
            ->orderBy('from_email')
            ->get(['id', 'name', 'from_email', 'driver']);

        $timezoneOptions = collect([
            'Africa/Johannesburg',
            'UTC',
            'Europe/London',
            'Europe/Stockholm',
            'Europe/Berlin',
            'America/New_York',
            'America/Chicago',
            'America/Denver',
            'America/Los_Angeles',
            'Asia/Dubai',
            'Asia/Singapore',
            'Australia/Sydney',
        ])->map(fn (string $tz) => ['id' => $tz, 'name' => $tz])->all();

        return view('laravel-crm::livewire.settings.integrations.calendar.calendar-connect', [
            'caldavAccounts' => $caldavAccounts,
            'timezoneOptions' => $timezoneOptions,
        ])->layout('laravel-crm::layouts.app');
    }
}
