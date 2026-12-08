<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['benefit_entitlement_id', 'benefit_schedule_id', 'reference_number', 'amount', 'claimant_type', 'claimant_name', 'claimant_relationship', 'claimant_contact', 'identity_verified', 'authorization_verified', 'external_reference', 'groceries_received', 'recorded_by', 'paid_at', 'actual_claimed_at', 'documentary_verified_at', 'presented_id_type', 'remarks', 'reversed_by', 'reversed_at', 'reversal_reason'])]
class BenefitPayment extends Model
{
    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_at' => 'datetime', 'actual_claimed_at' => 'datetime', 'documentary_verified_at' => 'datetime', 'reversed_at' => 'datetime', 'groceries_received' => 'boolean', 'identity_verified' => 'boolean', 'authorization_verified' => 'boolean'];
    }

    public function entitlement(): BelongsTo
    {
        return $this->belongsTo(BenefitEntitlement::class, 'benefit_entitlement_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
