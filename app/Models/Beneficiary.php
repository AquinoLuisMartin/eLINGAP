<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['program_id', 'senior_citizen_id', 'application_id', 'enrolled_on', 'status', 'assigned_by', 'assigned_at'])]
class Beneficiary extends Model
{
    #[Scope]
    protected function eligibleForRegistry(Builder $query): void
    {
        $ages = Program::EXPANDED_CENTENARIAN_AGES;
        $placeholders = implode(', ', array_fill(0, count($ages), '?'));

        $query->where(fn (Builder $assignments) => $assignments
            ->whereDoesntHave('program', fn (Builder $program) => $program->where('benefit_code', Program::EXPANDED_CENTENARIANS))
            ->orWhereHas('seniorCitizen', fn (Builder $senior) => $senior
                ->whereRaw("extract(year from age(?::date, birth_date)) in ($placeholders)", [today()->toDateString(), ...$ages])));
    }

    protected function casts(): array
    {
        return ['enrolled_on' => 'date', 'assigned_at' => 'datetime'];
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function seniorCitizen(): BelongsTo
    {
        return $this->belongsTo(SeniorCitizen::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
