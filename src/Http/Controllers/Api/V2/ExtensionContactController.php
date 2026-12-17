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
            'post_text' => ['nullable', 'string', 'max:5000'],
            'post_url' => ['nullable', 'string', 'max:1000'],
            'post_author' => ['nullable', 'string', 'max:255'],
            'mode' => ['nullable', 'string', 'in:authority,helpful,open_loop_hook,dm_bridge,soft_pivot,direct_solution,contrarian,question'],
            'size' => ['nullable', 'string', 'in:micro,medium,deep'],
            'custom_instruction' => ['nullable', 'string', 'max:1000'],
            'mode_instruction' => ['nullable', 'string', 'max:1500'],
            'voice_profile' => ['nullable', 'array'],
            'voice_profile.name' => ['nullable', 'string', 'max:120'],
            'voice_profile.role' => ['nullable', 'string', 'max:160'],
            'voice_profile.tone' => ['nullable', 'string', 'max:500'],
            'voice_profile.offer_context' => ['nullable', 'string', 'max:1000'],
            'voice_profile.voice_samples' => ['nullable', 'array', 'max:6'],
            'voice_profile.voice_samples.*' => ['string', 'max:600'],
            'guardrails' => ['nullable', 'array'],
            'guardrails.banned_openers' => ['nullable', 'array', 'max:40'],
            'guardrails.banned_openers.*' => ['string', 'max:120'],
            'guardrails.banned_words' => ['nullable', 'array', 'max:60'],
            'guardrails.banned_words.*' => ['string', 'max:120'],
            'guardrails.no_hashtags' => ['nullable', 'boolean'],
            'guardrails.no_emojis' => ['nullable', 'boolean'],
            'guardrails.no_em_dashes' => ['nullable', 'boolean'],
            'guardrails.lowercase_only_on_x' => ['nullable', 'boolean'],
            'guardrails.max_sentences' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $postText = trim((string) ($validated['post_text'] ?? ''));
        $customInstruction = trim((string) ($validated['custom_instruction'] ?? ''));

        if ($postText === '' && $customInstruction === '') {
            $postText = ! empty($validated['post_url'])
                ? 'Post at '.$validated['post_url']
                : 'General industry post on '.$validated['platform'];
        }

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

        $voice = is_array($validated['voice_profile'] ?? null) ? $validated['voice_profile'] : [];
        $guardrails = is_array($validated['guardrails'] ?? null) ? $validated['guardrails'] : [];

        $rules = [];
        if (($guardrails['no_hashtags'] ?? true) === true) {
            $rules[] = 'Never use hashtags.';
        }
        if (($guardrails['no_emojis'] ?? true) === true) {
            $rules[] = 'Never use emojis.';
        }
        if (($guardrails['no_em_dashes'] ?? true) === true) {
            $rules[] = 'Never use em-dashes or en-dashes.';
        }
        if (($guardrails['lowercase_only_on_x'] ?? false) === true && strtolower($validated['platform']) === 'x') {
            $rules[] = 'Write in casual lowercase only.';
        }
        if (! empty($guardrails['max_sentences'])) {
            $rules[] = 'Keep to at most '.(int) $guardrails['max_sentences'].' sentences.';
        }
        if (! empty($guardrails['banned_openers'])) {
            $rules[] = 'NEVER start with: '.implode(', ', array_slice($guardrails['banned_openers'], 0, 20)).'.';
        }
        if (! empty($guardrails['banned_words'])) {
            $rules[] = 'NEVER use these words/phrases: '.implode(', ', array_slice($guardrails['banned_words'], 0, 30)).'.';
        }

        $systemParts = [
            "You are Alchemy Companion drafting a public social comment on {$validated['platform']}.",
            "Engagement mode: {$mode}.",
            ! empty($validated['mode_instruction']) ? 'Mode instruction: '.$validated['mode_instruction'] : null,
            $sizeInstruction,
            ! empty($voice['name']) || ! empty($voice['role'])
                ? 'Voice persona: '.trim(($voice['name'] ?? '').(! empty($voice['role']) ? ' ('.$voice['role'].')' : ''))
                : null,
            ! empty($voice['tone']) ? 'Tone: '.$voice['tone'] : null,
            ! empty($voice['offer_context']) ? 'Background/Offer context: '.$voice['offer_context'] : null,
            ! empty($voice['voice_samples'])
                ? "Match the cadence of these real voice samples:\n- ".implode("\n- ", array_slice($voice['voice_samples'], 0, 4))
                : null,
            ! empty($rules) ? 'Strict rules: '.implode(' ', $rules) : null,
            'Zero corporate fluff. Return ONLY the comment text with no quotes or preamble.',
        ];

        $userParts = [
            'Founder Business: '.($profile?->company_name ?? 'Alchemy').' — '.($profile?->business_summary ?? ''),
            ! empty($validated['post_author']) ? 'Author: '.$validated['post_author'] : null,
            $postText !== '' ? "Post:\n".$postText : null,
            $customInstruction !== '' ? "Specific angle / instruction:\n".$customInstruction : null,
        ];

        $ai = app(AiProviderInterface::class);
        $fallback = 'Sharp perspective on this. Protecting channel health and showing up consistently in comments compounds faster than cold volume alone.';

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
                    'content' => implode("\n", array_filter($systemParts)),
                ],
                [
                    'role' => 'user',
                    'content' => implode("\n", array_filter($userParts)),
                ],
            ], ['max_tokens' => 280, 'temperature' => 0.45]);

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
