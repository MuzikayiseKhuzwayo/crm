<?php

namespace VentureDrake\LaravelCrm\Http\Controllers;

use VentureDrake\LaravelCrm\Models\EmailAccount;

class EmailAccountController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', EmailAccount::class);

        return view('laravel-crm::email-accounts.index');
    }
}
