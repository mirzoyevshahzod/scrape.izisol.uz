<?php

namespace App\Console\Commands;

use App\Models\CompanyCheckPlate;
use App\Models\JobRun;
use App\Services\MintransClient;
use App\Support\CompanyCheck\ActiveLicense;
use App\Support\CompanyCheck\CompanyMatcher;
use App\Support\CompanyCheck\SourceFile;
use App\Support\UzbekPlates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Kompaniya tekshiruvi, 1-bosqich: Excel'dagi har bir O'zbekiston avtoraqamini
 * Mintrans'dan so'rab, amaldagi litsenziyalardagi kompaniya nomini Excel'dagi
 * kompaniya bilan solishtiradi. Natija company_check_plates jadvaliga:
 *
 *   same       — nomi mos (kompaniya o'zgarmagan);
 *   pending    — nomi mos emas yoki Excel'da kompaniya yo'q: 2-bosqichda INN bilan solishtiriladi;
 *   not_found  — Mintrans'da yo'q;  no_active — amaldagi litsenziyasi yo'q;  error — so'rov xatosi.
 *
 * Mintrans Avtoraqam sahifasining jadvallariga (mintrans_found, mintrans_not_found)
 * hech narsa yozilmaydi va ulardan o'qilmaydi — har bir raqam har safar so'raladi.
 */
class CompanyCheckMintransCommand extends Command
{
    protected $signature = 'company-check:mintrans
                            {file : Excel ("Гос номер", "Организация", "ИНН" ustunlari)}
                            {--run= : Ish (job_runs.id) — natijalar shu ishga yoziladi}
                            {--delay=300 : Mintrans\'ga so\'rovlar orasidagi pauza, ms (kamida 300)}
                            {--resume : To\'xtagan ishni davom ettirish: tekshirilgan raqamlar qayta so\'ralmaydi, xato berganlari qayta so\'raladi}';

    protected $description = 'Kompaniya tekshiruvi (1-bosqich): Excel\'dagi kompaniyani Mintrans\'dagi amaldagi litsenziya bilan solishtirish';

    public function handle(MintransClient $client): int
    {
        $file = $this->argument('file');
        $run = JobRun::find($this->option('run'));
        $delayMs = max(300, (int) $this->option('delay'));

        if (! $run) {
            $this->error('--run (job_runs.id) ko\'rsatilmagan yoki topilmadi.');

            return self::FAILURE;
        }

        if (! is_file($file)) {
            $this->error("Fayl topilmadi: {$file}");

            return self::FAILURE;
        }

        $this->info("1-bosqich: Mintrans'dan so'rash va kompaniya nomini solishtirish");

        $columns = SourceFile::columns(SourceFile::header($file));

        if ($columns['plate'] === null || $columns['company'] === null) {
            $this->error('Faylning 1-qatorida "Гос номер" va "Организация" ustunlari bo\'lishi kerak.');

            return self::FAILURE;
        }

        if ($columns['inn'] === null) {
            $this->warn('"ИНН" ustuni topilmadi — nomi mos kelmagan kompaniyalar farq qilgan deb hisoblanadi.');
        }

        [$plates, $dropped, $rows] = $this->readPlates($file, $columns);
        $total = count($plates);

        $this->line("Fayldagi qatorlar: {$rows} ta; O'zbekiston avtoraqamlari (noyob): {$total} ta; raqami O'zbekistonniki bo'lmagan qatorlar: {$dropped} ta");

        if ($this->option('resume')) {
            // xato berganlari qayta so'raladi
            CompanyCheckPlate::where('job_run_id', $run->id)->where('status', CompanyCheckPlate::ERROR)->delete();
            $checked = array_flip(CompanyCheckPlate::where('job_run_id', $run->id)->pluck('plate')->all());
            $this->line('Davom ettirish: allaqachon tekshirilgan ' . count($checked) . ' ta raqam qayta so\'ralmaydi.');
        } else {
            CompanyCheckPlate::where('job_run_id', $run->id)->delete();
            $checked = [];
        }

        $todo = array_values(array_filter(array_keys($plates), fn ($plate) => ! isset($checked[$plate])));
        $stats = ['total' => $total, 'done' => $total - count($todo), 'dropped' => $dropped, 'errors' => 0];
        $this->progress($run, $stats);

        foreach ($todo as $i => $plate) {
            $companies = $plates[$plate];
            $prefix = '[' . ($stats['done'] + 1) . "/{$total}] {$plate} — ";

            try {
                $licenses = $client->search($plate);
                $active = ActiveLicense::filter($licenses);

                if (! $licenses) {
                    $status = CompanyCheckPlate::NOT_FOUND;
                    $this->line("❌ {$prefix}Mintrans'da topilmadi");
                } elseif (! $active) {
                    $status = CompanyCheckPlate::NO_ACTIVE;
                    $this->line("❌ {$prefix}amaldagi litsenziyasi yo'q");
                } elseif ($this->sameName($companies, $active)) {
                    $status = CompanyCheckPlate::SAME;
                    $this->line("✅ {$prefix}kompaniya mos: " . $active[0]['korxona']);
                } else {
                    $status = CompanyCheckPlate::PENDING;
                    $this->line("🔎 {$prefix}nomi boshqa: Excel'da " . $this->excelNames($companies) . ', Mintrans\'da ' . $active[0]['korxona'] . ' — INN tekshiriladi');
                }

                $this->store($run, $plate, $companies, $status, $active ?: null);
            } catch (Throwable $e) {
                $message = mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 150);
                Log::error('Company check: Mintrans error', ['plate' => $plate, 'error' => $e->getMessage()]);
                $this->store($run, $plate, $companies, CompanyCheckPlate::ERROR, null, $message);
                $stats['errors']++;
                $this->line("⚠️ {$prefix}xatolik: {$message}");
            }

            $stats['done']++;

            if ($stats['done'] % 10 === 0 || $stats['done'] === $total) {
                $this->progress($run, $stats);
            }

            if ($i < count($todo) - 1) {
                Sleep::usleep($delayMs * 1000);
            }
        }

        $this->progress($run, $stats);
        $this->line('');
        $this->info("Raqamlar: {$total} · shu safar so'raldi: " . count($todo) . " · xatolik: {$stats['errors']}");

        // hamma so'rov xato bo'lsa (masalan API yopiq) — ish muvaffaqiyatsiz
        return count($todo) > 0 && $stats['errors'] === count($todo) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Raqam => Excel'da shu raqam turgan qatorlardagi kompaniyalar (takrorlarsiz),
     * raqami O'zbekistonniki bo'lmagan qatorlar soni, to'ldirilgan qatorlar soni.
     *
     * @return array{0:array<string,list<array{name:string,inn:string}>>,1:int,2:int}
     */
    private function readPlates(string $file, array $columns): array
    {
        $plates = [];
        $dropped = 0;
        $rows = 0;

        foreach (SourceFile::rows($file) as $index => $row) {
            if ($index === 0) {
                continue; // sarlavha
            }

            $value = trim($row[$columns['plate']] ?? '');

            if ($value === '') {
                continue;
            }

            $rows++;
            $found = UzbekPlates::extract($value);

            if (! $found) {
                $dropped++;

                continue;
            }

            $company = [
                'name' => trim(preg_replace('/\s+/u', ' ', $row[$columns['company']] ?? '')),
                'inn' => $columns['inn'] === null ? '' : CompanyMatcher::inn($row[$columns['inn']] ?? ''),
            ];

            foreach ($found as $plate) {
                $plates[$plate] ??= [];

                if (! in_array($company, $plates[$plate], true)) {
                    $plates[$plate][] = $company;
                }
            }
        }

        return [$plates, $dropped, $rows];
    }

    /** Excel'dagi kompaniyalardan biri amaldagi litsenziyalardan biriga nomi bo'yicha mos */
    private function sameName(array $companies, array $licenses): bool
    {
        foreach ($companies as $company) {
            foreach ($licenses as $license) {
                if (CompanyMatcher::sameName($company['name'], $license['korxona'] ?? '')) {
                    return true;
                }
            }
        }

        return false;
    }

    private function excelNames(array $companies): string
    {
        $names = array_filter(array_column($companies, 'name'), fn ($name) => ! CompanyMatcher::isEmpty($name));

        return $names ? implode('; ', $names) : '(kompaniya yo\'q)';
    }

    private function store(JobRun $run, string $plate, array $companies, string $status, ?array $licenses, ?string $message = null): void
    {
        CompanyCheckPlate::updateOrCreate(
            ['job_run_id' => $run->id, 'plate' => $plate],
            ['excel_companies' => $companies, 'status' => $status, 'licenses' => $licenses, 'message' => $message]
        );
    }

    private function progress(JobRun $run, array $stats): void
    {
        $params = $run->fresh()?->params ?? [];
        $params['progress'] = $stats;
        JobRun::whereKey($run->id)->update(['params' => json_encode($params, JSON_UNESCAPED_UNICODE)]);
    }
}
