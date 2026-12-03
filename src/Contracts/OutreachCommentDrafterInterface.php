<?php

namespace VentureDrake\LaravelCrm\Contracts;

use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;

interface OutreachCommentDrafterInterface
{
    /**
     * Draft a concise, high-signal, non-salesy technical comment (<= 280 chars).
     *
     * @return array{draft: string, persona: string, source: string}
     */
    public function draft(
        LinkedinCampaignRecipient $recipient,
        string $platform,
        string $postText,
        ?string $postAuthor = null,
        ?string $postUrl = null
    ): array;
}
