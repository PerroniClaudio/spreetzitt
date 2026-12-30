<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class EmailDeliveryAttempt extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'provider_event_at' => 'datetime',
    ];
}
