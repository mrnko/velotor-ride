<?php

namespace Tests\Unit\Services\Telegram;

use App\Models\Participant;
use App\Services\Telegram\YearSummaryMessage;
use Tests\TestCase;

class YearSummaryMessageTest extends TestCase
{
    public function test_greets_the_new_year_and_links_to_the_finished_year_with_club_totals_and_top_twenty(): void
    {
        $rows = collect(range(1, 21))->map(fn (int $rank) => $this->row($rank, "Учасник {$rank}", 1000 - $rank));
        $text = (new YearSummaryMessage)->format(2026, $rows, $rows->sum('distance_km'), 21, 1234);

        $this->assertStringContainsString('ВелоТОР, з Новим 2027 роком!', $text);
        $this->assertStringContainsString('Підсумки 2026 року', $text);
        $this->assertStringContainsString('20 769 км', $text);
        $this->assertStringContainsString('Учасників — 21 · Результатів — 1 234', $text);
        $this->assertStringContainsString('ТОП-20 за кілометражем', $text);
        $this->assertStringContainsString("🥇 Учасник 1 — 999 км\n🥈 Учасник 2 — 998 км\n🥉 Учасник 3 — 997 км", $text);
        $this->assertStringContainsString('20. Учасник 20 — 980 км', $text);
        $this->assertStringNotContainsString('Учасник 21', $text);
        $this->assertStringContainsString('href="'.route('stat.year.show', 2026).'"', $text);
    }

    public function test_keeps_small_rankings_accurate_and_escapes_telegram_html_in_names(): void
    {
        $rows = [
            $this->row(1, " <b>Леся</b>\n&   Оля ", 1234.5),
            $this->row(2, '  ', 1.01),
        ];
        $text = (new YearSummaryMessage)->format(2027, $rows, 1235.51, 2, 2);

        $this->assertStringContainsString('з Новим 2028 роком!', $text);
        $this->assertStringContainsString('1 235,51 км', $text);
        $this->assertStringContainsString('🥇 &lt;b&gt;Леся&lt;/b&gt; &amp; Оля — 1 234,5 км', $text);
        $this->assertStringContainsString('🥈 Учасник — 1,01 км', $text);
        $this->assertStringNotContainsString('ТОП-20', $text);
    }

    public function test_long_names_fit_in_one_message_without_cutting_off_places_or_the_greeting(): void
    {
        $rows = array_map(fn (int $rank) => $this->row($rank, str_repeat('🚴<&', 85), 12345.67), range(1, 20));
        $text = (new YearSummaryMessage)->format(2026, $rows, 246913.4, 20, 20);
        $visible = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');

        $this->assertLessThanOrEqual(4096, strlen(mb_convert_encoding($visible, 'UTF-16LE', 'UTF-8')) / 2);
        $this->assertSame(20, substr_count($text, '… — 12 345,67 км'));
        $this->assertStringContainsString('До зустрічі на виїздах!', $text);
    }

    public function test_empty_year_still_gets_a_greeting_without_an_empty_ranking(): void
    {
        $text = (new YearSummaryMessage)->format(2026, [], 0, 0, 0);

        $this->assertStringContainsString('з Новим 2027 роком!', $text);
        $this->assertStringContainsString('немає результатів', $text);
        $this->assertStringNotContainsString('🏆', $text);
        $this->assertStringNotContainsString('<a ', $text);
    }

    private function row(int $rank, string $name, float $km): array
    {
        return [
            'rank' => $rank,
            'participant' => new Participant(['display_name' => $name]),
            'distance_km' => $km,
            'rides_count' => 1,
        ];
    }
}
