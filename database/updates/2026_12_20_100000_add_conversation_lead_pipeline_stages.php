<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Lead;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $pipelinesTable = $prefix.'pipelines';
        $stagesTable = $prefix.'pipeline_stages';

        if (! Schema::hasTable($pipelinesTable) || ! Schema::hasTable($stagesTable)) {
            return;
        }

        $hasExternalId = Schema::hasColumn($stagesTable, 'external_id');
        $hasTeamId = Schema::hasColumn($stagesTable, 'team_id');
        $hasOrder = Schema::hasColumn($stagesTable, 'order');
        $hasProbId = Schema::hasColumn($stagesTable, 'pipeline_stage_probability_id');

        $leadPipelines = DB::table($pipelinesTable)
            ->where('model', Lead::class)
            ->get();

        if ($leadPipelines->isEmpty()) {
            return;
        }

        // Ordered canonical conversation-aware Lead pipeline stages (1..12).
        $canonicalOrder = [
            'cold prospect' => 1,
            'new' => 1,
            'connection request sent' => 2,
            'connected / dm sent' => 3,
            'replied / qualifying' => 4,
            'engaged / qualified' => 5,
            'qualified to buy' => 5,
            'call scheduled' => 6,
            'appointment scheduled' => 6,
            'proposal sent' => 7,
            'presentation scheduled' => 7,
            'nurture / timing' => 8,
            'closed won' => 9,
            'not interested' => 10,
            'not qualified' => 11,
            'closed lost' => 12,
        ];

        $stagesToEnsure = [
            ['name' => 'Replied / Qualifying', 'order' => 4, 'prob' => 3],
            ['name' => 'Nurture / Timing', 'order' => 8, 'prob' => 3],
            ['name' => 'Not Interested', 'order' => 10, 'prob' => 12],
            ['name' => 'Not Qualified', 'order' => 11, 'prob' => 12],
        ];

        $now = now();

        foreach ($leadPipelines as $pipeline) {
            $existing = DB::table($stagesTable)
                ->where('pipeline_id', $pipeline->id)
                ->get();

            $existingByLower = [];
            foreach ($existing as $row) {
                $existingByLower[strtolower(trim((string) $row->name))] = $row;
            }

            foreach ($stagesToEnsure as $def) {
                $key = strtolower($def['name']);
                if (! isset($existingByLower[$key])) {
                    $insert = [
                        'name' => $def['name'],
                        'pipeline_id' => $pipeline->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    if ($hasExternalId) {
                        $insert['external_id'] = (string) \Ramsey\Uuid\Uuid::uuid4();
                    }
                    if ($hasTeamId && property_exists($pipeline, 'team_id')) {
                        $insert['team_id'] = $pipeline->team_id;
                    }
                    if ($hasOrder) {
                        $insert['order'] = $def['order'];
                    }
                    if ($hasProbId) {
                        $insert['pipeline_stage_probability_id'] = $def['prob'];
                    }
                    DB::table($stagesTable)->insert($insert);
                }
            }

            if ($hasOrder) {
                $allStages = DB::table($stagesTable)
                    ->where('pipeline_id', $pipeline->id)
                    ->get();

                foreach ($allStages as $row) {
                    $lower = strtolower(trim((string) $row->name));
                    if (isset($canonicalOrder[$lower])) {
                        DB::table($stagesTable)
                            ->where('id', $row->id)
                            ->update(['order' => $canonicalOrder[$lower], 'updated_at' => $now]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        // Keep user-assigned pipeline stages intact on rollback.
    }
};
