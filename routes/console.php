<?php

use App\Services\Auth\PasswordRecovery;
use App\Services\Benefits\AutomaticProgramAssignments;
use App\Services\Benefits\ExpandedCentenarianEligibility;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('app:prune-operational-logs')->dailyAt('02:30')->withoutOverlapping();
Schedule::call(fn () => app(PasswordRecovery::class)->expireDue())->name('expire-password-recovery')->everyMinute()->withoutOverlapping();
Schedule::command('benefits:sync-assignments')->daily()->withoutOverlapping();

Artisan::command('benefits:sync-assignments', function (AutomaticProgramAssignments $assignments) {
    $this->info($assignments->sync().' automatic program assignments saved.');
})->purpose('Synchronize automatic assignments from the verified senior registry');

Artisan::command('benefits:sync-centenarians', function (ExpandedCentenarianEligibility $eligibility) {
    $totals = $eligibility->sync();
    $this->info($totals['entitlements'].' new centenarian entitlements and '.$totals['assignments'].' program assignments saved.');
})->purpose('Record eligible Expanded Centenarian Program assignments and milestones');

if (config('capacity.monitor_enabled')) {
    Schedule::command('capacity:report --host --json')->hourly()->withoutOverlapping(10)
        ->appendOutputTo(storage_path('logs/capacity.log'));
}

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
