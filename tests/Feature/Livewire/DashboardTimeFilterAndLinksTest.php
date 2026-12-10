<?php

use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Livewire\Dashboard;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\PayPalTransaction;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

it('filters dashboard visual metrics by period and renders clickable links for attention instances', function () {
    $user = User::create(['name' => 'Dashboard Executive', 'email' => 'exec@example.com']);
    $this->actingAs($user);

    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Dashboard High Priority Lead',
        'amount' => 1500000,
        'currency' => 'USD',
        'user_owner_id' => $user->id,
    ]);

    $task = Task::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Review Executive Dashboard Metrics',
        'taskable_type' => get_class($lead),
        'taskable_id' => $lead->id,
        'due_at' => now()->addDay(),
        'user_owner_id' => $user->id,
    ]);

    $invoice = Invoice::create([
        'external_id' => Uuid::uuid4()->toString(),
        'invoice_id' => 'INV-9901',
        'amount_due' => 450000,
        'total' => 450000,
        'currency' => 'USD',
        'user_owner_id' => $user->id,
    ]);

    $leadUrl = route('laravel-crm.leads.show', $lead);
    $taskUrl = route('laravel-crm.tasks.show', $task);
    $invoiceUrl = route('laravel-crm.invoices.show', $invoice);

    Livewire::test(Dashboard::class)
        ->set('period', 'this_month')
        ->assertSeeHtml('href="'.$taskUrl.'"')
        ->assertSeeHtml('href="'.$leadUrl.'"')
        ->assertSeeHtml('href="'.$invoiceUrl.'"')
        ->set('period', 'last_30_days')
        ->assertSee('Last 30 Days')
        ->set('period', 'all_time')
        ->assertSee('All Time');
});

it('displays dashboard metrics and chart axes in USD when active monetary records are in USD despite a ZAR setting', function () {
    $user = User::create(['name' => 'Dashboard Currency User', 'email' => 'currency@example.com']);
    $this->actingAs($user);

    app('laravel-crm.settings')->set('currency', 'ZAR');
    app('laravel-crm.settings')->forgetCache();

    Deal::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'USD Pipeline Deal',
        'amount' => 4500,
        'currency' => 'USD',
        'user_owner_id' => $user->id,
    ]);

    Invoice::create([
        'external_id' => Uuid::uuid4()->toString(),
        'invoice_id' => 'INV-USD-1',
        'amount_due' => 1300,
        'total' => 1300,
        'currency' => 'USD',
        'user_owner_id' => $user->id,
    ]);

    PayPalTransaction::create([
        'transaction_id' => 'PP-USD-1',
        'status' => 'S',
        'direction' => 'incoming',
        'gross_amount' => 55000,
        'net_amount' => 55000,
        'currency' => 'USD',
        'transacted_at' => now()->subDay(),
    ]);

    $component = Livewire::test(Dashboard::class)
        ->set('period', 'last_30_days')
        ->assertSee('$4,500.00')
        ->assertSee('$1,300.00')
        ->assertSee('$550.00')
        ->assertDontSee('ZAR');

    expect($component->instance()->getCurrency())->toBe('USD')
        ->and($component->get('revenueChart.options.scales.y.title.text'))->toBe('USD')
        ->and($component->get('revenueChart.options.scales.y.ticks.callback'))->toBeNull()
        ->and($component->get('pipelineChart.options.scales.y.title.text'))->toBe('USD');
});

it('falls back to configured currency setting on dashboard when no monetary records exist', function () {
    $user = User::create(['name' => 'Dashboard Empty User', 'email' => 'empty-currency@example.com']);
    $this->actingAs($user);

    app('laravel-crm.settings')->set('currency', 'EUR');
    app('laravel-crm.settings')->forgetCache();

    $dashboard = new Dashboard;

    expect($dashboard->getCurrency())->toBe('EUR');
});
