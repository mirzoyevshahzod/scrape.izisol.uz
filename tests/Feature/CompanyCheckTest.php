<?php

namespace Tests\Feature;

use App\Jobs\RunOperationJob;
use App\Models\CompanyCheckPlate;
use App\Models\JobRun;
use App\Models\MintransFound;
use App\Models\MintransNotFound;
use App\Models\OrginfoInn;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CompanyCheckTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = ['ФИО водителя', 'Тел. номера водителя', 'Модель', 'Гос номер', 'Гос номер прицепа', 'Тип прицепа',
        'Создано пользователем', 'Организация', 'ИНН', 'Номер телефона директора', 'ID номер и серия'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Sleep::fake();
        $this->travelTo('2026-12-03 10:00:00');

        $this->dir = sys_get_temp_dir() . '/company-check-test-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*"));
        rmdir($this->dir);

        parent::tearDown();
    }

    /** autos.xlsx ko'rinishidagi fayl: [raqam, kompaniya, INN] qatorlari */
    private function autosFile(array $rows): string
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray(array_merge([self::HEADER], array_map(
            fn ($r) => ['DRIVER', '', 'DAF', $r[0], '501470BA', 'Тент', 'USER', $r[1], $r[2], '', ''],
            $rows
        )));
        $path = "{$this->dir}/autos-" . uniqid() . '.xlsx';
        (new Xlsx($book))->save($path);

        return $path;
    }

    /**
     * 50590HBA — nomi mos; 50858ACA — nomi boshqa, INN bir xil; 50720NBA — boshqa kompaniya;
     * 01A222MC — faqat ustidan chizilgan litsenziya; 01Z001ZZ — topilmadi; 75W606KA — server xatosi;
     * 10S208NB — Excel'da kompaniya "-".
     */
    private function fakeApis(): void
    {
        $license = fn ($plate, $company, $status = '<b>Действующий</b>') => ['license' => 'AT ' . $plate, 'plate' => $plate, 'company' => $company, 'status' => $status];

        Http::fake([
            'info.mintrans.uz/*' => function ($request) use ($license) {
                $html = fn (...$rows) => Http::response(['data' => MintransClientTest::html("Rusumi: DAF XF Yuk ko'tarish qobiliyati: 20.00", $rows)]);

                return match ($request['autoN']) {
                    '50590HBA' => $html($license('50590HBA', 'МЧЖ "IFTIHOR KIYIM SANOAT" MAS\'ULIYATI CHEKLANGAN JAMIYAT')),
                    '50858ACA' => $html($license('50858ACA', 'МЧЖ "ASAD TRANS" MAS\'ULIYATI CHEKLANGAN JAMIYAT')),
                    '50720NBA' => $html(
                        $license('50720NBA', 'МЧЖ "EURO LOGISTICA"', '<s><b>Действующий</b></s>'), // eski — hisobga olinmaydi
                        $license('50720NBA', 'МЧЖ "BAXT TRANSPORT"'),
                    ),
                    '01A222MC' => $html($license('01A222MC', 'МЧЖ "OLD"', '<s><b>Действующий</b></s>')),
                    '10S208NB' => $html($license('10S208NB', 'МЧЖ "BAXT TRANSPORT"')),
                    '75W606KA' => Http::response('down', 500),
                    default => Http::response(['data' => null, 'pdfUrl' => null]),
                };
            },
            'orginfo.uz/*' => function ($request) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

                return Http::response(OrginfoClientTest::page(match ($query['q']) {
                    'ASAD TRANS' => [['303462705', 'ASAD TRANS MCHJ']],
                    'BAXT TRANSPORT' => [['308413072', '"BAXT TRANSPORT" mas`uliyati cheklangan jamiyati']],
                    default => [],
                }));
            },
        ]);
    }

    private function newRun(): JobRun
    {
        return JobRun::create(['operation' => 'company-check', 'status' => JobRun::RUNNING, 'params' => []]);
    }

    private function user(array $permissions): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'guard_name' => 'web']);
        $role->syncPermissions($permissions);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_full_check_writes_only_different_companies_in_template_format(): void
    {
        $this->fakeApis();
        $run = $this->newRun();
        $input = $this->autosFile([
            ['50590HBA/', 'ООО "IFTIHOR KIYIM SANOAT"', '300687600'],
            ['50858ACA', 'ООО "ASAD TRANS SERVICE"', '303462705'],
            ['50720NBA', 'ООО "EURO LOGISTICA"', '310689086'],
            ['01A222MC', 'ООО "OLD"', '1'],
            ['01Z001ZZ', 'ООО "NOWHERE"', '2'],
            ['75W606KA', 'ООО "ERR"', '3'],
            ['10S208NB', '-', '308413072'],
            ['АН2074-2', 'Индивидуальный предприниматель Демко', '391908273'], // O'zbek raqami emas
        ]);
        $output = "{$this->dir}/result.xlsx";

        $this->artisan('company-check:mintrans', ['file' => $input, '--run' => $run->id])
            ->expectsOutputToContain('O\'zbekiston avtoraqamlari (noyob): 7 ta; raqami O\'zbekistonniki bo\'lmagan qatorlar: 1 ta')
            ->expectsOutputToContain('✅ [1/7] 50590HBA — kompaniya mos')
            ->expectsOutputToContain('🔎 [2/7] 50858ACA — nomi boshqa')
            ->expectsOutputToContain("❌ [4/7] 01A222MC — amaldagi litsenziyasi yo'q")
            ->expectsOutputToContain("❌ [5/7] 01Z001ZZ — Mintrans'da topilmadi")
            ->expectsOutputToContain('⚠️ [6/7] 75W606KA — xatolik')
            ->assertSuccessful();

        $this->artisan('company-check:inn', ['--run' => $run->id])
            ->expectsOutputToContain("INN bir xil (kompaniya o'sha): 1 · kompaniya farq qildi: 2")
            ->assertSuccessful();

        $this->artisan('company-check:export', ['--run' => $run->id, '--output' => $output])->assertSuccessful();

        $status = CompanyCheckPlate::where('job_run_id', $run->id)->pluck('status', 'plate')->all();
        $this->assertSame([
            '01A222MC' => 'no_active', '01Z001ZZ' => 'not_found', '10S208NB' => 'different', '50590HBA' => 'same',
            '50720NBA' => 'different', '50858ACA' => 'same_inn', '75W606KA' => 'error',
        ], collect($status)->sortKeys()->all());

        $book = IOFactory::load($output);
        $rows = $book->getSheet(0)->toArray(null, false, false, true);
        $this->assertSame(['Rusumi', "Yuk ko'tarish qobiliyati", 'Litsenziya varaqasi', 'Davlat raqami', 'Korxona nomi', 'Telefon raqami',
            'Faoliyat turi', 'Transport turi', 'Yuk turi', 'Berilgan sana', 'Amal qilish muddati', 'Holati', 'Hududiy boshqarma',
            'инн', 'Yangi telefon raqami'], array_values($rows[1]));
        $this->assertCount(3, $rows); // sarlavha + 50720NBA (faqat amaldagi litsenziya) + 10S208NB
        $this->assertSame(['50720NBA', 'OOO "BAXT TRANSPORT"', '308413072', 'Действующий', 'DAF XF'],
            [$rows[2]['D'], $rows[2]['E'], $rows[2]['N'], $rows[2]['L'], $rows[2]['A']]);
        $this->assertSame('10S208NB', $rows[3]['D']);
        $this->assertNull($rows[2]['O']);

        $missing = $book->getSheetByName('Topilmadi')->toArray(null, false, false, true);
        $this->assertSame(['01A222MC', 'ООО "OLD"', '1', 'Amaldagi litsenziyasi yo\'q'], [$missing[2]['A'], $missing[2]['B'], $missing[2]['C'], $missing[2]['D']]);
        $this->assertSame(['01Z001ZZ', "Mintrans'da topilmadi"], [$missing[3]['A'], $missing[3]['D']]);
        $this->assertSame(['75W606KA', 'Mintrans xatosi'], [$missing[4]['A'], $missing[4]['D']]);
        $this->assertCount(4, $missing);

        // Mintrans Avtoraqam sahifasining jadvallariga tegilmaydi
        $this->assertSame(0, MintransFound::count());
        $this->assertSame(0, MintransNotFound::count());
        $this->assertSame('303462705', OrginfoInn::where('name', 'OOO "ASAD TRANS"')->value('inn'));
    }

    public function test_plate_on_several_rows_matches_any_of_its_companies(): void
    {
        $this->fakeApis();
        $run = $this->newRun();
        $input = $this->autosFile([
            ['50720NBA', 'ООО "EURO LOGISTICA"', '310689086'],
            ['50720NBA', 'ООО "BAXT TRANSPORT"', '308413072'],
        ]);

        $this->artisan('company-check:mintrans', ['file' => $input, '--run' => $run->id])
            ->expectsOutputToContain('✅ [1/1] 50720NBA — kompaniya mos')
            ->assertSuccessful();
    }

    public function test_resume_skips_checked_plates_and_retries_errors(): void
    {
        $this->fakeApis();
        $run = $this->newRun();
        $input = $this->autosFile([
            ['50590HBA', 'ООО "IFTIHOR KIYIM SANOAT"', '300687600'],
            ['75W606KA', 'ООО "ERR"', '3'],
            ['01Z001ZZ', 'ООО "NOWHERE"', '2'],
        ]);
        CompanyCheckPlate::create(['job_run_id' => $run->id, 'plate' => '50590HBA', 'excel_companies' => [], 'status' => 'same']);
        CompanyCheckPlate::create(['job_run_id' => $run->id, 'plate' => '75W606KA', 'excel_companies' => [], 'status' => 'error']);

        $this->artisan('company-check:mintrans', ['file' => $input, '--run' => $run->id, '--resume' => true])
            ->expectsOutputToContain('allaqachon tekshirilgan 1 ta')
            ->expectsOutputToContain('⚠️ [2/3] 75W606KA — xatolik')
            ->expectsOutputToContain("❌ [3/3] 01Z001ZZ — Mintrans'da topilmadi")
            ->assertSuccessful();

        Http::assertNotSent(fn ($request) => ($request->data()['autoN'] ?? null) === '50590HBA');
    }

    public function test_orginfo_error_leaves_plate_pending_and_lists_it(): void
    {
        Http::fake([
            'info.mintrans.uz/*' => Http::response(['data' => MintransClientTest::html('Rusumi: DAF', [
                ['license' => 'AT 1', 'plate' => '50858ACA', 'company' => 'МЧЖ "ASAD TRANS"'],
            ])]),
            'orginfo.uz/*' => Http::response('down', 500),
        ]);
        $run = $this->newRun();

        $this->artisan('company-check:mintrans', ['file' => $this->autosFile([['50858ACA', 'ООО "ASAD"', '1']]), '--run' => $run->id])->assertSuccessful();
        $this->artisan('company-check:inn', ['--run' => $run->id])->assertFailed();
        $this->artisan('company-check:export', ['--run' => $run->id, '--output' => "{$this->dir}/r.xlsx"])->assertSuccessful();

        $this->assertSame('pending', CompanyCheckPlate::where('plate', '50858ACA')->value('status'));
        $missing = IOFactory::load("{$this->dir}/r.xlsx")->getSheetByName('Topilmadi')->toArray(null, false, false, true);
        $this->assertSame('INN tekshirilmadi (orginfo.uz xatosi)', $missing[2]['D']);
    }

    public function test_requires_plate_and_company_columns(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([['Avtoraqam'], ['01A222MC']]);
        (new Xlsx($book))->save($path = "{$this->dir}/bad.xlsx");

        $this->artisan('company-check:mintrans', ['file' => $path, '--run' => $this->newRun()->id])
            ->expectsOutputToContain('"Гос номер" va "Организация"')
            ->assertFailed();
    }

    // --- sahifa ---

    public function test_page_needs_permission(): void
    {
        $this->actingAs($this->user([]))->get('/company-check')->assertForbidden();
        $this->actingAs($this->user(['page.mintrans-auto']))->get('/company-check')->assertForbidden();
        $this->actingAs($this->user(['page.company-check']))->get('/company-check')->assertOk()->assertSee('Kompaniya tekshiruvi');
    }

    public function test_upload_queues_the_check(): void
    {
        Queue::fake();
        $user = $this->user(['page.company-check']);
        $file = new UploadedFile($this->autosFile([['50590HBA', 'ООО "X"', '1']]), 'autos (5).xlsx', null, null, true);

        $response = $this->actingAs($user)->post('/company-check/start', ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(202);

        $run = JobRun::find($response->json('run.id'));
        $this->assertSame('company-check', $run->operation);
        $this->assertSame('autos_5_farqlar.xlsx', $run->params['download_name']);
        Queue::assertPushed(RunOperationJob::class);

        $commands = array_column(RunOperationJob::commandsFor($run), 0);
        $this->assertSame(['company-check:mintrans', 'company-check:inn', 'company-check:export'], $commands);

        // bir vaqtda faqat bitta
        $this->actingAs($user)->post('/company-check/start', ['file' => new UploadedFile($this->autosFile([]), 'a.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertStatus(409);

        @unlink($run->params['file']);
    }

    public function test_upload_without_required_columns_is_rejected(): void
    {
        Queue::fake();
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([['Avtoraqam'], ['01A222MC']]);
        (new Xlsx($book))->save($path = "{$this->dir}/bad.xlsx");

        $this->actingAs($this->user(['page.company-check']))
            ->post('/company-check/start', ['file' => new UploadedFile($path, 'bad.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');

        Queue::assertNothingPushed();
    }
}
