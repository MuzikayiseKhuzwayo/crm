<?php

namespace VentureDrake\LaravelCrm\Observers;

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\OutreachPost;

class OutreachPostObserver
{
    public function creating(OutreachPost $post): void
    {
        if (empty($post->external_id)) {
            $post->external_id = Uuid::uuid4()->toString();
        }

        if (! app()->runningInConsole() && auth()->check()) {
            $post->user_created_id ??= auth()->user()->id;
            $post->user_updated_id ??= auth()->user()->id;
        }
    }

    public function updating(OutreachPost $post): void
    {
        if (! app()->runningInConsole() && auth()->check()) {
            $post->user_updated_id = auth()->user()->id;
        }
    }
}
