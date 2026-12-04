<?php

namespace VentureDrake\LaravelCrm\Livewire\OutreachActivities;

use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;

class OutreachActivityRelated extends Component
{
    public $model = null;

    public string $platformFilter = '';

    public string $actorFilter = '';

    #[Computed, On('activity-logged')]
    public function outreachActivities()
    {
        if (! $this->model) {
            return collect();
        }

        $query = OutreachActivity::query()
            ->with(['campaign', 'person', 'lead'])
            ->where(function ($q): void {
                if ($this->model instanceof Lead) {
                    $q->where('lead_id', $this->model->id);
                    if ($this->model->person_id) {
                        $q->orWhere('person_id', $this->model->person_id);
                    }
                } elseif ($this->model instanceof Person) {
                    $q->where('person_id', $this->model->id);
                } else {
                    $q->whereRaw('1 = 0');
                }
            });

        if ($this->platformFilter !== '') {
            $query->where('platform', $this->platformFilter);
        }

        if ($this->actorFilter !== '') {
            $query->where('actor', $this->actorFilter);
        }

        return $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();
    }

    public function render()
    {
        return view('laravel-crm::livewire.outreach-activities.outreach-activity-related');
    }
}
