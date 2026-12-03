<?php

use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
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
});

test('laravelcrm:import-outreach-leads imports CSV and JSON leads and deduplicates across handles and email', function () {
    $user = User::create([
        'name' => 'Import Owner',
        'email' => 'import-owner-'.uniqid().'@example.com',
        'password' => bcrypt('secret'),
        'crm_access' => true,
    ]);

    $csvPath = sys_get_temp_dir().'/outreach_leads_'.uniqid().'.csv';
    file_put_contents($csvPath, implode("\n", [
        'name,company,role,email,linkedin,x_handle,instagram,facebook,skool,lead_source',
        'Alice Chen,QuantLabs,CTO,alice@quantlabs.io,https://linkedin.com/in/alice-chen,@alicequant,@alice.ig,https://facebook.com/alice.chen,@alice-skool,Skool Scrape',
        'Alice Dup,QuantLabs,CTO,alice@quantlabs.io,,,,,@different-skool,Skool Scrape',
        'Bob Smith,AutoOps,Founder,bob@autoops.co,,@bobops,,,@bob-skool,X Scrape',
    ]));

    $this->artisan('laravelcrm:import-outreach-leads', [
        'file' => $csvPath,
        '--user' => (string) $user->id,
    ])->assertSuccessful();

    @unlink($csvPath);

    expect(Lead::count())->toBe(2);

    $alice = Lead::where('x_handle', '@alicequant')->first();
    expect($alice)->not->toBeNull()
        ->and($alice->instagram)->toBe('@alice.ig')
        ->and($alice->facebook)->toBe('https://facebook.com/alice.chen')
        ->and($alice->skool)->toBe('@alice-skool')
        ->and($alice->person->x_handle)->toBe('@alicequant');

    // JSON import with one duplicate handle (@bobops) and one new lead
    $jsonPath = sys_get_temp_dir().'/outreach_leads_'.uniqid().'.json';
    file_put_contents($jsonPath, json_encode([
        [
            'name' => 'Bob Duplicate',
            'x_handle' => '@bobops',
            'company' => 'AutoOps',
        ],
        [
            'name' => 'Cara Diaz',
            'company' => 'SignalGrid',
            'role' => 'VP Eng',
            'instagram' => 'https://instagram.com/caradiaz',
            'skool' => 'https://www.skool.com/@caradiaz',
        ],
    ]));

    $this->artisan('laravelcrm:import-outreach-leads', [
        'file' => $jsonPath,
        '--user' => (string) $user->id,
    ])->assertSuccessful();

    @unlink($jsonPath);

    expect(Lead::count())->toBe(3)
        ->and(Lead::where('instagram', 'https://instagram.com/caradiaz')->exists())->toBeTrue();
});
