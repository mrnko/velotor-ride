<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\RideResult;
use App\Models\TorcoinBonus;
use App\Models\User;
use App\Models\WeeklyPeriod;
use App\Services\Stats\LeaderboardService;
use App\Services\Weeks\WeekResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CalendarYearTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config([
            'velotor.timezone' => 'Europe/Kyiv',
            'services.telegram.bot_token' => 'test',
            'services.telegram.webhook_secret' => null,
        ]);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $this->travelTo(Carbon::parse('2026-12-31 23:59:59', 'Europe/Kyiv'));
    }

    private function telegram(string $text, int $id): void
    {
        $this->postJson(route('telegram.webhook'), [
            'update_id' => $id,
            'message' => [
                'message_id' => $id,
                'from' => ['id' => 111, 'first_name' => 'Олена'],
                'chat' => ['id' => -100123, 'type' => 'supergroup'],
                'date' => now()->timestamp,
                'text' => $text,
            ],
        ])->assertOk();
    }

    public function test_current_year_changes_at_kyiv_midnight_even_before_the_first_new_result(): void
    {
        $this->telegram('результат 25', 1);
        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('year', 2026)->where('totalDistance', 25));

        $this->travel(1)->second();

        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('year', 2027)->where('availableYears', [2027, 2026])
            ->where('totalDistance', 0)->where('participantsCount', 0)
            ->where('totalTorcoins', 0)->has('rankings', 0));
        $this->telegram('/year', 2);
        Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', 'Рейтинг 2027')
            && ! str_contains($request['text'], 'Олена'));

        $summary = app(LeaderboardService::class)->participantSummary(Participant::sole(), app(WeekResolverService::class));
        $this->assertSame(0.0, $summary['year_distance']);
        $this->assertSame(0.0, $summary['torcoins_year']);
        $this->assertNull($summary['rank_year']);
        $this->assertSame(25.0, $summary['current_week_distance']);
    }

    public function test_years_split_a_single_iso_week_without_resetting_its_bonus_or_lifetime_totals(): void
    {
        $this->telegram('результат 25', 1);
        $this->travel(1)->second();
        $this->telegram('результат 15,25', 2);

        $this->assertSame(1, TorcoinBonus::count());
        $this->assertSame(1, WeeklyPeriod::count());
        $this->get('/stat/weeks/2026/53')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('period.status', 'active')->where('weekRidesCount', 2)
            ->where('weekTotalDistance', 40.25)->where('weekTorcoins', 0.5));
        $this->get('/stat/weeks/2026')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('weeks.0.week_number', 53)->where('weeks.0.total_distance', 40.25)
            ->where('weeks.0.participants_count', 1));
        $this->get('/stat/year/2026')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('year', 2026)->where('totalDistance', 25)->where('participantsCount', 1)
            ->where('rankings.0.rides_count', 1)->where('rankings.0.torcoins', 0.35)
            ->where('totalTorcoins', 0.35));
        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('year', 2027)->where('totalDistance', 15.25)->where('participantsCount', 1)
            ->where('rankings.0.rides_count', 1)->where('rankings.0.torcoins', 0.15)
            ->where('totalTorcoins', 0.15));
        $this->telegram('/year', 3);
        Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', 'Рейтинг 2027')
            && str_contains($request['text'], 'Олена'));

        $summary = app(LeaderboardService::class)->participantSummary(Participant::sole(), app(WeekResolverService::class));
        $this->assertSame(15.25, $summary['year_distance']);
        $this->assertSame(1, $summary['rank_year']);
        $this->assertSame(0.15, $summary['torcoins_year']);
        $this->assertSame(40.25, $summary['current_week_distance']);
        $this->assertSame(40.25, $summary['all_time_distance']);
        $this->assertSame(0.5, $summary['torcoins_all_time']);
    }

    public function test_first_weekly_bonus_earned_in_january_belongs_to_the_new_calendar_year(): void
    {
        $this->travel(1)->second();
        $this->telegram('результат 25', 1);

        $this->assertSame(2026, WeeklyPeriod::sole()->year);
        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('year', 2027)->where('availableYears', [2027])
            ->where('totalTorcoins', 0.35)->where('rankings.0.torcoins', 0.35));
        $this->get('/stat/year/2026')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rankings', 0)->where('totalTorcoins', 0));
    }

    public function test_late_december_import_stays_in_its_calendar_year_when_iso_week_one_has_started(): void
    {
        $this->travelTo(Carbon::parse('2025-12-29 12:00', 'Europe/Kyiv'));
        $period = app(WeekResolverService::class)->activePeriod();
        $this->assertSame(2026, $period->year);
        $this->assertSame(1, $period->week_number);
        RideResult::factory()->create([
            'weekly_period_id' => $period->id,
            'distance_km' => 42.5,
            'source' => 'admin',
            'legacy_source' => 'legacy_ride_results',
            'legacy_id' => 10,
        ]);

        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('year', 2025)->where('availableYears', [2025])->where('totalDistance', 42.5));
        $this->travelTo(Carbon::parse('2026-01-01 00:00', 'Europe/Kyiv'));
        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('year', 2026)->where('availableYears', [2026, 2025])->has('rankings', 0));
    }

    public function test_manual_entry_for_a_closed_december_week_does_not_leak_into_january(): void
    {
        $this->travel(1)->second();
        $previous = WeeklyPeriod::factory()->create([
            'year' => 2026,
            'week_number' => 52,
            'start_date' => '2026-12-21',
            'end_date' => '2026-12-28',
        ]);
        $rider = Participant::factory()->create();
        $this->actingAs(User::factory()->create())->post(route('admin.ride-results.store'), [
            'participant_id' => $rider->id,
            'weekly_period_id' => $previous->id,
            'distance_km' => 17.5,
        ])->assertRedirect(route('admin.ride-results.index'));

        $this->assertSame('admin', RideResult::sole()->source);
        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('year', 2027)->where('availableYears', [2027, 2026])->has('rankings', 0));
        $this->get('/stat/year/2026')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('totalDistance', 17.5)->where('rankings.0.participant_id', $rider->id));
    }

    public function test_equal_yearly_distances_are_ordered_by_participant_id_before_limiting(): void
    {
        $period = app(WeekResolverService::class)->activePeriod();
        $first = Participant::factory()->create(['display_name' => 'Zoe']);
        $second = Participant::factory()->create(['display_name' => 'Anna']);
        foreach ([[$second, 30], [$first, 20], [$first, 10]] as [$rider, $km]) {
            RideResult::factory()->create([
                'weekly_period_id' => $period->id,
                'participant_id' => $rider->id,
                'distance_km' => $km,
            ]);
        }

        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('totalDistance', 60)->where('participantsCount', 2)
            ->where('rankings.0.participant_id', $first->id)->where('rankings.1.participant_id', $second->id));
        $winner = app(LeaderboardService::class)->forYear(2026, 1)->sole();
        $this->assertSame($first->id, $winner['participant']->id);
    }

    public function test_year_command_shows_twenty_leaders_but_site_includes_every_rider(): void
    {
        $period = app(WeekResolverService::class)->activePeriod();
        foreach (range(1, 21) as $km) {
            $rider = Participant::factory()->create(['display_name' => sprintf('Rider %02d', $km)]);
            RideResult::factory()->create([
                'weekly_period_id' => $period->id,
                'participant_id' => $rider->id,
                'distance_km' => $km,
            ]);
        }

        $this->telegram('/year', 1);
        Http::assertSent(fn ($request) => substr_count($request['text'] ?? '', 'Rider ') === 20
            && str_contains($request['text'], 'Rider 21')
            && str_contains($request['text'], 'Rider 02')
            && ! str_contains($request['text'], 'Rider 01'));
        $this->get('/stat/year')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('totalDistance', 231)->where('participantsCount', 21)
            ->has('rankings', 21)->where('rankings.20.name', 'Rider 01'));
    }
}
