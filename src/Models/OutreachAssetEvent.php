<?php

namespace VentureDrake\LaravelCrm\Models;

use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OutreachAssetEvent extends Model
{
    use BelongsToTeams;

    public const EVENT_PAGE_VIEW = 'page_view';

    public const EVENT_SCROLL = 'scroll';

    public const EVENT_DWELL = 'dwell';

    public const EVENT_DOWNLOAD_PNG = 'download_png';

    public const EVENT_DOWNLOAD_PDF = 'download_pdf';

    public const EVENT_COPY_TEXT = 'copy_text';

    public const EVENT_EXPAND_TEXT = 'expand_text';

    public const EVENT_PRINT_SAVE = 'print_save';

    public const EVENT_MODAL_SHOWN = 'modal_shown';

    public const EVENT_MODAL_DISMISSED = 'modal_dismissed';

    public const EVENT_CTA_CLICK = 'cta_click';

    public const EVENT_EMAIL_CLICK = 'email_click';

    public const CLIENT_EVENTS = [
        self::EVENT_SCROLL,
        self::EVENT_DWELL,
        self::EVENT_DOWNLOAD_PNG,
        self::EVENT_DOWNLOAD_PDF,
        self::EVENT_COPY_TEXT,
        self::EVENT_EXPAND_TEXT,
        self::EVENT_PRINT_SAVE,
        self::EVENT_MODAL_SHOWN,
        self::EVENT_MODAL_DISMISSED,
        self::EVENT_CTA_CLICK,
        self::EVENT_EMAIL_CLICK,
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'event_value' => 'integer',
        'metadata' => 'array',
        'occurred_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'outreach_asset_events';
    }

    public function asset()
    {
        return $this->belongsTo(OutreachAsset::class, 'outreach_asset_id');
    }

    public function campaign()
    {
        return $this->belongsTo(LinkedinCampaign::class, 'linkedin_campaign_id');
    }

    public function recipient()
    {
        return $this->belongsTo(LinkedinCampaignRecipient::class, 'linkedin_campaign_recipient_id');
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }
}
