<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

#[Fillable(['name', 'agency', 'budget', 'starts_on', 'ends_on', 'status', 'description', 'created_by', 'benefit_code', 'government_level', 'benefit_rules', 'default_amount', 'provisional'])]
class Program extends Model
{
    public const NATIONAL_PENSION = 'national-social-pension';

    public const LOCAL_PENSION = 'local-social-pension';

    public const EXPANDED_CENTENARIANS = 'national-milestones';

    public const EXPANDED_CENTENARIAN_AGES = [80, 85, 90, 95, 100];

    public const DECEMBER_PROGRAMS = ['december-assistance', 'december-assistance-90', 'december-assistance-100'];

    public const RETIRED_DECEMBER_PROGRAMS = [
        'lgu-age-90' => 'LGU Age 90 Cash Gift',
        'lgu-age-100' => 'LGU Age 100 Cash Gift',
    ];

    public const OCTOBER = 'october-assistance';

    public const TSS = 'tss';

    public const PROVINCIAL_CENTENARIAN = 'provincial-centenarian';

    public const MANUAL_PROGRAMS = [self::NATIONAL_PENSION, self::OCTOBER, self::TSS];

    public static function isRetiredDecemberName(string $name): bool
    {
        return in_array(strtolower(trim($name)), array_map('strtolower', self::RETIRED_DECEMBER_PROGRAMS), true);
    }

    protected static function booted(): void
    {
        static::saving(function (self $program): void {
            $attributes = $program->getAttributes();
            if (self::isRetiredDecemberName($attributes['name'] ?? '') || isset(self::RETIRED_DECEMBER_PROGRAMS[$attributes['benefit_code'] ?? ''])) {
                throw ValidationException::withMessages(['name' => 'Use the corresponding December Assistance Program.']);
            }
        });
    }

    public function assignmentName(): string
    {
        return $this->benefit_code === self::EXPANDED_CENTENARIANS ? 'Expanded Centenarian Program' : $this->name;
    }

    public function benefitEntitlements(): HasMany
    {
        return $this->hasMany(BenefitEntitlement::class);
    }

    protected function casts(): array
    {
        return ['budget' => 'decimal:2', 'starts_on' => 'date', 'ends_on' => 'date', 'benefit_rules' => 'array', 'default_amount' => 'decimal:2', 'provisional' => 'boolean'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function beneficiaries(): HasMany
    {
        return $this->hasMany(Beneficiary::class);
    }
}
