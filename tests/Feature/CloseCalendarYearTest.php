<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\RideResult;
use App\Models\Setting;
use App\Models\WeeklyPeriod;
use App\Services\Weeks\WeekResolverService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloseCalendarYearTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'velotor.timezone' => 'Europe/Kyiv',
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.chat_id' => '-1001',
        ]);
        $this->travelTo(Carbon::parse('2026-12-31 23:59:59', 'Europe/Kyiv'));
    }

    public function test_scheduler_is_due_at_kyiv_midnight_without_disturbing_the_weekly_jobs(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $schedule = app(Schedule::class);
        $due = function (string $utc) use ($schedule): array {
            $this->travelTo(Carbon::parse($utc, 'UTC'));

            return $schedule->dueEvents($this->app)->map(function ($event) {
                preg_match('/(year:close|week:close|week:remind --hours=\d)/', $event->command, $match);

                return $match[0] ?? $event->command;
            })->values()->all();
        };

        $this->assertSame([], $due('2026-12-31 21:59:59'));
        $this->assertSame(['year:close'], $due('2026-12-31 22:00:00'));
        $this->assertSame([], $due('2026-12-31 22:01:00'));
        $this->assertSame(['year:close'], $due('2026-12-31 23:00:00'));
        $this->assertSame([], $due('2027-01-01 22:00:00'));
        $this->assertSame(['week:remind --hours=2'], $due('2027-01-03 20:00:00'));
        $this->assertSame(['week:remind --hours=1'], $due('2027-01-03 21:00:00'));
        $this->assertSame(['week:close'], $due('2027-01-03 22:00:00'));
        $this->assertEqualsCanonicalizing(['week:close', 'year:close'], $due('2028-12-31 22:00:00'));
    }

    public function test_preview_and_early_or_late_calls_do_not_send_or_record_a_report(): void
    {
        Http::fake();
        $this->artisan('year:close')->assertSuccessful();
        $this->artisan('year:close --year=2026')->assertExitCode(2);
        $this->artisan('year:close --preview')->expectsOutputToContain('Підсумки 2026 року')->assertSuccessful();
        $this->travel(1)->second();
        $this->artisan('year:close --preview --year=2026')->expectsOutputToContain('Підсумки 2026 року')->assertSuccessful();
        $this->travel(1)->day();
        $this->artisan('year:close')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertDatabaseCount('yearly_reports', 0);
        $this->assertDatabaseCount('weekly_periods', 0);
    }

    public function test_first_midnight_sends_only_december_results_once_and_monday_closes_the_full_week(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
        Setting::set('telegram_chat_id', '-1002');
        $week = app(WeekResolverService::class)->activePeriod();
        $rider = Participant::factory()->create(['display_name' => 'Іван & Оля']);
        RideResult::factory()->create(['weekly_period_id' => $week->id, 'participant_id' => $rider->id, 'distance_km' => 42.75]);
        $this->travel(1)->second();
        RideResult::factory()->create(['weekly_period_id' => $week->id, 'participant_id' => $rider->id, 'distance_km' => 13]);
        $this->artisan('year:close')->assertSuccessful();
        $this->artisan('year:close')->assertSuccessful();
        $this->travel(1)->hour();
        $this->artisan('year:close')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req['chat_id'] === '-1002'
            && $req['parse_mode'] === 'HTML'
            && str_contains($req['text'], 'з Новим 2027 роком!')
            && str_contains($req['text'], 'Іван &amp; Оля — 42,75 км')
            && str_contains($req['text'], '/stat/year/2026')
            && ! str_contains($req['text'], '55,75 км'));
        $this->assertDatabaseHas('yearly_reports', ['year' => 2026, 'status' => 'sent', 'telegram_message_id' => 42]);
        $this->assertDatabaseCount('yearly_reports', 1);
        $this->assertTrue($week->refresh()->isActive());
        $this->assertNull($week->report_sent_at);

        $this->travelTo(Carbon::parse('2027-01-04 00:00', 'Europe/Kyiv'));
        $this->artisan('week:close')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertEquals(55.75, $week->refresh()->total_distance);
        $this->assertSame(1, WeeklyPeriod::where('status', 'active')->sole()->week_number);
        $this->assertDatabaseHas('bot_reports', ['report_type' => 'weekly_close', 'status' => 'sent']);
    }

    public function test_explicit_rejection_allows_recovery_without_a_second_successful_send(): void
    {
        Http::fakeSequence()
            ->push(['ok' => false, 'description' => 'Too Many Requests'], 429)
            ->push(['ok' => true, 'result' => ['message_id' => 99]]);
        $this->travel(1)->second();
        $this->artisan('year:close')->assertFailed();
        $this->assertDatabaseHas('yearly_reports', ['year' => 2026, 'status' => 'failed', 'sent_at' => null]);
        $this->travel(1)->hour();
        $this->artisan('year:close')->assertSuccessful();
        $this->artisan('year:close')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('yearly_reports', 1);
        $this->assertDatabaseHas('yearly_reports', ['year' => 2026, 'status' => 'sent', 'telegram_message_id' => 99]);
    }

    public function test_no_blind_resend_when_telegram_delivery_is_uncertain(): void
    {
        Http::fake(['*' => Http::response('gateway timeout', 504)]);
        $this->travel(1)->second();
        $this->artisan('year:close')->assertFailed();
        $this->travel(1)->hour();
        $this->artisan('year:close')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('yearly_reports', ['year' => 2026, 'status' => 'unknown', 'sent_at' => null]);
    }

    public function test_failure_before_connecting_does_not_block_the_next_attempt(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new ConnectException('Could not resolve host', new Request('POST', '/'), null, ['errno' => 6]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 505]]);
        });
        $this->travel(1)->second();
        $this->artisan('year:close')->assertFailed();
        $this->assertDatabaseHas('yearly_reports', ['year' => 2026, 'status' => 'failed']);
        $this->travel(1)->hour();
        $this->artisan('year:close')->assertSuccessful();
        $this->assertDatabaseHas('yearly_reports', ['year' => 2026, 'status' => 'sent', 'telegram_message_id' => 505]);
    }
}
