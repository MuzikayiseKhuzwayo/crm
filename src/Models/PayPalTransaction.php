<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class PayPalTransaction extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'transacted_at' => 'datetime',
        'raw_payload' => 'array',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'paypal_transactions';
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function person()
    {
        return $this->belongsTo(Person::class);
    }

    public function scopeSettledIncoming(Builder $query): Builder
    {
        return $query
            ->where('direction', 'incoming')
            ->where('status', 'S')
            ->where('gross_amount', '>', 0);
    }

    public function scopeUnlinked(Builder $query): Builder
    {
        return $query->whereNull('invoice_id');
    }
}
