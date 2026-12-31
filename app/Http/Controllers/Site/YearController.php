<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Stats\LeaderboardService;
use App\Services\Torcoins\TorcoinCalculator;
use App\Support\Seo;
use Inertia\Inertia;
use Inertia\Response;

class YearController extends Controller
{
    public function show(LeaderboardService $leaderboard, ?int $year = null): Response
    {
        $year ??= now(config('velotor.timezone'))->year;
        $rows = $leaderboard->forYear($year);
        $totalDistance = round($rows->sum('distance_km'), 2);
        $bonuses = TorcoinCalculator::bonusesByParticipant(year: $year);

        return Inertia::render('Year/Show', [
            'year' => (int) $year,
            'availableYears' => $leaderboard->availableYears(),
            'totalDistance' => $totalDistance,
            'participantsCount' => $rows->count(),
            'totalTorcoins' => round(TorcoinCalculator::fromDistance($totalDistance) + $bonuses->sum(), 2),
            'rankings' => $rows->map(fn (array $row) => [
                'rank' => $row['rank'],
                'participant_id' => $row['participant']->id,
                'slug' => $row['participant']->slug,
                'avatar_url' => $row['participant']->avatar_url,
                'initials' => $row['participant']->initials(),
                'name' => $row['participant']->display_name,
                'distance_km' => $row['distance_km'],
                'rides_count' => $row['rides_count'],
                'torcoins' => round(TorcoinCalculator::fromDistance($row['distance_km']) + $bonuses->get($row['participant']->id, 0), 2),
            ]),
            'seo' => Seo::make(
                title: "Річний рейтинг {$year}",
                description: "Річний рейтинг велоклубу «ВелоТОР» за {$year} рік: загальний кілометраж, учасники та Torcoins.",
            ),
        ]);
    }
}
