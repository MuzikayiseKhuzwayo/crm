<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;

class ExtensionContactController extends ApiController
{
    public function classify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', 'string', 'max:32'],
            'profile_url' => ['required', 'string', 'max:1000'],
            'author_name' => ['required', 'string', 'max:255'],
            'classification' => ['required', 'string', 'in:lead,contact'],
            'post_url' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $teamId = auth()->user()?->current_team_id;
        $parts = preg_split('/\s+/', trim($validated['author_name']), 2) ?: [$validated['author_name']];
        $firstName = trim($parts[0] ?? 'Contact');
        $lastName = trim($parts[1] ?? '');

        $personAttrs = [
            'external_id' => (string) Str::uuid(),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'description' => trim(implode("\n", array_filter([
                'Classification: '.strtoupper($validated['classification']),
                'Platform: '.$validated['platform'],
                'Profile: '.$validated['profile_url'],
                ! empty($validated['post_url']) ? 'Post: '.$validated['post_url'] : null,
                ! empty($validated['note']) ? $validated['note'] : null,
            ]))),
            'user_owner_id' => auth()->id(),
            'user_created_id' => auth()->id(),
        ];

        $socialColumn = match (strtolower($validated['platform'])) {
            'linkedin' => 'linkedin_url',
            'x', 'twitter' => 'x_url',
            'instagram' => 'instagram_url',
            'facebook' => 'facebook_url',
            'skool' => 'skool_url',
            default => null,
        };

        $personTable = (new Person)->getTable();
        $person = null;

        if ($socialColumn && Schema::hasColumn($personTable, $socialColumn)) {
            $person = Person::query()->where($socialColumn, $validated['profile_url'])->first();
            $personAttrs[$socialColumn] = $validated['profile_url'];
        }

        if (! $person) {
            $person = Person::create($personAttrs);
        } elseif (! empty($validated['note'])) {
            $person->update([
                'description' => trim(($person->description ? $person->description."\n\n" : '').$validated['note']),
            ]);
        }

        $leadId = null;

        if ($validated['classification'] === 'lead') {
            $lead = Lead::create([
                'external_id' => (string) Str::uuid(),
                'person_id' => $person->id,
                'title' => mb_substr($validated['author_name'].' ('.ucfirst($validated['platform']).')', 0, 250),
                'description' => $personAttrs['description'],
                'user_owner_id' => auth()->id(),
                'user_created_id' => auth()->id(),
            ]);
            $leadId = $lead->id;
        }

        return response()->json([
            'data' => [
                'classification' => $validated['classification'],
                'person_id' => $person->id,
                'lead_id' => $leadId,
                'team_id' => $teamId,
            ],
        ], 201);
    }

    public function draftComment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', 'string', 'max:32'],
            'post_text' => ['required', 'string', 'max:5000'],
            'post_url' => ['nullable', 'string', 'max:1000'],
            'post_author' => ['nullable', 'string', 'max:255'],
            'mode' => ['nullable', 'string', 'in:authority,helpful,open_loop_hook,dm_bridge,soft_pivot,direct_solution,contrarian,question'],
            'size' => ['nullable', 'string', 'in:micro,medium,deep'],
        ]);

        $mode = $validated['mode'] ?? 'authority';
        $size = $validated['size'] ?? 'medium';

        $sizeInstruction = match ($size) {
            'micro' => 'Write 1 punchy sentence under 20 words.',
            'deep' => 'Write 4-6 crisp lines structured with a hook, concrete takeaway, and closing question.',
            default => 'Write 2-3 sharp, human-sounding sentences.',
        };

        $profile = Schema::hasTable((new WorkspaceProfile)->getTable())
            ? WorkspaceProfile::forCurrentWorkspace()
            : null;

        $ai = app(AiProviderInterface::class);
        $fallback = "Sharp perspective on this — protecting channel health and showing up consistently in comments compounds faster than cold volume alone.";

        if (! $ai->isConfigured()) {
            return response()->json([
                'data' => [
                    'draft' => $fallback,
                    'mode' => $mode,
                    'size' => $size,
                    'model' => 'deterministic-fallback',
                ],
            ]);
        }

        try {
            $reply = $ai->chat([
                [
                    'role' => 'system',
                    'content' => "You are Alchemy Companion drafting a public social comment on {$validated['platform']}. Mode: {$mode}. {$sizeInstruction} Zero hashtags, zero corporate fluff, no em-dashes. Return ONLY the comment text.",
                ],
                [
                    'role' => 'user',
                    'content' => "Founder Business: ".($profile?->company_name ?? 'Alchemy')." — ".($profile?->business_summary ?? '')."\nAuthor: ".($validated['post_author'] ?? 'Post Author')."\nPost:\n".$validated['post_text'],
                ],
            ], ['max_tokens' => 260, 'temperature' => 0.45]);

            return response()->json([
                'data' => [
                    'draft' => $reply['content'],
                    'mode' => $mode,
                    'size' => $size,
                    'model' => $reply['model'],
                ],
            ]);
        } catch (\Throwable) {
            return response()->json([
                'data' => [
                    'draft' => $fallback,
                    'mode' => $mode,
                    'size' => $size,
                    'model' => 'deterministic-fallback',
                ],
            ]);
        }
    }
}
