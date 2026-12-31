<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class VoiceExemplar extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const BUCKET_PUBLIC = 'public';

    public const BUCKET_DIRECT = 'direct';

    public const ORIGIN_MANUAL_PASTE = 'manual_paste';

    public const ORIGIN_CALIBRATION = 'calibration';

    public const ORIGIN_USER_EDITED_SEND = 'user_edited_send';

    public const ORIGIN_VERIFIED_ORGANIC = 'verified_organic';

    public const ORIGIN_STARTER_PACK = 'starter_pack';

    public const MAX_PER_BUCKET = 25;

    /**
     * 8 realistic prompts for 2-minute Day-1 Voice Calibration (6 public + 2 direct).
     *
     * @var array<int, array{id: string, bucket: string, platform: string, label: string, prompt: string}>
     */
    public const CALIBRATION_PROMPTS = [
        [
            'id' => 'cal_1',
            'bucket' => self::BUCKET_PUBLIC,
            'platform' => 'linkedin',
            'label' => 'Workflow rant',
            'prompt' => 'Still hunting across WhatsApp, sticky notes, spreadsheets, and email just to see if someone followed up with a lead from Tuesday. Feels like half my week is just copy-pasting between tabs.',
        ],
        [
            'id' => 'cal_2',
            'bucket' => self::BUCKET_PUBLIC,
            'platform' => 'x',
            'label' => 'Hot take / pricing debate',
            'prompt' => "Unpopular opinion: 90% of 'AI agents' people are selling right now are just 3 webhooks and a prompt wrapped in a \$2k/mo retainer.",
        ],
        [
            'id' => 'cal_3',
            'bucket' => self::BUCKET_PUBLIC,
            'platform' => 'reddit',
            'label' => 'Asking for tool recommendations',
            'prompt' => "Solo ops manager at a 30-person company. We're drowning in supplier quotes and invoice mismatches in email. What tools are people actually using to fix this without ripping everything out?",
        ],
        [
            'id' => 'cal_4',
            'bucket' => self::BUCKET_PUBLIC,
            'platform' => 'linkedin',
            'label' => 'Tool bloat frustration',
            'prompt' => "Bought another CRM add-on to 'save our sales team time' and now they spend 45 minutes a day updating two dashboards instead of selling.",
        ],
        [
            'id' => 'cal_5',
            'bucket' => self::BUCKET_PUBLIC,
            'platform' => 'linkedin',
            'label' => 'Slow lead response',
            'prompt' => 'Tested our own website contact form on Friday afternoon. Nobody on my team replied until Monday at 11am. Brutal wake-up call.',
        ],
        [
            'id' => 'cal_6',
            'bucket' => self::BUCKET_PUBLIC,
            'platform' => 'linkedin',
            'label' => 'Genuine milestone / win',
            'prompt' => 'Finally hit our first big revenue milestone with a 4-person team and zero outside funding. Took 3 years of eating glass to get here.',
        ],
        [
            'id' => 'cal_7',
            'bucket' => self::BUCKET_DIRECT,
            'platform' => 'linkedin',
            'label' => 'Warm DM reply',
            'prompt' => "Hey, interesting timing — we're actually drowning in manual follow-ups right now. How does your setup even work?",
        ],
        [
            'id' => 'cal_8',
            'bucket' => self::BUCKET_DIRECT,
            'platform' => 'linkedin',
            'label' => 'Skeptical DM reply',
            'prompt' => 'Not gonna lie, I get 10 pitches a week and most of them are fluff. Why would this actually work for our team?',
        ],
    ];

    /**
     * 4 contrasting Day-1 Starter Exemplar Packs (real non-corporate human snippets).
     *
     * @var array<string, array{label: string, description: string, public: array<int, string>, direct: array<int, string>}>
     */
    public const STARTER_PACKS = [
        'unfiltered_casual' => [
            'label' => 'Unfiltered / Casual',
            'description' => 'Talks like texting a friend — blunt, teasing, spoken cadence, zero LinkedIn polish.',
            'public' => [
                "Still copy-pasting between tabs in 2027? That's crazy, what are you doing with your life bro.",
                'I mean, half the bots in these comments are just peddling a tool anyway. To be honest you can build most of this yourself if you stop stacking five apps together.',
                "There's nothing worse than burning your whole day on admin instead of the stuff that actually puts revenue in the bank. Gets old fast.",
                'The price of an outcome has nothing to do with how hard it looked to build. If 2k/mo brings back 20k, nobody cares how many webhooks are under the hood.',
                'Congrats bro, genuinely love seeing a real win.',
            ],
            'direct' => [
                "Hey glad you replied — honestly it'd take way too much space to type out in chat, easier if I just show you live. Free today or tomorrow afternoon?",
                "Because those guys are trying to shove a pre-built template down your throat. I don't even know if you need anything yet — let's hop on a quick 15-min call and see what's actually broken first.",
            ],
        ],
        'blunt_builder' => [
            'label' => 'Blunt Builder',
            'description' => 'Short, direct operator take — cuts through fluff without slang.',
            'public' => [
                'Most teams do not have a tooling problem. They have three disconnected spreadsheets nobody owns.',
                'If a new tool adds 45 minutes of daily data entry, kill it on Friday. Adoption is not a training issue when the UX creates extra work.',
                'Pricing by effort is a rookie trap. Buyers pay for the bottleneck disappearing, not the number of lines of code.',
                'Testing your own contact form is the fastest humbling exercise in B2B. Almost nobody passes it.',
                'Well earned. Bootstrapping through three rough years builds real resilience.',
            ],
            'direct' => [
                'Easier to show than type out in a wall of text. Open to a 15-minute screen-share tomorrow afternoon?',
                'Fair skepticism. Half the pitches in my inbox are fluff too. Happy to look at one workflow together and tell you honestly if it is even worth automating.',
            ],
        ],
        'dry_technical' => [
            'label' => 'Dry Technical',
            'description' => 'Precise, understated engineering voice — concise, systems-first.',
            'public' => [
                'Adding another UI layer on top of an un-normalized data source usually doubles reconciliation work rather than removing it.',
                'A deterministic webhook + queue handles 90% of what vendors rebrand as autonomous agents, and you can actually debug it at 2am.',
                'Before buying an ERP plugin, audit how many exceptions actually fail schema validation. Usually a thin email parser covers the bulk.',
                'Slow first-response is rarely a staffing issue — it is almost always an unowned queue with no SLA alert.',
                'Solid milestone with a 4-person footprint. Keeping headcount lean pays off long term.',
            ],
            'direct' => [
                'Happy to walk through the exact architecture on a quick call — much clearer than a long DM thread. Does tomorrow at 2pm work?',
                'Makes sense to be skeptical. We usually scope one isolated workflow in a read-only sandbox first so you can verify output quality before committing.',
            ],
        ],
        'warm_direct' => [
            'label' => 'Warm Direct',
            'description' => 'Approachable, conversational peer — friendly without corporate buzzwords.',
            'public' => [
                'Nothing drains a week faster than bouncing between four tabs just to figure out who replied to whom.',
                'Totally feel this — when a new dashboard makes reps spend more time updating software than talking to buyers, everyone quietly goes back to their old notes.',
                'The Friday-to-Monday inbox gap catches almost everyone off guard the first time they actually test their own form.',
                'Really happy for you and the team — three years of grinding with four people is no joke.',
                'Honestly, you probably do not need five tools here. One clean intake flow usually beats a stack of subscriptions.',
            ],
            'direct' => [
                'Thanks for getting back to me! Much easier to walk you through it live than send a giant wall of text — free for 15 minutes tomorrow?',
                'Totally fair question — I would be skeptical too. No pitch deck on my end, just happy to look at your current flow and see if we can actually help.',
            ],
        ],
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'is_pinned' => 'boolean',
        'word_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $exemplar): void {
            if (empty($exemplar->external_id)) {
                $exemplar->external_id = (string) Str::uuid();
            }
            if (empty($exemplar->content_hash) && is_string($exemplar->body)) {
                $exemplar->content_hash = self::computeHash($exemplar->body);
            }
            if (empty($exemplar->word_count) && is_string($exemplar->body)) {
                $exemplar->word_count = str_word_count(trim($exemplar->body));
            }
        });
    }

    public static function computeHash(string $text): string
    {
        $norm = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $text)), 'UTF-8');

        return hash('sha256', $norm);
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix', 'crm_').'voice_exemplars';
    }
}
