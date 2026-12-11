<?php

namespace App\Support\Checkpoints;

use App\Models\Setting;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Chegara navbati scraping'lari (qozoq:scrape, scrape:belarus-queue,
 * scrape:zitic-command, scrape:turkey-command) natijalarni yuboradigan API.
 *
 * Domen (masalan ngrok: https://abcd-1-2-3-4.ngrok-free.app) "Ngrok'ga
 * yuborish" sahifasida saqlanadi (settings jadvali); saqlanmagan bo'lsa
 * .env'dagi CHECKPOINT_SCRAPER_URL. Yo'l doim PATH.
 *
 * Har soatlik avtomatik yuborish (checkpoint:auto-send) o'z manzili
 * (standart: izitruck.uz) va API kaliti bilan — ular ham shu sahifada
 * saqlanadi. Kalit saqlanmagan bo'lsa .env'dagi CHECKPOINT_SCRAPER_API_KEY.
 */
final class CheckpointApi
{
    public const SETTING = 'checkpoint_api_url';

    public const PATH = '/api/checkpoints/queue-records';

    public const AUTO_URL = 'checkpoint_auto_url';

    public const AUTO_KEY = 'checkpoint_auto_key';

    public const AUTO_ENABLED = 'checkpoint_auto_enabled';

    public const DEFAULT_AUTO_URL = 'https://izitruck.uz';

    /** Saqlangan domen, masalan "https://abcd.ngrok-free.app" (yo'q bo'lsa null) */
    public static function baseUrl(): ?string
    {
        return self::normalize(Setting::get(self::SETTING))
            ?? self::normalize(config('services.checkpoint_scraper.url'));
    }

    public static function save(string $baseUrl): void
    {
        Setting::put(self::SETTING, $baseUrl);
    }

    /** Har soatda yuboriladigan manzil */
    public static function autoUrl(): string
    {
        return self::normalize(Setting::get(self::AUTO_URL)) ?? self::DEFAULT_AUTO_URL;
    }

    /** Avtomatik yuborish uchun saqlangan API kaliti (yo'q bo'lsa null — .env'dagisi ishlatiladi) */
    public static function autoKey(): ?string
    {
        return filled($key = Setting::get(self::AUTO_KEY)) ? $key : null;
    }

    public static function autoEnabled(): bool
    {
        return Setting::get(self::AUTO_ENABLED, '1') === '1';
    }

    /**
     * Manzilga mos API kaliti: avtomatik yuborish manzili uchun o'z kaliti
     * (saqlangan bo'lsa), qolganlariga .env'dagi. Kalit buyruq parametrlariga
     * qo'yilmaydi — aks holda ishlar tarixidagi log'da ko'rinib qolardi.
     */
    public static function apiKeyFor(string $baseUrl): string
    {
        if ($baseUrl === self::autoUrl() && ($key = self::autoKey()) !== null) {
            return $key;
        }

        return (string) config('services.checkpoint_scraper.api_key');
    }

    public static function endpoint(string $baseUrl): string
    {
        return rtrim($baseUrl, '/') . self::PATH;
    }

    /**
     * Kiritilgan manzildan faqat sxema + domen (+ port): "abcd.ngrok-free.app",
     * "https://abcd.ngrok-free.app/" yoki to'liq endpoint ham bo'laveradi.
     * Yaroqsiz bo'lsa null.
     */
    public static function normalize(?string $input): ?string
    {
        $input = trim((string) $input);

        if ($input === '') {
            return null;
        }

        if (! preg_match('~^[a-z][a-z0-9+.-]*://~i', $input)) {
            $input = 'https://' . $input;
        }

        $parts = parse_url($input);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true)
            || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $host)
            || (! str_contains($host, '.') && $host !== 'localhost')
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Recordlarni yuboradi: ulanish xatosi yoki 5xx bo'lsa 3 marta urinadi;
     * baribir ulanib bo'lmasa istisno otadi, HTTP xato javobini qaytaradi.
     */
    public static function post(string $baseUrl, array $records, int $timeout = 60): Response
    {
        return self::request($baseUrl, $timeout)
            ->retry(3, 1000, fn (Throwable $e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
            ->post(self::endpoint($baseUrl), ['records' => $records]);
    }

    /**
     * Manzil ishlayaptimi: bo'sh ro'yxat yuborib ko'riladi (hech narsa
     * yozilmaydi). API kaliti noto'g'ri yoki ngrok tunneli o'chiq bo'lsa
     * shuni aytadi.
     *
     * @return array{ok:bool,ms:int,status:?int,message:string}
     */
    public static function ping(string $baseUrl): array
    {
        $started = microtime(true);

        try {
            $response = self::request($baseUrl, 15)->post(self::endpoint($baseUrl), ['records' => []]);
        } catch (Throwable $e) {
            return self::pingResult(false, $started, null, 'Ulanib bo\'lmadi: ' . $e->getMessage());
        }

        $status = $response->status();
        $ngrokError = $response->header('ngrok-error-code');

        [$ok, $message] = match (true) {
            $ngrokError !== '' => [false, "ngrok tunneli ishlamayapti ({$ngrokError}) — ngrok'ni qayta ishga tushirib, yangi URL'ni kiriting."],
            in_array($status, [401, 403], true) => [false, "API kaliti qabul qilinmadi (HTTP {$status}) — to'g'ri kalitni kiriting."],
            $status === 404 => [false, 'Manzil topildi, lekin ' . self::PATH . ' yo\'li yo\'q (HTTP 404).'],
            $response->successful(), $status === 422 => [true, "API javob berdi (HTTP {$status})."],
            default => [false, "API xato qaytardi (HTTP {$status})."],
        };

        return self::pingResult($ok, $started, $status, $message);
    }

    private static function request(string $baseUrl, int $timeout)
    {
        return Http::timeout($timeout)
            ->acceptJson()
            ->withHeaders([
                'X-API-KEY' => self::apiKeyFor($baseUrl),
                // ngrok-free brauzer ogohlantirish sahifasini chiqarmasin
                'ngrok-skip-browser-warning' => '1',
            ]);
    }

    private static function pingResult(bool $ok, float $started, ?int $status, string $message): array
    {
        return [
            'ok' => $ok,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'status' => $status,
            'message' => $message,
        ];
    }
}
