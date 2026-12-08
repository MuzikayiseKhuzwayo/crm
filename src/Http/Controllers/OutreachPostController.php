<?php

namespace VentureDrake\LaravelCrm\Http\Controllers;

use VentureDrake\LaravelCrm\Models\OutreachPost;

class OutreachPostController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', OutreachPost::class);

        return view('laravel-crm::outreach-posts.index');
    }

    public function create()
    {
        $this->authorize('create', OutreachPost::class);

        return view('laravel-crm::outreach-posts.create');
    }

    public function bulkDraft()
    {
        $this->authorize('create', OutreachPost::class);

        return view('laravel-crm::outreach-posts.bulk-draft');
    }

    public function brandVoices()
    {
        $this->authorize('create', OutreachPost::class);

        return view('laravel-crm::outreach-posts.brand-voices');
    }
}
