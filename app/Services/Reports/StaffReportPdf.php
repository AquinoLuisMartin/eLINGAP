<?php

namespace App\Services\Reports;

use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;
use RuntimeException;

class StaffReportPdf
{
    public const MAX_RECORDS = 2000;

    public function render(array $data): string
    {
        $pdf = $this->document();
        $pdf->setPaper('a4', count($data['headings']) > 6 ? 'landscape' : 'portrait');
        $pdf->loadHtml(view('reports.pdf', $data)->render());
        $pdf->render();

        return $this->output($pdf);
    }

    public function renderScheduleMasterlist(array $data): string
    {
        $pdf = $this->document();
        $canvas = $pdf->getCanvas();
        $metrics = $pdf->getFontMetrics();
        $font = $metrics->getFont('Inter');
        $bold = $metrics->getFont('Inter', 'bold');
        $columns = [66, 154, 103, 72, 75, 65];
        $margin = 30;
        $tableWidth = array_sum($columns);
        $schedule = $data['filterLabels']['Schedule'].' / '.$data['filterLabels']['Program'];
        $drawHeading = function (bool $firstPage) use ($canvas, $metrics, $font, $bold, $columns, $margin, $tableWidth, $schedule, $data): int {
            $canvas->line($margin, 64, $margin + $tableWidth, 64, [0.2, 0.25, 0.32], 0.6);
            $canvas->text($margin, 73, $data['title'], $bold, 15);
            $y = 96;
            $details = $firstPage ? [$schedule, $data['summary']['Payout window'].' / '.$data['summary']['Venue'],
                'Schedule status: '.$data['summary']['Schedule status'].' | Recipients: '.number_format($data['total']),
                'Generated: '.$data['generatedAt']->format('M j, Y g:i A e').' by '.$data['generatedBy']] : [$schedule];
            foreach ($details as $detail) {
                foreach ($this->wrapText($detail, $tableWidth, $metrics, $font) as $line) {
                    $canvas->text($margin, $y, $line, $font, 9);
                    $y += 12;
                }
            }
            $y += 5;
            $canvas->filled_rectangle($margin, $y, $tableWidth, 21, [0.91, 0.93, 0.96]);
            $x = $margin;
            foreach ($data['headings'] as $index => $heading) {
                $canvas->text($x + 5, $y + 5, $heading, $bold, 9);
                $x += $columns[$index];
            }

            return $y + 21;
        };

        $y = $drawHeading(true);
        $rowNumber = 0;
        foreach ($data['rows'] as $row) {
            $cells = [];
            foreach ($row as $index => $value) {
                $cells[] = $this->wrapText((string) $value, $columns[$index] - 10, $metrics, $font);
            }
            $height = 10 + 12 * max(array_map(count(...), $cells));
            if ($y + $height > $canvas->get_height() - 42) {
                $canvas->new_page();
                $y = $drawHeading(false);
            }
            if (++$rowNumber % 2 === 0) {
                $canvas->filled_rectangle($margin, $y, $tableWidth, $height, [0.97, 0.98, 0.99]);
            }
            $x = $margin;
            foreach ($cells as $index => $lines) {
                foreach ($lines as $line => $text) {
                    $canvas->text($x + 5, $y + 5 + $line * 12, $text, $font, 9);
                }
                $x += $columns[$index];
            }
            $y += $height;
            $canvas->line($margin, $y, $margin + $tableWidth, $y, [0.84, 0.87, 0.91], 0.4);
        }
        if ($rowNumber === 0) {
            $canvas->text($margin + 5, $y + 6, 'No recipients are assigned to this schedule.', $font, 9);
        }

        return $this->output($pdf);
    }

    private function wrapText(string $value, float $width, FontMetrics $metrics, string $font): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $combined = $line === '' ? $word : $line.' '.$word;
            if ($metrics->getTextWidth($combined, $font, 9) <= $width) {
                $line = $combined;

                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            while ($metrics->getTextWidth($word, $font, 9) > $width) {
                $length = mb_strlen($word);
                do {
                    $part = mb_substr($word, 0, --$length);
                } while ($metrics->getTextWidth($part, $font, 9) > $width);
                $lines[] = $part;
                $word = mb_substr($word, $length);
            }
            $line = $word;
        }

        return [...$lines, $line];
    }

    private function document(): Dompdf
    {
        $options = new Options;
        $options->setDefaultPaperSize('a4');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot([storage_path('app'), resource_path('fonts')]);
        $options->setTempDir(storage_path('framework/cache'));
        $options->setFontDir(storage_path('framework/cache'));
        $options->setFontCache(storage_path('framework/cache'));
        $pdf = new Dompdf($options);
        foreach (['normal' => 'regular', 'bold' => 'bold'] as $weight => $file) {
            if (! $pdf->getFontMetrics()->registerFont(['family' => 'Inter', 'style' => 'normal', 'weight' => $weight], resource_path('fonts/inter/inter-'.$file.'.ttf'))) {
                throw new RuntimeException('The report font could not be loaded.');
            }
        }

        return $pdf;
    }

    private function output(Dompdf $pdf): string
    {
        $canvas = $pdf->getCanvas();
        $canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics): void {
            $font = $fontMetrics->getFont('Inter');
            $canvas->save();
            $canvas->image(public_path('images/eLINGAP.png'), 22.5, 16, 44, 44);
            $canvas->text(72, 22, 'eLINGAP', $fontMetrics->getFont('Inter', 'bold'), 16, [0, 0, 0]);
            $canvas->text(72, 45, 'Office of the Senior Citizen Affairs', $font, 7, [0, 0, 0]);
            $canvas->text(30, $canvas->get_height() - 25, 'eLINGAP | Page '.$pageNumber.' of '.$pageCount, $font, 8, [0, 0, 0]);
            $canvas->restore();
        });

        return $pdf->output();
    }
}
