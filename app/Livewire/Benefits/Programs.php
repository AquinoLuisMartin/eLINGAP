<?php

namespace App\Livewire\Benefits;

use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Services\Benefits\BenefitEligibility;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class Programs extends Component
{
    public function boot(): void
    {
        Gate::authorize('viewAny', BenefitSchedule::class);
    }

    public function render(BenefitEligibility $eligibility)
    {
        return view('livewire.benefits.programs', [
            'programs' => Program::query()->orderBy('government_level')->orderBy('name')->get(),
            'eligibility' => $eligibility,
        ]);
    }
}
