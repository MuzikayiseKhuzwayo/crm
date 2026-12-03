<?php

namespace VentureDrake\LaravelCrm\Observers;

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;

class LinkedinCampaignRecipientObserver
{
    public function creating(LinkedinCampaignRecipient $recipient): void
    {
        if (! $recipient->external_id) {
            $recipient->external_id = Uuid::uuid4()->toString();
        }

        $platform = strtolower((string) ($recipient->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN));
        $recipient->platform = $platform;

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
            if (! $recipient->profile_url && $recipient->linkedin_url) {
                $recipient->profile_url = $recipient->linkedin_url;
            } elseif (! $recipient->linkedin_url && $recipient->profile_url) {
                $recipient->linkedin_url = $recipient->profile_url;
            }

            if (! $recipient->normalized_linkedin_slug && $recipient->linkedin_url) {
                $recipient->normalized_linkedin_slug = LinkedinCampaignRecipient::normalizeLinkedinUrl($recipient->linkedin_url);
            }

            if (! $recipient->normalized_handle && $recipient->normalized_linkedin_slug) {
                $recipient->normalized_handle = $recipient->normalized_linkedin_slug;
            }
        } else {
            if ($recipient->linkedin_url === null) {
                $recipient->linkedin_url = '';
            }

            if (! $recipient->normalized_handle && $recipient->profile_url) {
                $recipient->normalized_handle = LinkedinCampaignRecipient::normalizeProfileUrl($platform, $recipient->profile_url);
            }
        }
    }

    public function updating(LinkedinCampaignRecipient $recipient): void
    {
        $platform = strtolower((string) ($recipient->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN));

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
            if ($recipient->isDirty('linkedin_url') && $recipient->linkedin_url) {
                if (! $recipient->isDirty('profile_url')) {
                    $recipient->profile_url = $recipient->linkedin_url;
                }
                if (! $recipient->isDirty('normalized_linkedin_slug')) {
                    $recipient->normalized_linkedin_slug = LinkedinCampaignRecipient::normalizeLinkedinUrl($recipient->linkedin_url);
                }
                if (! $recipient->isDirty('normalized_handle')) {
                    $recipient->normalized_handle = $recipient->normalized_linkedin_slug;
                }
            } elseif ($recipient->isDirty('profile_url') && $recipient->profile_url) {
                if (! $recipient->isDirty('linkedin_url')) {
                    $recipient->linkedin_url = $recipient->profile_url;
                }
                if (! $recipient->isDirty('normalized_handle')) {
                    $recipient->normalized_handle = LinkedinCampaignRecipient::normalizeLinkedinUrl($recipient->profile_url);
                }
                if (! $recipient->isDirty('normalized_linkedin_slug')) {
                    $recipient->normalized_linkedin_slug = $recipient->normalized_handle;
                }
            }
        } elseif ($recipient->isDirty('profile_url') && ! $recipient->isDirty('normalized_handle') && $recipient->profile_url) {
            $recipient->normalized_handle = LinkedinCampaignRecipient::normalizeProfileUrl($platform, $recipient->profile_url);
        }
    }
}
