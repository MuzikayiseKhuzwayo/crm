@php($brandFaviconUrl = \Illuminate\Support\Facades\Route::has('laravel-crm.portal.outreach-assets.brand-logo') ? route('laravel-crm.portal.outreach-assets.brand-logo') : '/p/assets/brand-logo.png')
<link rel="icon" type="image/png" href="{{ $brandFaviconUrl }}" />
<link rel="shortcut icon" type="image/png" href="{{ $brandFaviconUrl }}" />
<link rel="apple-touch-icon" sizes="180x180" href="{{ $brandFaviconUrl }}">
<meta name="theme-color" content="#0a0b0e">