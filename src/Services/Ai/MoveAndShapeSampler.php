<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\AiGenerationLog;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class MoveAndShapeSampler
{
    public const TONE_TECHNICAL_DEBATE = 'technical_debate';

    public const TONE_ASKING_FOR_HELP = 'asking_for_help';

    public const TONE_PERSONAL_MILESTONE = 'personal_milestone';

    public const TONE_VULNERABLE_SENSITIVE = 'vulnerable_sensitive';

    public const TONE_RANT_OR_HOT_TAKE = 'rant_or_hot_take';

    /**
     * 5 truth-safe communicative moves (require zero invented biography).
     *
     * @var array<string, array{id: string, label: string, asks_question: bool, order: int, instruction: string, blocked_tones: array<int, string>}>
     */
    public const MOVES = [
        'dry_oneliner' => [
            'id' => 'dry_oneliner',
            'label' => 'Playful / Blunt Callout',
            'asks_question' => false,
            'order' => 1,
            'instruction' => 'Short, teasing or playful reaction like texting a friend (1-2 casual spoken sentences, NO question mark, zero corporate advice).',
            'blocked_tones' => [self::TONE_VULNERABLE_SENSITIVE, self::TONE_PERSONAL_MILESTONE],
        ],
        'blunt_take' => [
            'id' => 'blunt_take',
            'label' => 'Straight Reality Check',
            'asks_question' => false,
            'order' => 2,
            'instruction' => 'Plainspoken, honest reality check calling out what actually matters or what people overlook (1-2 spoken sentences, NO question mark, zero buzzwords).',
            'blocked_tones' => [self::TONE_VULNERABLE_SENSITIVE],
        ],
        'sharp_question' => [
            'id' => 'sharp_question',
            'label' => 'Casual Curious Poke',
            'asks_question' => true,
            'order' => 3,
            'instruction' => 'One casual, direct question poking at what is actually breaking behind the scenes (1-2 spoken sentences, ends with ?).',
            'blocked_tones' => [],
        ],
        'tactical_angle' => [
            'id' => 'tactical_angle',
            'label' => 'Candid Practical Take',
            'asks_question' => false,
            'order' => 4,
            'instruction' => 'Candid, anti-BS practical take like talking out loud to a peer who builds things (2-3 spoken sentences, NO question mark, zero lecturing).',
            'blocked_tones' => [self::TONE_VULNERABLE_SENSITIVE, self::TONE_PERSONAL_MILESTONE],
        ],
        'reframe' => [
            'id' => 'reframe',
            'label' => 'Contrarian / Relatable Reframe',
            'asks_question' => false,
            'order' => 5,
            'instruction' => 'Flip an assumption in the post or share a relatable plainspoken human reaction (2-3 spoken sentences, NO question mark, zero sales pitch).',
            'blocked_tones' => [self::TONE_VULNERABLE_SENSITIVE, self::TONE_PERSONAL_MILESTONE],
        ],
    ];

    /**
     * Sample 1 or 3 orthogonal moves filtered by post_tone and hard recency cooldown.
     *
     * @param  array<int, string>  $excludeMoves
     * @return array{
     *     slots: array<int, array{id: string, label: string, asks_question: bool, order: int, instruction: string}>,
     *     recent_exemplar_ids: array<int, int>,
     *     recent_openers: array<int, string>
     * }
     */
    public function sample(
        ?int $teamId,
        ?int $userId,
        string $platform,
        int $variants = 3,
        ?string $postTone = null,
        ?string $accountKey = null,
        array $excludeMoves = []
    ): array {
        $recentLogs = $this->fetchRecentLogs($teamId, $userId, $platform, $accountKey);

        $recentMoveCounts = [];
        $recentExemplarIds = [];
        $recentOpeners = [];

        foreach ($recentLogs as $idx => $log) {
            if (! empty($log->move_id)) {
                $weight = $idx < 3 ? 3 : 1;
                $recentMoveCounts[$log->move_id] = ($recentMoveCounts[$log->move_id] ?? 0) + $weight;
            }
            if (is_array($log->exemplar_ids_json)) {
                foreach ($log->exemplar_ids_json as $eid) {
                    if (is_numeric($eid)) {
                        $recentExemplarIds[] = (int) $eid;
                    }
                }
            }
            $opener = self::extractOpener((string) $log->raw_draft);
            if ($opener !== '') {
                $recentOpeners[] = $opener;
            }
        }

        $tone = $this->normalizeTone($postTone);
        $eligible = [];
        foreach (self::MOVES as $moveId => $spec) {
            if (in_array($moveId, $excludeMoves, true)) {
                continue;
            }
            if ($tone !== null && in_array($tone, $spec['blocked_tones'], true)) {
                continue;
            }
            $eligible[$moveId] = $spec;
        }

        // For personal_milestone / vulnerable_sensitive, ensure at least 3 respectful options when variants=3.
        if (count($eligible) < $variants) {
            $eligible['warm_human'] = [
                'id' => 'warm_human',
                'label' => 'Genuine Human Reaction',
                'asks_question' => false,
                'order' => 1,
                'instruction' => 'Short, genuine, grounded human reaction respecting the moment (1-2 natural spoken sentences, zero advice, zero pitch).',
                'blocked_tones' => [],
            ];
            $eligible['grounded_support'] = [
                'id' => 'grounded_support',
                'label' => 'Grounded Peer Note',
                'asks_question' => false,
                'order' => 2,
                'instruction' => 'Brief, respectful peer note acknowledging the real work or difficulty behind what they shared (1-2 spoken sentences, NO question mark).',
                'blocked_tones' => [],
            ];
        }

        $scored = [];
        foreach ($eligible as $moveId => $spec) {
            $penalty = (int) ($recentMoveCounts[$moveId] ?? 0);
            $scored[] = [
                'spec' => $spec,
                'score' => $penalty * 10 + mt_rand(0, 9),
            ];
        }

        usort($scored, fn (array $a, array $b): int => $a['score'] <=> $b['score']);
        $chosen = array_map(fn (array $item): array => $item['spec'], array_slice($scored, 0, max(1, min($variants, count($scored)))));

        // Order shortest/bluntest -> longest to minimize left-to-right autoregressive bleed.
        usort($chosen, fn (array $a, array $b): int => ($a['order'] ?? 9) <=> ($b['order'] ?? 9));

        return [
            'slots' => $chosen,
            'recent_exemplar_ids' => array_values(array_unique(array_slice($recentExemplarIds, 0, 12))),
            'recent_openers' => array_values(array_unique($recentOpeners)),
        ];
    }

    public static function extractOpener(string $text): string
    {
        $clean = mb_strtolower((string) preg_replace('/[^a-z0-9\s]/i', ' ', $text), 'UTF-8');
        $words = array_values(array_filter(preg_split('/\s+/', trim($clean)) ?: []));

        return implode(' ', array_slice($words, 0, 3));
    }

    protected function normalizeTone(?string $tone): ?string
    {
        if ($tone === null || trim($tone) === '') {
            return null;
        }
        $norm = strtolower(trim($tone));

        return in_array($norm, [
            self::TONE_TECHNICAL_DEBATE,
            self::TONE_ASKING_FOR_HELP,
            self::TONE_PERSONAL_MILESTONE,
            self::TONE_VULNERABLE_SENSITIVE,
            self::TONE_RANT_OR_HOT_TAKE,
        ], true) ? $norm : null;
    }

    protected function fetchRecentLogs(?int $teamId, ?int $userId, string $platform, ?string $accountKey)
    {
        $table = (new AiGenerationLog)->getTable();
        if (! Schema::hasTable($table)) {
            return collect();
        }

        $query = AiGenerationLog::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('platform', strtolower(trim($platform)) ?: 'linkedin');

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }
        if ($userId !== null) {
            $query->where('user_id', $userId);
        } elseif ($accountKey !== null && trim($accountKey) !== '') {
            $query->where('account_key', trim($accountKey));
        }

        return $query->orderByDesc('id')->limit(15)->get(['id', 'move_id', 'exemplar_ids_json', 'raw_draft']);
    }
}
