<?php

namespace Tests\Feature;

use App\Jobs\RunOperationJob;
use App\Models\JobRun;
use App\Models\Setting;
use App\Models\User;
use App\Support\Checkpoints\CheckpointApi;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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
}
