<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmailDelivery extends Model
{
    public const WAITING = ['pending', 'retrying'];

    public const FAILED = ['failed', 'bounced', 'blocked'];

    public const STATUS = ['pending', 'sending', 'retrying', 'accepted', 'delivered', 'failed', 'bounced', 'blocked', 'uncertain', 'cancelled', 'simulated'];

    protected $guarded = [];

    protected $hidden = ['payload', 'deduplication_key', 'activation_token_id'];

    protected $casts = [
        'payload' => 'encrypted',
        'company_visible' => 'boolean',
        'available_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function attempts(): HasMany
    {
        return $this->hasMany(EmailDeliveryAttempt::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->is_admin) {
            return $query;
        }

        $companyId = $user->is_company_admin ? $user->selectedCompany()?->id : null;

        return $companyId
            ? $query->where('company_id', $companyId)->where('company_visible', true)
            : $query->whereRaw('1 = 0');
    }

    public function scopeReady(Builder $query): Builder
    {
        return $query->whereIn('status', self::WAITING)->where('available_at', '<=', now());
    }
}
