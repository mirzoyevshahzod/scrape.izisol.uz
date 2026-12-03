<?php

namespace App\Http\Controllers;

use App\Jobs\RunOperationJob;
use App\Models\CompanyCheckPlate;
use App\Models\JobRun;
use App\Services\MintransClient;
use App\Support\CompanyCheck\SourceFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * "Kompaniya tekshiruvi" sahifasi (permission: page.company-check).
 *
 * Yuklangan Excel'dagi (autos.xlsx kabi: "Гос номер", "Организация", "ИНН")
 * har bir avtoraqam Mintrans'dan so'raladi, amaldagi litsenziyadagi kompaniya
 * Excel'dagi bilan solishtiriladi; farq qilganlari auto_import_template
 * formatidagi Excel'ga yoziladi (config/operations.php → company-check).
 *
 * Mintrans Avtoraqam sahifasidan mustaqil: o'z jadvali (company_check_plates)
 * va fayllari (storage/app/company-check).
 */
class CompanyCheckController extends Controller
{
    public const OPERATION = 'company-check';

    /** "Natija" oynasi har 2 s so'raydi — butun log emas, oxirgi qismi */
    private const OUTPUT_TAIL_BYTES = 300_000;

    /** Ilovaning o'z chegarasi (validatsiya: max:10240) */
    private const MAX_UPLOAD_MB = 10;

    public function index(): View
    {
        return view('company-check.index', ['maxUploadMb' => self::uploadLimitMb()]);
    }

    public function start(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ], [
            'file.required' => 'Excel faylni tanlang.',
            'file.mimes' => 'Faqat .xlsx, .xls yoki .csv fayl.',
            'file.max' => 'Fayl 10 MB dan oshmasin.',
            'file.uploaded' => 'Fayl serverga yuklanmadi: hajmi serverning PHP chegarasidan katta (' . self::uploadLimitMb() . ' MB).',
        ]);

        $upload = $request->file('file');

        // kerakli ustunlar bo'lmasa — navbatga qo'ymasdan darhol aytamiz
        try {
            $columns = SourceFile::columns(SourceFile::header($upload->getRealPath()));
        } catch (Throwable) {
            $columns = ['plate' => null, 'company' => null];
        }

        if ($columns['plate'] === null || $columns['company'] === null) {
            return response()->json([
                'message' => 'Faylda kerakli ustunlar topilmadi.',
                'errors' => ['file' => ['Faylning 1-qatorida "Гос номер" va "Организация" sarlavhali ustunlar bo\'lishi kerak ("ИНН" — ixtiyoriy).']],
            ], 422);
        }

        // nom foydalanuvchidan emas — uuid + fayl mazmuniga qarab aniqlangan kengaytma
        $name = Str::uuid() . '.' . ($upload->guessExtension() ?: 'xlsx');
        $dir = storage_path('app/company-check/uploads');
        $upload->move($dir, $name);

        $originalName = mb_substr($upload->getClientOriginalName(), 0, 150);

        $run = Cache::lock('operations:run:' . self::OPERATION, 10)->block(5, function () use ($request, $dir, $name, $originalName) {
            if (JobRun::where('operation', self::OPERATION)->active()->exists()) {
                return null;
            }

            return JobRun::create([
                'operation' => self::OPERATION,
                'status' => JobRun::QUEUED,
                'user_id' => $request->user()->id,
                'params' => [
                    'file' => "{$dir}/{$name}",
                    'original_name' => $originalName,
                    'result' => storage_path('app/company-check/results/' . Str::uuid() . '.xlsx'),
                    'download_name' => $this->safeBaseName($originalName) . '_farqlar.xlsx',
                ],
            ]);
        });

        if (! $run) {
            @unlink("{$dir}/{$name}");

            return response()->json(['message' => 'Kompaniya tekshiruvi allaqachon ishlayapti — tugashini kuting.'], 409);
        }

        RunOperationJob::dispatch($run);

        return response()->json([
            'message' => 'Fayl qabul qilindi, tekshiruv navbatga qo\'shildi.',
            'run' => $this->present($run, []),
        ], 202);
    }

    /**
     * To'xtab qolgan ishni davom ettiradi: 1-bosqich tekshirilgan raqamlarni
     * qayta so'ramaydi (xato berganlarini qayta so'raydi), 2-bosqich qolgan
     * raqamlarni tekshiradi, 3-bosqich natija Excel'ini qaytadan yozadi.
     */
    public function resume(JobRun $run): JsonResponse
    {
        abort_unless($run->operation === self::OPERATION, 404);

        if (! $this->resumable($run)) {
            return response()->json(['message' => 'Bu ishni davom ettirib bo\'lmaydi: u tugallanmagan yoki yuklangan fayl topilmadi.'], 422);
        }

        $resumed = Cache::lock('operations:run:' . self::OPERATION, 10)->block(5, function () use ($run) {
            if (JobRun::where('operation', self::OPERATION)->active()->exists()) {
                return false;
            }

            $params = $run->params;
            $params['resume'] = true;
            unset($params['inn']);

            $run->appendOutput("\n— Davom ettirildi [" . now()->format('Y-m-d H:i:s') . "] —\n");
            $run->update(['status' => JobRun::QUEUED, 'params' => $params, 'finished_at' => null]);

            return true;
        });

        if (! $resumed) {
            return response()->json(['message' => 'Kompaniya tekshiruvi allaqachon ishlayapti — tugashini kuting.'], 409);
        }

        RunOperationJob::dispatch($run);

        return response()->json([
            'message' => "#{$run->id} davom ettirilmoqda: tekshirilmagan raqamlardan boshlanadi.",
            'run' => $this->present($run->fresh(), CompanyCheckPlate::countsFor([$run->id])[$run->id] ?? []),
        ], 202);
    }

    public function runs(): JsonResponse
    {
        $runs = JobRun::with('user:id,name')->where('operation', self::OPERATION)->latest('id')->limit(20)->get();
        $counts = CompanyCheckPlate::countsFor($runs->pluck('id')->all());

        return response()->json([
            'runs' => $runs->map(fn ($run) => $this->present($run, $counts[$run->id] ?? [])),
        ]);
    }

    public function show(JobRun $run): JsonResponse
    {
        abort_unless($run->operation === self::OPERATION, 404);

        return response()->json(
            $this->present($run, CompanyCheckPlate::countsFor([$run->id])[$run->id] ?? [])
            + ['output' => $run->outputTail(self::OUTPUT_TAIL_BYTES)]
        );
    }

    public function download(JobRun $run): BinaryFileResponse
    {
        abort_unless($run->operation === self::OPERATION, 404);

        $file = $run->params['result'] ?? null;
        abort_unless($file && is_file($file), 404, 'Natija fayli hali tayyor emas.');

        return response()->download($file, $run->params['download_name'] ?? basename($file));
    }

    public function ping(MintransClient $client): JsonResponse
    {
        return response()->json($client->ping());
    }

    private function present(JobRun $run, array $counts): array
    {
        $isActive = in_array($run->status, [JobRun::QUEUED, JobRun::RUNNING], true);
        $stale = $isActive && $run->updated_at?->lt(now()->subMinutes(JobRun::STALE_AFTER_MINUTES));
        $result = $run->params['result'] ?? null;

        return [
            'id' => $run->id,
            'file' => $run->params['original_name'] ?? '—',
            'status' => $stale ? 'stale' : $run->status,
            'active' => $isActive && ! $stale,
            'progress' => $run->params['progress'] ?? null,
            'inn' => $run->params['inn'] ?? null,
            'counts' => [
                'same' => ($counts[CompanyCheckPlate::SAME] ?? 0) + ($counts[CompanyCheckPlate::SAME_INN] ?? 0),
                'same_inn' => $counts[CompanyCheckPlate::SAME_INN] ?? 0,
                'different' => $counts[CompanyCheckPlate::DIFFERENT] ?? 0,
                'pending' => $counts[CompanyCheckPlate::PENDING] ?? 0,
                'not_found' => $counts[CompanyCheckPlate::NOT_FOUND] ?? 0,
                'no_active' => $counts[CompanyCheckPlate::NO_ACTIVE] ?? 0,
                'errors' => $counts[CompanyCheckPlate::ERROR] ?? 0,
            ],
            'downloadable' => ! $isActive && $result && is_file($result),
            'resumable' => $this->resumable($run),
            'user' => $run->user?->name,
            'created_at' => $run->created_at?->format('Y-m-d H:i:s'),
            'started_at' => $run->started_at?->format('Y-m-d H:i:s'),
            'finished_at' => $run->finished_at?->format('Y-m-d H:i:s'),
            'queued_seconds' => $run->status === JobRun::QUEUED ? (int) $run->created_at->diffInSeconds(now(), true) : null,
        ];
    }

    /** Xato bilan to'xtagan (yoki osilib qolgan) ish — yuklangan fayl joyida */
    private function resumable(JobRun $run): bool
    {
        $stale = in_array($run->status, [JobRun::QUEUED, JobRun::RUNNING], true)
            && $run->updated_at?->lt(now()->subMinutes(JobRun::STALE_AFTER_MINUTES));

        return ($run->status === JobRun::FAILED || $stale) && is_file($run->params['file'] ?? '');
    }

    /** Yuklab olinadigan fayl nomi uchun: "autos (5).xlsx" -> "autos_5" */
    private function safeBaseName(string $original): string
    {
        $base = preg_replace('/[^\p{L}\p{N}_-]+/u', '_', pathinfo($original, PATHINFO_FILENAME));

        return trim(mb_substr($base, 0, 100), '_') ?: 'natija';
    }

    /** Haqiqatda yuklash mumkin bo'lgan eng katta hajm (MB): ilova va PHP chegaralarining eng kichigi */
    private static function uploadLimitMb(): float
    {
        $limits = [self::MAX_UPLOAD_MB];

        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $value = trim((string) ini_get($key));
            $mb = (float) $value * match (strtoupper(substr($value, -1))) {
                'G' => 1024,
                'M' => 1,
                'K' => 1 / 1024,
                default => 1 / 1048576,
            };

            // 0 yoki bo'sh — PHP'da cheklov yo'q
            if ($mb > 0) {
                $limits[] = $mb;
            }
        }

        return round(min($limits), 1);
    }
}
