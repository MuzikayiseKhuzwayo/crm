<?php

namespace VentureDrake\LaravelCrm\Http\Controllers;

use VentureDrake\LaravelCrm\Models\EmailAccount;

class ChannelController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', EmailAccount::class);

        return view('laravel-crm::channels.index');
    }

    public function discovery()
    {
        $this->authorize('viewAny', EmailAccount::class);

        return view('laravel-crm::channels.discovery');
    }
}
