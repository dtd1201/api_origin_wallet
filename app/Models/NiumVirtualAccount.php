<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class NiumVirtualAccount extends Model
{
    use HasFactory;

    protected $hidden = ['discovery_scope', 'discovery_item', 'discovery_digest'];

    protected $fillable = [
        'user_provider_account_id',
        'provider_payment_id',
        'virtual_account_reference',
        'currency',
        'account_category',
        'account_type',
        'status',
        'assigned_at',
    ];

    protected function casts(): array
    {
        return ['assigned_at' => 'datetime', 'discovered_at' => 'datetime', 'last_discovered_at' => 'datetime',
            'discovery_scope' => 'encrypted:array', 'discovery_item' => 'encrypted:array'];
    }

    public function toArray(): array
    {
        $data = parent::toArray();
        if ($this->provenance === \App\Services\Nium\NiumVirtualAccountDiscoveryService::PROVENANCE) {
            // Authenticated receiving-bank facts remain visible in detail. These flags
            // describe financial eligibility only; GET does not establish a funding rail
            // or authorize financial operations, even when banking fields are complete.
            $data['funding_ready'] = false;
            $data['funding_rail'] = null;
            $data['funding_instructions'] = null;
            $data['funding_unavailable_reason'] = 'discovery_funding_semantics_unverified';
        }

        return $data;
    }

    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(UserProviderAccount::class, 'user_provider_account_id');
    }

    public function detail(): HasOne
    {
        return $this->hasOne(NiumVirtualAccountDetail::class);
    }

    public function assignmentOperations(): HasMany
    {
        return $this->hasMany(NiumVirtualAccountOperation::class);
    }
}
