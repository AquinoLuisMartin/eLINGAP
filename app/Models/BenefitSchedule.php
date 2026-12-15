<?php

namespace App\Models;

use App\Enums\BenefitStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

#[Fillable(['program_id', 'reference_number', 'period_key', 'eligibility_on', 'scheduled_at', 'ends_at', 'location', 'batch_name', 'remarks', 'barangay_ids', 'requirements', 'allow_representative', 'amount', 'available_funds', 'rule_snapshot', 'status', 'created_by', 'approved_by', 'approved_at', 'closed_at'])]
class BenefitSchedule extends Model
{
    protected function casts(): array
    {
        return ['eligibility_on' => 'date', 'scheduled_at' => 'datetime', 'ends_at' => 'datetime', 'approved_at' => 'datetime', 'published_at' => 'datetime', 'started_at' => 'datetime', 'closed_at' => 'datetime', 'barangay_ids' => 'array', 'rule_snapshot' => 'array', 'allow_representative' => 'boolean', 'amount' => 'decimal:2', 'available_funds' => 'decimal:2'];
    }

    public function isPublished(): bool
    {
        return $this->status === 'APPROVED';
    }

    public function isScheduled(): bool
    {
        return $this->isPublished() && $this->started_at === null;
    }

    public function isOngoing(): bool
    {
        return $this->isPublished() && $this->started_at !== null;
    }

    public function canProcess(): bool
    {
        return $this->isOngoing();
    }

    public function isWithinPayoutWindow(Carbon $time): bool
    {
        return $time->gte($this->started_at ?? $this->scheduled_at)
            && $time->lte($this->ends_at ?? $this->scheduled_at->copy()->endOfDay());
    }

    public function firstPayoutDay(): Carbon
    {
        $firstDay = min($this->started_at ?? $this->scheduled_at, $this->scheduled_at)->copy()->startOfDay();
        $original = $this->rule_snapshot['original_payout_on'] ?? null;

        return $original ? $firstDay->min(Carbon::parse($original)) : $firstDay;
    }

    public function canEdit(): bool
    {
        return ($this->status === 'DRAFT' || $this->isPublished()) && ! $this->isOngoing();
    }

    public function isFollowUp(): bool
    {
        return isset($this->rule_snapshot['follow_up_of']);
    }

    public function isFollowUpDraft(): bool
    {
        return $this->status === 'DRAFT' && $this->isFollowUp();
    }

    public function needsSchedulingDetails(): bool
    {
        return ($this->attributes['location'] ?? null) === '';
    }

    public function claimIsPending(BenefitStatus $status): bool
    {
        return in_array($status, [BenefitStatus::Pending, BenefitStatus::Unpaid, BenefitStatus::Unclaimed], true);
    }

    public function workflowLabel(): string
    {
        return match ($this->status) {
            'DRAFT' => 'Draft',
            'APPROVED' => $this->isOngoing() ? 'Ongoing' : 'Scheduled',
            'CLOSED' => 'Completed',
            'CANCELLED' => 'Cancelled',
            default => $this->status,
        };
    }

    protected function barangayIds(): Attribute
    {
        return Attribute::get(function (?string $value): ?array {
            $ids = $value === null ? null : Json::decode($value);
            if ($ids === null || is_array($ids)) {
                return $ids;
            }

            // Older imports stored the array inside a JSON string.
            $ids = is_string($ids) ? Json::decode($ids) : null;
            if (! is_array($ids) || ! array_is_list($ids)) {
                throw new UnexpectedValueException('Invalid barangay assignments on a benefit schedule.');
            }

            return $ids;
        });
    }

    public function payoutWindow(): string
    {
        if ($this->needsSchedulingDetails()) {
            return 'Date and time not set';
        }

        return $this->scheduled_at->format('M j, Y g:i A')
            .($this->ends_at ? ' - '.$this->ends_at->format('g:i A') : '')
            .' (Philippine time)';
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(BenefitEntitlement::class);
    }

    public function listedEntitlements(): Builder
    {
        $historical = in_array($this->status, ['CLOSED', 'CANCELLED'], true);

        return BenefitEntitlement::query()->select(['id', 'benefit_schedule_id', 'senior_citizen_id', 'period_key', 'amount', 'status'])
            ->where(fn ($query) => $query->where('benefit_schedule_id', $this->id)
                ->when($historical, fn ($query) => $query->orWhereIn('id', $this->recipients()->whereIn('outcome', ['CLAIMED', 'UNCLAIMED', 'REVERSED'])->select('benefit_entitlement_id'))))
            ->when(in_array($this->status, ['DRAFT', 'APPROVED'], true), fn ($query) => $query->where(fn ($query) => $query
                ->whereHas('seniorCitizen', fn ($senior) => $senior->withoutDeathDeclaration())
                ->orWhereHas('payments', fn ($payments) => $payments->where('benefit_schedule_id', $this->id)->whereNull('reversed_at'))))
            ->when($historical, fn ($query) => $query->addSelect([
                'historical_outcome' => $this->recipientSnapshot('outcome'),
                'historical_amount' => $this->recipientSnapshot('allocated_amount'),
            ])->whereNotIn('id', $this->recipients()->where('outcome', 'EXCLUDED')->select('benefit_entitlement_id')))
            ->when($this->isFollowUpDraft(), function ($query) {
                $snapshot = $this->recipientSnapshot('outcome')->toBase();
                $query->selectRaw("coalesce(({$snapshot->toSql()}), 'UNCLAIMED') as historical_outcome", $snapshot->getBindings());
            })
            ->with(['seniorCitizen:id,barangay_id,osca_id_number,first_name,middle_name,last_name,name_suffix,status', 'seniorCitizen.barangay:id,name'])
            ->orderBy('id');
    }

    public function distributionSummary(): array
    {
        $amount = in_array($this->status, ['CLOSED', 'CANCELLED'], true) ? 'coalesce(historical_amount, amount)' : 'amount';
        $roster = DB::query()->fromSub($this->listedEntitlements()->reorder()->toBase(), 'roster')
            ->selectRaw("count(*) as beneficiaries, coalesce(sum($amount), 0) as allocated")->first();
        $payments = $this->payments()->whereNull('reversed_at')
            ->selectRaw("count(*) as claimed, count(*) filter (where claimant_type = 'SELF') as personal, coalesce(sum(amount), 0) as distributed")->first();
        $total = (int) $roster->beneficiaries;
        $claimed = (int) $payments->claimed;
        $allocated = (float) $roster->allocated;
        $distributed = (float) $payments->distributed;

        return [
            'total' => $total, 'claimed' => $claimed, 'unclaimed' => max(0, $total - $claimed),
            'personal' => (int) $payments->personal, 'representative' => $claimed - (int) $payments->personal,
            'allocated' => $allocated, 'distributed' => $distributed, 'undistributed' => round($allocated - $distributed, 2),
            'progress' => $total ? round(100 * $claimed / $total, 1) : 0,
        ];
    }

    private function recipientSnapshot(string $column): Builder
    {
        return BenefitScheduleRecipient::query()->select($column)->where('benefit_schedule_id', $this->id)
            ->whereColumn('benefit_entitlement_id', 'benefit_entitlements.id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(BenefitScheduleRecipient::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(BenefitPayment::class);
    }
}
