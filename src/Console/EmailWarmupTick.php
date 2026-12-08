<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Throwable;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Services\EmailAccountMailerService;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;

class EmailWarmupTick extends Command
{
    protected $signature = 'laravelcrm:email-warmup-tick
                            {--dry-run : Preview warmup pairs without sending emails}';

    protected $description = 'Send optional peer-to-peer warmup emails between active warmup-enabled mailboxes.';

    public function handle(EmailAccountMailerService $mailer, EmailWarmupGovernor $governor): int
    {
        if (! config('laravel-crm.email_peer_warmup_enabled', false)) {
            $this->info('Peer email warmup is disabled (laravel-crm.email_peer_warmup_enabled=false).');

            return self::SUCCESS;
        }

        $now = now();

        $eligible = EmailAccount::withoutGlobalScopes()
            ->where('is_active', true)
            ->where('warmup_enabled', true)
            ->where('circuit_broken', false)
            ->orderBy('id')
            ->get()
            ->filter(fn (EmailAccount $account) => $governor->canSend($account, $now))
            ->values();

        $count = $eligible->count();

        if ($count < 2) {
            $this->info('Peer warmup skipped: at least 2 active warmup-enabled mailboxes with remaining daily capacity are required.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $sent = 0;
        $failed = 0;

        for ($i = 0; $i < $count; $i++) {
            /** @var EmailAccount $sender */
            $sender = $eligible[$i];
            /** @var EmailAccount $recipient */
            $recipient = $eligible[($i + 1) % $count];

            $senderEmail = strtolower(trim((string) $sender->from_email));
            $recipientEmail = strtolower(trim((string) $recipient->from_email));

            if ($senderEmail === '' || $recipientEmail === '' || $senderEmail === $recipientEmail) {
                continue;
            }

            if ($dryRun) {
                $this->line("[dry-run] {$sender->from_email} -> {$recipient->from_email}");
                $sent++;

                continue;
            }

            $day = $governor->warmupDayNumber($sender, $now);
            $subject = sprintf('Mailbox check-in (Day %d) — %s', $day, $now->format('M j'));
            $html = '<p>Hi '.e($recipient->from_name ?: $recipient->name).',</p>'
                .'<p>Quick automated deliverability check-in from '.e($sender->name).' to keep our sending reputation healthy.</p>'
                .'<p>Have a great day!</p>';
            $text = "Hi ".($recipient->from_name ?: $recipient->name).",\n\n"
                ."Quick automated deliverability check-in from {$sender->name} to keep our sending reputation healthy.\n\n"
                ."Have a great day!";

            try {
                $mailer->sendRaw(
                    $sender,
                    $recipient->from_email,
                    $subject,
                    $html,
                    $text,
                    ['X-CRM-Warmup' => '1']
                );
                $governor->recordSuccess($sender, $now);
                $sent++;
            } catch (Throwable $e) {
                $governor->recordFailure($sender, $e->getMessage(), $now);
                $failed++;
                $this->warn("Warmup send failed for {$sender->from_email} -> {$recipient->from_email}: {$e->getMessage()}");
            }
        }

        $this->info("Peer warmup tick complete: {$sent} sent, {$failed} failed.");

        return self::SUCCESS;
    }
}
