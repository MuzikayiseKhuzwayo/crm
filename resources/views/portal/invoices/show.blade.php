@extends('laravel-crm::layouts.portal', ['hideNav' => true])

@php
    $signedAction = url()->current().'?signature='.request()->input('signature').'&expires='.request()->input('expires');
    $isPaid = (bool) $invoice->fully_paid_at;
    $now = \Carbon\Carbon::now()->timezone($timezone);
    $isExpired = ! $isPaid && $invoice->due_date && $invoice->due_date < $now;

    if ($isPaid) {
        $statusLabel = ucfirst(__('laravel-crm::lang.paid'));
        $statusClass = 'badge-success';
    } elseif ($isExpired) {
        $statusLabel = ucfirst(__('laravel-crm::lang.overdue'));
        $statusClass = 'badge-error';
    } else {
        $statusLabel = ucfirst(__('laravel-crm::lang.unpaid'));
        $statusClass = 'badge-neutral';
    }
@endphp

@section('content')

    @if(session('payment_status') === 'paid')
        <div class="alert alert-success mb-4">
            <span>Payment confirmed. Thank you — this invoice has been marked as paid.</span>
        </div>
    @elseif(session('payment_status') === 'error')
        <div class="alert alert-error mb-4">
            <span>We could not complete your online payment right now. Please try again or contact us.</span>
        </div>
    @elseif(request()->boolean('payment_cancelled'))
        <div class="alert alert-warning mb-4">
            <span>Checkout was cancelled. You can pay whenever you are ready.</span>
        </div>
    @endif

    <x-mary-header
        :title="money($invoice->total, $invoice->currency).' '.$invoice->currency"
        :subtitle="ucfirst(__('laravel-crm::lang.invoice')).($invoice->reference ? ' · '.$invoice->reference : '')"
    >
        <x-slot:actions>
            <x-mary-badge :value="$statusLabel" class="{{ $statusClass }}" />

            @if(! $isPaid && ($invoice->amount_due ?? 0) > 0)
                @if(filled($invoice->payment_url))
                    <a
                        href="{{ $invoice->payment_url }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="btn btn-primary btn-sm"
                    >
                        Pay Now
                    </a>
                @elseif(! empty($paypalConfigured) && ! empty($payActionUrl))
                    <form action="{{ $payActionUrl }}" method="POST" class="inline">
                        @csrf
                        <x-mary-button type="submit" icon="o-credit-card" class="btn-primary btn-sm" label="Pay Now" />
                    </form>
                @endif
            @endif

            <form action="{{ $signedAction }}" method="POST" class="inline">
                @csrf
                <input type="hidden" name="action" value="download" />
                <x-mary-button type="submit" icon="o-arrow-down-tray" class="btn-neutral btn-sm" :label="ucfirst(__('laravel-crm::lang.download'))" />
            </form>
        </x-slot:actions>
    </x-mary-header>

    <div class="bg-white rounded-box shadow overflow-hidden p-6 md:p-10">
        @include('laravel-crm::portal.partials.document-frame')
    </div>

@endsection
