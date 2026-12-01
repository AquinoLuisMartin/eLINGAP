<?php

namespace Database\Seeders;

use App\Models\Program;
use App\Models\SmsTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProgramSmsTemplateSeeder extends Seeder
{
    public function run(bool $decemberOnly = false): void
    {
        DB::transaction(function () use ($decemberOnly): void {
            Program::query()->select(['id', 'name', 'benefit_code'])->whereIn('status', ['ACTIVE', 'UPCOMING'])
                ->when($decemberOnly, fn ($query) => $query->whereIn('benefit_code', Program::DECEMBER_PROGRAMS))
                ->orderBy('id')->each(function (Program $program): void {
                    $legacyName = match ($program->benefit_code) {
                        'december-assistance' => 'Annual December Senior Assistance',
                        'december-assistance-90' => 'LGU Age 90 Cash Gift',
                        'december-assistance-100' => 'LGU Age 100 Cash Gift',
                        default => null,
                    };
                    $purpose = match ($program->benefit_code) {
                        'december-assistance' => 'Pamamahagi ng tulong pinansyal ngayong Disyembre sa mga kwalipikadong senior na 60–89 taong gulang.',
                        'tss' => 'Pagsusuri ng inyong kahilingan para sa tulong pinansyal.',
                        'national-milestones' => 'Pagpapatunay ng edad at pagproseso ng cash gift para sa mga kwalipikadong senior.',
                        'december-assistance-90' => 'Pamamahagi ng tulong pinansyal ngayong Disyembre sa mga kwalipikadong 90 taong gulang.',
                        'december-assistance-100' => 'Pamamahagi ng tulong pinansyal ngayong Disyembre sa mga kwalipikadong 100 taong gulang.',
                        'provincial-centenarian' => 'Pagpapatunay para sa cash gift at grocery assistance ng mga kwalipikadong centenarian.',
                        'national-social-pension' => 'Pagpapatunay ng kwalipikasyon at talaan para sa payout ng pambansang social pension.',
                        'local-social-pension' => 'Pagpapatunay ng kwalipikasyon at talaan para sa payout ng lokal na social pension.',
                        'october-assistance' => 'Pagpapatunay ng kwalipikasyon para sa tulong sa mga nakaratay at indigent na senior.',
                        default => 'Pagpapatunay ng kwalipikasyon at pagproseso ng tulong para sa mga benepisyaryo.',
                    };
                    $documents = match ($program->benefit_code) {
                        'tss' => ' at mga dokumentong sumusuporta sa kahilingan',
                        'national-milestones', 'december-assistance-90', 'december-assistance-100', 'provincial-centenarian' => ' at patunay ng kapanganakan',
                        'october-assistance' => ' at mga dokumentong nagpapatunay ng kalagayan',
                        default => '',
                    };
                    $name = Str::limit($program->name, 120, '');
                    $body = "OSCA | {$program->name}\n{$purpose}\nPetsa: [Petsa]\nOras: [Oras]\nLugar: [Lugar/Venue]\nDalhin: OSCA ID o valid ID{$documents}. Kung pinapayagan ang kinatawan, kailangan ang authorization letter at valid ID ng kinatawan.\nDumating sa oras. Walang bayad; huwag magbigay ng pera o personal na impormasyon sa hindi awtorisadong tao.";
                    $template = SmsTemplate::query()->where('program_id', $program->id)->first()
                        ?? SmsTemplate::query()->whereNull('program_id')->whereNull('superseded_by_id')->where('name', $name)->first();
                    if ($template === null && SmsTemplate::onlyTrashed()->where('program_id', $program->id)->exists()) {
                        return;
                    }
                    $legacy = SmsTemplate::query()->whereNull('program_id')->whereNull('superseded_by_id')->where('name', $legacyName);
                    $template ??= $legacyName ? (clone $legacy)->first() : null;
                    $template ??= new SmsTemplate(['name' => $name, 'body' => $body, 'is_active' => true]);
                    if ($legacyName) {
                        if ($template->name === $legacyName) {
                            $template->name = $name;
                        }
                        $template->body = str_replace(
                            [$legacyName, 'Pamamahagi ng taunang tulong pinansyal sa mga nakumpirmang benepisyaryo ngayong Disyembre.'],
                            [$name, $purpose],
                            $template->body,
                        );
                    }
                    $template->fill(['program_id' => $program->id])->save();
                    if ($legacyName) {
                        $legacy->whereKeyNot($template->id)->update(['is_active' => false, 'superseded_by_id' => $template->id]);
                    }
                    SmsTemplate::query()->whereKeyNot($template->id)->whereIn('name', [Str::limit($program->name, 85).' - Iskedyul', Str::limit($program->name, 85).' - Mga kinakailangan'])
                        ->update(['is_active' => false, 'superseded_by_id' => $template->id]);
                });
        });

        $this->command?->info('One complete SMS template per program is ready. Superseded fragments and message history are retained.');
    }
}
