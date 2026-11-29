<?php

use Database\Seeders\DecemberAssistanceSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new DecemberAssistanceSeeder)->run();
    }

    public function down(): void
    {
        // Keep program records and their payout history.
    }
};
