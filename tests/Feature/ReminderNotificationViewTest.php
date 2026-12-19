<?php

use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Notifications\TaskReminderNotification;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

it('renders laravel-crm::notifications.email without missing view errors', function () {
    $user = User::create([
        'name' => 'Reminder Owner',
        'email' => 'reminder-owner@example.test',
        'password' => bcrypt('secret'),
    ]);

    $task = Task::create([
        'name' => 'Follow up with Dubstrata prospect',
        'description' => 'Send architecture walkthrough',
        'due_at' => now()->addHour(),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
        'user_created_id' => $user->id,
        'taskable_type' => User::class,
        'taskable_id' => $user->id,
    ]);

    $notification = new TaskReminderNotification($task, $user);
    $mailMessage = $notification->toMail($user);
    $rendered = (string) $mailMessage->render();

    expect($rendered)
        ->toContain('Hi Reminder Owner,')
        ->toContain('THIS TASK IS DUE:')
        ->toContain('Follow up with Dubstrata prospect');
});
