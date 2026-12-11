<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SendsCheckpointRecords;
use App\Http\Controllers\API\BelarusQueueController;
use App\Services\DeclarantQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use App\Models\Auto;

class ScrapeBelarusCommand extends Command
{
    use SendsCheckpointRecords;

    /** Brauzerdan kelgan javob shundan eski bo'lsa yuborilmaydi (kengaytma har 30 daqiqada yangilaydi) */
    private const BROWSER_DATA_MAX_MINUTES = 90;

    protected $signature = 'scrape:belarus-queue
        {--api-url= : Natijalar yuboriladigan domen (berilmasa "Ngrok\'ga yuborish" sahifasida saqlangani)}';

    protected $description =
        'Scrape Belarus queue for both checkpoints and send Uzbek cars to API';

    private array $zones = [
        [
            'checkpoint_id' => '53d94097-2b34-11ec-8467-ac1f6bf889c0',
            'name' => 'Бенякони - Шальчининкай',
        ],
        [
            'checkpoint_id' => 'b60677d4-8a00-4f93-a781-e129e1692a03',
            'name' => 'Каменный Лог - Мядининкай',
        ],
    ];

    private array $uzbekPatterns = [
        '/^(01|10|20|25|30|40|50|60|70|75|80|85|90|95)[A-Z]\d{3}[A-Z]{2}$/',
        '/^(01|10|20|25|30|40|50|60|70|75|80|85|90|95)\d{3}[A-Z]{3}$/',
        '/^(01|10|20|25|30|40|50|60|70|75|80|85|90|95)\d{4}[A-Z]{2}$/',
    ];

    public function handle()
    {
        if (! $this->resolveCheckpointEndpoint()) {
            return self::FAILURE;
        }

        set_time_limit(0);

        $this->info('Belarus scraping boshlandi...');
        $this->info('Jami chegara: ' . count($this->zones));

        $totalFound = 0;
        $totalSent = 0;
        $missingZones = 0;

        foreach ($this->zones as $zone) {

            $checkpointId = $zone['checkpoint_id'];
            $checkpointName = $zone['name'];

            $this->newLine();

            $this->info('========================================');
            $this->info("Chegara: {$checkpointName}");
            $this->info("Checkpoint ID: {$checkpointId}");
            $this->info('========================================');

            $data = $this->zoneData($checkpointId);

            if ($data === null) {
                $missingZones++;

                continue;
            }

            $records = [];

            foreach ($data['truckLiveQueue'] ?? [] as $item) {

                $regnum = strtoupper(
                    preg_replace(
                        '/[^A-Z0-9]/',
                        '',
                        $item['regnum'] ?? ''
                    )
                );

                if ($regnum === '') {
                    continue;
                }

                $this->info("Processing: {$regnum}");


                /*
                 * Faqat kerakli statuslar.
                 */
                $statusCode = (int) ($item['status'] ?? 0);

                $statusMap = [
                    2 => 'passed', // Прибыл в ЗО
                    3 => 'passed', // Вызван в ПП
                ];

                $status = $statusMap[$statusCode] ?? null;

                if ($status === null) {
                    $statusName = match ($statusCode) {
                        1 => 'В очереди',
                        default => 'Noma\'lum',
                    };

                    $this->info(
                        "O'tkazib yuborildi: {$regnum} | status: {$statusName}"
                    );

                    continue;
                }

                $statusName = match ($statusCode) {
                    2 => 'Прибыл в ЗО',
                    3 => 'Вызван в ПП',
                    default => 'Noma\'lum',
                };

                $this->info(
                    "Topildi: {$regnum} | {$statusName} -> {$status}"
                );

                /*
                 * Auto ma'lumotlarini olish.
                 */
                $auto = Auto::where(
                    'state_number',
                    $regnum
                )->first();

                /*
                 * Registration date.
                 */
                $registrationDate =
                    $item['registration_date'] ?? null;

                if (!$registrationDate) {
                    $this->warn(
                        "Registration date yo'q: {$regnum}"
                    );

                    continue;
                }

                /*
                 * API uchun sana va vaqtni ajratamiz.
                 */
                try {
                    $dateTime = \Carbon\Carbon::parse(
                        $registrationDate
                    );
                } catch (\Throwable $e) {

                    $this->warn(
                        "Sana parse bo'lmadi: {$registrationDate}"
                    );

                    continue;
                }

                $record = [
                    'checkpoint_external_id' => $checkpointId,
                    'checkpoint' => $checkpointName,

                    'plate_number' => $regnum,

                    'record_date' => $dateTime->format('Y-m-d'),

                    'time_slot_start' => $dateTime->format('H:i'),

                    'time_slot_end' => null,

                    'status' => $status,

                    'scraped_at' => now()->format(
                        'Y-m-d H:i:s'
                    ),
                ];

                $records[] = $record;

                $totalFound++;
            }

            /*
             * API ga yuborish.
             */
            if (!empty($records)) {

                $this->info(
                    'API ga yuborilmoqda: ' .
                    count($records) .
                    ' ta record'
                );

                $written = $this->sendRecordsToApi(
                    $records
                );

                $totalSent += $written;

                $this->info(
                    "API written: {$written}"
                );

            } else {

                $this->info(
                    'Bu chegarada yuboriladigan record topilmadi.'
                );
            }
        }

        $this->newLine();

        $this->info('========================================');
        $this->info('SCRAPING TUGADI');
        $this->info('========================================');
        $this->info(
            "Topilgan recordlar: {$totalFound}"
        );
        $this->info(
            "API written: {$totalSent}"
        );
        $this->info('========================================');

        if ($missingZones === count($this->zones)) {
            $this->error('❌ Hech bir chegara bo\'yicha ma\'lumot yo\'q — ofis kompyuterida mon.declarant.by captcha\'sini yeching.');

            return self::FAILURE;
        }

        return $this->apiExitCode();
    }

    /**
     * Zona navbati: avval to'g'ridan-to'g'ri belarusborder.by API'si (Cloudflare
     * Turnstile qo'yilgandan beri ro'yxatlari bo'sh qaytadi), bo'sh bo'lsa —
     * captcha'ni odam yechgan brauzerdan kelgan oxirgi javob
     * (BelarusQueueController), agar u BROWSER_DATA_MAX_MINUTES'dan eski bo'lmasa.
     */
    private function zoneData(string $checkpointId): ?array
    {
        try {
            $response = Http::timeout(20)
                ->acceptJson()
                ->get('https://belarusborder.by/info/monitoring-new', [
                    'token' => 'test',
                    'checkpointId' => $checkpointId,
                ]);

            if ($response->successful() && is_array($data = $response->json()) && DeclarantQueue::hasData($data)) {
                $this->line('Manba: belarusborder.by API');

                return $data;
            }

            $this->line('belarusborder.by API ma\'lumot bermadi (HTTP ' . $response->status() . ') — brauzerdan kelgani olinadi.');
        } catch (\Throwable $e) {
            $this->line('belarusborder.by API\'ga ulanib bo\'lmadi — brauzerdan kelgani olinadi.');
        }

        $zone = DeclarantQueue::zoneByCheckpoint($checkpointId);
        $latest = $zone ? Cache::get(BelarusQueueController::LATEST_KEY . $zone) : null;

        if (! $latest) {
            $this->error('❌ Brauzerdan ma\'lumot kelmagan — ofis kompyuterida mon.declarant.by captcha\'sini yeching.');

            return null;
        }

        $age = (int) floor((now()->getTimestamp() - $latest['received_at']) / 60);

        if ($age > self::BROWSER_DATA_MAX_MINUTES) {
            $this->error("❌ Brauzerdan kelgan oxirgi ma'lumot {$age} daqiqa oldin (" . date('d.m H:i', $latest['received_at']) . ') — eskirgan, yuborilmadi. Captcha\'ni yeching.');

            return null;
        }

        $this->line("Manba: brauzer (mon.declarant.by), {$age} daqiqa oldin kelgan");

        return $latest['data'];
    }
}
