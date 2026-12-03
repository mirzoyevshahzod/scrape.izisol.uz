<?php

namespace App\Support\CompanyCheck;

use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * "Kompaniya tekshiruvi"ga yuklangan Excel: 1-qatordagi sarlavhalar bo'yicha
 * avtoraqam, kompaniya va INN ustunlarini topadi va qatorlarni o'qiydi.
 *
 * .xlsx oqim bilan o'qiladi (OpenSpout) — o'n minglab qatorli fayl ham
 * xotiraga to'liq olinmaydi; .xls/.csv — PhpSpreadsheet.
 */
final class SourceFile
{
    /** Ustun => qabul qilinadigan sarlavhalar (kichik harfda, bo'sh joylar bitta) */
    public const HEADERS = [
        'plate' => ['гос номер', 'гос. номер', 'госномер', 'davlat raqami', 'avtoraqam'],
        'company' => ['организация', 'korxona nomi', 'kompaniya', 'компания'],
        'inn' => ['инн', 'inn', 'stir'],
    ];

    /**
     * Sarlavha qatoridan ustunlar indekslari (0 dan).
     *
     * @param  array<int,mixed>  $header
     * @return array{plate:?int,company:?int,inn:?int}
     */
    public static function columns(array $header): array
    {
        $normalized = array_map(fn ($v) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $v))), $header);
        $columns = [];

        foreach (self::HEADERS as $key => $titles) {
            $found = null;

            foreach ($normalized as $index => $value) {
                if (in_array($value, $titles, true)) {
                    $found = $index;
                    break;
                }
            }

            $columns[$key] = $found;
        }

        return $columns;
    }

    /** @return array<int,string> 1-qator */
    public static function header(string $file): array
    {
        foreach (self::rows($file, 1) as $row) {
            return $row;
        }

        return [];
    }

    /**
     * Qatorlar (sarlavha bilan birga), har bir katak — satr.
     *
     * @return \Generator<int,array<int,string>>
     */
    public static function rows(string $file, ?int $limit = null): \Generator
    {
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'xlsx') {
            $reader = IOFactory::createReaderForFile($file);

            if ($limit !== null) {
                $reader->setReadFilter(new class($limit) implements IReadFilter {
                    public function __construct(private int $limit) {}

                    public function readCell($columnAddress, $row, $worksheetName = ''): bool
                    {
                        return $row <= $this->limit;
                    }
                });
            }

            $sheet = $reader->load($file)->getActiveSheet();
            $count = 0;

            foreach ($sheet->toArray(null, false, true, false) as $row) {
                if ($limit !== null && $count++ >= $limit) {
                    return;
                }

                yield array_map(fn ($v) => (string) $v, $row);
            }

            return;
        }

        $reader = new XlsxReader();
        $reader->open($file);

        try {
            $sheets = iterator_to_array($reader->getSheetIterator(), false);
            // Excel'da faol bo'lgan varaq, bo'lmasa birinchisi
            $sheet = collect($sheets)->first(fn ($s) => $s->isActive()) ?? $sheets[0];
            $count = 0;

            foreach ($sheet->getRowIterator() as $row) {
                if ($limit !== null && $count++ >= $limit) {
                    return;
                }

                yield array_map(
                    fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value,
                    $row->toArray()
                );
            }
        } finally {
            $reader->close();
        }
    }
}
