<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * "Kompaniya tekshiruvi" ishidagi bitta avtoraqam: Excel'dagi kompaniya(lar)
 * va Mintrans'dagi amaldagi litsenziyalar solishtirilgan natija.
 */
class CompanyCheckPlate extends Model
{
    /** Nomi mos keldi — kompaniya o'zgarmagan */
    public const SAME = 'same';

    /** Nomi boshqacha yozilgan, lekin INN bir xil — kompaniya o'zgarmagan */
    public const SAME_INN = 'same_inn';

    /** Kompaniya farq qiladi — natija Excel'ining 1-varag'iga */
    public const DIFFERENT = 'different';

    /** Nomi mos kelmadi, orginfo.uz'dan INN olinishi kutilmoqda (2-bosqich) */
    public const PENDING = 'pending';

    /** Mintrans'da umuman yo'q */
    public const NOT_FOUND = 'not_found';

    /** Mintrans'da bor, lekin amaldagi litsenziyasi yo'q */
    public const NO_ACTIVE = 'no_active';

    /** Mintrans so'rovida xatolik */
    public const ERROR = 'error';

    /** Natija Excel'ining "Topilmadi" varag'iga tushadigan holatlar va sababi */
    public const MISSING_REASONS = [
        self::NOT_FOUND => 'Mintrans\'da topilmadi',
        self::NO_ACTIVE => 'Amaldagi litsenziyasi yo\'q',
        self::ERROR => 'Mintrans xatosi',
        self::PENDING => 'INN tekshirilmadi (orginfo.uz xatosi)',
    ];

    protected $fillable = ['job_run_id', 'plate', 'excel_companies', 'status', 'licenses', 'message'];

    protected function casts(): array
    {
        return ['excel_companies' => 'array', 'licenses' => 'array'];
    }

    /**
     * Ishlar bo'yicha holatlar soni.
     *
     * @param  list<int>  $runIds
     * @return array<int,array<string,int>> ish id => [holat => soni]
     */
    public static function countsFor(array $runIds): array
    {
        $counts = [];

        if (! $runIds) {
            return $counts;
        }

        static::whereIn('job_run_id', $runIds)
            ->selectRaw('job_run_id, status, count(*) as total')
            ->groupBy('job_run_id', 'status')
            ->get()
            ->each(function ($row) use (&$counts) {
                $counts[$row->job_run_id][$row->status] = (int) $row->total;
            });

        return $counts;
    }
}
