<?php

namespace App\Console\Commands;

use App\Models\CompanyCheckPlate;
use App\Models\JobRun;
use App\Support\CompanyCheck\CompanyMatcher;
use App\Support\CompanyName;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Kompaniya tekshiruvi, 3-bosqich: natija Excel'i.
 *
 *   1-varaq — kompaniyasi farq qilgan raqamlarning amaldagi litsenziyalari,
 *             auto_import_template formatida (A–M Mintrans ma'lumoti,
 *             E — OOO "NOMI", N — orginfo.uz INN, O — bo'sh);
 *   2-varaq "Topilmadi" — Mintrans'da topilmagan, amaldagi litsenziyasi
 *             yo'q va xato bergan raqamlar, sababi bilan.
 */
class CompanyCheckExportCommand extends Command
{
    protected $signature = 'company-check:export
                            {--run= : Ish (job_runs.id)}
                            {--output= : Natija fayli}';

    protected $description = 'Kompaniya tekshiruvi (3-bosqich): farq qilgan raqamlarni auto_import_template formatidagi Excel\'ga yozish';

    /** auto_import_template.xlsx ustunlari: sarlavha, litsenziya kaliti, kenglik */
    public const COLUMNS = [
        'A' => ['Rusumi', 'rusumi', 24],
        'B' => ['Yuk ko\'tarish qobiliyati', 'yuk', 29.4],
        'C' => ['Litsenziya varaqasi', 'litsenziya', 23.4],
        'D' => ['Davlat raqami', 'raqam', 16.4],
        'E' => ['Korxona nomi', 'korxona', 73.55],
        'F' => ['Telefon raqami', 'telefon', 36.11],
        'G' => ['Faoliyat turi', 'faoliyat', 60],
        'H' => ['Transport turi', 'transport', 17.6],
        'I' => ['Yuk turi', 'yuk_turi', 28.1],
        'J' => ['Berilgan sana', 'berilgan', 16.4],
        'K' => ['Amal qilish muddati', 'muddati', 23.4],
        'L' => ['Holati', 'holati', 13.78],
        'M' => ['Hududiy boshqarma', 'boshqarma', 24.66],
        'N' => ['инн', 'inn', 22],
        'O' => ['Yangi telefon raqami', null, 22],
    ];

    public const MISSING_SHEET = 'Topilmadi';

    public function handle(): int
    {
        $run = JobRun::find($this->option('run'));
        $output = $this->option('output');

        if (! $run || ! $output) {
            $this->error('--run (job_runs.id) va --output ko\'rsatilishi kerak.');

            return self::FAILURE;
        }

        $this->info('3-bosqich: natija Excel\'ini yozish');

        $book = new Spreadsheet();
        $different = $this->writeDifferent($book->getActiveSheet(), $run);
        $missing = $this->writeMissing($book->createSheet(), $run);
        $book->setActiveSheetIndex(0);

        if (! is_dir(dirname($output))) {
            mkdir(dirname($output), 0775, true);
        }

        (new Xlsx($book))->save($output);

        $this->info("Kompaniyasi farq qilgan raqamlar: {$different['plates']} ta ({$different['rows']} qator) · \"Topilmadi\" varag'ida: {$missing} ta");
        $this->line("Natija: {$output}");

        return self::SUCCESS;
    }

    /** @return array{plates:int,rows:int} */
    private function writeDifferent(Worksheet $sheet, JobRun $run): array
    {
        $sheet->setTitle('Worksheet');

        foreach (self::COLUMNS as $col => [$title, , $width]) {
            $sheet->setCellValue("{$col}1", $title);
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $row = 2;
        $plates = 0;

        $query = CompanyCheckPlate::where('job_run_id', $run->id)->where('status', CompanyCheckPlate::DIFFERENT);

        foreach ($query->lazyById(500) as $plate) {
            $plates++;

            foreach ($plate->licenses ?? [] as $license) {
                $license['korxona'] = CompanyName::format($license['korxona'] ?? '');
                $license['inn'] = CompanyMatcher::inn($license['inn'] ?? '');

                foreach (self::COLUMNS as $col => [, $key]) {
                    $value = $key ? (string) ($license[$key] ?? '') : '';

                    if ($value === '') {
                        continue;
                    }

                    if ($col === 'B' && is_numeric($value)) {
                        $sheet->setCellValue("{$col}{$row}", (float) $value);
                    } else {
                        // matn sifatida: raqam, telefon va INN Excel'da songa aylanmasin
                        $sheet->setCellValueExplicit("{$col}{$row}", $value, DataType::TYPE_STRING);
                    }
                }

                $row++;
            }
        }

        return ['plates' => $plates, 'rows' => $row - 2];
    }

    private function writeMissing(Worksheet $sheet, JobRun $run): int
    {
        $sheet->setTitle(self::MISSING_SHEET);
        $sheet->fromArray(['Avtoraqam', 'Excel\'dagi kompaniya', 'Excel\'dagi INN', 'Sabab', 'Izoh'], null, 'A1');
        $sheet->getStyle('A1:E1')->getFont()->setBold(true);

        foreach (['A' => 16, 'B' => 50, 'C' => 16, 'D' => 36, 'E' => 60] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $row = 2;
        $query = CompanyCheckPlate::where('job_run_id', $run->id)
            ->whereIn('status', array_keys(CompanyCheckPlate::MISSING_REASONS))
            ->orderBy('plate');

        foreach ($query->cursor() as $plate) {
            $companies = $plate->excel_companies ?? [];
            $names = implode('; ', array_unique(array_filter(array_column($companies, 'name'))));
            $inns = implode('; ', array_unique(array_filter(array_column($companies, 'inn'))));

            $sheet->setCellValueExplicit("A{$row}", $plate->plate, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$row}", $names, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$row}", $inns, DataType::TYPE_STRING);
            $sheet->setCellValue("D{$row}", CompanyCheckPlate::MISSING_REASONS[$plate->status]);
            $sheet->setCellValue("E{$row}", $plate->message);
            $row++;
        }

        return $row - 2;
    }
}
