<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @include('laravel-crm::layouts.partials.meta')

        <title>{{ config('app.name') }}{{ ! empty($title ?? null) ? ' - ' . $title : '' }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        {{ \Illuminate\Support\Facades\Vite::useBuildDirectory('vendor/laravel-crm')->withEntryPoints(['resources/css/app.css', 'resources/js/app.js']) }}

        {{-- Flatpickr  --}}
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
        <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
        
        <!-- Styles -->
        @livewireStyles

        <style>
            .alchemy-walkthrough-spotlight {
                position: relative;
                z-index: 40;
                border-radius: 0.75rem;
                outline: 2px solid var(--color-primary, #ff6b1a);
                outline-offset: 2px;
                background: color-mix(in srgb, var(--color-primary, #ff6b1a) 14%, transparent);
                box-shadow: 0 0 0 6px color-mix(in srgb, var(--color-primary, #ff6b1a) 22%, transparent);
                transition: all 200ms ease;
            }
        </style>

        @include('laravel-crm::layouts.partials.favicon')
    </head>
    <body class="font-sans antialiased bg-base-200">
    
    <x-mary-nav sticky full-width>
        <x-slot:brand>
            <label for="main-drawer" class="lg:hidden mr-3">
                <x-mary-icon name="o-bars-3" class="cursor-pointer" />
            </label>
            <a class="navbar-brand inline-flex items-center gap-2.5 text-xl font-bold tracking-tight text-base-content" href="{{ url(route('laravel-crm.dashboard')) }}">
                <img src="{{ asset('vendor/laravel-crm/img/alchemy-logo.png') }}" alt="Alchemy" width="32" height="32" class="h-8 w-8 rounded-lg object-contain shrink-0" />
                <span class="leading-none">
                    <span class="block">Alchemy</span>
                    <span class="block text-[10px] font-medium uppercase tracking-widest text-base-content/60">Techfusion Automata</span>
                </span>
            </a>
        </x-slot:brand>
        
        <x-slot:actions>
            {{--<x-mary-input icon="o-magnifying-glass" placeholder="Search..." />--}}
            {{--<x-mary-button label="Messages" icon="o-envelope" link="###" class="btn-ghost btn-sm" responsive />
            <x-mary-button label="Notifications" icon="o-bell" link="###" class="btn-ghost btn-sm" responsive />--}}
            <x-mary-theme-toggle class="btn btn-ghost" />
            @if (config('laravel-crm.teams'))
            @php
                $crmUser = Auth::user();
                $crmCurrentTeam = null;
                if ($crmUser) {
                    try { $crmCurrentTeam = $crmUser->currentTeam; } catch (\Throwable $e) {}
                }
                if ($crmUser && ! $crmCurrentTeam && method_exists($crmUser, 'crmTeams')) {
                    $crmCurrentTeam = $crmUser->crmTeams()->first();
                }

                $crmAllTeams = collect();
                if ($crmUser) {
                    if (method_exists($crmUser, 'allTeams')) {
                        $crmAllTeams = collect($crmUser->allTeams());
                    } elseif (method_exists($crmUser, 'crmTeams')) {
                        $crmAllTeams = $crmUser->crmTeams()->get();
                    }
                }

                $crmIsCurrentTeam = function ($team) use ($crmUser, $crmCurrentTeam) {
                    if ($crmUser && method_exists($crmUser, 'isCurrentTeam')) {
                        return $crmUser->isCurrentTeam($team);
                    }
                    return $crmCurrentTeam && $crmCurrentTeam->id === $team->id;
                };

                $newTeamRoute = null;
                foreach (['laravel-crm.host-teams.create', 'teams.create', 'laravel-crm.teams.create'] as $candidate) {
                    if (Route::has($candidate)) {
                        $newTeamRoute = $candidate;
                        break;
                    }
                }
            @endphp
            @if ($crmCurrentTeam || $crmAllTeams->isNotEmpty() || $newTeamRoute)
                <x-mary-dropdown label="{{ $crmCurrentTeam?->name ?? __('Enterprises') }}" class="btn-neutral btn-sm" right>
                    <x-mary-menu-item title="{{ __('Enterprises') }}" class="menu-title" />
                    @if (Route::has('current-team.update'))
                        @foreach ($crmAllTeams as $team)
                            <li>
                                <form method="POST" action="{{ route('current-team.update') }}" class="!p-0">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="team_id" value="{{ $team->id }}">
                                    <button type="submit" class="my-0.5 py-1.5 px-4 w-full text-left hover:text-inherit whitespace-nowrap flex items-center gap-2">
                                        @if ($crmIsCurrentTeam($team))
                                            <x-mary-icon name="o-check" class="w-5 h-5" />
                                        @else
                                            <span class="w-5"></span>
                                        @endif
                                        <span class="whitespace-nowrap truncate">{{ $team->name }}</span>
                                    </button>
                                </form>
                            </li>
                        @endforeach
                    @endif
                    @if ($newTeamRoute)
                        <x-mary-menu-separator />
                        <li>
                            <a href="{{ route($newTeamRoute) }}" class="my-0.5 py-1.5 px-4 hover:text-inherit whitespace-nowrap">
                                <span class="block py-0.5"><x-mary-icon name="o-plus" class="mb-0.5" /></span>
                                <span class="whitespace-nowrap truncate">{{ __('New enterprise') }}</span>
                            </a>
                        </li>
                    @endif
                </x-mary-dropdown>
            @endif
            @endif
            @if (class_exists('\Laravel\Jetstream\Jetstream') && Laravel\Jetstream\Jetstream::managesProfilePhotos())
                <x-mary-avatar :image="auth()->user()->profile_photo_url" alt="{{ Auth::user()->name }}" />
            @else    
            <x-mary-dropdown label="{{ auth()->user()->name }}" class="btn-neutral btn-sm" right>
                @if(Route::has('profile.show'))
                    <x-mary-menu-item href="{{ route('profile.show') }}" title="{{ __('Profile') }} ({{ __('Host') }})" />
                @else
                    <x-mary-menu-item href="{{ route('laravel-crm.profile') }}" title="{{ ucfirst(__('laravel-crm::lang.profile')) }}" />
                @endif
              {{--  @if (class_exists('\Laravel\Jetstream\Jetstream') && Laravel\Jetstream\Jetstream::hasApiFeatures())
                    <x-mary-menu-item href="{{ route('api-tokens.index') }}" title="{{ __('API Tokens') }}" />
                @endif--}}
                    <x-mary-menu-separator />
                    <form method="POST" action="{{ route('laravel-crm.logout') }}" x-data>
                        @csrf
                        <x-mary-menu-item href="{{ route('laravel-crm.logout') }}" @click.prevent="$root.submit();"  title="{{ __('Log Out') }}" />
                    </form>
            </x-mary-dropdown>
            @endif    
        </x-slot:actions>
    </x-mary-nav>
    
    <x-mary-main with-nav full-width>
        
        <x-slot:sidebar drawer="main-drawer" collapsible class="bg-base-200">

            {{-- Activates the menu item when a route matches the `link` property --}}
            <x-mary-menu activate-by-route class="w-full bg-base-100 rounded-none pt-3">
                {{-- Group 1: Command --}}
                <li class="menu-title text-[11px] uppercase tracking-wider text-base-content/50 px-3 pt-1">Command</li>
                <div data-walkthrough-id="dashboard">
                    <x-mary-menu-item title="Dashboard" icon="bxs.dashboard" link="{{ url(route('laravel-crm.dashboard')) }}" />
                </div>
                <div data-walkthrough-id="alchemy-ai">
                    <x-mary-menu-item title="Alchemy AI" icon="o-sparkles" link="{{ url(route('laravel-crm.chat.index')) }}" />
                </div>
                <div data-walkthrough-id="opportunities">
                    <x-mary-menu-item title="Opportunities" icon="o-bolt" link="{{ url(route('laravel-crm.opportunities.index')) }}" />
                </div>
                <x-mary-menu-item title="Onboarding" icon="o-rocket-launch" link="{{ url(route('laravel-crm.onboarding.index')) }}" />
                <x-mary-menu-item title="Calendar" icon="o-calendar" link="{{ url(route('laravel-crm.calendar.index')) }}" />
                <x-mary-menu-item title="Meetings & Performance" icon="o-presentation-chart-line" link="{{ url(route('laravel-crm.meetings.performance')) }}" />
                @can('view crm tasks')
                    <x-mary-menu-item title="Tasks" icon="fas.tasks" link="{{ url(route('laravel-crm.tasks.index')) }}" />
                @endcan

                <hr class="my-2 border-t-[length:var(--border)] border-base-content/10">

                {{-- Group 2: Outreach & Reputation --}}
                <li class="menu-title text-[11px] uppercase tracking-wider text-base-content/50 px-3 pt-1">Outreach &amp; Reputation</li>
                @hasemailmarketingenabled
                    @can('view crm email-campaigns')
                        <div data-walkthrough-id="channel-health">
                            <x-mary-menu-item title="Channel Health" icon="o-signal" link="{{ url(route('laravel-crm.channels.index')) }}" />
                        </div>
                    @endcan
                @endhasemailmarketingenabled
                @can('viewAny', \VentureDrake\LaravelCrm\Models\LinkedinCampaign::class)
                    <div data-walkthrough-id="social-outreach">
                        <x-mary-menu-item title="Social Outreach" icon="o-megaphone" link="{{ url(route('laravel-crm.linkedin-campaigns.index')) }}" />
                    </div>
                @endcan
                @hasemailmarketingenabled
                    @can('view crm email-campaigns')
                        <x-mary-menu-item title="Email Campaigns" icon="fas.envelope" link="{{ url(route('laravel-crm.email-campaigns.index')) }}" />
                    @endcan
                @endhasemailmarketingenabled
                @hassmsmarketingenabled
                    @can('view crm sms-campaigns')
                        <x-mary-menu-item title="SMS & WhatsApp" icon="fas.sms" link="{{ url(route('laravel-crm.sms-campaigns.index')) }}" />
                    @endcan
                @endhassmsmarketingenabled
                @can('viewAny', \VentureDrake\LaravelCrm\Models\OutreachPost::class)
                    <x-mary-menu-item title="Content Calendar" icon="o-calendar-days" link="{{ url(route('laravel-crm.outreach-posts.index')) }}" />
                    <x-mary-menu-item title="Voice & Content DNA" icon="o-microphone" link="{{ url(route('laravel-crm.outreach-posts.brand-voices')) }}" />
                @endcan
                @can('viewAny', \VentureDrake\LaravelCrm\Models\LinkedinCampaign::class)
                    <x-mary-menu-item title="Analytics" icon="o-chart-bar" link="{{ url(route('laravel-crm.outreach-analytics.index')) }}" />
                @endcan
                <div data-walkthrough-id="extension">
                    <x-mary-menu-item title="Browser Extension" icon="o-puzzle-piece" link="{{ url(route('laravel-crm.extension.index')) }}" />
                </div>

                <hr class="my-2 border-t-[length:var(--border)] border-base-content/10">

                {{-- Group 3: Pipeline --}}
                <li class="menu-title text-[11px] uppercase tracking-wider text-base-content/50 px-3 pt-1">Pipeline</li>
                @hasleadsenabled
                    @can('view crm leads')
                        <div data-walkthrough-id="leads">
                            <x-mary-menu-item title="Leads" icon="fas.crosshairs" link="{{ url(route('laravel-crm.leads.index')) }}" />
                        </div>
                    @endcan
                @endhasleadsenabled
                @hasdealsenabled
                    @can('view crm deals')
                        <x-mary-menu-item title="Deals" icon="fas.dollar-sign" link="{{ url(route('laravel-crm.deals.index')) }}" />
                    @endcan
                @endhasdealsenabled
                @hasquotesenabled
                    @can('view crm quotes')
                        <x-mary-menu-item title="Quotes" icon="fas.file-lines" link="{{ url(route('laravel-crm.quotes.index')) }}" />
                    @endcan
                @endhasquotesenabled
                @can('view crm people')
                    <x-mary-menu-item title="Contacts" icon="fas.user-circle" link="{{ url(route('laravel-crm.people.index')) }}" />
                @endcan
                @can('view crm organizations')
                    <x-mary-menu-item title="Companies" icon="fas.building" link="{{ url(route('laravel-crm.organizations.index')) }}" />
                @endcan
                @canany(['view crm activities', 'view crm tasks', 'view crm notes'])
                    <x-mary-menu-item title="Activity" icon="fas.timeline" link="{{ url(route('laravel-crm.activities.index')) }}" />
                @endcanany

                <hr class="my-2 border-t-[length:var(--border)] border-base-content/10">

                {{-- Group 4: Billing & Ops (Collapsed Submenus) --}}
                <li class="menu-title text-[11px] uppercase tracking-wider text-base-content/50 px-3 pt-1">Billing &amp; Ops</li>
                @canany(['view crm orders', 'view crm invoices', 'view crm deliveries', 'view crm purchase orders'])
                    <x-mary-menu-sub title="Billing & Fulfillment" icon="fas.file-invoice-dollar" link="###">
                        @hasordersenabled
                            @can('view crm orders')
                                <x-mary-menu-item title="Orders" link="{{ url(route('laravel-crm.orders.index')) }}" />
                            @endcan
                        @endhasordersenabled
                        @hasinvoicesenabled
                            @can('view crm invoices')
                                <x-mary-menu-item title="Invoices" link="{{ url(route('laravel-crm.invoices.index')) }}" />
                            @endcan
                        @endhasinvoicesenabled
                        @hasdeliveriesenabled
                            @can('view crm deliveries')
                                <x-mary-menu-item title="Deliveries" link="{{ url(route('laravel-crm.deliveries.index')) }}" />
                            @endcan
                        @endhasdeliveriesenabled
                        @haspurchaseordersenabled
                            @can('view crm purchase orders')
                                <x-mary-menu-item title="Purchase Orders" link="{{ url(route('laravel-crm.purchase-orders.index')) }}" />
                            @endcan
                        @endhaspurchaseordersenabled
                    </x-mary-menu-sub>
                @endcanany

                @canany(['view crm users', 'view crm teams', 'view crm products', 'view crm features', 'view crm monitors'])
                    <x-mary-menu-sub title="Workspace" icon="fas.users" link="###">
                        @can('view crm users')
                            <x-mary-menu-item title="Users" link="{{ url(route('laravel-crm.users.index')) }}" />
                        @endcan
                        @hasteamsenabled
                            @can('view crm teams')
                                <x-mary-menu-item title="Teams" link="{{ url(route('laravel-crm.teams.index')) }}" />
                            @endcan
                        @endhasteamsenabled
                        @can('view crm products')
                            <x-mary-menu-item title="Products" link="{{ url(route('laravel-crm.products.index')) }}" />
                        @endcan
                        @hasmonitoringenabled
                            @can('view crm monitors')
                                <x-mary-menu-item title="Monitors" link="{{ url(route('laravel-crm.monitors.index')) }}" />
                            @endcan
                        @endhasmonitoringenabled
                        @hasfeaturesenabled
                            @can('view crm features')
                                <x-mary-menu-item title="Feature Requests" link="{{ url(route('laravel-crm.features.index')) }}" />
                            @endcan
                        @endhasfeaturesenabled
                    </x-mary-menu-sub>
                @endcanany

                @canany(['view crm settings', 'view crm roles', 'view crm pipelines', 'view crm product categories', 'view crm tax rates', 'view crm labels', 'view crm lead sources', 'view crm fields', 'view crm integrations', 'manage crm chat widgets'])
                    <x-mary-menu-sub title="{{ ucfirst(__('laravel-crm::lang.settings')) }}" icon="fas.cog" link="###">
                        @can('view crm settings')
                            <x-mary-menu-item exact link="{{ url(route('laravel-crm.settings.edit')) }}" title="{{ ucwords(__('laravel-crm::lang.general_settings')) }}" />
                            <x-mary-menu-item link="{{ url(route('laravel-crm.settings.templates.edit')) }}" title="{{ ucwords(__('laravel-crm::lang.templates')) }}" />
                        @endcan
                        @can('view crm roles')
                            <x-mary-menu-item link="{{ url(route('laravel-crm.roles.index')) }}" title="{{ new \Illuminate\Support\HtmlString(ucwords(__('laravel-crm::lang.roles_and_permissions'))) }}" />
                        @endcan
                        @can('view crm pipelines')
                            <x-mary-menu-item link="{{ url(route('laravel-crm.pipelines.index')) }}" title="{{ ucwords(__('laravel-crm::lang.pipelines')) }}" />
                            <x-mary-menu-item link="{{ url(route('laravel-crm.pipeline-stages.index')) }}" title="{{ ucwords(__('laravel-crm::lang.pipeline_stages')) }}" />
                        @endcan
                        @can('view crm product categories')
                            <x-mary-menu-item link="{{ url(route('laravel-crm.product-categories.index')) }}" title="{{ ucwords(__('laravel-crm::lang.product_categories')) }}" />
                        @endcan
                        @can('view crm tax rates')
                            <x-mary-menu-item link="{{ url(route('laravel-crm.tax-rates.index')) }}" title="{{ ucwords(__('laravel-crm::lang.tax_rates')) }}" />
                        @endcan
                        @can('view crm labels')
                            <x-mary-menu-item link="{{ url(route('laravel-crm.labels.index')) }}" title="{{ ucwords(__('laravel-crm::lang.labels')) }}" />
                        @endcan
                        @can('view crm lead sources')
                            <x-mary-menu-item link="{{ url(route('laravel-crm.lead-sources.index')) }}" title="{{ ucwords(__('laravel-crm::lang.lead_sources')) }}" />
                        @endcan
                        @can('view crm fields')
                            <x-mary-menu-item link="{{ url(route('laravel-crm.fields.index')) }}" title="{{ ucwords(__('laravel-crm::lang.custom_fields')) }}" />
                            <x-mary-menu-item link="{{ url(route('laravel-crm.field-groups.index')) }}" title="{{ ucwords(__('laravel-crm::lang.custom_field_groups')) }}" />
                        @endcan
                        @can('view crm integrations')
                            <x-mary-menu-item link="{{ url(route('laravel-crm.integrations.xero')) }}" title="{{ ucwords(__('laravel-crm::lang.integrations')) }}" />
                            @hassmsmarketingenabled
                                <x-mary-menu-item link="{{ url(route('laravel-crm.integrations.sms')) }}" title="{{ ucwords(__('laravel-crm::lang.sms_provider')) }}" />
                            @endhassmsmarketingenabled
                        @endcan
                        @if(config('laravel-crm.public_chat_enabled'))
                            @haschatenabled
                                @can('manage crm chat widgets')
                                    <x-mary-menu-item link="{{ url(route('laravel-crm.chat-widgets.index')) }}" title="{{ ucwords(__('laravel-crm::lang.chat_widgets')) }}" />
                                @endcan
                            @endhaschatenabled
                        @endif
                    </x-mary-menu-sub>
                @endcanany

            </x-mary-menu>
        </x-slot:sidebar>
        <x-slot:content>
            @if(config('laravel-crm.update_notifications'))
                <livewire:crm-system-check />
            @endif
            <!-- Page Heading -->
            @if (isset($header))
                {{ $header }}
            @endif
            {{ $slot ?? null }}
        </x-slot:content>
    </x-mary-main>
    
    <x-mary-toast />

    {{-- Rendered once, outside every Livewire root, so an open preview
         survives wire:navigate visits and index-table re-renders. Opened from
         anywhere via the bubbling `crm-pdf-preview` window event. --}}
    <x-crm-pdf-preview />

    {{-- Likewise mounted once, outside every Livewire root, so the buttons on
         an index row all drive the same modal rather than one each. --}}
    <livewire:crm-get-link />

    @stack('modals')
    @livewireScripts
    @stack('livewire-js')
    </body>
</html>
