<?php

namespace App\Services\Telegram;

use App\Models\Participant;
use App\Services\Telegram\Commands\FormatsLeaderboard;

class YearSummaryMessage
{
    use FormatsLeaderboard;

    public const LIMIT = 20;

    /**
     * @param  iterable<array{rank: int, participant: Participant, distance_km: float, rides_count: int}>  $leaders
     */
    public function format(int $year, iterable $leaders, float $totalKm, int $participants, int $rides): string
    {
        $newYear = $year + 1;
        $lines = [
            "🎄 <b>ВелоТОР, з Новим {$newYear} роком!</b>",
            '',
            "🚴 <b>Підсумки {$year} року</b>",
        ];

        if ($rides > 0) {
            $lines[] = 'Разом ми проїхали <b>'.$this->distance($totalKm).'</b>!';
            $lines[] = 'Учасників — '.number_format($participants, 0, ',', ' ').' · Результатів — '.number_format($rides, 0, ',', ' ');
            $lines[] = '';
            $lines[] = $participants >= self::LIMIT
                ? '🏆 <b>ТОП-'.self::LIMIT.' за кілометражем</b>'
                : '🏆 <b>Рейтинг за кілометражем</b>';

            $lines[] = $this->formatLeaderboard($leaders, self::LIMIT, medals: true);

            $url = e(route('stat.year.show', ['year' => $year]));
            $lines[] = '';
            $lines[] = "<a href=\"{$url}\">Повний рейтинг за {$year} рік</a>";
            $lines[] = '';
            $lines[] = 'Дякуємо за кожен кілометр і за кожне «Хто завтра катає?» у чаті 💙';
        } else {
            $lines[] = 'За цей рік у клубному заліку немає результатів. Хто відкриє рахунок у новому році?';
        }

        $lines[] = '';
        $lines[] = 'Бажаємо мирного року, попутного вітру й друзів, які завжди зачекають на вершині підйому. До зустрічі на виїздах! 🚲';

        return implode("\n", $lines);
    }
}
