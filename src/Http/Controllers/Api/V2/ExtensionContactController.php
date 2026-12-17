<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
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
            'subforum_or_topic' => ['nullable', 'string', 'max:200'],
            'top_comments' => ['nullable', 'array', 'max:6'],
            'top_comments.*' => ['string', 'max:400'],
            'images' => ['nullable', 'array', 'max:3'],
            'images.*.data' => ['required_with:images', 'string', 'max:1500000'],
            'images.*.mime_type' => ['required_with:images', 'string', 'in:image/jpeg,image/png,image/webp'],
            'images.*.alt' => ['nullable', 'string', 'max:300'],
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
        $images = is_array($validated['images'] ?? null) ? $validated['images'] : [];
        $topComments = is_array($validated['top_comments'] ?? null) ? array_values(array_filter($validated['top_comments'])) : [];

        if ($postText === '' && $customInstruction === '' && count($images) === 0) {
            $postText = ! empty($validated['post_url'])
                ? 'Post at '.$validated['post_url']
                : 'General industry post on '.$validated['platform'];
        }

        $mode = $validated['mode'] ?? 'authority';
        $size = $validated['size'] ?? 'medium';
        $includeBusinessPitch = in_array($mode, ['soft_pivot', 'direct_solution', 'dm_bridge'], true);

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
            $rules[] = 'Never use hashtags (#).';
        }
        if (($guardrails['no_emojis'] ?? true) === true) {
            $rules[] = 'Never use emojis.';
        }
        if (($guardrails['no_em_dashes'] ?? true) === true) {
            $rules[] = 'Never use em-dashes or en-dashes. Use commas or periods instead.';
        }
        if (($guardrails['lowercase_only_on_x'] ?? false) === true && strtolower($validated['platform']) === 'x') {
            $rules[] = 'Write in casual lowercase only.';
        }
        if (! empty($guardrails['max_sentences'])) {
            $rules[] = 'Keep the entire reply to at most '.(int) $guardrails['max_sentences'].' sentences.';
        }
        if (! empty($guardrails['banned_openers'])) {
            $rules[] = 'NEVER start with: '.implode(', ', array_slice($guardrails['banned_openers'], 0, 20)).'.';
        }
        if (! empty($guardrails['banned_words'])) {
            $rules[] = 'NEVER use these words/phrases: '.implode(', ', array_slice($guardrails['banned_words'], 0, 30)).'.';
        }

        $businessBlock = $includeBusinessPitch
            ? trim('OPTIONAL OFFER CONTEXT (use naturally ONLY if directly relevant to the post): '.($voice['offer_context'] ?? '').' '.($profile?->company_name ? $profile->company_name.' — '.($profile->business_summary ?? '') : ''))
            : 'STRICT NON-PROMOTION RULE: Do NOT pitch or mention your company/product. Focus 100% on pure peer insight anchored to the exact post so the author inspects your profile out of curiosity.';

        $visionBlock = count($images) > 0
            ? 'VISUAL GROUNDING ('.count($images).' ATTACHED POST IMAGE(S)): Read all text, numbers, charts, screenshots, or diagrams inside the attached image(s) as primary post content alongside the caption. Anchor your reply in specific details visible in the image. NEVER open with robotic vision tells ("In this image", "Looking at your screenshot", "Based on the chart").'
            : null;

        $systemParts = [
            "You are drafting a sharp, human-sounding public reply on {$validated['platform']}.",
            'CORE GROUNDING RULE: Anchor your reply directly on a specific claim, detail, metric, or visual element from the ORIGINAL POST (and attached images if present). Stay 100% on the exact topic of the post. Never force unrelated jargon onto a post about a different topic.',
            "Engagement mode: {$mode}.",
            ! empty($validated['mode_instruction']) ? 'Mode instruction: '.$validated['mode_instruction'] : null,
            $sizeInstruction,
            ! empty($voice['name']) || ! empty($voice['role'])
                ? 'Voice persona: '.trim(($voice['name'] ?? '').(! empty($voice['role']) ? ' ('.$voice['role'].')' : ''))
                : null,
            ! empty($voice['tone']) ? 'Tone: '.$voice['tone'] : null,
            ! empty($voice['voice_samples'])
                ? "Clone cadence/rhythm ONLY from these voice samples (do NOT copy their topic):\n- ".implode("\n- ", array_slice($voice['voice_samples'], 0, 4))
                : null,
            $businessBlock,
            $visionBlock,
            ! empty($rules) ? 'Strict rules: '.implode(' ', $rules) : null,
            'Output ONLY the final comment text with no quotes, no preamble, and no markdown bolding.',
        ];

        $userParts = [
            ! empty($validated['subforum_or_topic']) ? 'Community / Topic: '.$validated['subforum_or_topic'] : null,
            ! empty($validated['post_author']) ? 'Post Author: '.$validated['post_author'] : null,
            $postText !== '' ? "ORIGINAL POST:\n".$postText : 'ORIGINAL POST: (See attached post image(s) below)',
            count($topComments) > 0
                ? "EXISTING TOP COMMENTS (do not repeat what others already said):\n- ".implode("\n- ", array_slice($topComments, 0, 4))
                : null,
            $customInstruction !== '' ? "SPECIFIC ANGLE / USER DIRECTION:\n".$customInstruction : null,
        ];

        $userText = implode("\n\n", array_filter($userParts));

        $ai = app(AiProviderInterface::class);
        $fallback = 'Sharp point on this. The operational nuance usually shows up once you scale past the first handful of runs.';

        if (! $ai->isConfigured()) {
            return response()->json([
                'data' => [
                    'draft' => $fallback,
                    'mode' => $mode,
                    'size' => $size,
                    'model' => 'deterministic-fallback',
                    'images_used' => count($images),
                ],
            ]);
        }

        $userContent = $userText;
        $chatOptions = ['max_tokens' => 280, 'temperature' => 0.45];

        if (count($images) > 0) {
            $blocks = [['type' => 'text', 'text' => $userText]];
            foreach (array_slice($images, 0, 3) as $img) {
                $blocks[] = [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => 'data:'.$img['mime_type'].';base64,'.$img['data'],
                    ],
                ];
            }
            $userContent = $blocks;
            $chatOptions['model'] = (string) config(
                'laravel-crm.alchemy_ai.cloudflare.vision_model',
                '@cf/meta/llama-4-scout-17b-16e-instruct'
            );
        }

        try {
            $reply = $ai->chat([
                [
                    'role' => 'system',
                    'content' => implode("\n", array_filter($systemParts)),
                ],
                [
                    'role' => 'user',
                    'content' => $userContent,
                ],
            ], $chatOptions);

            return response()->json([
                'data' => [
                    'draft' => $reply['content'],
                    'mode' => $mode,
                    'size' => $size,
                    'model' => $reply['model'] ?? null,
                    'images_used' => count($images),
                ],
            ]);
        } catch (\Throwable) {
            return response()->json([
                'data' => [
                    'draft' => $fallback,
                    'mode' => $mode,
                    'size' => $size,
                    'model' => 'deterministic-fallback',
                    'images_used' => 0,
                ],
            ]);
        }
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
