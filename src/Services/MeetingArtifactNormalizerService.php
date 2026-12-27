<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Carbon;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;

class MeetingArtifactNormalizerService
{
    /**
     * Normalize raw text/markdown or structured webhook JSON into a CanonicalMeetingArtifact array.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function normalize(
        string $provider,
        array $payload,
        string $hostName = ''
    ): array {
        $docId = isset($payload['external_doc_id']) ? trim((string) $payload['external_doc_id']) : null;
        $docUrl = isset($payload['external_doc_url']) ? trim((string) $payload['external_doc_url']) : null;
        $title = isset($payload['title']) ? trim((string) $payload['title']) : null;

        if (! empty($payload['raw_markdown']) || ! empty($payload['raw_transcript'])) {
            $raw = (string) ($payload['raw_markdown'] ?? $payload['raw_transcript']);
            $detectedProvider = isset($payload['detected_provider']) ? trim((string) $payload['detected_provider']) : null;

            if ($provider === MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI || $detectedProvider === MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI) {
                $canonical = $this->normalizeGoogleMeetGemini($raw, $hostName, $docId);
                $canonical['source_provider'] = $provider;
                if ($title && ($canonical['title'] === 'Untitled Meeting' || empty($canonical['title']))) {
                    $canonical['title'] = $title;
                }
            } else {
                $canonical = $this->normalizeGenericTranscript($raw, $provider, $hostName, $title, $docId);
            }

            if ($detectedProvider) {
                $canonical['detected_provider'] = $detectedProvider;
            }
            if (! empty($payload['attendee_emails']) && is_array($payload['attendee_emails'])) {
                $canonical['attendee_emails'] = array_values(array_unique(array_filter(array_map('strval', $payload['attendee_emails']))));
            }
            if ($docUrl) {
                $canonical['external_doc_url'] = $docUrl;
            }
            if (! empty($payload['meeting_at'])) {
                $canonical['meeting_at'] = Carbon::parse((string) $payload['meeting_at'])->utc()->toIso8601String();
            }

            return $canonical;
        }

        return $this->normalizeStructuredPayload($payload, $provider, $hostName);
    }

    /**
     * Parse a Google Meet "Notes by Gemini" Markdown export.
     *
     * @return array<string, mixed>
     */
    public function normalizeGoogleMeetGemini(string $markdown, string $hostName, ?string $docId = null): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $markdown) ?: [];

        $title = 'Untitled Meeting';
        $meetingAt = now()->utc()->toIso8601String();
        $dateFound = false;

        foreach (array_slice($lines, 0, 60) as $line) {
            $s = trim($line);
            if (preg_match('/^##\s+\*\*(.+?)\*\*\s*$/', $s, $m)) {
                $cand = $this->cleanMarkdown($m[1]);
                if ($title === 'Untitled Meeting' && $cand !== '') {
                    $title = $cand;
                }
                if (preg_match('/([A-Z][a-z]{2}\s+\d{1,2},\s+\d{4})(?:\s+at\s+(\d{1,2}:\d{2}))?/', $cand, $dm)) {
                    $parsed = $this->safeParseDate($dm[1].(isset($dm[2]) ? ' '.$dm[2] : ''));
                    if ($parsed) {
                        $meetingAt = $parsed;
                        $dateFound = true;
                        break;
                    }
                }
                if (preg_match('/(\d{4}\/\d{2}\/\d{2})(?:\s+(\d{1,2}:\d{2}))?/', $cand, $dm2)) {
                    $parsed = $this->safeParseDate(str_replace('/', '-', $dm2[1]).(isset($dm2[2]) ? ' '.$dm2[2] : ''));
                    if ($parsed) {
                        $meetingAt = $parsed;
                        $dateFound = true;
                        break;
                    }
                }
            } elseif (! $dateFound && preg_match('/^([A-Z][a-z]{2}\s+\d{1,2},\s+\d{4})$/', $s, $dm3)) {
                $parsed = $this->safeParseDate($dm3[1]);
                if ($parsed) {
                    $meetingAt = $parsed;
                    $dateFound = true;
                }
            }
        }

        // Summary
        $summaryLines = [];
        $inSummary = false;
        foreach ($lines as $line) {
            $s = trim($line);
            if (preg_match('/^###\s+\*\*Summary\*\*/i', $s)) {
                $inSummary = true;
                continue;
            }
            if ($inSummary) {
                if (str_starts_with($s, '##') || str_starts_with($s, '###')) {
                    break;
                }
                if ($s !== '') {
                    $summaryLines[] = $this->cleanMarkdown($s);
                }
            }
        }
        $summary = $summaryLines !== [] ? implode(' ', array_slice($summaryLines, 0, 4)) : null;

        // Decisions
        $decisions = [];
        $inDecisions = false;
        foreach ($lines as $line) {
            $s = trim($line);
            if (preg_match('/^###\s+\*\*Decisions\*\*/i', $s)) {
                $inDecisions = true;
                continue;
            }
            if ($inDecisions) {
                if (preg_match('/^###\s+/', $s)) {
                    break;
                }
                if (str_starts_with($s, '* ') || str_starts_with($s, '- ')) {
                    $decisions[] = $this->cleanMarkdown(substr($s, 2));
                }
            }
        }

        // Next steps (deduplicated across Quick notes & Full notes tabs)
        $actions = [];
        $seenActions = [];
        foreach ($lines as $line) {
            $s = trim($line);
            if (! preg_match('/^-\s+\[\s*[xX ]?\s*\]\s+(.*)$/', $s, $m)) {
                continue;
            }
            $body = $this->cleanMarkdown($m[1]);
            if (preg_match('/^\[([^\]]+)\]\s*(.*)$/', $body, $om)) {
                $owner = trim($om[1]);
                $text = trim($om[2]);
            } else {
                $owner = 'Unassigned';
                $text = $body;
            }
            $dedupeKey = mb_strtolower($owner.'::'.$text);
            if (isset($seenActions[$dedupeKey])) {
                continue;
            }
            $seenActions[$dedupeKey] = true;

            $actions[] = [
                'owner' => $owner,
                'text' => $text,
                'due_date' => null,
                'is_orphan' => $this->isOrphanOwner($owner),
                'completed_on_time' => null,
            ];
        }

        // Transcript speakers & duration
        $transcriptIdx = null;
        foreach ($lines as $idx => $line) {
            if (preg_match('/Transcript\*\*\s*$/', trim($line))) {
                $transcriptIdx = $idx + 1;
                break;
            }
        }

        $speakerWords = [];
        $speakerTurns = [];
        $timestampsMin = [];

        if ($transcriptIdx !== null) {
            $currentSpeaker = null;
            foreach (array_slice($lines, $transcriptIdx) as $line) {
                $s = trim($line);
                if ($s === '') {
                    continue;
                }
                if (preg_match('/^###\s+\*\*(\d{2}:\d{2}(?::\d{2})?)\*\*/', $s, $tm)) {
                    $mins = $this->parseTimestampToMinutes($tm[1]);
                    if ($mins !== null) {
                        $timestampsMin[] = $mins;
                    }
                    continue;
                }
                if (preg_match('/^\*\*([^*:]{1,60}):\*\*\s*(.*)$/', $s, $sm)) {
                    $currentSpeaker = $this->cleanMarkdown($sm[1]);
                    $utterance = $this->cleanMarkdown($sm[2]);
                    $speakerTurns[$currentSpeaker] = ($speakerTurns[$currentSpeaker] ?? 0) + 1;
                    $speakerWords[$currentSpeaker] = ($speakerWords[$currentSpeaker] ?? 0) + $this->wordCount($utterance);
                } elseif ($currentSpeaker !== null && ! str_starts_with($s, '#')) {
                    $speakerWords[$currentSpeaker] = ($speakerWords[$currentSpeaker] ?? 0) + $this->wordCount($this->cleanMarkdown($s));
                }
            }
        }

        return $this->buildCanonical(
            provider: MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI,
            docId: $docId,
            docUrl: $docId ? "https://docs.google.com/document/d/{$docId}/edit" : null,
            meetingAt: $meetingAt,
            title: $title,
            hostName: $hostName,
            summary: $summary,
            decisions: $decisions,
            actions: $actions,
            speakerWords: $speakerWords,
            speakerTurns: $speakerTurns,
            timestampsMin: $timestampsMin,
        );
    }

    /**
     * Parse plain-text/Markdown transcripts from Fireflies, Fathom, Otter, Granola, Zoom, Teams, or email-forward.
     *
     * @return array<string, mixed>
     */
    public function normalizeGenericTranscript(
        string $raw,
        string $provider,
        string $hostName,
        ?string $title = null,
        ?string $docId = null
    ): array {
        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        $speakerWords = [];
        $speakerTurns = [];
        $timestampsMin = [];

        foreach ($lines as $line) {
            $s = trim($line);
            if ($s === '') {
                continue;
            }
            if (preg_match('/\b(\d{1,2}:\d{2}(?::\d{2})?)\b/', $s, $tm)) {
                $mins = $this->parseTimestampToMinutes($tm[1]);
                if ($mins !== null) {
                    $timestampsMin[] = $mins;
                }
            }
            if (preg_match('/^(?:\[?[\d:]+\]?\s+)?\*{0,2}([A-Za-z][A-Za-z0-9 .\'\-]{1,45}):\*{0,2}\s+(.+)$/', $s, $sm)) {
                $spk = trim($sm[1]);
                $utt = trim($sm[2]);
                $speakerTurns[$spk] = ($speakerTurns[$spk] ?? 0) + 1;
                $speakerWords[$spk] = ($speakerWords[$spk] ?? 0) + $this->wordCount($utt);
            }
        }

        return $this->buildCanonical(
            provider: $provider,
            docId: $docId,
            docUrl: null,
            meetingAt: now()->utc()->toIso8601String(),
            title: $title ?: "Imported {$provider} Meeting",
            hostName: $hostName,
            summary: null,
            decisions: [],
            actions: [],
            speakerWords: $speakerWords,
            speakerTurns: $speakerTurns,
            timestampsMin: $timestampsMin,
        );
    }

    /**
     * Normalize structured JSON webhook payloads (Fireflies, Fathom, Read.ai, Recall.ai, Zapier/n8n).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function normalizeStructuredPayload(array $payload, string $provider, string $hostName): array
    {
        $speakerWords = [];
        $speakerTurns = [];
        $timestampsMin = [];

        foreach ((array) ($payload['utterances'] ?? $payload['segments'] ?? []) as $seg) {
            if (! is_array($seg)) {
                continue;
            }
            $spk = trim((string) ($seg['speaker'] ?? $seg['speaker_name'] ?? 'Unknown'));
            $text = trim((string) ($seg['text'] ?? $seg['content'] ?? ''));
            if ($text !== '') {
                $speakerTurns[$spk] = ($speakerTurns[$spk] ?? 0) + 1;
                $speakerWords[$spk] = ($speakerWords[$spk] ?? 0) + $this->wordCount($text);
            }
            if (isset($seg['end_seconds']) && is_numeric($seg['end_seconds'])) {
                $timestampsMin[] = ((float) $seg['end_seconds']) / 60.0;
            }
        }

        $actions = [];
        foreach ((array) ($payload['actions'] ?? $payload['action_items'] ?? []) as $item) {
            if (is_string($item)) {
                $actions[] = [
                    'owner' => 'Unassigned',
                    'text' => trim($item),
                    'due_date' => null,
                    'is_orphan' => true,
                    'completed_on_time' => null,
                ];
            } elseif (is_array($item)) {
                $owner = trim((string) ($item['owner'] ?? $item['assignee'] ?? 'Unassigned'));
                $actions[] = [
                    'owner' => $owner !== '' ? $owner : 'Unassigned',
                    'text' => trim((string) ($item['text'] ?? $item['description'] ?? '')),
                    'due_date' => $item['due_date'] ?? null,
                    'is_orphan' => $this->isOrphanOwner($owner),
                    'completed_on_time' => null,
                ];
            }
        }

        $duration = isset($payload['duration_minutes']) && is_numeric($payload['duration_minutes'])
            ? [(float) $payload['duration_minutes']]
            : $timestampsMin;

        return $this->buildCanonical(
            provider: $provider,
            docId: isset($payload['external_doc_id']) ? (string) $payload['external_doc_id'] : null,
            docUrl: isset($payload['external_doc_url']) ? (string) $payload['external_doc_url'] : null,
            meetingAt: ! empty($payload['meeting_at'])
                ? Carbon::parse((string) $payload['meeting_at'])->utc()->toIso8601String()
                : now()->utc()->toIso8601String(),
            title: trim((string) ($payload['title'] ?? "Imported {$provider} Meeting")),
            hostName: $hostName,
            summary: isset($payload['summary']) ? trim((string) $payload['summary']) : null,
            decisions: array_values(array_map('strval', (array) ($payload['decisions'] ?? []))),
            actions: $actions,
            speakerWords: $speakerWords,
            speakerTurns: $speakerTurns,
            timestampsMin: $duration,
        );
    }

    /**
     * Compute deterministic coaching and no-show diagnostic flags from a canonical artifact.
     *
     * @param  array<string, mixed>  $canonical
     * @return array<string, mixed>
     */
    public function diagnoseSignals(array $canonical): array
    {
        $speakers = (array) ($canonical['speakers'] ?? []);
        $externalSpeakers = array_values(array_filter($speakers, fn (array $s): bool => empty($s['is_host'])));
        $wordCount = (int) ($canonical['transcript_word_count'] ?? 0);
        $hostPct = $canonical['host_talk_share_pct'] ?? null;
        $orphanCount = (int) ($canonical['orphan_action_count'] ?? 0);
        $decisionCount = count((array) ($canonical['extracted_decisions'] ?? []));

        $likelyNoShow = $wordCount < 30 && count($externalSpeakers) === 0;
        $flags = [];

        if ($likelyNoShow) {
            $flags[] = 'no_show_detected';
        }
        if ($hostPct !== null && (float) $hostPct >= 75.0 && ! $likelyNoShow) {
            $flags[] = 'host_monologue_critical';
        } elseif ($hostPct !== null && (float) $hostPct > 45.0 && ! $likelyNoShow) {
            $flags[] = 'host_talk_above_target';
        }
        if ($orphanCount > 0) {
            $flags[] = 'orphan_actions_detected';
        }
        if ($decisionCount === 0 && ! $likelyNoShow) {
            $flags[] = 'no_decisions_recorded';
        }

        return [
            'likely_no_show' => $likelyNoShow,
            'external_speaker_count' => count($externalSpeakers),
            'flags' => $flags,
        ];
    }

    /**
     * @param  array<int, string>  $decisions
     * @param  array<int, array<string, mixed>>  $actions
     * @param  array<string, int>  $speakerWords
     * @param  array<string, int>  $speakerTurns
     * @param  array<int, float>  $timestampsMin
     * @return array<string, mixed>
     */
    protected function buildCanonical(
        string $provider,
        ?string $docId,
        ?string $docUrl,
        string $meetingAt,
        string $title,
        string $hostName,
        ?string $summary,
        array $decisions,
        array $actions,
        array $speakerWords,
        array $speakerTurns,
        array $timestampsMin
    ): array {
        arsort($speakerWords);
        $totalWords = array_sum($speakerWords);
        $hostLower = mb_strtolower(trim($hostName));
        $speakers = [];
        $hostWords = 0;

        foreach ($speakerWords as $name => $wc) {
            $nameLower = mb_strtolower($name);
            $isHost = $hostLower !== '' && (str_contains($nameLower, $hostLower) || str_contains($hostLower, $nameLower));
            if ($isHost) {
                $hostWords += $wc;
            }
            $speakers[] = [
                'name' => $name,
                'word_count' => $wc,
                'word_share_pct' => $totalWords > 0 ? round(($wc / $totalWords) * 100, 1) : 0.0,
                'turns' => $speakerTurns[$name] ?? 0,
                'is_host' => $isHost,
            ];
        }

        $duration = $timestampsMin !== [] ? round(max($timestampsMin), 1) : null;
        $hostPct = $totalWords > 0 ? round(($hostWords / $totalWords) * 100, 1) : null;
        $extPct = $hostPct !== null ? round(100.0 - $hostPct, 1) : null;

        return [
            'schema_version' => '1.0',
            'source_provider' => $provider,
            'external_doc_id' => $docId,
            'external_doc_url' => $docUrl,
            'meeting_at' => $meetingAt,
            'duration_minutes' => $duration,
            'title' => $title,
            'host' => $hostName,
            'summary' => $summary,
            'speakers' => $speakers,
            'host_talk_share_pct' => $hostPct,
            'external_talk_share_pct' => $extPct,
            'extracted_decisions' => $decisions,
            'extracted_actions' => $actions,
            'orphan_action_count' => count(array_filter($actions, fn (array $a): bool => (bool) ($a['is_orphan'] ?? false))),
            'has_transcript' => $totalWords > 0,
            'transcript_word_count' => $totalWords,
        ];
    }

    protected function cleanMarkdown(string $text): string
    {
        $text = preg_replace('/\\\\([\[\]\-\*\(\)_])/', '$1', $text) ?? $text;
        $text = preg_replace('/\*\*(.*?)\*\*/', '$1', $text) ?? $text;

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    protected function wordCount(string $text): int
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return 0;
        }

        return count(preg_split('/\s+/', $trimmed) ?: []);
    }

    protected function parseTimestampToMinutes(string $ts): ?float
    {
        $parts = array_map('intval', explode(':', trim($ts)));
        if (count($parts) === 3) {
            return ($parts[0] * 60) + $parts[1] + ($parts[2] / 60.0);
        }
        if (count($parts) === 2) {
            return $parts[0] + ($parts[1] / 60.0);
        }

        return null;
    }

    protected function safeParseDate(string $raw): ?string
    {
        try {
            return Carbon::parse($raw)->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function isOrphanOwner(string $owner): bool
    {
        return in_array(mb_strtolower(trim($owner)), ['', 'unassigned', 'tbd', 'unknown', 'team'], true);
    }
}
