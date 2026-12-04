<?php

use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\LeadService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $this->pipeline = Pipeline::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Lead Sales Funnel',
        'model' => Lead::class,
        'default' => true,
        'order' => 1,
    ]);

    $this->coldStage = PipelineStage::create([
        'external_id' => Uuid::uuid4()->toString(),
        'pipeline_id' => $this->pipeline->id,
        'name' => 'Cold Prospect',
        'order' => 1,
    ]);

    $this->closedLostStage = PipelineStage::create([
        'external_id' => Uuid::uuid4()->toString(),
        'pipeline_id' => $this->pipeline->id,
        'name' => 'Closed Lost',
        'order' => 8,
    ]);
});

test('LeadService::create mandates an initial assigned playbook task owned by the lead owner', function () {
    $admin = User::create([
        'name' => 'Admin Operator',
        'email' => 'admin-'.uniqid().'@dubstrata.com',
        'password' => bcrypt('secret'),
        'crm_access' => true,
    ]);
    $tfaOwner = User::create([
        'name' => 'Techfusion Automata',
        'email' => 'tfa-'.uniqid().'@techfusion.xyz',
        'password' => bcrypt('secret'),
        'crm_access' => true,
    ]);

    $this->actingAs($admin);

    $lead = app(LeadService::class)->create(new Request([
        'title' => 'Acme Logistics - COO',
        'description' => 'Automated supplier PO intake and fulfillment',
        'currency' => 'USD',
        'user_owner_id' => $tfaOwner->id,
        'pipeline_stage_id' => $this->coldStage->id,
    ]));

    $tasks = Task::where('taskable_type', Lead::class)->where('taskable_id', $lead->id)->get();

    expect($tasks)->toHaveCount(1)
        ->and($tasks->first()->user_owner_id)->toBe($tfaOwner->id)
        ->and($tasks->first()->user_assigned_id)->toBe($tfaOwner->id)
        ->and($tasks->first()->name)->toContain('Angle B (Vision OMS & Document Intake)');
});

test('outreach ingest mandates initial playbook tasks for active leads, assigns to lead owner, skips terminal stages, and is idempotent', function () {
    $admin = User::create([
        'name' => 'Muzikayise Khuzwayo',
        'email' => 'muzi-'.uniqid().'@example.com',
        'password' => bcrypt('secret'),
        'crm_access' => true,
    ]);
    $tfaOwner = User::create([
        'name' => 'Techfusion Automata',
        'email' => 'techfusion-'.uniqid().'@example.com',
        'password' => bcrypt('secret'),
        'crm_access' => true,
    ]);

    $token = $admin->createToken('connector')->plainTextToken;
    $headers = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];

    $payload = [
        'owner' => 'Techfusion Automata',
        'leads' => [
            [
                'client_ref' => 'active-1',
                'full_name' => 'Sarah Connor',
                'company' => 'Cyberdyne Systems',
                'role' => 'CTO',
                'linkedin' => 'https://www.linkedin.com/in/sarah-connor-cto/',
                'pipeline_stage' => 'Cold Prospect',
            ],
            [
                'client_ref' => 'lost-1',
                'full_name' => 'Miles Dyson',
                'company' => 'Closed Corp',
                'role' => 'VP Engineering',
                'linkedin' => 'https://www.linkedin.com/in/miles-dyson/',
                'pipeline_stage' => 'Closed Lost',
            ],
        ],
    ];

    $res = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/ingest', $payload);
    $res->assertOk()
        ->assertJsonPath('data.summary.leads_created', 2)
        ->assertJsonPath('data.summary.tasks_created', 1)
        ->assertJsonPath('data.results.1.task_id', null);

    $activeLead = Lead::where('linkedin', 'https://www.linkedin.com/in/sarah-connor-cto/')->firstOrFail();
    $lostLead = Lead::where('linkedin', 'https://www.linkedin.com/in/miles-dyson/')->firstOrFail();

    $activeTasks = Task::where('taskable_type', Lead::class)->where('taskable_id', $activeLead->id)->get();
    $lostTasks = Task::where('taskable_type', Lead::class)->where('taskable_id', $lostLead->id)->get();

    expect($activeTasks)->toHaveCount(1)
        ->and($activeTasks->first()->user_owner_id)->toBe($tfaOwner->id)
        ->and($activeTasks->first()->user_assigned_id)->toBe($tfaOwner->id)
        ->and($lostTasks)->toHaveCount(0);

    // Re-ingest should not duplicate tasks
    $res2 = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/ingest', $payload);
    $res2->assertOk()->assertJsonPath('data.summary.tasks_created', 0);

    expect(Task::where('taskable_type', Lead::class)->where('taskable_id', $activeLead->id)->count())->toBe(1);
});

test('generate-playbook-tasks command and API backfill leads without tasks while respecting dry-run and terminal stages', function () {
    $dubstrataUser = User::create([
        'name' => 'Dubstrata Desk',
        'email' => 'desk-'.uniqid().'@dubstrata.com',
        'password' => bcrypt('secret'),
        'crm_access' => true,
    ]);
    $tfaUser = User::create([
        'name' => 'Techfusion Automata',
        'email' => 'tfa-'.uniqid().'@techfusion.xyz',
        'password' => bcrypt('secret'),
        'crm_access' => true,
    ]);

    // Raw Lead::create simulates pre-existing leads that missed task assignment
    $orphanDubstrata = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Jane Street - Quant Researcher',
        'description' => 'Systematic macro and crypto prop trading',
        'pipeline_id' => $this->pipeline->id,
        'pipeline_stage_id' => $this->coldStage->id,
        'user_owner_id' => $dubstrataUser->id,
        'user_assigned_id' => $dubstrataUser->id,
    ]);

    $orphanTfa = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Growth Agency - Founder',
        'description' => 'Inbound sales velocity',
        'pipeline_id' => $this->pipeline->id,
        'pipeline_stage_id' => $this->coldStage->id,
        'user_owner_id' => $tfaUser->id,
        'user_assigned_id' => $tfaUser->id,
    ]);

    $closedLost = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Old Prospect - CTO',
        'pipeline_id' => $this->pipeline->id,
        'pipeline_stage_id' => $this->closedLostStage->id,
        'user_owner_id' => $tfaUser->id,
        'user_assigned_id' => $tfaUser->id,
    ]);

    // Dry-run must not write tasks
    $this->artisan('laravelcrm:generate-playbook-tasks', ['--dry-run' => true])
        ->assertExitCode(0);
    expect(Task::count())->toBe(0);

    // Real run backfills the 2 active orphans and skips Closed Lost
    $this->artisan('laravelcrm:generate-playbook-tasks')
        ->assertExitCode(0);

    expect(Task::where('taskable_id', $orphanDubstrata->id)->count())->toBe(1)
        ->and(Task::where('taskable_id', $orphanTfa->id)->count())->toBe(1)
        ->and(Task::where('taskable_id', $closedLost->id)->count())->toBe(0);

    // Verify API endpoint also works (previously threw undefined method generateTasksForLead)
    $anotherOrphan = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Ops Co - Head of Operations',
        'pipeline_id' => $this->pipeline->id,
        'pipeline_stage_id' => $this->coldStage->id,
        'user_owner_id' => $tfaUser->id,
        'user_assigned_id' => $tfaUser->id,
    ]);

    $token = $dubstrataUser->createToken('automation')->plainTextToken;
    $apiRes = $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->postJson('/crm/api/v2/automations/generate-playbook-tasks', [
        'lead_id' => $anotherOrphan->external_id,
    ]);

    $apiRes->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('tasks_generated', 1);

    $createdTask = Task::where('taskable_id', $anotherOrphan->id)->first();
    expect($createdTask)->not->toBeNull()
        ->and($createdTask->user_assigned_id)->toBe($tfaUser->id);
});
