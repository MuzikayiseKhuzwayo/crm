<?php

namespace VentureDrake\LaravelCrm\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use VentureDrake\LaravelCrm\Models\Opportunity;

class MorningOpportunityDigestMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /**
     * @param  Collection<int, Opportunity>  $opportunities
     * @param  array<string, int>  $platformBreakdown
     * @param  array<string, mixed>  $brandKit
     */
    public function __construct(
        public object $recipient,
        public Collection $opportunities,
        public int $totalCount,
        public int $highIntentCount,
        public int $fresh24hCount,
        public array $platformBreakdown,
        public string $timezone,
        public string $localDateLabel,
        public array $brandKit = []
    ) {}

    public function build(): self
    {
        $brandName = (string) ($this->brandKit['brand_name'] ?? config('app.name', 'Alchemy'));

        $subject = sprintf(
            '%s Morning Opportunities — %d ready to engage (%s)',
            $brandName,
            $this->totalCount,
            $this->localDateLabel
        );

        $prefix = trim((string) config('laravel-crm.route_prefix', 'crm'), '/');
        $baseUrl = rtrim((string) config('app.url', ''), '/');
        $opportunitiesUrl = $baseUrl.($prefix !== '' ? '/'.$prefix : '').'/opportunities';

        $topPlatform = array_key_first($this->platformBreakdown);

        return $this->subject($subject)
            ->view('laravel-crm::mail.morning-opportunity-digest', [
                'recipientName' => $this->recipient->name ?? 'there',
                'opportunities' => $this->opportunities,
                'totalCount' => $this->totalCount,
                'highIntentCount' => $this->highIntentCount,
                'fresh24hCount' => $this->fresh24hCount,
                'platformBreakdown' => $this->platformBreakdown,
                'topPlatform' => $topPlatform ? ucfirst($topPlatform) : 'Multi-channel',
                'overflowCount' => max(0, $this->totalCount - $this->opportunities->count()),
                'timezone' => $this->timezone,
                'localDateLabel' => $this->localDateLabel,
                'brandKit' => $this->brandKit,
                'opportunitiesUrl' => $opportunitiesUrl,
            ]);
    }
}
