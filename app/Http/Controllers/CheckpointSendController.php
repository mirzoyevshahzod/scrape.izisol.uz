<?php

namespace App\Http\Controllers;

use App\Jobs\RunOperationJob;
use App\Models\JobRun;
use App\Support\Checkpoints\CheckpointApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Ngrok'ga yuborish" sahifasi (permission: page.checkpoint-send).
 *
 * Admin ngrok domenini kiritib saqlaydi va "Barcha scraping'ni yuborish"
 * tugmasini bosadi: Qozoq (Qoldau), Belarus, Zitic va Turkiya scraping'lari
 * queue orqali ketma-ket ishlaydi va recordlarni
 * {domen}/api/checkpoints/queue-records'ga yuboradi
 * (config/operations.php → checkpoint-send).
 */
class CheckpointSendController extends Controller
{
    public const OPERATION = 'checkpoint-send';

    private const OUTPUT_TAIL_BYTES = 300_000;

    public function index(): View
    {
        $commands = array_column(config('operations.operations.' . self::OPERATION . '.commands'), 0);

        return view('checkpoint-send.index', [
            'baseUrl' => CheckpointApi::baseUrl(),
            'path' => CheckpointApi::PATH,
            'hasApiKey' => filled(config('services.checkpoint_scraper.api_key')),
            'steps' => array_map(fn ($command) => ['command' => $command, 'label' => self::stepLabel($command)], $commands),
        ]);
    }

    public function saveUrl(Request $request): JsonResponse
    {
        $baseUrl = $this->validatedUrl($request);
        CheckpointApi::save($baseUrl);

        return response()->json([
            'message' => 'Manzil saqlandi.',
            'url' => $baseUrl,
            'endpoint' => CheckpointApi::endpoint($baseUrl),
        ]);
    }

    /** Kiritilgan manzilni saqlab, barcha scraping'ni navbatga qo'yadi */
    public function start(Request $request): JsonResponse
    {
        $baseUrl = $this->validatedUrl($request);
        CheckpointApi::save($baseUrl);

        $run = Cache::lock('operations:run:' . self::OPERATION, 10)->block(5, function () use ($request, $baseUrl) {
            if (JobRun::where('operation', self::OPERATION)->active()->exists()) {
                return null;
            }

            return JobRun::create([
                'operation' => self::OPERATION,
                'status' => JobRun::QUEUED,
                'user_id' => $request->user()->id,
                'params' => ['url' => $baseUrl],
            ]);
        });

        if (! $run) {
            return response()->json(['message' => 'Yuborish allaqachon ishlayapti — tugashini kuting.'], 409);
        }

        RunOperationJob::dispatch($run);

        return response()->json([
            'message' => 'Barcha scraping navbatga qo\'shildi — natijalar ' . CheckpointApi::endpoint($baseUrl) . ' manziliga yuboriladi.',
            'url' => $baseUrl,
            'run' => $this->present($run),
        ], 202);
    }

    /** Kiritilgan (saqlanmagan bo'lsa ham) manzil ishlayaptimi */
    public function ping(Request $request): JsonResponse
    {
        return response()->json(CheckpointApi::ping($this->validatedUrl($request)));
    }

    public function runs(): JsonResponse
    {
        $runs = JobRun::with('user:id,name')->where('operation', self::OPERATION)->latest('id')->limit(20)->get();

        return response()->json(['runs' => $runs->map(fn ($run) => $this->present($run))]);
    }

    public function show(JobRun $run): JsonResponse
    {
        abort_unless($run->operation === self::OPERATION, 404);

        return response()->json($this->present($run) + ['output' => $run->outputTail(self::OUTPUT_TAIL_BYTES)]);
    }

    private function validatedUrl(Request $request): string
    {
        $request->validate(['url' => ['required', 'string', 'max:255']], ['url.required' => 'Ngrok URL\'ni kiriting.']);

        $baseUrl = CheckpointApi::normalize($request->input('url'));

        if (! $baseUrl) {
            throw ValidationException::withMessages([
                'url' => 'Manzil noto\'g\'ri. Masalan: https://abcd-12-34-56-78.ngrok-free.app',
            ]);
        }

        return $baseUrl;
    }

    private function present(JobRun $run): array
    {
        $isActive = in_array($run->status, [JobRun::QUEUED, JobRun::RUNNING], true);
        $stale = $isActive && $run->updated_at?->lt(now()->subMinutes(JobRun::STALE_AFTER_MINUTES));

        return [
            'id' => $run->id,
            'url' => $run->params['url'] ?? null,
            'status' => $stale ? 'stale' : $run->status,
            'active' => $isActive && ! $stale,
            'steps' => $this->steps($run, $isActive && ! $stale),
            'user' => $run->user?->name,
            'created_at' => $run->created_at?->format('Y-m-d H:i:s'),
            'started_at' => $run->started_at?->format('Y-m-d H:i:s'),
            'finished_at' => $run->finished_at?->format('Y-m-d H:i:s'),
            'duration' => $run->started_at ? (int) $run->started_at->diffInSeconds($run->finished_at ?? now(), true) : null,
            'queued_seconds' => $run->status === JobRun::QUEUED ? (int) $run->created_at->diffInSeconds(now(), true) : null,
        ];
    }

    /**
     * Har bir scraping holati — RunOperationJob yozadigan "▶ php artisan X"
     * va "✔/✖ tugadi" qatorlaridan: ok | failed | running | waiting | unknown.
     *
     * @return array<int,array{label:string,state:string}>
     */
    private function steps(JobRun $run, bool $active): array
    {
        preg_match_all('/^(?:▶ php artisan (\S+)|(✔|✖) tugadi)/mu', $run->output ?? '', $matches, PREG_SET_ORDER);

        $states = [];
        $current = null;

        foreach ($matches as $match) {
            if (! empty($match[1])) {
                $current = $match[1];
                $states[$current] = 'running';
            } elseif ($current !== null) {
                $states[$current] = $match[2] === '✔' ? 'ok' : 'failed';
                $current = null;
            }
        }

        return array_map(function ($command) use ($states, $active) {
            $state = $states[$command] ?? ($active ? 'waiting' : 'unknown');

            // ish tugagan (yoki tiqilib qolgan), lekin "tugadi" qatori yo'q — worker to'xtatgan
            if ($state === 'running' && ! $active) {
                $state = 'failed';
            }

            return ['label' => self::stepLabel($command), 'state' => $state];
        }, array_column(config('operations.operations.' . self::OPERATION . '.commands'), 0));
    }

    private static function stepLabel(string $command): string
    {
        return match ($command) {
            'qozoq:scrape' => 'Qozoq (Qoldau)',
            'scrape:belarus-queue' => 'Belarus',
            'scrape:zitic-command' => 'Zitic',
            'scrape:turkey-command' => 'Turkiya',
            default => $command,
        };
    }
}
