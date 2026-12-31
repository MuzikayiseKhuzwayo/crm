<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\AiGenerationLog;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\CommentDraftingEngine;
use VentureDrake\LaravelCrm\Services\Ai\VoiceDraftingEngine;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReconciliationService;
use VentureDrake\LaravelCrm\Services\OutreachBrandVoiceService;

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
            'subforum_or_topic' => ['nullable', 'string', 'max:200'],
            'top_comments' => ['nullable', 'array', 'max:6'],
            'top_comments.*' => ['string', 'max:400'],
            'images' => ['nullable', 'array', 'max:3'],
            'images.*.data' => ['required_with:images', 'string', 'max:1500000'],
            'images.*.mime_type' => ['required_with:images', 'string', 'in:image/jpeg,image/png,image/webp'],
            'images.*.alt' => ['nullable', 'string', 'max:300'],
            'mode' => ['nullable', 'string', 'in:authority,helpful,open_loop_hook,dm_bridge,soft_pivot,direct_solution,contrarian,question'],
            'size' => ['nullable', 'string', 'in:micro,medium,deep'],
            'brand_persona' => ['nullable', 'string', 'max:64'],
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

        $mode = (string) ($validated['mode'] ?? 'authority');
        $size = (string) ($validated['size'] ?? 'medium');
        $profile = WorkspaceProfile::forCurrentWorkspace();
        $teamId = auth()->user()?->current_team_id ? (int) auth()->user()->current_team_id : ($profile->team_id ? (int) $profile->team_id : null);
        $userId = auth()->id() ? (int) auth()->id() : null;
        $activeVoice = app(OutreachBrandVoiceService::class)->getActiveProfile($teamId);
        $resolvedPersona = $validated['brand_persona'] ?? ($activeVoice['brand_persona'] ?? null);

        // Multimodal vision requests (post screenshots/charts) route through CommentDraftingEngine's Llama 4 Scout vision pipeline
        // and still record into the unified AiGenerationLog.
        if (! empty($validated['images'])) {
            $visionResult = app(CommentDraftingEngine::class)->draftComment($validated);
            $logId = null;
            if (Schema::hasTable((new AiGenerationLog)->getTable())) {
                $log = AiGenerationLog::withoutGlobalScopes()->create([
                    'team_id' => $teamId,
                    'user_id' => $userId,
                    'surface' => AiGenerationLog::SURFACE_INLINE_COPILOT,
                    'platform' => strtolower((string) $validated['platform']),
                    'model' => (string) ($visionResult['model'] ?? 'llama-4-scout'),
                    'move_id' => 'vision_comment',
                    'shape_id' => 'single',
                    'options_json' => [['text' => (string) $visionResult['draft'], 'move_id' => 'vision_comment', 'label' => 'Vision Draft']],
                    'selected_option_index' => 0,
                    'raw_draft' => (string) $visionResult['draft'],
                    'outcome' => AiGenerationLog::OUTCOME_PENDING,
                ]);
                $logId = (int) $log->id;
            }

            return response()->json([
                'data' => [
                    'draft' => $visionResult['draft'],
                    'options' => [['text' => (string) $visionResult['draft'], 'move_id' => 'vision_comment', 'label' => 'Vision Draft']],
                    'generation_log_id' => $logId,
                    'mode' => $mode,
                    'size' => $size,
                    'model' => $visionResult['model'],
                    'images_used' => (int) ($visionResult['images_used'] ?? count($validated['images'])),
                    'voice_persona' => $visionResult['voice_persona'] ?? $resolvedPersona,
                ],
            ]);
        }

        $modeHint = trim((string) ($validated['mode_instruction'] ?? ''));
        $custom = trim((string) ($validated['custom_instruction'] ?? ''));
        $combinedInstruction = trim(implode(' ', array_filter([$custom, $modeHint])));

        $result = app(VoiceDraftingEngine::class)->draft([
            'surface' => AiGenerationLog::SURFACE_INLINE_COPILOT,
            'platform' => (string) $validated['platform'],
            'team_id' => $teamId,
            'user_id' => $userId,
            'post_text' => (string) ($validated['post_text'] ?? ''),
            'post_url' => $validated['post_url'] ?? null,
            'post_author' => $validated['post_author'] ?? null,
            'subforum_or_topic' => $validated['subforum_or_topic'] ?? null,
            'top_comments' => $validated['top_comments'] ?? [],
            'images' => [],
            'include_offer' => in_array($mode, ['direct_solution', 'soft_pivot', 'dm_bridge'], true),
            'offer_context' => $validated['voice_profile']['offer_context'] ?? $profile->resolvedOfferBrief(),
            'custom_instruction' => $combinedInstruction !== '' ? $combinedInstruction : null,
            'voice_profile' => $validated['voice_profile'] ?? null,
            'guardrails' => $validated['guardrails'] ?? null,
            'brand_voice_profile' => $activeVoice,
            'variants' => 3,
        ]);

        return response()->json([
            'data' => [
                'draft' => $result['draft'],
                'options' => $result['options'],
                'generation_log_id' => $result['generation_log_id'],
                'mode' => $mode,
                'size' => $size,
                'model' => $result['model'],
                'images_used' => 0,
                'voice_persona' => $resolvedPersona,
            ],
        ]);
    }

    public function logTouchpoint(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', 'string', 'max:32'],
            'post_url' => ['required', 'string', 'max:1000'],
            'comment_text' => ['required', 'string', 'max:5000'],
            'post_author' => ['nullable', 'string', 'max:255'],
            'post_author_url' => ['nullable', 'string', 'max:1000'],
            'post_excerpt' => ['nullable', 'string', 'max:1000'],
            'mode' => ['nullable', 'string', 'max:64'],
            'size' => ['nullable', 'string', 'max:32'],
            'images_used' => ['nullable', 'integer', 'min:0', 'max:10'],
            'generation_log_id' => ['nullable', 'integer', 'min:1'],
            'selected_option_index' => ['nullable', 'integer', 'min:0', 'max:5'],
        ]);

        $teamId = auth()->user()?->current_team_id;
        $platform = strtolower($validated['platform']);
        $authorName = trim((string) ($validated['post_author'] ?? ''));
        $authorUrl = trim((string) ($validated['post_author_url'] ?? ''));

        $person = null;
        $leadId = null;

        if ($authorName !== '' || $authorUrl !== '') {
            $socialColumn = match ($platform) {
                'linkedin' => 'linkedin_url',
                'x', 'twitter' => 'x_url',
                'instagram' => 'instagram_url',
                'facebook' => 'facebook_url',
                'skool' => 'skool_url',
                default => null,
            };

            $personTable = (new Person)->getTable();
            if ($socialColumn && $authorUrl !== '' && Schema::hasColumn($personTable, $socialColumn)) {
                $person = Person::query()->where($socialColumn, $authorUrl)->first();
            }

            if (! $person && $authorName !== '') {
                $parts = preg_split('/\s+/', $authorName, 2) ?: [$authorName];
                $firstName = trim($parts[0] ?? 'Contact');
                $lastName = trim($parts[1] ?? '');

                $person = Person::query()
                    ->where('first_name', $firstName)
                    ->where('last_name', $lastName)
                    ->first();

                if (! $person) {
                    $attrs = [
                        'external_id' => (string) Str::uuid(),
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'description' => trim(implode("\n", array_filter([
                            'Classification: CONTACT (Warming via Comments)',
                            'Platform: '.$platform,
                            $authorUrl !== '' ? 'Profile: '.$authorUrl : null,
                            'Latest Post: '.$validated['post_url'],
                        ]))),
                        'user_owner_id' => auth()->id(),
                        'user_created_id' => auth()->id(),
                    ];
                    if ($socialColumn && $authorUrl !== '' && Schema::hasColumn($personTable, $socialColumn)) {
                        $attrs[$socialColumn] = $authorUrl;
                    }
                    $person = Person::create($attrs);
                }
            }

            if ($person) {
                $existingLead = Lead::query()
                    ->where('person_id', $person->id)
                    ->latest('id')
                    ->first();
                $leadId = $existingLead?->id;
            }
        }

        $status = $leadId ? 'lead_warming' : 'contact_warming';

        $activity = OutreachActivity::create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $teamId,
            'person_id' => $person?->id,
            'lead_id' => $leadId,
            'platform' => $platform,
            'account_key' => 'default',
            'activity_type' => OutreachActivity::TYPE_COMMENT,
            'actor' => 'user',
            'direction' => OutreachActivity::DIRECTION_OUTBOUND,
            'body' => $validated['comment_text'],
            'sender_name' => $authorName !== '' ? $authorName : null,
            'source' => 'alchemy_companion_copilot',
            'thread_url' => $validated['post_url'],
            'content_hash' => hash('sha256', $platform.'|'.$validated['post_url'].'|'.$validated['comment_text']),
            'metadata' => [
                'mode' => $validated['mode'] ?? 'authority',
                'size' => $validated['size'] ?? 'medium',
                'images_used' => (int) ($validated['images_used'] ?? 0),
                'post_excerpt' => $validated['post_excerpt'] ?? null,
                'post_author_url' => $authorUrl !== '' ? $authorUrl : null,
                'warmup_status' => $status,
            ],
            'occurred_at' => now(),
        ]);

        if ($authorUrl !== '' || $authorName !== '') {
            app(OpportunityReconciliationService::class)->reconcileForAuthor(
                $teamId !== null ? (int) $teamId : null,
                $authorUrl,
                null,
                $authorName
            );
        }

        if (! empty($validated['generation_log_id'])) {
            app(VoiceDraftingEngine::class)->recordOutcome(
                (int) $validated['generation_log_id'],
                AiGenerationLog::OUTCOME_SENT_EDITED,
                $validated['comment_text'],
                isset($validated['selected_option_index']) ? (int) $validated['selected_option_index'] : null
            );
        }

        return response()->json([
            'data' => [
                'activity_id' => $activity->id,
                'person_id' => $person?->id,
                'lead_id' => $leadId,
                'status' => $status,
            ],
        ], 201);
    }
}
