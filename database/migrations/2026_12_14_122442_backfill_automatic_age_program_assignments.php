<?php

use App\Models\Program;
use App\Services\Benefits\AutomaticProgramAssignments;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $assignments = app(AutomaticProgramAssignments::class);
        $programIds = Program::query()->whereIn('benefit_code', [
            'december-assistance', 'december-assistance-100', Program::EXPANDED_CENTENARIANS,
        ])->pluck('id');

        foreach ($programIds as $programId) {
            $assignments->sync(programId: $programId, missingOnly: true);
        }
    }

    public function down(): void
    {
        // Keep assignments because they may already be used in payout records.
    }
};
