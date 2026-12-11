<?php

namespace Tests\Feature;

use App\Http\Controllers\API\BelarusQueueController;
use App\Jobs\RunOperationJob;
use App\Models\JobRun;
use App\Models\Setting;
use App\Models\User;
use App\Support\Checkpoints\CheckpointApi;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CheckpointSendTest extends TestCase
{
    use RefreshDatabase;

    private const TURKEY = 'www.hopatirparki.com/*';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Sleep::fake();
        config(['services.checkpoint_scraper.api_key' => 'secret-key', 'services.checkpoint_scraper.url' => null]);
    }

    private function user(bool $allowed = true): User
    {
        $user = User::factory()->create();

        if ($allowed) {
            $role = Role::firstOrCreate(['name' => 'sender', 'guard_name' => 'web']);
            $role->givePermissionTo('page.checkpoint-send');
            $user->assignRole($role);
        }

        return $user;
    }

    private function turkeyPage(): string
    {
        return '<table id="myTable"><tbody>'
            . '<tr><td>1</td><td>x</td><td>34abc123 (TR)</td><td>2026-12-09 08:30</td><td>Hopa</td></tr>'
            . '<tr><td>2</td><td>x</td><td>06XYZ99</td><td>2026-12-09 09:15</td><td>Hopa</td></tr>'
            . '</tbody></table>';
    }

    public function test_normalize_keeps_only_scheme_and_host(): void
    {
        $this->assertSame('https://abcd-1-2-3-4.ngrok-free.app', CheckpointApi::normalize('abcd-1-2-3-4.ngrok-free.app'));
        $this->assertSame('https://abcd.ngrok-free.app', CheckpointApi::normalize(' https://ABCD.ngrok-free.app/ '));
        $this->assertSame('https://abcd.ngrok-free.app', CheckpointApi::normalize('https://abcd.ngrok-free.app/api/checkpoints/queue-records'));
        $this->assertSame('http://localhost:8000', CheckpointApi::normalize('http://localhost:8000'));
        $this->assertNull(CheckpointApi::normalize(''));
        $this->assertNull(CheckpointApi::normalize('ftp://abcd.ngrok-free.app'));
        $this->assertNull(CheckpointApi::normalize('not a url'));
        $this->assertNull(CheckpointApi::normalize('https://user:pass@abcd.ngrok-free.app'));
    }

    public function test_page_requires_permission(): void
    {
        $this->actingAs($this->user(false))->get(route('checkpoint-send.index'))->assertForbidden();
        $this->actingAs($this->user())->get(route('checkpoint-send.index'))->assertOk()->assertSee('Barcha scraping');
    }

    public function test_save_url_stores_normalized_domain(): void
    {
        $this->actingAs($this->user())
            ->postJson(route('checkpoint-send.url'), ['url' => 'abcd.ngrok-free.app/'])
            ->assertOk()
            ->assertJson(['url' => 'https://abcd.ngrok-free.app', 'endpoint' => 'https://abcd.ngrok-free.app/api/checkpoints/queue-records']);

        $this->assertSame('https://abcd.ngrok-free.app', CheckpointApi::baseUrl());

        $this->actingAs($this->user())
            ->postJson(route('checkpoint-send.url'), ['url' => 'nonsense'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('url');
    }

    public function test_start_saves_url_and_queues_all_scrapers_with_it(): void
    {
        Queue::fake();

        $this->actingAs($this->user())
            ->postJson(route('checkpoint-send.start'), ['url' => 'https://new.ngrok-free.app'])
            ->assertStatus(202);

        $run = JobRun::sole();
        $this->assertSame(['url' => 'https://new.ngrok-free.app'], $run->params);
        $this->assertSame('https://new.ngrok-free.app', Setting::get(CheckpointApi::SETTING));
        Queue::assertPushed(RunOperationJob::class);

        $this->assertSame([
            ['qozoq:scrape', ['--api-url' => 'https://new.ngrok-free.app']],
            ['scrape:belarus-queue', ['--api-url' => 'https://new.ngrok-free.app']],
            ['scrape:zitic-command', ['--api-url' => 'https://new.ngrok-free.app']],
            ['scrape:turkey-command', ['--api-url' => 'https://new.ngrok-free.app']],
        ], RunOperationJob::commandsFor($run));

        // ikkinchi marta bosilsa — navbatga qo'shilmaydi
        $this->actingAs($this->user())
            ->postJson(route('checkpoint-send.start'), ['url' => 'https://new.ngrok-free.app'])
            ->assertStatus(409);
    }

    public function test_command_sends_records_to_saved_url_with_api_key(): void
    {
        Setting::put(CheckpointApi::SETTING, 'https://saved.ngrok-free.app');

        Http::fake([
            self::TURKEY => Http::response($this->turkeyPage()),
            'saved.ngrok-free.app/*' => Http::response(['written' => 2]),
        ]);

        $this->artisan('scrape:turkey-command')->assertSuccessful();

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://saved.ngrok-free.app/api/checkpoints/queue-records'
                && $request->header('X-API-KEY') === ['secret-key']
                && $request->hasHeader('ngrok-skip-browser-warning')
                && array_column($request['records'], 'plate_number') === ['34ABC123', '06XYZ99'];
        });
    }

    public function test_api_url_option_overrides_saved_url(): void
    {
        Setting::put(CheckpointApi::SETTING, 'https://saved.ngrok-free.app');

        Http::fake([
            self::TURKEY => Http::response($this->turkeyPage()),
            '*' => Http::response(['written' => 2]),
        ]);

        $this->artisan('scrape:turkey-command', ['--api-url' => 'https://other.ngrok-free.app'])->assertSuccessful();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://other.ngrok-free.app/'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'saved.ngrok-free.app'));
    }

    public function test_command_fails_without_url_or_when_api_rejects(): void
    {
        Http::fake([
            self::TURKEY => Http::response($this->turkeyPage()),
            'offline.ngrok-free.app/*' => Http::response('Tunnel not found', 404, ['ngrok-error-code' => 'ERR_NGROK_3200']),
        ]);

        $this->artisan('scrape:turkey-command')->assertFailed();
        Http::assertNothingSent();

        $this->artisan('scrape:turkey-command', ['--api-url' => 'https://offline.ngrok-free.app'])
            ->expectsOutputToContain('ERR_NGROK_3200')
            ->assertFailed();
    }

    public function test_ping_reports_offline_tunnel_and_bad_key(): void
    {
        Http::fake([
            'offline.ngrok-free.app/*' => Http::response('', 404, ['ngrok-error-code' => 'ERR_NGROK_3200']),
            'badkey.ngrok-free.app/*' => Http::response(['message' => 'Unauthorized'], 401),
            'ok.ngrok-free.app/*' => Http::response(['message' => 'The records field is required.'], 422),
        ]);

        $user = $this->user();

        $this->actingAs($user)->postJson(route('checkpoint-send.ping'), ['url' => 'offline.ngrok-free.app'])
            ->assertOk()->assertJson(['ok' => false])->assertJsonFragment(['status' => 404]);
        $this->actingAs($user)->postJson(route('checkpoint-send.ping'), ['url' => 'badkey.ngrok-free.app'])
            ->assertOk()->assertJson(['ok' => false, 'status' => 401]);
        $this->actingAs($user)->postJson(route('checkpoint-send.ping'), ['url' => 'ok.ngrok-free.app'])
            ->assertOk()->assertJson(['ok' => true, 'status' => 422]);
    }

    public function test_runs_show_per_scraper_state_from_output(): void
    {
        $run = JobRun::create([
            'operation' => 'checkpoint-send',
            'status' => JobRun::FAILED,
            'params' => ['url' => 'https://x.ngrok-free.app'],
            'output' => "\n▶ php artisan qozoq:scrape --api-url=https://x.ngrok-free.app  [10:00:00]\nok\n✔ tugadi (kod 0)  [10:05:00]\n"
                . "\n▶ php artisan scrape:belarus-queue --api-url=https://x.ngrok-free.app  [10:05:00]\n✖ tugadi (kod 1)  [10:05:10]\n"
                . "\n▶ php artisan scrape:zitic-command --api-url=https://x.ngrok-free.app  [10:05:10]\n✔ tugadi (kod 0)  [10:05:20]\n"
                . "\n▶ php artisan scrape:turkey-command --api-url=https://x.ngrok-free.app  [10:05:20]\n",
        ]);

        $this->actingAs($this->user())->getJson(route('checkpoint-send.show', $run))
            ->assertOk()
            ->assertJsonPath('steps', [
                ['label' => 'Qozoq (Qoldau)', 'state' => 'ok'],
                ['label' => 'Belarus', 'state' => 'failed'],
                ['label' => 'Zitic', 'state' => 'ok'],
                ['label' => 'Turkiya', 'state' => 'failed'],
            ]);
    }

    public function test_auto_send_posts_to_izitruck_with_its_own_key_and_records_run(): void
    {
        Setting::put(CheckpointApi::AUTO_KEY, 'izitruck-key');

        Http::fake([
            self::TURKEY => Http::response($this->turkeyPage()),
            'izitruck.uz/*' => Http::response(['written' => 2]),
            '*' => Http::response('', 500),
        ]);

        // faqat Turkiya — qolganlari bu testga kerak emas
        config(['operations.operations.checkpoint-send.commands' => [['scrape:turkey-command', ['--api-url' => '{url}']]]]);

        $this->artisan('checkpoint:auto-send')->assertSuccessful();

        $run = JobRun::sole();
        $this->assertSame(['url' => 'https://izitruck.uz', 'auto' => true], $run->params);
        $this->assertSame(JobRun::SUCCESS, $run->status);
        $this->assertStringNotContainsString('izitruck-key', $run->output);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://izitruck.uz/api/checkpoints/queue-records'
            && $request->header('X-API-KEY') === ['izitruck-key']);
    }

    public function test_auto_send_does_nothing_when_disabled_or_already_running(): void
    {
        Http::fake();

        Setting::put(CheckpointApi::AUTO_ENABLED, '0');
        $this->artisan('checkpoint:auto-send')->assertSuccessful();
        $this->assertSame(0, JobRun::count());

        Setting::put(CheckpointApi::AUTO_ENABLED, '1');
        JobRun::create(['operation' => 'checkpoint-send', 'status' => JobRun::RUNNING, 'params' => ['url' => 'https://x.ngrok-free.app']]);
        $this->artisan('checkpoint:auto-send')->assertSuccessful();
        $this->assertSame(1, JobRun::count());
        Http::assertNothingSent();
    }

    public function test_manual_urls_keep_the_env_key(): void
    {
        Setting::put(CheckpointApi::AUTO_KEY, 'izitruck-key');

        $this->assertSame('izitruck-key', CheckpointApi::apiKeyFor('https://izitruck.uz'));
        $this->assertSame('secret-key', CheckpointApi::apiKeyFor('https://abcd.ngrok-free.app'));
    }

    public function test_save_auto_settings_never_returns_the_key(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson(route('checkpoint-send.auto'), ['url' => 'izitruck.uz', 'key' => 'abcdef123456', 'enabled' => false])
            ->assertOk()
            ->assertJsonPath('auto.key_hint', '…3456')
            ->assertJsonPath('auto.enabled', false)
            ->assertDontSee('abcdef123456');

        $this->assertSame('abcdef123456', CheckpointApi::autoKey());
        $this->assertFalse(CheckpointApi::autoEnabled());

        // bo'sh kalit — saqlangani o'zgarmaydi; clear_key — o'chiriladi
        $this->actingAs($user)->postJson(route('checkpoint-send.auto'), ['url' => 'izitruck.uz', 'key' => '', 'enabled' => true])->assertOk();
        $this->assertSame('abcdef123456', CheckpointApi::autoKey());

        $this->actingAs($user)->postJson(route('checkpoint-send.auto'), ['url' => 'izitruck.uz', 'clear_key' => true, 'enabled' => true])->assertOk();
        $this->assertNull(CheckpointApi::autoKey());

        $this->actingAs($user)->get(route('checkpoint-send.index'))->assertOk()->assertSee('https://izitruck.uz');
    }

    public function test_belarus_uses_fresh_browser_data_when_direct_api_is_empty(): void
    {
        $this->travelTo('2026-12-11 10:00:00');

        // autos — eski (migratsiyasiz) jadval, prod'da bor
        Schema::create('autos', function (Blueprint $table) {
            $table->id();
            $table->string('state_number');
            $table->string('company_name')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
        });

        $queue = fn (string $id) => [
            'info' => ['id' => $id],
            'truckLiveQueue' => [
                ['regnum' => '01A123BC', 'status' => 2, 'registration_date' => '2026-12-11 08:15:00'],
                ['regnum' => '40B555CD', 'status' => 1, 'registration_date' => '2026-12-11 08:20:00'],
            ],
        ];

        Cache::put(BelarusQueueController::LATEST_KEY . 'benyakoni', [
            'received_at' => now()->subMinutes(20)->getTimestamp(),
            'data' => $queue('53d94097-2b34-11ec-8467-ac1f6bf889c0'),
        ]);
        // eskirgan — yuborilmaydi
        Cache::put(BelarusQueueController::LATEST_KEY . 'kamennii-log', [
            'received_at' => now()->subHours(2)->getTimestamp(),
            'data' => $queue('b60677d4-8a00-4f93-a781-e129e1692a03'),
        ]);

        Http::fake([
            'belarusborder.by/*' => Http::response(['info' => [], 'truckLiveQueue' => []]),
            'izitruck.uz/*' => Http::response(['written' => 1]),
        ]);

        $this->artisan('scrape:belarus-queue', ['--api-url' => 'https://izitruck.uz'])->assertSuccessful();

        $sent = Http::recorded(fn (Request $request) => str_contains($request->url(), 'izitruck.uz'))->values();
        $this->assertCount(1, $sent);
        $this->assertSame(['01A123BC'], array_column($sent[0][0]['records'], 'plate_number'));
        $this->assertSame('53d94097-2b34-11ec-8467-ac1f6bf889c0', $sent[0][0]['records'][0]['checkpoint_external_id']);
    }

    public function test_belarus_fails_when_no_zone_has_data(): void
    {
        Http::fake(['belarusborder.by/*' => Http::response(['info' => [], 'truckLiveQueue' => []])]);

        $this->artisan('scrape:belarus-queue', ['--api-url' => 'https://izitruck.uz'])->assertFailed();
    }
}
