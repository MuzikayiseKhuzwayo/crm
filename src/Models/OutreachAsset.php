<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OutreachAsset extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const TRACK_OUTREACH_7_PHASE = 'outreach_7_phase';

    public const TRACK_PRE_MEETING_WARMUP = 'pre_meeting_warmup';

    public const TRACKS = [
        self::TRACK_OUTREACH_7_PHASE,
        self::TRACK_PRE_MEETING_WARMUP,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_GENERATING = 'generating';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const SOURCE_AI_GENERATED = 'ai_generated';

    public const SOURCE_UPLOADED = 'uploaded';

    public const SOURCE_FALLBACK = 'fallback';

    /**
     * Canonical 7-phase outreach asset definitions (Phase 0 initial strike + Phases 1-7 value drops).
     *
     * @var array<string, array{number: int, label: string, default_day: int, objective: string}>
     */
    public const OUTREACH_PHASES = [
        'phase_0_assessment' => [
            'number' => 0,
            'label' => 'Forensic Growth & Automation Opportunity Assessment',
            'default_day' => 0,
            'objective' => 'Deliver verified live infrastructure/speed-to-lead findings and establish peer-level authority.',
        ],
        'phase_1_quick_fix' => [
            'number' => 1,
            'label' => '10-Minute Quick-Fix & Leak Checklist',
            'default_day' => 3,
            'objective' => 'Give 3 immediately actionable fixes the team can deploy in 10 minutes without touching ad spend.',
        ],
        'phase_2_attribution_benchmark' => [
            'number' => 2,
            'label' => 'Attribution, Pixel & Speed-to-Lead Benchmark Briefing',
            'default_day' => 6,
            'objective' => 'Anchor their current performance against industry benchmarks and expose invisible tracking/SLA leaks.',
        ],
        'phase_3_intake_blueprint' => [
            'number' => 3,
            'label' => 'Sub-60-Second AI Intake & Lead Routing Blueprint',
            'default_day' => 10,
            'objective' => 'Show how automated qualification and routing plug alongside existing tools with zero operational disruption.',
        ],
        'phase_4_recovery_sequence' => [
            'number' => 4,
            'label' => 'Multi-Touch Unbooked Lead Recovery & Nurture Scripts',
            'default_day' => 15,
            'objective' => 'Provide ready-to-paste Day 0/3/7 follow-up scripts to recover stalled enquiries immediately.',
        ],
        'phase_5_roi_multiplication' => [
            'number' => 5,
            'label' => 'ROI Cost-of-Inaction Math & Content/Pipeline Multiplication SOP',
            'default_day' => 21,
            'objective' => 'Quantify recoverable monthly pipeline and tie it to the written relative-multiple guarantee.',
        ],
        'phase_6_copilot_demo' => [
            'number' => 6,
            'label' => 'AI Copilot Architecture Spec & 2-Minute Sandbox Brief',
            'default_day' => 35,
            'objective' => 'De-risk implementation by proposing a tailored 2-minute live sandbox trained on their business.',
        ],
        'phase_7_90_day_reaudit' => [
            'number' => 7,
            'label' => '90-Day ROI Re-Audit Blueprint & Graceful Close',
            'default_day' => 60,
            'objective' => 'Close the loop professionally with a 90-day baseline re-audit offer and open door.',
        ],
    ];

    /**
     * Canonical 5-touch Pre-Meeting Warmup sequence (T-7d through T-15m before booked strategy call).
     *
     * @var array<string, array{number: int, label: string, offset_label: string, objective: string}>
     */
    public const PRE_MEETING_PHASES = [
        'pre_meeting_t7d' => [
            'number' => 1,
            'label' => 'The 3-Layer Revenue Leak Map',
            'offset_label' => 'T-7 Days',
            'objective' => 'Prime the buyer on the 3 structural leak layers (Capture, Speed-to-Lead, Follow-Up) before the call.',
        ],
        'pre_meeting_t3d' => [
            'number' => 2,
            'label' => 'Before vs. After: Zero-Overhead Stack Architecture',
            'offset_label' => 'T-3 Days',
            'objective' => 'Show the concrete architectural transition without ripping out existing tools.',
        ],
        'pre_meeting_t1d' => [
            'number' => 3,
            'label' => 'Working Session Prep Card (60-Second Checklist)',
            'offset_label' => 'T-1 Day',
            'objective' => 'Ensure the buyer brings baseline metrics (monthly leads, conversion %, ACV) to lock the 90-day guarantee.',
        ],
        'pre_meeting_t1h' => [
            'number' => 4,
            'label' => 'Post-Call 7-Day Implementation Order',
            'offset_label' => 'T-1 Hour',
            'objective' => 'Show exact Week-1 execution velocity and reduce pre-call friction.',
        ],
        'pre_meeting_t15m' => [
            'number' => 5,
            'label' => 'T-15 Min Final Confirmation Nudge',
            'offset_label' => 'T-15 Min',
            'objective' => 'Maximize show-up rate with a crisp 2-line confirmation and meeting link reminder.',
        ],
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'phase_number' => 'integer',
        'context_snapshot' => 'array',
        'content_json' => 'array',
        'view_count' => 'integer',
        'download_count' => 'integer',
        'first_viewed_at' => 'datetime',
        'last_viewed_at' => 'datetime',
        'generated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $asset): void {
            if (empty($asset->external_id)) {
                $asset->external_id = Uuid::uuid4()->toString();
            }
            if (empty($asset->slug) && ! empty($asset->title)) {
                $asset->slug = Str::slug(Str::limit($asset->title, 80, ''));
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'outreach_assets';
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function campaign()
    {
        return $this->belongsTo(LinkedinCampaign::class, 'linkedin_campaign_id');
    }

    public function events()
    {
        return $this->hasMany(OutreachAssetEvent::class, 'outreach_asset_id');
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    public function publicUrl(): string
    {
        $base = rtrim((string) config('app.url', ''), '/');

        return $base.'/p/assets/'.$this->external_id;
    }

    public function pdfUrl(): string
    {
        return $this->publicUrl().'/pdf';
    }

    public function imagePath(): ?string
    {
        $path = is_array($this->content_json) ? ($this->content_json['image_path'] ?? null) : null;

        return is_string($path) && trim($path) !== '' ? trim($path) : null;
    }

    public function imageUrl(): ?string
    {
        return $this->imagePath() !== null ? $this->publicUrl().'/image' : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function phaseCatalogForTrack(string $track): array
    {
        return $track === self::TRACK_PRE_MEETING_WARMUP
            ? self::PRE_MEETING_PHASES
            : self::OUTREACH_PHASES;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function phaseMeta(string $track, string $phaseKey): ?array
    {
        return self::phaseCatalogForTrack($track)[$phaseKey] ?? null;
    }
}
