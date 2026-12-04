<?php

namespace VentureDrake\LaravelCrm\Livewire\OutreachActivities;

use Livewire\Component;
use VentureDrake\LaravelCrm\Models\OutreachActivity;

class OutreachActivityItem extends Component
{
    public OutreachActivity $outreachactivity;

    public bool $related = false;

    public function mount(OutreachActivity $outreachactivity, bool $related = false): void
    {
        $this->outreachactivity = $outreachactivity->loadMissing(['campaign', 'person', 'lead']);
        $this->related = $related;
    }

    public function render()
    {
        return view('laravel-crm::livewire.outreach-activities.outreach-activity-item');
    }
}
