<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Services\NumberGeneratorService;
use VentureDrake\LaravelCrm\Services\SalesPlaybookService;

class LaravelCrmImportOutreachLeads extends Command
{
    protected $signature = 'laravelcrm:import-outreach-leads
                            {file : Path to a CSV or JSON file containing multi-platform leads}
                            {--user=1 : User ID, name, or email to assign as owner}
                            {--source= : Default lead source name when row has none}
                            {--dry-run : Validate and preview import without persisting changes}';

    protected $description = 'Import multi-platform outreach leads (LinkedIn, Skool, X, Instagram, Facebook) from CSV or JSON';

    public function handle(): int
    {
        $filePath = (string) $this->argument('file');

        if (! file_exists($filePath) || ! is_readable($filePath)) {
            $this->error("File not found or unreadable: {$filePath}");

            return self::FAILURE;
        }

        $rows = $this->parseFile($filePath);

        if ($rows === null) {
            $this->error('Unable to parse input file. Expected valid JSON array or CSV with header row.');

            return self::FAILURE;
        }

        $owner = $this->resolveOwner((string) $this->option('user'));
        if (! $owner) {
            $this->error("User owner not found for identifier: '{$this->option('user')}'");

            return self::FAILURE;
        }

        $ownerId = (int) $owner->id;
        $isDryRun = (bool) $this->option('dry-run');
        $defaultSource = trim((string) ($this->option('source') ?? ''));

        $pipeline = Pipeline::where('model', Lead::class)->first();
        $pipelineStage = $pipeline?->pipelineStages()->orderBy('order', 'asc')->first();

        $createdLeads = 0;
        $createdPeople = 0;
        $createdOrgs = 0;
        $createdTasks = 0;
        $skippedEmpty = 0;
        $skippedDuplicate = 0;
        $seenKeys = [];
        $playbookService = app(SalesPlaybookService::class);

        foreach ($rows as $rawRow) {
            if (! is_array($rawRow)) {
                $skippedEmpty++;

                continue;
            }

            $row = $this->normalizeRowKeys($rawRow);

            $linkedin = $this->firstNonEmpty($row, ['linkedin', 'linkedin_url', 'linkedinurl']);
            $instagram = $this->firstNonEmpty($row, ['instagram', 'instagram_url', 'ig', 'ig_handle']);
            $facebook = $this->firstNonEmpty($row, ['facebook', 'facebook_url', 'fb', 'fb_url']);
            $xHandle = $this->firstNonEmpty($row, ['x_handle', 'x', 'x_url', 'twitter', 'twitter_handle']);
            $skool = $this->firstNonEmpty($row, ['skool', 'skool_url', 'skool_handle']);
            $email = $this->firstNonEmpty($row, ['email', 'email_address']);

            if (! $linkedin && ! $instagram && ! $facebook && ! $xHandle && ! $skool && ! $email) {
                $skippedEmpty++;

                continue;
            }

            $dedupeTokens = $this->buildDedupeTokens($linkedin, $instagram, $facebook, $xHandle, $skool, $email);

            if ($this->isDuplicate($dedupeTokens, $seenKeys, $linkedin, $instagram, $facebook, $xHandle, $skool, $email)) {
                $skippedDuplicate++;

                continue;
            }

            foreach ($dedupeTokens as $token) {
                $seenKeys[$token] = true;
            }

            if ($isDryRun) {
                $createdLeads++;

                continue;
            }

            DB::transaction(function () use (
                $row,
                $linkedin,
                $instagram,
                $facebook,
                $xHandle,
                $skool,
                $email,
                $ownerId,
                $defaultSource,
                $pipeline,
                $pipelineStage,
                $playbookService,
                &$createdLeads,
                &$createdPeople,
                &$createdOrgs,
                &$createdTasks
            ): void {
                $companyName = $this->firstNonEmpty($row, ['company', 'company_name', 'organization']);
                $role = $this->firstNonEmpty($row, ['role', 'title', 'position', 'job_title']);
                $fullName = $this->firstNonEmpty($row, ['name', 'full_name']);
                $firstName = $this->firstNonEmpty($row, ['first_name', 'firstname']);
                $lastName = $this->firstNonEmpty($row, ['last_name', 'lastname']);

                if (! $firstName && $fullName) {
                    $parts = preg_split('/\s+/', trim($fullName), 2) ?: [];
                    $firstName = $parts[0] ?? 'Prospect';
                    $lastName = $lastName ?: ($parts[1] ?? null);
                }
                $firstName = $firstName ?: 'Prospect';

                $sourceName = $this->firstNonEmpty($row, ['lead_source', 'source']) ?: ($defaultSource !== '' ? $defaultSource : $this->inferSourceName($linkedin, $skool, $xHandle, $instagram, $facebook));
                $leadSource = $sourceName
                    ? LeadSource::firstOrCreate(
                        ['name' => $sourceName],
                        ['external_id' => Uuid::uuid4()->toString()]
                    )
                    : null;

                $organization = null;
                if ($companyName) {
                    $organization = Organization::where('name', $companyName)->first();
                    if (! $organization) {
                        $organization = Organization::create([
                            'external_id' => Uuid::uuid4()->toString(),
                            'name' => $companyName,
                            'user_owner_id' => $ownerId,
                            'user_created_id' => $ownerId,
                        ]);
                        $createdOrgs++;
                    }
                }

                $person = Person::create([
                    'external_id' => Uuid::uuid4()->toString(),
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'title' => $role,
                    'organization_id' => $organization?->id,
                    'linkedin' => $linkedin,
                    'instagram' => $instagram,
                    'facebook' => $facebook,
                    'x_handle' => $xHandle,
                    'skool' => $skool,
                    'user_owner_id' => $ownerId,
                    'user_created_id' => $ownerId,
                ]);
                $createdPeople++;

                if ($email) {
                    $person->emails()->create([
                        'external_id' => Uuid::uuid4()->toString(),
                        'address' => strtolower($email),
                        'type' => 'work',
                        'primary' => 1,
                    ]);
                }

                $displayName = trim($firstName.' '.($lastName ?? ''));
                if ($companyName && $role) {
                    $leadTitle = "{$companyName} - {$role}";
                } elseif ($companyName) {
                    $leadTitle = "{$companyName} - {$displayName}";
                } elseif ($role) {
                    $leadTitle = "{$displayName} - {$role}";
                } else {
                    $leadTitle = "{$displayName} - Lead";
                }

                $lead = Lead::create([
                    'external_id' => Uuid::uuid4()->toString(),
                    'person_id' => $person->id,
                    'organization_id' => $organization?->id,
                    'title' => $leadTitle,
                    'lead_source_id' => $leadSource?->id,
                    'lead_status_id' => 1,
                    'user_owner_id' => $ownerId,
                    'user_assigned_id' => $ownerId,
                    'user_created_id' => $ownerId,
                    'linkedin' => $linkedin,
                    'instagram' => $instagram,
                    'facebook' => $facebook,
                    'x_handle' => $xHandle,
                    'skool' => $skool,
                    'pipeline_id' => $pipeline?->id,
                    'pipeline_stage_id' => $pipelineStage?->id,
                    'currency' => config('laravel-crm.currency', 'USD'),
                ]);
                $createdLeads++;

                if ($playbookService->ensureInitialTaskForLead($lead)) {
                    $createdTasks++;
                }
            });
        }

        if (! $isDryRun && $createdLeads > 0) {
            NumberGeneratorService::reset(Lead::class);
        }

        $this->table(
            ['Metric', 'Count'],
            [
                ['Rows Processed', count($rows)],
                ['Leads Created', $createdLeads],
                ['People Created', $createdPeople],
                ['Organizations Created', $createdOrgs],
                ['Tasks Created', $createdTasks],
                ['Skipped (Duplicate)', $skippedDuplicate],
                ['Skipped (Empty / No Handle)', $skippedEmpty],
            ]
        );

        return self::SUCCESS;
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    protected function parseFile(string $filePath): ?array
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $raw = (string) file_get_contents($filePath);

        if ($ext === 'json' || str_starts_with(ltrim($raw), '[')) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : null;
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            return null;
        }

        $headers = fgetcsv($handle);
        if (! is_array($headers) || empty($headers)) {
            fclose($handle);

            return null;
        }

        $headers = array_map(static fn ($h): string => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h)), $headers);
        $rows = [];

        while (($data = fgetcsv($handle)) !== false) {
            if (count($data) === 1 && trim((string) $data[0]) === '') {
                continue;
            }

            $assoc = [];
            foreach ($headers as $idx => $header) {
                if ($header === '') {
                    continue;
                }
                $assoc[$header] = $data[$idx] ?? null;
            }
            $rows[] = $assoc;
        }

        fclose($handle);

        return $rows;
    }

    protected function resolveOwner(string $identifier): ?object
    {
        if (is_numeric($identifier)) {
            return DB::table('users')->where('id', (int) $identifier)->first();
        }

        return DB::table('users')
            ->where('name', $identifier)
            ->orWhere('email', $identifier)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function normalizeRowKeys(array $row): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            $key = strtolower(trim(str_replace([' ', '-'], '_', (string) $k)));
            $out[$key] = $v;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $keys
     */
    protected function firstNonEmpty(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && is_scalar($row[$key])) {
                $val = trim((string) $row[$key]);
                if ($val !== '') {
                    return $val;
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    protected function buildDedupeTokens(
        ?string $linkedin,
        ?string $instagram,
        ?string $facebook,
        ?string $xHandle,
        ?string $skool,
        ?string $email
    ): array {
        $tokens = [];

        if ($linkedin) {
            $norm = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_LINKEDIN, $linkedin) ?: strtolower($linkedin);
            $tokens[] = 'linkedin:'.$norm;
        }
        if ($instagram) {
            $norm = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_INSTAGRAM, $instagram) ?: strtolower(ltrim($instagram, '@'));
            $tokens[] = 'instagram:'.$norm;
        }
        if ($facebook) {
            $norm = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_FACEBOOK, $facebook) ?: strtolower(ltrim($facebook, '@'));
            $tokens[] = 'facebook:'.$norm;
        }
        if ($xHandle) {
            $norm = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_X, $xHandle) ?: strtolower(ltrim($xHandle, '@'));
            $tokens[] = 'x:'.$norm;
        }
        if ($skool) {
            $norm = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_SKOOL, $skool) ?: strtolower(ltrim($skool, '@'));
            $tokens[] = 'skool:'.$norm;
        }
        if ($email) {
            $tokens[] = 'email:'.strtolower($email);
        }

        return $tokens;
    }

    /**
     * @param  array<int, string>  $dedupeTokens
     * @param  array<string, bool>  $seenKeys
     */
    protected function isDuplicate(
        array $dedupeTokens,
        array $seenKeys,
        ?string $linkedin,
        ?string $instagram,
        ?string $facebook,
        ?string $xHandle,
        ?string $skool,
        ?string $email
    ): bool {
        foreach ($dedupeTokens as $token) {
            if (isset($seenKeys[$token])) {
                return true;
            }
        }

        $socialColumns = [
            'linkedin' => $linkedin,
            'instagram' => $instagram,
            'facebook' => $facebook,
            'x_handle' => $xHandle,
            'skool' => $skool,
        ];

        foreach ($socialColumns as $column => $value) {
            if (! $value) {
                continue;
            }
            if (Lead::where($column, $value)->exists() || Person::where($column, $value)->exists()) {
                return true;
            }
        }

        if ($email && Email::whereRaw('LOWER(address) = ?', [strtolower($email)])->exists()) {
            return true;
        }

        return false;
    }

    protected function inferSourceName(
        ?string $linkedin,
        ?string $skool,
        ?string $xHandle,
        ?string $instagram,
        ?string $facebook
    ): string {
        if ($linkedin) {
            return 'LinkedIn';
        }
        if ($skool) {
            return 'Skool';
        }
        if ($xHandle) {
            return 'X';
        }
        if ($instagram) {
            return 'Instagram';
        }
        if ($facebook) {
            return 'Facebook';
        }

        return 'Outreach Import';
    }
}
