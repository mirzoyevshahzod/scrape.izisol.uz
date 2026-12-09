<?php

namespace App\Console\Commands\Concerns;

use App\Support\Checkpoints\CheckpointApi;
use Throwable;

/**
 * Chegara navbati scraping buyruqlari uchun: recordlarni "Ngrok'ga
 * yuborish" sahifasida saqlangan (yoki --api-url bilan berilgan) manzilga
 * yuborish. Buyruq signature'ida {--api-url=} bo'lishi kerak.
 */
trait SendsCheckpointRecords
{
    private ?string $checkpointEndpoint = null;

    private int $apiFailures = 0;

    /** handle() boshida: manzil yo'q yoki yaroqsiz bo'lsa false */
    protected function resolveCheckpointEndpoint(): bool
    {
        $given = $this->option('api-url');
        $base = $given ? CheckpointApi::normalize($given) : CheckpointApi::baseUrl();

        if (! $base) {
            $this->error($given
                ? "❌ API manzili yaroqsiz: {$given}"
                : '❌ API manzili kiritilmagan — "Ngrok\'ga yuborish" sahifasida ngrok URL\'ni saqlang.');

            return false;
        }

        $this->checkpointEndpoint = CheckpointApi::endpoint($base);
        $this->line("API: {$this->checkpointEndpoint}");

        return true;
    }

    /** @return int API yozgan recordlar soni (xato bo'lsa 0) */
    private function sendRecordsToApi(array $records): int
    {
        try {
            $response = CheckpointApi::post($this->checkpointEndpoint, $records);
        } catch (Throwable $e) {
            $this->apiFailures++;
            $this->error('❌ API request xatosi: ' . $e->getMessage());

            return 0;
        }

        if (! $response->successful()) {
            $this->apiFailures++;
            $this->error('❌ API HTTP error: ' . $response->status()
                . ($response->header('ngrok-error-code') ? ' (ngrok: ' . $response->header('ngrok-error-code') . ')' : ''));
            $this->error('Response: ' . mb_substr($response->body(), 0, 1000));

            return 0;
        }

        $this->info('API response: ' . mb_substr($response->body(), 0, 1000));

        return (int) ($response->json('written') ?? 0);
    }

    /** Biror yuborish muvaffaqiyatsiz bo'lsa — buyruq xato bilan tugaydi */
    protected function apiExitCode(): int
    {
        if ($this->apiFailures > 0) {
            $this->error("❌ API'ga yuborishda {$this->apiFailures} ta xato.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
