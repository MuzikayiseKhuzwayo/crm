<?php

namespace VentureDrake\LaravelCrm\Console;

use App\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Composer;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\AlertDigestItem;
use VentureDrake\LaravelCrm\Models\Call;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Lunch;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Notifications\CallReminderNotification;
use VentureDrake\LaravelCrm\Notifications\LunchReminderNotification;
use VentureDrake\LaravelCrm\Notifications\MeetingReminderNotification;
use VentureDrake\LaravelCrm\Notifications\TaskReminderNotification;
use VentureDrake\LaravelCrm\Services\AlertDigestService;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\SettingService;

class LaravelCrmReminders extends Command
{
    /**
     * @var SettingService
     */
    private $settingService;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:reminders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send reminder notifications';

    /**
     * The Composer instance.
     *
     * @var \Illuminate\Foundation\Composer
     */
    protected $composer;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct(Composer $composer, SettingService $settingService)
    {
        parent::__construct();
        $this->composer = $composer;
        $this->settingService = $settingService;
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->info('Sending Laravel CRM Reminders...');

        $tzValue = $this->settingService->get('timezone');
        $timezone = is_string($tzValue) && $tzValue !== ''
            ? $tzValue
            : (is_object($tzValue) && ! empty($tzValue->value) ? $tzValue->value : config('laravel-crm.timezone', 'UTC'));

        $digestService = app(AlertDigestService::class);
        $aggregate = $digestService->shouldAggregateReminders();
        $userModel = config('auth.providers.users.model', User::class);
        $baseUrl = rtrim((string) config('app.url', ''), '/');
        $prefix = trim((string) config('laravel-crm.route_prefix', 'crm'), '/');
        $crmBase = $baseUrl.($prefix !== '' ? '/'.$prefix : '');

        foreach (Task::whereNull('completed_at')
            ->where('reminder_email', 0)
            ->where('due_at', '>=', Carbon::now()->timezone($timezone)->subMinutes(5)->format('Y-m-d H:i:\\00'))
            ->where('due_at', '<=', Carbon::now()->timezone($timezone)->addMinutes(15)->format('Y-m-d H:i:\\00'))
            ->orderBy('due_at', 'asc')
            ->get() as $task) {
            if ($task->user_assigned_id) {
                $user = $userModel::find($task->user_assigned_id);
                if (! $user) {
                    continue;
                }

                if ($aggregate) {
                    $this->info('Queuing task #'.$task->id.' alert digest item for '.$user->name);
                    $digestService->recordAlert(
                        userId: (int) $user->id,
                        category: AlertDigestItem::CATEGORY_TASK,
                        severity: AlertDigestItem::SEVERITY_INFO,
                        title: 'Task due: '.$task->name,
                        summary: trim(strip_tags((string) ($task->description ?? ''))) ?: 'Scheduled due at '.Carbon::parse($task->due_at)->format('M j, g:i A'),
                        actionUrl: $crmBase.'/tasks/'.$task->id,
                        actionLabel: 'View task',
                        teamId: $task->team_id ?? ($user->current_team_id ?? null),
                        dedupeKey: 'task-reminder:'.$task->id,
                        metadata: ['task_id' => $task->id, 'due_at' => (string) $task->due_at],
                    );
                } else {
                    $this->info('Sending task #'.$task->id.' reminder to '.$user->name);
                    $user->notify(new TaskReminderNotification($task, $user));
                }

                $task->update([
                    'reminder_email' => 1,
                ]);
            }
        }

        foreach (Call::where('reminder_email', 0)
            ->where('start_at', '>=', Carbon::now()->timezone($timezone)->subMinutes(5)->format('Y-m-d H:i:\\00'))
            ->where('start_at', '<=', Carbon::now()->timezone($timezone)->addMinutes(15)->format('Y-m-d H:i:\\00'))
            ->orderBy('start_at', 'asc')
            ->get() as $call) {
            if ($call->user_assigned_id) {
                $user = $userModel::find($call->user_assigned_id);
                if (! $user) {
                    continue;
                }

                if ($aggregate) {
                    $this->info('Queuing call #'.$call->id.' alert digest item for '.$user->name);
                    $digestService->recordAlert(
                        userId: (int) $user->id,
                        category: AlertDigestItem::CATEGORY_CALL,
                        severity: AlertDigestItem::SEVERITY_WARNING,
                        title: 'Call scheduled: '.$call->name,
                        summary: trim(strip_tags((string) ($call->description ?? ''))) ?: 'Starts at '.Carbon::parse($call->start_at)->format('M j, g:i A'),
                        actionUrl: $crmBase.'/calls',
                        actionLabel: 'View calls',
                        teamId: $call->team_id ?? ($user->current_team_id ?? null),
                        dedupeKey: 'call-reminder:'.$call->id,
                        metadata: ['call_id' => $call->id, 'start_at' => (string) $call->start_at],
                    );
                } else {
                    $this->info('Sending call #'.$call->id.' reminder to '.$user->name);
                    $user->notify(new CallReminderNotification($call, $user));
                }

                $call->update([
                    'reminder_email' => 1,
                ]);
            }
        }

        foreach (Meeting::where('reminder_email', 0)
            ->where('start_at', '>=', Carbon::now()->timezone($timezone)->subMinutes(5)->format('Y-m-d H:i:\\00'))
            ->where('start_at', '<=', Carbon::now()->timezone($timezone)->addMinutes(15)->format('Y-m-d H:i:\\00'))
            ->orderBy('start_at', 'asc')
            ->get() as $meeting) {
            if ($meeting->user_assigned_id) {
                $user = $userModel::find($meeting->user_assigned_id);
                if (! $user) {
                    continue;
                }

                if ($aggregate) {
                    $this->info('Queuing meeting #'.$meeting->id.' alert digest item for '.$user->name);
                    $digestService->recordAlert(
                        userId: (int) $user->id,
                        category: AlertDigestItem::CATEGORY_MEETING,
                        severity: AlertDigestItem::SEVERITY_WARNING,
                        title: 'Meeting scheduled: '.$meeting->name,
                        summary: trim(strip_tags((string) ($meeting->description ?? ''))) ?: 'Starts at '.Carbon::parse($meeting->start_at)->format('M j, g:i A'),
                        actionUrl: $crmBase.'/meetings',
                        actionLabel: 'View meetings',
                        teamId: $meeting->team_id ?? ($user->current_team_id ?? null),
                        dedupeKey: 'meeting-reminder:'.$meeting->id,
                        metadata: ['meeting_id' => $meeting->id, 'start_at' => (string) $meeting->start_at],
                    );
                } else {
                    $this->info('Sending meeting #'.$meeting->id.' reminder to '.$user->name);
                    $user->notify(new MeetingReminderNotification($meeting, $user));
                }

                $meeting->update([
                    'reminder_email' => 1,
                ]);
            }
        }

        foreach (Lunch::where('reminder_email', 0)
            ->where('start_at', '>=', Carbon::now()->timezone($timezone)->subMinutes(5)->format('Y-m-d H:i:\\00'))
            ->where('start_at', '<=', Carbon::now()->timezone($timezone)->addMinutes(15)->format('Y-m-d H:i:\\00'))
            ->orderBy('start_at', 'asc')
            ->get() as $lunch) {
            if ($lunch->user_assigned_id) {
                $user = $userModel::find($lunch->user_assigned_id);
                if (! $user) {
                    continue;
                }

                if ($aggregate) {
                    $this->info('Queuing lunch #'.$lunch->id.' alert digest item for '.$user->name);
                    $digestService->recordAlert(
                        userId: (int) $user->id,
                        category: AlertDigestItem::CATEGORY_LUNCH,
                        severity: AlertDigestItem::SEVERITY_INFO,
                        title: 'Lunch scheduled: '.$lunch->name,
                        summary: trim(strip_tags((string) ($lunch->description ?? ''))) ?: 'Starts at '.Carbon::parse($lunch->start_at)->format('M j, g:i A'),
                        actionUrl: $crmBase.'/lunches',
                        actionLabel: 'View lunches',
                        teamId: $lunch->team_id ?? ($user->current_team_id ?? null),
                        dedupeKey: 'lunch-reminder:'.$lunch->id,
                        metadata: ['lunch_id' => $lunch->id, 'start_at' => (string) $lunch->start_at],
                    );
                } else {
                    $this->info('Sending lunch #'.$lunch->id.' reminder to '.$user->name);
                    $user->notify(new LunchReminderNotification($lunch, $user));
                }

                $lunch->update([
                    'reminder_email' => 1,
                ]);
            }
        }

        if (Schema::hasTable((new LinkedinCampaignRecipient)->getTable())) {
            $reclaimed = app(LinkedinOutreachService::class)->reclaimAllExpiredLeases();
            if ($reclaimed > 0) {
                $this->info("Reclaimed {$reclaimed} expired outreach lease(s).");
            }
        }

        $this->info('Laravel CRM reminders sent.');
    }
}
