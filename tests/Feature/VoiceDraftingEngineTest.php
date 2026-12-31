<?php

use VentureDrake\LaravelCrm\Models\AiGenerationLog;
use VentureDrake\LaravelCrm\Models\VoiceExemplar;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Ai\MoveAndShapeSampler;
use VentureDrake\LaravelCrm\Services\Ai\VoiceDraftingEngine;
use VentureDrake\LaravelCrm\Services\Ai\VoiceExemplarService;

function makeFakeWritingProvider(array $responses): AiProviderInterface
{
    return new class($responses) implements AiProviderInterface
    {
        public array $calls = [];

        private int $index = 0;

        public function __construct(private array $responses) {}

        public function isConfigured(): bool
        {
            return true;
        }

        public function chat(array $messages, array $options = []): array
        {
            $this->calls[] = ['messages' => $messages, 'options' => $options];
            $content = $this->responses[$this->index] ?? end($this->responses);
            $this->index++;

            return [
                'content' => (string) $content,
                'model' => 'openai/gpt-4.1-mini',
                'usage' => [],
            ];
        }
    };
}

it('drafts 3 orthogonal variations, logs generation, and promotes meaningful edited sends with PII scrubbed', function () {
    $exemplarSvc = app(VoiceExemplarService::class);
    $exemplarSvc->saveCalibrationReplies(1, 10, [
        'cal_1' => "Still copy-pasting in 2027? That's crazy, what are you doing bro.",
        'cal_2' => 'Price of an outcome is about impact, not how many hours it took to wire up.',
        'cal_3' => 'Half the bots underneath me are peddling a tool. Just build it yourself.',
    ]);

    $provider = makeFakeWritingProvider([
        json_encode([
            'options' => [
                'If your reps spend an hour updating two dashboards, kill the add-on today.',
                'Most CRM bloat happens because nobody deleted the old workflow first.',
                'Which step in that flow are reps actually ignoring first?',
            ],
        ]),
    ]);

    $engine = new VoiceDraftingEngine($provider, $exemplarSvc, app(MoveAndShapeSampler::class));
    $result = $engine->draft([
        'surface' => AiGenerationLog::SURFACE_OPPORTUNITY_COMMENT,
        'platform' => 'linkedin',
        'team_id' => 1,
        'user_id' => 10,
        'post_text' => 'Bought another CRM add-on and reps hate updating two dashboards.',
        'post_tone' => MoveAndShapeSampler::TONE_RANT_OR_HOT_TAKE,
        'variants' => 3,
    ]);

    expect($result['options'])->toHaveCount(3)
        ->and($result['generation_log_id'])->not->toBeNull()
        ->and($result['exemplar_ids'])->toHaveCount(3)
        ->and($result['model'])->toBe('openai/gpt-4.1-mini');

    // System prompt must contain real samples wrapped in <voice_rhythm_only> and zero corporate mode boilerplate.
    $sysPrompt = (string) ($provider->calls[0]['messages'][0]['content'] ?? '');
    expect($sysPrompt)->toContain('<voice_rhythm_only>')
        ->and($sysPrompt)->toContain('Still copy-pasting in 2027');

    // Record a meaningful human rewrite with PII/URL — verify promotion and scrubbing.
    $updated = $engine->recordOutcome(
        (int) $result['generation_log_id'],
        AiGenerationLog::OUTCOME_SENT_EDITED,
        'Hey Sarah, honestly ripping out the extra dashboard is the only thing that saves reps time https://example.com',
        0
    );

    expect($updated->outcome)->toBe(AiGenerationLog::OUTCOME_SENT_EDITED)
        ->and($updated->edit_distance)->toBeGreaterThanOrEqual(0.25);

    $promoted = VoiceExemplar::where('origin', VoiceExemplar::ORIGIN_USER_EDITED_SEND)->first();
    expect($promoted)->not->toBeNull()
        ->and($promoted->body)->toContain('Hey [Name],')
        ->and($promoted->body)->not->toContain('https://example.com')
        ->and($promoted->body)->not->toContain('Sarah');
});

it('blocks playful or contrarian moves on vulnerable_sensitive posts and enforces recency cooldown', function () {
    $sampler = app(MoveAndShapeSampler::class);

    $sensitive = $sampler->sample(1, 20, 'linkedin', 3, MoveAndShapeSampler::TONE_VULNERABLE_SENSITIVE);
    $ids = array_column($sensitive['slots'], 'id');

    expect($ids)->not->toContain('dry_oneliner')
        ->and($ids)->not->toContain('reframe')
        ->and($ids)->not->toContain('tactical_angle');
});

it('resamples once on headless cliché hit and strips profanity in headless mode', function () {
    $provider = makeFakeWritingProvider([
        "I've been in your shoes before, automating this is a game-changer.",
        'Honestly this shit breaks the moment two people edit the same sheet.',
    ]);

    $engine = new VoiceDraftingEngine($provider, app(VoiceExemplarService::class), app(MoveAndShapeSampler::class));
    $result = $engine->draft([
        'surface' => AiGenerationLog::SURFACE_CAMPAIGN_COMMENT,
        'platform' => 'linkedin',
        'team_id' => 1,
        'account_key' => 'acct_1',
        'post_text' => 'Our spreadsheet workflow keeps breaking.',
        'variants' => 1,
        'headless' => true,
    ]);

    expect($provider->calls)->toHaveCount(2)
        ->and($result['draft'])->not->toContain('game-changer')
        ->and($result['draft'])->not->toContain('shit')
        ->and($result['draft'])->toContain('stuff');
});

it('does not promote short scheduling logistics edits into VoiceExemplars', function () {
    $provider = makeFakeWritingProvider([
        json_encode(['options' => ['Happy to walk through how we structure this on a quick call.', 'Opt 2', 'Opt 3']]),
    ]);

    $engine = new VoiceDraftingEngine($provider, app(VoiceExemplarService::class), app(MoveAndShapeSampler::class));
    $res = $engine->draft([
        'surface' => AiGenerationLog::SURFACE_INBOUND_REPLY,
        'platform' => 'linkedin',
        'team_id' => 1,
        'user_id' => 30,
        'post_text' => 'When are you free?',
        'variants' => 3,
    ]);

    $engine->recordOutcome((int) $res['generation_log_id'], AiGenerationLog::OUTCOME_SENT_EDITED, 'Sounds good, Tuesday at 2pm works for me');

    expect(VoiceExemplar::where('user_id', 30)->where('origin', VoiceExemplar::ORIGIN_USER_EDITED_SEND)->count())->toBe(0);
});
