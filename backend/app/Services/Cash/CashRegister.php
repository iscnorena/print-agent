<?php

namespace App\Services\Cash;

use App\Enums\CashEntryKind;
use App\Models\Cashier;
use App\Models\CashShift;
use App\Services\Alerts\TelegramClient;
use App\Services\Orders\OrderQuote;
use App\Support\OpeningHours;
use Carbon\CarbonInterface;

/**
 * The cashiers' shifts: open, close with the count, or closed by the system at the
 * end of the day. The shop learns each close by Telegram; the cashier never sees
 * what the drawer should hold.
 */
class CashRegister
{
    public function __construct(private TelegramClient $telegram) {}

    public function open(Cashier $cashier, float $amount): CashShift
    {
        return $cashier->shifts()->create([
            'business_id' => $cashier->business_id,
            'cashier_name' => $cashier->name,
            'opening_amount' => $amount,
            'opened_at' => now(),
        ]);
    }

    public function close(CashShift $shift, float $counted): void
    {
        $shift->update(['closed_at' => now(), 'counted_amount' => $counted, 'counting_at' => null]);
        $this->tell($shift, self::summary($shift->fresh(['entries', 'business'])));
    }

    /**
     * The cashier typed the wrong count: the shift waits for it again, and the shop knows what it said before.
     */
    public function recount(CashShift $shift): void
    {
        $before = $shift->counted_amount;
        $shift->update(['closed_at' => null, 'counted_amount' => null, 'counting_at' => now()]);
        $this->tell($shift, "{$shift->cashier_name} va a corregir el conteo de su corte. Había puesto ".OrderQuote::money($before).'.');
    }

    /**
     * A shift still open when its day ended: closed at midnight, marked, and the shop is told.
     */
    public function closeWithoutCount(CashShift $shift): void
    {
        $shift->update([
            'closed_at' => self::local($shift->opened_at)->endOfDay()->utc(),
            'closed_without_count' => true,
        ]);
        $this->tell($shift, self::summary($shift->fresh(['entries', 'business'])));
    }

    /**
     * The close as the shop reads it by Telegram.
     */
    public static function summary(CashShift $shift): string
    {
        $money = OrderQuote::money(...);
        $sales = $shift->counting(CashEntryKind::Sale);
        $refunds = $shift->counting(CashEntryKind::Refund);
        $payments = $shift->counting(CashEntryKind::Payment);
        $voided = $shift->entries->whereNotNull('voided_at');

        $lines = [
            $shift->closed_without_count ? "⚠️ Turno sin corte · {$shift->cashier_name}" : "Corte de caja · {$shift->cashier_name}",
            $shift->business->name.' · '.self::local($shift->opened_at)->translatedFormat('l j \d\e F').', '.self::time($shift->opened_at)
                .($shift->closed_without_count ? ', sin cerrar' : ' a '.self::time($shift->closed_at)),
            '',
            'Caja inicial: '.$money($shift->opening_amount),
            'Ventas: '.self::count($sales->count(), 'venta', 'ventas').', '.$money($shift->total(CashEntryKind::Sale)),
        ];
        if ($refunds->isNotEmpty()) {
            $lines[] = 'Devoluciones: −'.$money($shift->total(CashEntryKind::Refund));
        }
        foreach ($payments as $payment) {
            $lines[] = 'Pago: −'.$money($payment->amount).($payment->note !== null ? " ({$payment->note})" : '');
        }
        if ($voided->isNotEmpty()) {
            $lines[] = 'Borradas: '.self::count($voided->count(), 'venta', 'ventas').', '.$money((float) $voided->sum('amount'));
        }
        $lines[] = '';
        $lines[] = 'Debía haber: '.$money($shift->expected());

        if ($shift->closed_without_count) {
            $lines[] = 'No hizo corte: el sistema cerró el turno al terminar el día.';

            return implode("\n", $lines);
        }

        $difference = $shift->difference();
        $lines[] = 'Contado: '.$money($shift->counted_amount);
        $lines[] = match (true) {
            $difference < 0 => '❗ Faltan '.$money(-$difference),
            $difference > 0 => '❗ Sobran '.$money($difference),
            default => '✅ Cuadra exacto',
        };

        return implode("\n", $lines);
    }

    public static function time(CarbonInterface $at): string
    {
        return OpeningHours::time(self::local($at)->format('H:i'));
    }

    public static function local(CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->timezone(config('printing.display_timezone'));
    }

    private static function count(int $count, string $one, string $many): string
    {
        return $count.' '.($count === 1 ? $one : $many);
    }

    private function tell(CashShift $shift, string $text): void
    {
        if (! $this->telegram->enabled()) {
            return;
        }
        foreach ($shift->business->telegram_chat_ids ?? [] as $chat) {
            $this->telegram->send($chat, $text);
        }
    }
}
