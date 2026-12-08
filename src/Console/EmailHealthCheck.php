<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use VentureDrake\LaravelCrm\Services\EmailDomainHealthService;

class EmailHealthCheck extends Command
{
    protected $signature = 'laravelcrm:email-health-check
                            {--domain= : Check a specific sending domain instead of all connected accounts}
                            {--dkim-selector= : Optional DKIM selector when checking a specific domain}';

    protected $description = 'Run automated DNS deliverability health checks (SPF, DKIM, DMARC, MX, blacklists) for email sending domains.';

    public function handle(EmailDomainHealthService $service): int
    {
        $domainOption = $this->option('domain');

        if (is_string($domainOption) && trim($domainOption) !== '') {
            $selector = $this->option('dkim-selector');

            try {
                $health = $service->checkDomain(
                    $domainOption,
                    is_string($selector) && trim($selector) !== '' ? $selector : null,
                );
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info(sprintf(
                'Domain %s: score %d/100 (%s) [SPF:%s DKIM:%s DMARC:%s MX:%s DNSBL:%s]',
                $health->domain,
                $health->score,
                strtoupper($health->status),
                $health->spf_status,
                $health->dkim_status,
                $health->dmarc_status,
                $health->mx_status,
                $health->blacklist_status,
            ));

            return self::SUCCESS;
        }

        $count = $service->checkAllConnectedDomains();

        $this->info("Checked {$count} connected email sending domain(s).");

        return self::SUCCESS;
    }
}
