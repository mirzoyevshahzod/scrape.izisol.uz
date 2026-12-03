<?php

namespace App\Console\Commands;

use App\Models\CompanyCheckPlate;
use App\Models\JobRun;
use App\Models\OrginfoInn;
use App\Services\OrginfoClient;
use App\Support\CompanyCheck\CompanyMatcher;
use App\Support\CompanyName;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Kompaniya tekshiruvi, 2-bosqich: nomi mos kelmagan raqamlar (pending)
 * uchun Mintrans'dagi kompaniyalarning INN'i orginfo.uz'dan olinadi va
 * Excel'dagi INN bilan solishtiriladi:
 *
 *   same_inn   — INN bir xil (nomi boshqacha yozilgan, kompaniya o'sha);
 *   different  — INN boshqa, topilmadi yoki Excel'da kompaniya ko'rsatilmagan.
 *
 * Har bir noyob nom bir marta qidiriladi; orginfo_inns keshidan foydalaniladi
 * (OOO "NOMI" ko'rinishidagi nom => INN). orginfo xato bergan raqamlar
 * pending holatida qoladi — davom ettirilganda qayta tekshiriladi.
 */
class CompanyCheckInnCommand extends Command
{
    protected $signature = 'company-check:inn
                            {--run= : Ish (job_runs.id)}
                            {--delay=1000 : orginfo.uz\'ga parallel so\'rovlar guruhlari orasidagi pauza, ms}';

    protected $description = 'Kompaniya tekshiruvi (2-bosqich): nomi mos kelmagan kompaniyalarni orginfo.uz INN\'i bo\'yicha solishtirish';

    /** orginfo.uz'ga bir vaqtda yuboriladigan so'rovlar soni */
    private const CONCURRENCY = 4;

    public function handle(OrginfoClient $client): int
    {
        $run = JobRun::find($this->option('run'));
        $delayMs = max(500, (int) $this->option('delay'));

        if (! $run) {
            $this->error('--run (job_runs.id) ko\'rsatilmagan yoki topilmadi.');

            return self::FAILURE;
        }

        $this->info("2-bosqich: orginfo.uz'dan INN olib solishtirish");

        $pending = CompanyCheckPlate::where('job_run_id', $run->id)->where('status', CompanyCheckPlate::PENDING);

        // Mintrans'dagi noyob nomlar (OOO "NOMI" ko'rinishida)
        $names = [];
        foreach ($pending->clone()->lazyById(500) as $row) {
            foreach ($row->licenses ?? [] as $license) {
                $name = CompanyName::format($license['korxona'] ?? '');

                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }

        $names = array_keys($names);
        $stats = ['total' => count($names), 'done' => 0, 'found' => 0, 'not_found' => 0, 'errors' => 0, 'cached' => 0];
        $this->line("Nomi mos kelmagan raqamlar: {$pending->count()} ta; ulardagi noyob kompaniya nomlari: {$stats['total']} ta");
        $this->progress($run, $stats);

        $inns = [];   // nom => INN|null
        $failed = []; // nom => true (orginfo xatosi)

        foreach (array_chunk($names, self::CONCURRENCY) as $batch) {
            $results = [];
            $queried = [];

            foreach ($batch as $name) {
                $cached = OrginfoInn::cachedFor($name);
                if ($cached) {
                    $results[$name] = ['inn' => $cached->inn, 'cached' => true];
                } else {
                    $queried[] = $name;
                }
            }

            if ($queried) {
                foreach ($client->findInnMany($queried) as $name => $result) {
                    if (! array_key_exists('error', $result)) {
                        OrginfoInn::updateOrCreate(['name' => $name], ['inn' => $result['inn'], 'checked_at' => now()]);
                    }

                    $results[$name] = $result + ['cached' => false];
                }
            }

            foreach ($batch as $name) {
                $result = $results[$name];
                $label = '[' . ($stats['done'] + 1) . "/{$stats['total']}] {$name} — ";

                if (array_key_exists('error', $result)) {
                    Log::error('Company check: orginfo error', ['name' => $name, 'error' => $result['error']]);
                    $failed[$name] = true;
                    $stats['errors']++;
                    $this->line("⚠️ {$label}xatolik: " . mb_substr(preg_replace('/\s+/', ' ', $result['error']), 0, 150));
                } else {
                    $inns[$name] = $result['inn'];
                    $stats['cached'] += $result['cached'] ? 1 : 0;
                    $stats[$result['inn'] ? 'found' : 'not_found']++;
                    $this->line(($result['inn'] ? "✅ {$label}INN {$result['inn']}" : "❌ {$label}INN topilmadi") . ($result['cached'] ? ' (bazadan)' : ''));
                }

                $stats['done']++;
            }

            $this->progress($run, $stats);

            if ($queried && $stats['done'] < $stats['total']) {
                Sleep::usleep($delayMs * 1000);
            }
        }

        $decided = ['same_inn' => 0, 'different' => 0, 'left' => 0];

        foreach ($pending->clone()->lazyById(500) as $row) {
            $licenses = $row->licenses ?? [];
            $unresolved = false;

            foreach ($licenses as &$license) {
                $name = CompanyName::format($license['korxona'] ?? '');
                $unresolved = $unresolved || isset($failed[$name]);
                $license['inn'] = $inns[$name] ?? '';
            }
            unset($license);

            if ($unresolved) {
                $row->update(['licenses' => $licenses, 'message' => 'orginfo.uz xatosi — INN tekshirilmadi']);
                $decided['left']++;

                continue;
            }

            $same = $this->sameInn($row->excel_companies ?? [], $licenses);
            $row->update([
                'licenses' => $licenses,
                'status' => $same ? CompanyCheckPlate::SAME_INN : CompanyCheckPlate::DIFFERENT,
                'message' => null,
            ]);
            $decided[$same ? 'same_inn' : 'different']++;
        }

        $this->line('');
        $this->info("Nomlar: {$stats['total']} · INN topildi: {$stats['found']} · topilmadi: {$stats['not_found']} · xatolik: {$stats['errors']}"
            . ($stats['cached'] ? " · bazadan: {$stats['cached']}" : ''));
        $this->info("Raqamlar: INN bir xil (kompaniya o'sha): {$decided['same_inn']} · kompaniya farq qildi: {$decided['different']}"
            . ($decided['left'] ? " · orginfo xatosi sabab tekshirilmadi: {$decided['left']}" : ''));

        return $stats['total'] > 0 && $stats['errors'] === $stats['total'] ? self::FAILURE : self::SUCCESS;
    }

    /** Excel'dagi kompaniyalardan biri (nomi ko'rsatilgan) INN bo'yicha litsenziyalardan biriga mos */
    private function sameInn(array $companies, array $licenses): bool
    {
        $licenseInns = array_filter(array_map(fn ($l) => CompanyMatcher::inn($l['inn'] ?? ''), $licenses));

        foreach ($companies as $company) {
            $inn = CompanyMatcher::inn($company['inn'] ?? '');

            if ($inn !== '' && ! CompanyMatcher::isEmpty($company['name'] ?? '') && in_array($inn, $licenseInns, true)) {
                return true;
            }
        }

        return false;
    }

    private function progress(JobRun $run, array $stats): void
    {
        $params = $run->fresh()?->params ?? [];
        $params['inn'] = $stats;
        JobRun::whereKey($run->id)->update(['params' => json_encode($params, JSON_UNESCAPED_UNICODE)]);
    }
}
