<?php

namespace App\Services\Telegram\Commands;

use Illuminate\Support\Str;

trait FormatsLeaderboard
{
    private function formatLeaderboard(iterable $rows, int $limit, bool $medals = false): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $rank = $row['rank'];
            $place = $medals ? ([1 => '🥇', 2 => '🥈', 3 => '🥉'][$rank] ?? "{$rank}.") : "{$rank}.";
            // Keep participant names on one line and fit 20 places in a single Telegram message.
            $name = Str::squish($row['participant']->display_name);
            $name = e(Str::limit($name !== '' ? $name : 'Учасник', 48, '…'));
            $lines[] = "{$place} {$name} — ".$this->distance($row['distance_km']);

            if (count($lines) >= $limit) {
                break;
            }
        }

        return $lines ? implode("\n", $lines) : 'Поки немає жодного результату.';
    }

    private function distance(float $km): string
    {
        return rtrim(rtrim(number_format($km, 2, ',', ' '), '0'), ',').' км';
    }
}
