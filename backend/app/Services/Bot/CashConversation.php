<?php

namespace App\Services\Bot;

use App\Enums\CashEntryKind;
use App\Models\Cashier;
use App\Models\CashShift;
use App\Services\Cash\CashRegister;
use App\Services\Orders\OrderQuote;
use Illuminate\Support\Str;

/**
 * What a cashier writes to the bot: "abrir caja 250", each sale ("23", "150 engargolado"),
 * "borrar", "pago 80 bolsas", "devolución 30", and "corte" followed by what is in the drawer ("350").
 * The cashier is never told running totals nor what the drawer should hold.
 */
class CashConversation
{
    private const AMOUNT = '(\d{1,6}(?:\.\d{1,2})?)';

    private const MAX_AMOUNT = 100000;

    /** How long after closing the count can still be corrected. */
    private const CORRECT_MINUTES = 30;

    private const COUNT_QUESTION = 'Cuenta el dinero que queda en la caja, ya sin los pagos que sacaste, y escríbeme solo cuánto hay. Por ejemplo: 350';

    public function __construct(private CashRegister $register) {}

    public function answer(Cashier $cashier, string $input): string
    {
        $text = self::normalize($input);
        $shift = $cashier->openShift;

        if (preg_match('/^(?:abrir|abro|abri)(?: la)?(?: caja)?(?: con)? '.self::AMOUNT.'(?: pesos)?$/iu', $text, $match) === 1) {
            return $this->open($cashier, $shift, (float) $match[1]);
        }
        if (preg_match('/^(?:abrir|abro|abri)(?: la)?(?: caja)?$/iu', $text) === 1) {
            return 'Escríbeme con cuánto abres, por ejemplo: abrir caja 250';
        }
        if (in_array(mb_strtolower($text), ['ayuda', 'hola', '?'], true)) {
            return $this->help($cashier, $shift);
        }

        $corrects = preg_match('/^corregir(?: (?:el )?(?:corte|conteo))?$/iu', $text) === 1;
        if ($shift === null && $corrects && ($closed = $this->lastCount($cashier)) !== null) {
            $this->register->recount($closed);

            return self::COUNT_QUESTION;
        }

        if ($shift === null) {
            return preg_match('/^(?:pago|devoluci[oó]n|borrar|corte|contado)\b|^'.self::AMOUNT.'\b/iu', $text) === 1
                ? 'Primero abre la caja, por ejemplo: abrir caja 250'
                : $this->help($cashier, null);
        }

        // After "corte", an amount alone is what is in the drawer, not one more sale.
        $counted = preg_match('/^(?:(?:contado|cont[eé]|hay|son|quedan?) )?'.self::AMOUNT.'(?: pesos)?(?: en (?:la )?caja| en total)?$/iu', $text, $count) === 1;
        if ($shift->counting_at !== null) {
            if ($counted) {
                return $this->close($shift, (float) $count[1]);
            }
            if ($corrects) {
                return self::COUNT_QUESTION;
            }
            if (in_array(mb_strtolower($text), ['seguir', 'seguir vendiendo'], true)) {
                $shift->update(['counting_at' => null]);

                return 'Tu caja sigue abierta. Mándame las ventas; al terminar escribe: corte';
            }
        }

        return match (true) {
            preg_match('/^'.self::AMOUNT.'(?:\s+(.+))?$/iu', $text, $match) === 1 => $this->add($shift, CashEntryKind::Sale, $match),
            preg_match('/^pago '.self::AMOUNT.'(?:\s+(.+))?$/iu', $text, $match) === 1 => $this->add($shift, CashEntryKind::Payment, $match),
            preg_match('/^devoluci[oó]n '.self::AMOUNT.'(?:\s+(.+))?$/iu', $text, $match) === 1 => $this->add($shift, CashEntryKind::Refund, $match),
            preg_match('/^borrar(?: la)?(?: [uú]ltima)?(?: venta)?$/iu', $text) === 1 => $this->void($shift),
            preg_match('/^(?:hacer )?(?:el )?(?:corte|cortar)(?: de caja| caja)?$|^cerrar(?: (?:la )?caja| (?:el )?turno)?$/iu', $text) === 1 => $this->startCount($shift),
            $counted => $this->close($shift, (float) $count[1]),
            default => $this->help($cashier, $shift),
        };
    }

    /**
     * Without "$", thousands commas nor extra spaces: "Pago $1,200 Renta" → "Pago 1200 Renta". Notes keep their case.
     */
    public static function normalize(string $input): string
    {
        return Str::of($input)
            ->replace('$', ' ')
            ->replaceMatches('/(\d),(\d{3})\b/u', '$1$2')
            ->squish()
            ->trim(' .!')
            ->toString();
    }

    private function open(Cashier $cashier, ?CashShift $shift, float $amount): string
    {
        if ($shift !== null) {
            return 'Ya tienes la caja abierta desde las '.CashRegister::time($shift->opened_at).'. Mándame las ventas; al terminar escribe: corte';
        }
        if ($amount > self::MAX_AMOUNT) {
            return 'Revisa la cantidad: escríbela sin puntos, por ejemplo: abrir caja 250';
        }
        $shift = $this->register->open($cashier, $amount);

        return 'Caja abierta a las '.CashRegister::time($shift->opened_at).' con '.OrderQuote::money($amount).'. Mándame cada venta, por ejemplo: 23 o 150 engargolado. Al terminar escribe: corte';
    }

    /**
     * @param  array<int, string>  $match
     */
    private function add(CashShift $shift, CashEntryKind $kind, array $match): string
    {
        $amount = (float) $match[1];
        if ($amount <= 0 || $amount > self::MAX_AMOUNT) {
            return 'Revisa la cantidad, por ejemplo: 23';
        }
        $note = isset($match[2]) && $match[2] !== '' ? Str::limit($match[2], 57) : null;
        $shift->entries()->create(['kind' => $kind, 'amount' => $amount, 'note' => $note]);

        $label = match ($kind) {
            CashEntryKind::Sale => '',
            default => $kind->label().' ',
        };

        return "✓ {$label}".OrderQuote::money($amount).($note !== null ? " · {$note}" : '')
            .($shift->counting_at !== null ? "\n\nSigo esperando cuánto hay en la caja. Si vas a seguir vendiendo, escribe: seguir" : '');
    }

    /**
     * Only the last sale, and only if it is the last thing sent: "borrar" twice does not go back further.
     */
    private function void(CashShift $shift): string
    {
        $last = $shift->entries()->reorder('id', 'desc')->first();
        if ($last === null || $last->kind !== CashEntryKind::Sale || $last->voided_at !== null) {
            return 'Solo puedo borrar la última venta que mandaste, justo después de mandarla.';
        }
        $last->update(['voided_at' => now()]);

        return 'Borré la venta de '.OrderQuote::money($last->amount).'.';
    }

    private function startCount(CashShift $shift): string
    {
        $shift->update(['counting_at' => now()]);

        return self::COUNT_QUESTION;
    }

    private function close(CashShift $shift, float $counted): string
    {
        if ($counted > self::MAX_AMOUNT) {
            return 'Revisa la cantidad, por ejemplo: 350';
        }
        $this->register->close($shift, $counted);

        return 'Turno cerrado: contaste '.OrderQuote::money($counted).". Gracias, {$shift->cashier_name}. Si te equivocaste de cantidad, escribe: corregir";
    }

    /**
     * The shift she has just closed with a count.
     */
    private function lastCount(Cashier $cashier): ?CashShift
    {
        $last = $cashier->shifts()->latest('id')->first();

        return $last?->counted_amount !== null && $last->closed_at?->gte(now()->subMinutes(self::CORRECT_MINUTES)) ? $last : null;
    }

    private function help(Cashier $cashier, ?CashShift $shift): string
    {
        $intro = $shift === null
            ? "Hola, {$cashier->name}. Soy la caja de {$cashier->business->name}. Para empezar escribe: abrir caja 250"
            : 'Tu caja está abierta desde las '.CashRegister::time($shift->opened_at).'.';

        return $intro."\n\n"
            ."• Cada venta: 23 o 150 engargolado\n"
            ."• Borrar la última venta: borrar\n"
            ."• Lo que sacas de la caja: pago 80 bolsas\n"
            ."• Una devolución: devolución 30\n"
            .'• Al terminar: corte, y luego solo cuánto hay en la caja';
    }
}
