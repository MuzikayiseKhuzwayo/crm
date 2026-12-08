<x-crm::app-layout title="{{ ucfirst(__('laravel-crm::lang.email_accounts')) }}">
    <livewire:crm-email-account-index />
    <div class="crm-content pt-0">
        <livewire:crm-email-domain-health-panel />
    </div>
</x-crm::app-layout>
