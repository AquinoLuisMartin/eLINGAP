<?php

namespace Database\Seeders;

use App\Models\Program;
use Illuminate\Database\Seeder;

class DecemberAssistanceSeeder extends Seeder
{
    public static function programs(): array
    {
        return [
            ['december-assistance', 'December Assistance Program (60–89)', 'LGU', 500, ['cadence' => 'ANNUAL', 'payout_month' => 12, 'age_min' => 60, 'age_max' => 89], false],
            ['december-assistance-90', 'December Assistance Program (90)', 'LGU', 5000, ['cadence' => 'ANNUAL', 'payout_month' => 12, 'age_min' => 90, 'age_max' => 90], false],
            ['december-assistance-100', 'December Assistance Program (100)', 'LGU', 10000, ['cadence' => 'ANNUAL', 'payout_month' => 12, 'age_min' => 100, 'age_max' => 100], false],
        ];
    }

    public function run(): void
    {
        foreach (self::programs() as [$code, $name, $level, $amount, $rules, $provisional]) {
            $program = Program::firstOrNew(['benefit_code' => $code], ['agency' => 'OSCA Sta. Maria', 'government_level' => $level, 'status' => 'UPCOMING']);
            $program->fill(['name' => $name, 'default_amount' => $amount, 'benefit_rules' => $rules, 'provisional' => $provisional])->save();
        }
    }
}
