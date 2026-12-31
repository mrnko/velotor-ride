<?php

namespace App\Services\Telegram\Commands;

use App\Models\Participant;
use App\Services\Stats\LeaderboardService;
use App\Services\Telegram\YearSummaryMessage;

class YearCommand implements TelegramCommand
{
    use FormatsLeaderboard;

    public function __construct(
        private readonly LeaderboardService $leaderboard,
    ) {}

    public function handle(Participant $participant): string
    {
        $year = now(config('velotor.timezone'))->year;
        $rows = $this->leaderboard->forYear($year, YearSummaryMessage::LIMIT);

        return implode("\n", [
            "📆 Рейтинг {$year} року",
            '',
            $this->formatLeaderboard($rows, YearSummaryMessage::LIMIT),
        ]);
    }
}
