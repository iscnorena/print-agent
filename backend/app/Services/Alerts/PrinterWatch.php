<?php

namespace App\Services\Alerts;

use App\Enums\PrinterProblem;
use App\Enums\PrintJobStatus;
use App\Models\Printer;
use App\Models\PrintJob;
use Carbon\CarbonInterface;

/**
 * Looks at each printer every minute and tells the shop's phones once when it
 * stops working (after it has lasted a couple of minutes, so a blip says nothing)
 * and once when it works again. Only within the shop's alert hours: a printer
 * left off overnight is reported when the shop opens.
 */
class PrinterWatch
{
    /** Minutes a problem must last before anyone is told. */
    public const CONFIRM_MINUTES = 2;

    /** Minutes a job may wait in the printer's queue before it counts as stuck (the agent asks every 5 s). */
    public const STUCK_MINUTES = 4;

    public function __construct(private TelegramClient $telegram) {}

    /**
     * What is wrong with the printer right now, or null.
     */
    public static function problem(Printer $printer, ?CarbonInterface $now = null): ?PrinterProblem
    {
        $now ??= now();

        if ($printer->last_seen_at === null) {
            return null; // Never installed yet: nothing to warn about.
        }
        if (! $printer->isOnline()) {
            return PrinterProblem::AgentOffline;
        }
        if ($problem = PrinterProblem::fromAgentState($printer->printer_state)) {
            return $problem;
        }

        $stuck = PrintJob::query()->whereBelongsTo($printer)->where('status', PrintJobStatus::Queued)
            ->where('queued_at', '<=', $now->copy()->subMinutes(self::STUCK_MINUTES))->exists();

        return $stuck ? PrinterProblem::Stuck : null;
    }

    public function check(Printer $printer, ?CarbonInterface $now = null): void
    {
        $now ??= now();
        $problem = self::problem($printer, $now);

        if ($problem?->value !== $printer->problem) {
            $printer->forceFill(['problem' => $problem?->value, 'problem_since' => $now])->save();
        }
        if ($problem?->value === $printer->notified_problem) {
            return;
        }

        $business = $printer->location->business;
        $lasting = $problem === null || $printer->problem_since->lte($now->copy()->subMinutes(self::CONFIRM_MINUTES));
        if (! $lasting) {
            return;
        }

        // Out of hours: a recovery is noted without a message; a problem waits for the morning.
        if ($business->alertsOpen($now)) {
            $this->tell($business, $problem === null
                ? "✅ {$business->name}: la {$printer->name} ya funciona otra vez."
                : "⚠️ {$business->name}: ".$problem->message($printer->name, $printer->printer_detail).self::waiting($printer));
        } elseif ($problem !== null) {
            return;
        }

        $printer->forceFill(['notified_problem' => $problem?->value])->save();
    }

    /**
     * A job the agent could not print: the operator is there, so it is told at any hour.
     */
    public function jobFailed(PrintJob $job): void
    {
        $business = $job->location->business;
        $what = $job->folio ? "el folio #{$job->folio}" : 'un trabajo';
        $this->tell($business, "❌ {$business->name}: no se imprimió {$what} ({$job->original_name})".($job->error_message ? ": {$job->error_message}" : '.'));
    }

    private function tell($business, string $text): void
    {
        foreach ($business->telegram_chat_ids ?? [] as $chat) {
            $this->telegram->send($chat, $text);
        }
    }

    private static function waiting(Printer $printer): string
    {
        $count = PrintJob::query()->whereBelongsTo($printer)->whereIn('status', [PrintJobStatus::Queued, PrintJobStatus::Printing])->count();

        return match ($count) {
            0 => '',
            1 => ' Hay 1 trabajo esperando.',
            default => " Hay {$count} trabajos esperando.",
        };
    }
}
