<?php

namespace VentureDrake\LaravelCrm\Services\Onboarding;

use Illuminate\Support\Facades\Storage;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use ZipArchive;

class IcpProfileService
{
    /**
     * Extract text from uploaded ICP documents (TXT, MD, CSV, JSON, DOCX, PDF) and structure with AI.
     *
     * @param  array<int, string>  $storedPaths
     */
    public function process(WorkspaceProfile $profile, string $typedText = '', array $storedPaths = []): WorkspaceProfile
    {
        $profile->update(['icp_status' => 'processing']);

        $extractedParts = [];
        if (trim($typedText) !== '') {
            $extractedParts[] = trim($typedText);
        }

        foreach ($storedPaths as $path) {
            $docText = $this->extractTextFromStoredFile($path);
            if ($docText !== '') {
                $extractedParts[] = $docText;
            }
        }

        $combinedText = trim(implode("\n\n---\n\n", $extractedParts));
        $structured = $this->structureWithAi($profile, $combinedText);

        $existingPaths = is_array($profile->icp_document_paths) ? $profile->icp_document_paths : [];
        $mergedPaths = array_values(array_unique(array_merge($existingPaths, $storedPaths)));

        $profile->update([
            'icp_raw_text' => $combinedText !== '' ? $combinedText : $profile->icp_raw_text,
            'icp_document_paths' => $mergedPaths,
            'icp_structured_json' => $structured,
            'icp_status' => 'completed',
        ]);

        return $profile->fresh();
    }

    public function extractTextFromStoredFile(string $relativePath): string
    {
        if (! Storage::disk('local')->exists($relativePath)) {
            return '';
        }

        $fullPath = Storage::disk('local')->path($relativePath);
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));

        if (in_array($ext, ['txt', 'md', 'csv', 'json'], true)) {
            return mb_substr(trim((string) @file_get_contents($fullPath)), 0, 12000);
        }

        if ($ext === 'docx' && class_exists(ZipArchive::class)) {
            $zip = new ZipArchive;
            if ($zip->open($fullPath) === true) {
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                if (is_string($xml)) {
                    return mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($xml))), 0, 12000);
                }
            }
        }

        if ($ext === 'pdf') {
            $raw = (string) @file_get_contents($fullPath);
            if (preg_match_all('/\(([^()]{3,200})\)/', $raw, $matches)) {
                $text = implode(' ', $matches[1]);
                $text = preg_replace('/[^\x20-\x7E\n]/', ' ', $text) ?? $text;

                return mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 12000);
            }
        }

        return '';
    }

    /**
     * @return array{summary: string, target_titles: array<int, string>, industries: array<int, string>, pain_points: array<int, string>, buying_signals: array<int, string>, search_keywords: array<int, string>}
     */
    protected function structureWithAi(WorkspaceProfile $profile, string $rawIcp): array
    {
        $fallback = [
            'summary' => $rawIcp !== '' ? mb_substr($rawIcp, 0, 320) : 'Ideal customer profile pending details.',
            'target_titles' => ['Founder', 'CEO', 'Head of Sales', 'VP Marketing'],
            'industries' => [$profile->company_name ? "{$profile->company_name} target vertical" : 'B2B Services'],
            'pain_points' => ['Inconsistent pipeline', 'Manual outbound follow-ups', 'Deliverability & account health risk'],
            'buying_signals' => ['Hiring sales reps', 'Asking for outbound tool recommendations', 'Complaining about cold email deliverability'],
            'search_keywords' => $this->fallbackKeywords($rawIcp ?: (string) $profile->business_summary),
        ];

        $provider = app(AiProviderInterface::class);
        if (! $provider->isConfigured() || $rawIcp === '') {
            return $fallback;
        }

        try {
            $reply = $provider->chat([
                [
                    'role' => 'system',
                    'content' => 'Return ONLY valid JSON with keys: "summary" (2 sentences), "target_titles" (array of 4-6 strings), "industries" (array of 3-5 strings), "pain_points" (array of 3-5 strings), "buying_signals" (array of 3-5 high-intent social triggers), and "search_keywords" (array of 5-8 search phrases for finding prospects on LinkedIn/Reddit/X). No markdown fences.',
                ],
                [
                    'role' => 'user',
                    'content' => "Business: {$profile->company_name} ({$profile->domain})\nSummary: {$profile->business_summary}\n\nICP Input:\n".mb_substr($rawIcp, 0, 5000),
                ],
            ], ['max_tokens' => 600, 'temperature' => 0.2]);

            $clean = trim(preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $reply['content']) ?? $reply['content']);
            $decoded = json_decode($clean, true);

            if (is_array($decoded) && ! empty($decoded['summary'])) {
                return [
                    'summary' => trim((string) $decoded['summary']),
                    'target_titles' => array_values(array_filter(array_map('strval', (array) ($decoded['target_titles'] ?? $fallback['target_titles'])))),
                    'industries' => array_values(array_filter(array_map('strval', (array) ($decoded['industries'] ?? $fallback['industries'])))),
                    'pain_points' => array_values(array_filter(array_map('strval', (array) ($decoded['pain_points'] ?? $fallback['pain_points'])))),
                    'buying_signals' => array_values(array_filter(array_map('strval', (array) ($decoded['buying_signals'] ?? $fallback['buying_signals'])))),
                    'search_keywords' => array_values(array_filter(array_map('strval', (array) ($decoded['search_keywords'] ?? $fallback['search_keywords'])))),
                ];
            }
        } catch (\Throwable) {
            // Fall back cleanly to deterministic structure.
        }

        return $fallback;
    }

    /**
     * @return array<int, string>
     */
    protected function fallbackKeywords(string $text): array
    {
        $words = preg_split('/[^a-zA-Z0-9]+/', strtolower($text)) ?: [];
        $stop = ['the', 'and', 'for', 'with', 'that', 'this', 'from', 'your', 'our', 'are', 'have', 'they', 'their', 'about', 'into', 'who', 'what'];
        $filtered = array_values(array_unique(array_filter($words, fn ($w) => strlen($w) >= 4 && ! in_array($w, $stop, true))));

        return array_slice($filtered, 0, 6) ?: ['b2b outbound', 'lead generation', 'sales pipeline'];
    }
}
