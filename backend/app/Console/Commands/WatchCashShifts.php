<?php

namespace App\Console\Commands;

use App\Models\CashShift;
use App\Services\Cash\CashRegister;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cash:watch')]
#[Description('Remind cashiers to close their shift at closing time, and close the shifts left open when the day ended')]
class WatchCashShifts extends Command
{
    public function handle(CashRegister $register, WhatsAppClient $whatsApp): int
    {
        $today = CashRegister::local(now())->startOfDay();

        CashShift::query()->whereNull('closed_at')->with(['business', 'cashier', 'entries'])->each(function (CashShift $shift) use ($register, $whatsApp, $today): void {
            if (CashRegister::local($shift->opened_at)->startOfDay()->lt($today)) {
                $register->closeWithoutCount($shift);

                return;
            }

            if ($shift->reminded_at === null && $shift->cashier !== null && $shift->business->pastClosingTime()) {
                $shift->update(['reminded_at' => now()]);
                $bot = $shift->business->sender();
                $customer = $bot->customers()->firstOrCreate(['phone' => $shift->cashier->phone]);
                $whatsApp->sendText($bot, $customer, "{$shift->cashier->name}, ya es hora de cierre. No olvides tu corte: escribe corte.");
            }
        });

        return self::SUCCESS;
    }
}
