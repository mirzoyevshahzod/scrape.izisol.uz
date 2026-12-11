<?php

namespace App\Console\Commands;

use App\Http\Controllers\CheckpointSendController;
use App\Jobs\RunOperationJob;
use App\Models\JobRun;
use App\Support\Checkpoints\CheckpointApi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Har soatda (routes/console.php): barcha chegara navbati scraping'lari
 * (config/operations.php → checkpoint-send) recordlarni "Ngrok'ga yuborish"
 * sahifasida saqlangan avtomatik manzilga (standart: izitruck.uz) yuboradi.
 *
 * Ish JobRun sifatida yoziladi — natijasi sahifadagi "Ishlar tarixi"da
 * ko'rinadi. Queue'ga emas, shu jarayonning o'zida bajariladi: operations
 * worker'i uzoq ish (masalan Kompaniya tekshiruvi) bilan band bo'lsa ham
 * yuborish kechikmaydi.
 */
class CheckpointAutoSendCommand extends Command
{
    protected $signature = 'checkpoint:auto-send';

    protected $description = 'Chegara navbati scraping\'larini avtomatik manzilga (izitruck.uz) yuboradi';

    public function handle(): int
    {
        if (! CheckpointApi::autoEnabled()) {
            $this->info('Avtomatik yuborish o\'chirilgan.');

            return self::SUCCESS;
        }

        $operation = CheckpointSendController::OPERATION;
        $url = CheckpointApi::autoUrl();

        $run = Cache::lock("operations:run:{$operation}", 10)->block(5, function () use ($operation, $url) {
            if (JobRun::where('operation', $operation)->active()->exists()) {
                return null;
            }

            return JobRun::create([
                'operation' => $operation,
                'status' => JobRun::QUEUED,
                'params' => ['url' => $url, 'auto' => true],
            ]);
        });

        if (! $run) {
            $this->warn('Yuborish hozir ishlayapti (qo\'lda boshlangan) — bu soat o\'tkazib yuborildi.');

            return self::SUCCESS;
        }

        $this->info("#{$run->id}: {$url} manziliga yuborilmoqda…");

        RunOperationJob::dispatchSync($run);

        $run->refresh();
        $this->line("#{$run->id}: {$run->status}");

        return $run->status === JobRun::SUCCESS ? self::SUCCESS : self::FAILURE;
    }
}
