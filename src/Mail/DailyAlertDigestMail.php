<?php

namespace VentureDrake\LaravelCrm\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use VentureDrake\LaravelCrm\Models\AlertDigestItem;
use VentureDrake\LaravelCrm\Services\AlertDigestService;

class DailyAlertDigestMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /**
     * @param  Collection<int, AlertDigestItem>  $items
     * @param  array<string, mixed>  $brandKit
     */
    public function __construct(
        public object $recipient,
        public Collection $items,
        public int $totalAlertCount,
        public int $overflowCount,
        public string $timezone,
        public string $localDateLabel,
        public array $brandKit = []
    ) {}

    public function build(): self
    {
        $criticalCount = $this->items->where('severity', AlertDigestItem::SEVERITY_CRITICAL)->count();
        $warningCount = $this->items->where('severity', AlertDigestItem::SEVERITY_WARNING)->count();
        $brandName = (string) ($this->brandKit['brand_name'] ?? config('app.name', 'Alchemy'));

        $subjectPrefix = $criticalCount > 0
            ? "[{$criticalCount} Critical] "
            : '';

        $subject = sprintf(
            '%s%s Daily Alerts Digest — %d %s (%s)',
            $subjectPrefix,
            $brandName,
            $this->totalAlertCount,
            $this->totalAlertCount === 1 ? 'alert' : 'alerts',
            $this->localDateLabel
        );

        $groupedItems = AlertDigestService::groupItemsForDisplay($this->items);
        $dashboardUrl = rtrim((string) config('app.url', ''), '/').'/'.ltrim((string) config('laravel-crm.route_prefix', 'crm'), '/');

        return $this->subject($subject)
            ->view('laravel-crm::mail.daily-alert-digest', [
                'recipientName' => $this->recipient->name ?? 'there',
                'items' => $this->items,
                'groupedItems' => $groupedItems,
                'totalAlertCount' => $this->totalAlertCount,
                'criticalCount' => $criticalCount,
                'warningCount' => $warningCount,
                'overflowCount' => $this->overflowCount,
                'timezone' => $this->timezone,
                'localDateLabel' => $this->localDateLabel,
                'brandKit' => $this->brandKit,
                'dashboardUrl' => $dashboardUrl,
            ]);
    }
}
