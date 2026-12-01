<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DecemberSmsTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $this->callWith(ProgramSmsTemplateSeeder::class, ['decemberOnly' => true]);
    }
}
