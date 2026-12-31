<?php

namespace App\Services\Stats;

use App\Models\Participant;
use App\Models\RideResult;
use App\Models\WeeklyPeriod;
use App\Services\Torcoins\TorcoinCalculator;
use App\Services\Weeks\WeekResolverService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Shared ranking queries used by both the Telegram bot commands and the
 * public site pages, so "who's in the lead" is computed in exactly one
 * place regardless of where it's displayed.
 */
class LeaderboardService
{
    /**
     * @return Collection<int, array{rank: int, participant: Participant, distance_km: float, rides_count: int}>
     */
    public function forPeriod(WeeklyPeriod $period, ?int $limit = null): Collection
    {
        return $this->aggregate(RideResult::where('weekly_period_id', $period->id), $limit);
    }

    /**
     * @return Collection<int, array{rank: int, participant: Participant, distance_km: float, rides_count: int}>
     */
    public function forYear(int $year, ?int $limit = null): Collection
    {
        return $this->aggregate($this->calendarRides()->where('calendar_year', (string) $year), $limit);
    }

    /** @return Collection<int, int> */
    public function availableYears(): Collection
    {
        return $this->calendarRides()->distinct()->pluck('calendar_year')
            ->map(fn ($year) => (int) $year)
            ->push(now(config('velotor.timezone'))->year)
            ->unique()->sortDesc()->values();
    }

    /**
     * ISO weeks may span two calendar years. Telegram submissions and imports
     * carry their local date. A manual correction only specifies a week, so
     * clamp its entry date to that week without changing the audit timestamp.
     */
    private function calendarRides(): Builder
    {
        $lastDay = RideResult::query()->getConnection()->getDriverName() === 'sqlite'
            ? "date(w.end_date, '-1 day')"
            : 'DATE_SUB(w.end_date, INTERVAL 1 DAY)';

        $rides = RideResult::query()
            ->join('weekly_periods as w', 'w.id', '=', 'ride_results.weekly_period_id')
            ->select('ride_results.participant_id', 'ride_results.distance_km')
            ->selectRaw("SUBSTR(CASE
                WHEN ride_results.source <> 'admin' OR ride_results.legacy_source IS NOT NULL THEN ride_results.created_at
                WHEN ride_results.created_at < w.start_date THEN w.start_date
                WHEN ride_results.created_at >= w.end_date THEN {$lastDay}
                ELSE ride_results.created_at
            END, 1, 4) AS calendar_year");

        return RideResult::query()->fromSub($rides, 'calendar_rides');
    }

    /**
     * @return Collection<int, array{rank: int, participant: Participant, distance_km: float, rides_count: int}>
     */
    public function allTime(?int $limit = null): Collection
    {
        return $this->aggregate(RideResult::query(), $limit);
    }

    public function rankOf(Collection $leaderboard, int $participantId): ?int
    {
        $row = $leaderboard->first(fn (array $row) => $row['participant']->id === $participantId);

        return $row['rank'] ?? null;
    }

    /**
     * Full stat block for a single participant, as shown in /me and on the
     * participant profile page.
     */
    public function participantSummary(Participant $participant, WeekResolverService $resolver): array
    {
        $activePeriod = $resolver->activePeriod();
        $previousPeriod = $resolver->previousPeriod($activePeriod);
        $currentYear = now(config('velotor.timezone'))->year;

        $currentWeekDistance = $this->participantDistanceInPeriod($participant, $activePeriod);
        $lastWeekDistance = $previousPeriod ? $this->participantDistanceInPeriod($participant, $previousPeriod) : 0.0;

        $allTimeDistance = (float) RideResult::where('participant_id', $participant->id)->sum('distance_km');

        $weekLeaderboard = $this->forPeriod($activePeriod);
        $yearLeaderboard = $this->forYear($currentYear);
        $yearRow = $yearLeaderboard->first(fn (array $row) => $row['participant']->id === $participant->id);
        $yearDistance = $yearRow['distance_km'] ?? 0.0;

        return [
            'active_period' => $activePeriod,
            'previous_period' => $previousPeriod,
            'current_week_distance' => $currentWeekDistance,
            'last_week_distance' => $lastWeekDistance,
            'year_distance' => $yearDistance,
            'all_time_distance' => $allTimeDistance,
            'torcoins_year' => TorcoinCalculator::balanceForParticipant($participant, $yearDistance, year: $currentYear),
            'torcoins_all_time' => TorcoinCalculator::balanceForParticipant($participant, $allTimeDistance),
            'rank_week' => $this->rankOf($weekLeaderboard, $participant->id),
            'rank_year' => $yearRow['rank'] ?? null,
        ];
    }

    public function participantDistanceInPeriod(Participant $participant, WeeklyPeriod $period): float
    {
        return (float) RideResult::where('participant_id', $participant->id)
            ->where('weekly_period_id', $period->id)
            ->sum('distance_km');
    }

    /**
     * @return Collection<int, array{rank: int, participant: Participant, distance_km: float, rides_count: int}>
     */
    private function aggregate(Builder $query, ?int $limit): Collection
    {
        $query = $query->selectRaw('participant_id, SUM(distance_km) as total_distance, COUNT(*) as rides_count')
            ->groupBy('participant_id')
            ->orderByDesc('total_distance')
            ->orderBy('participant_id');

        if ($limit) {
            $query->limit($limit);
        }

        $rows = $query->get();
        $participants = Participant::whereIn('id', $rows->pluck('participant_id'))->get()->keyBy('id');

        return $rows->values()->map(fn ($row, int $index) => [
            'rank' => $index + 1,
            'participant' => $participants[$row->participant_id],
            'distance_km' => (float) $row->total_distance,
            'rides_count' => (int) $row->rides_count,
        ]);
    }
}
