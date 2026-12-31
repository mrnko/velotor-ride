<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\Stats\LeaderboardService;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\YearSummaryMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

class CloseCalendarYear extends Command
{
    protected $signature = 'year:close
        {--preview : Print the report without sending or recording it}
        {--year= : Calendar year to preview, defaults to the current year}';

    protected $description = 'Send the previous calendar year’s club results once on January 1';

    public function handle(LeaderboardService $leaderboard, YearSummaryMessage $message, TelegramClient $telegram): int
    {
        $now = now(config('velotor.timezone'));
        $preview = $this->option('preview');
        $requested = $this->option('year');

        if ($requested !== null && (! $preview || ! preg_match('/^[1-9]\d{3}$/', $requested))) {
            $this->error('Use --year=YYYY only together with --preview.');

            return self::INVALID;
        }

        if (! $preview && $now->format('m-d') !== '01-01') {
            $this->info('Annual reports are sent only on January 1 in the club time zone.');

            return self::SUCCESS;
        }

        $year = $preview ? (int) ($requested ?? $now->year) : $now->year - 1;
        $report = DB::table('yearly_reports')->where('year', $year);

        if (! $preview && (clone $report)->where('status', 'sent')->exists()) {
            $this->info("The report for {$year} has already been sent.");

            return self::SUCCESS;
        }

        $rows = $leaderboard->forYear($year);
        $text = $message->format($year, $rows, $rows->sum('distance_km'), $rows->count(), $rows->sum('rides_count'));

        if ($preview) {
            $this->output->writeln($text, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $chatId = Setting::get('telegram_chat_id') ?: config('services.telegram.chat_id');
        if (! $chatId || ! config('services.telegram.bot_token')) {
            $this->error('Telegram chat or token is not configured.');

            return self::FAILURE;
        }

        // Claim the unique year before contacting Telegram. A process crash after
        // sending cannot roll this back and cause another greeting on the next run.
        $payload = ['chat_id' => (string) $chatId, 'content' => $text, 'updated_at' => $now];
        DB::table('yearly_reports')->insertOrIgnore([
            ...$payload, 'year' => $year, 'created_at' => $now, 'status' => 'pending',
        ]);
        $claimed = (clone $report)->whereIn('status', ['pending', 'failed'])
            ->update([...$payload, 'status' => 'sending', 'error_message' => null]);

        if (! $claimed) {
            $this->warn("Report for {$year} already claimed. Check its delivery status before retrying.");

            return self::SUCCESS;
        }

        $result = $telegram->sendMessage((string) $chatId, $text, ['link_preview_options' => ['is_disabled' => true]]);
        $status = $result['ok'] ? 'sent' : (($result['uncertain'] ?? false) ? 'unknown' : 'failed');
        $report->update([
            'status' => $status,
            'telegram_message_id' => $result['message_id'],
            'error_message' => $result['error'],
            'sent_at' => $result['ok'] ? now() : null,
            'updated_at' => now(),
        ]);

        if (! $result['ok']) {
            $this->error("Telegram delivery for {$year}: {$status}.");

            return self::FAILURE;
        }

        $this->info("Sent the club results for {$year}.");

        return self::SUCCESS;
    }
}
