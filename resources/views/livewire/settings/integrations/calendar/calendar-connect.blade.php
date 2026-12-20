<div class="crm-content">
    <x-mary-header title="{{ ucwords(__('laravel-crm::lang.integrations')) }}" class="mb-5" progress-indicator>
        <x-slot:actions>
            <x-mary-button
                label="Open Calendar"
                icon="o-calendar"
                link="{{ route('laravel-crm.calendar.index') }}"
                class="btn-outline btn-sm"
            />
        </x-slot:actions>
    </x-mary-header>

    <x-laravel-crm::integration-tabs>
        <div class="grid gap-y-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h3 class="text-base font-semibold">Calendar Sync (Google Calendar, iCloud, Outlook &amp; CalDAV)</h3>
                    <p class="text-sm opacity-75 mt-1">
                        Connect any private iCal (<code>.ics</code>) feed for your workspace. URLs are encrypted at rest in the CRM database and synced every 15 minutes into your unified <a href="{{ route('laravel-crm.calendar.index') }}" class="link link-primary">Internal Calendar</a>.
                    </p>
                </div>
                <x-mary-button
                    label="Sync All Calendars Now"
                    icon="o-arrow-path"
                    wire:click="syncNow"
                    spinner="syncNow"
                    class="btn-primary btn-sm text-white"
                />
            </div>

            @if($statusMessage)
                <div role="alert" class="alert alert-success">
                    <span>{{ $statusMessage }}</span>
                </div>
            @endif

            @if($errorMessage)
                <div role="alert" class="alert alert-warning">
                    <span>{{ $errorMessage }}</span>
                </div>
            @endif

            <div class="rounded-lg border border-base-300 bg-base-200/40 p-4 text-xs leading-relaxed">
                <strong class="font-semibold">How to get your Google Calendar Secret iCal URL:</strong>
                Open <strong>Google Calendar</strong> &rarr; <strong>Settings</strong> &rarr; select your calendar under <em>Settings for my calendars</em> &rarr; scroll to <strong>Integrate calendar</strong> &rarr; copy <strong>Secret address in iCal format</strong> (contains <code>/private-.../basic.ics</code>).
            </div>

            <form wire:submit="addFeed" class="grid gap-4 max-w-2xl">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <x-mary-input
                            wire:model="feed_label"
                            label="Calendar Label"
                            placeholder="e.g. Google Calendar"
                            autocomplete="off"
                        />
                    </div>
                    <div class="md:col-span-2">
                        <x-mary-input
                            wire:model="feed_url_input"
                            type="url"
                            label="Secret iCal (.ics) URL"
                            placeholder="https://calendar.google.com/calendar/ical/.../private-.../basic.ics"
                            hint="Encrypted before saving. Secret token is masked after saving."
                            autocomplete="off"
                            data-agent-secret="true"
                        />
                    </div>
                </div>

                <div>
                    <x-mary-button
                        label="Add & Test Calendar Feed"
                        icon="o-plus"
                        type="submit"
                        spinner="addFeed"
                        class="btn-primary text-white btn-sm"
                    />
                </div>
            </form>

            <hr class="border-base-300" />

            <div class="grid gap-y-3">
                <div class="flex items-center justify-between gap-2">
                    <h4 class="text-sm font-semibold">Connected ICS Calendars</h4>
                    <span class="badge badge-outline badge-sm tabular-nums">{{ count($feeds) }} connected</span>
                </div>

                @if(empty($feeds))
                    <div class="rounded-lg border border-dashed border-base-300 p-5 text-sm opacity-75">
                        No workspace ICS calendars connected yet. Paste your Google Calendar, iCloud, or Outlook secret iCal URL above to start syncing meetings automatically.
                    </div>
                @else
                    <div class="overflow-x-auto rounded-lg border border-base-300">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th>Label</th>
                                    <th>Provider</th>
                                    <th>Feed URL</th>
                                    <th>Status</th>
                                    <th>Last Synced</th>
                                    <th class="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($feeds as $feed)
                                    @php
                                        $providerLabel = match ($feed['source']) {
                                            'google_ics' => 'Google Calendar',
                                            'icloud_ics' => 'Apple iCloud',
                                            'outlook_ics' => 'Outlook',
                                            default => 'iCal Feed',
                                        };
                                    @endphp
                                    <tr wire:key="ics-feed-{{ $feed['id'] }}">
                                        <td class="font-medium">{{ $feed['label'] }}</td>
                                        <td>
                                            <span class="badge badge-sm badge-outline">{{ $providerLabel }}</span>
                                        </td>
                                        <td class="font-mono text-xs opacity-75 max-w-xs truncate" title="{{ $feed['masked_url'] }}">
                                            {{ $feed['masked_url'] }}
                                        </td>
                                        <td>
                                            @if(! $feed['enabled'])
                                                <span class="badge badge-sm badge-ghost">Paused</span>
                                            @elseif($feed['last_error'])
                                                <span class="badge badge-sm badge-error text-white" title="{{ $feed['last_error'] }}">Error</span>
                                            @else
                                                <span class="badge badge-sm badge-success text-white">Active</span>
                                            @endif
                                        </td>
                                        <td class="text-xs opacity-75 tabular-nums whitespace-nowrap">
                                            {{ $feed['last_synced_at'] ? \Carbon\Carbon::parse($feed['last_synced_at'])->diffForHumans() : 'Pending' }}
                                        </td>
                                        <td class="text-right whitespace-nowrap">
                                            <div class="inline-flex items-center gap-1">
                                                <button
                                                    type="button"
                                                    wire:click="toggleFeed('{{ $feed['id'] }}')"
                                                    aria-label="{{ $feed['enabled'] ? 'Pause' : 'Resume' }} calendar feed {{ $feed['label'] }}"
                                                    class="btn btn-ghost btn-xs"
                                                >
                                                    {{ $feed['enabled'] ? 'Pause' : 'Resume' }}
                                                </button>
                                                <button
                                                    type="button"
                                                    wire:click="removeFeed('{{ $feed['id'] }}')"
                                                    wire:confirm="Remove calendar feed {{ $feed['label'] }}?"
                                                    aria-label="Remove calendar feed {{ $feed['label'] }}"
                                                    data-agent-confirm="Disconnects {{ $feed['label'] }} from future syncs"
                                                    class="btn btn-ghost btn-xs text-error"
                                                >
                                                    Remove
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <hr class="border-base-300" />

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div class="grid gap-y-3 content-start">
                    <div class="flex items-center justify-between gap-2">
                        <h4 class="text-sm font-semibold">Connected Email Mailboxes (CalDAV)</h4>
                        <a href="{{ route('laravel-crm.channels.index') }}" class="link link-primary text-xs">Manage in Channel Health</a>
                    </div>
                    @if($caldavAccounts->isEmpty())
                        <p class="text-xs opacity-75">No active email mailboxes connected yet. Any Private Email / CalDAV mailbox added in Channel Health is synced automatically.</p>
                    @else
                        <div class="rounded-lg border border-base-300 divide-y divide-base-300">
                            @foreach($caldavAccounts as $account)
                                <div class="px-3 py-2 flex items-center justify-between gap-2 text-sm">
                                    <div class="min-w-0">
                                        <div class="font-medium truncate">{{ $account->name ?: $account->from_email }}</div>
                                        <div class="text-xs opacity-70 truncate">{{ $account->from_email }}</div>
                                    </div>
                                    <span class="badge badge-sm badge-outline shrink-0">Auto-CalDAV</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

                <form wire:submit="savePreferences" class="grid gap-y-4 content-start rounded-lg border border-base-300 p-4">
                    <h4 class="text-sm font-semibold">Sync Preferences</h4>
                    <x-mary-select
                        wire:model="timezone"
                        label="Default Display & Sync Timezone"
                        :options="$timezoneOptions"
                    />
                    <x-mary-checkbox
                        wire:model="skip_routine_recurring"
                        label="Skip solo routine recurring blocks (events with no attendees or video links)"
                    />
                    <div>
                        <x-mary-button
                            label="Save Preferences"
                            type="submit"
                            spinner="savePreferences"
                            class="btn-outline btn-sm"
                        />
                    </div>
                </form>
            </div>

            <hr class="border-base-300" />

            <form wire:submit="saveFilterSettings" class="grid gap-y-4 rounded-lg border border-base-300 p-4 max-w-3xl">
                <div>
                    <h4 class="text-sm font-semibold">Pre-Call Warmup Filtering &amp; Calendar Notifications</h4>
                    <p class="text-xs opacity-75 mt-1">
                        Confirmed meetings with video links (Google Meet, Microsoft Teams, Zoom, Webex, Whereby, Jitsi, etc.) are never filtered out by exclusion keywords. Confirmed external meetings without a link can also be included via attendee list &amp; context.
                    </p>
                </div>

                <div class="grid gap-3">
                    <x-mary-checkbox
                        wire:model="precall_auto_arm"
                        label="Auto-arm 4-touchpoint Pre-Call Warmups for newly synced confirmed external calls (with attendee email & meeting link)"
                    />
                    <x-mary-checkbox
                        wire:model="precall_require_link"
                        label="Require a video meeting link for warmup eligibility (leave unchecked to include confirmed external meetings even without a video link)"
                    />
                    <x-mary-checkbox
                        wire:model="precall_notify_non_calls"
                        label="Send CRM alert notifications for non-call calendar events & incoming submissions too"
                    />
                    <x-mary-checkbox
                        wire:model="precall_use_llm"
                        label="Use AI to polish the pre-call meeting context line"
                    />
                </div>

                <x-mary-textarea
                    wire:model="precall_exclude_keywords"
                    label="Non-Call Exclusion Keywords (comma-separated, applied only when no meeting link is present)"
                    rows="2"
                />

                <div>
                    <x-mary-button
                        label="Save Filter & Notification Rules"
                        type="submit"
                        spinner="saveFilterSettings"
                        class="btn-primary text-white btn-sm"
                    />
                </div>
            </form>
        </div>
    </x-laravel-crm::integration-tabs>
</div>
