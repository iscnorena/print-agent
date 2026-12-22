<?php

namespace App\Enums;

use App\Models\Business;
use Illuminate\Support\Str;

/**
 * The menus a cashier's account can have. Anything not listed here is closed to it.
 */
enum CashierMenu: string
{
    case Counter = 'counter';
    case Pdf = 'pdf';
    case Translations = 'translations';
    case Logos = 'logos';
    case Cash = 'cash';
    case Guests = 'guests';
    case Reports = 'reports';
    case Waste = 'waste';

    public function label(): string
    {
        return match ($this) {
            self::Counter => 'Mostrador',
            self::Pdf => 'PDF',
            self::Translations => 'Traducciones',
            self::Logos => 'Logos',
            self::Cash => 'Caja',
            self::Guests => 'Invitados',
            self::Reports => 'Reportes',
            self::Waste => 'Merma',
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::Counter => 'Cobrar, imprimir y reimprimir',
            self::Pdf => 'Unir, separar, girar y numerar',
            self::Translations => 'Cobrar, terminar y entregar',
            self::Logos => 'Aprobar, cobrar y entregar',
            self::Cash => 'Ver ventas, cortes y faltantes de todas',
            self::Guests => 'Registrar y dar códigos',
            self::Reports => 'Ver pedidos e ingresos',
            self::Waste => 'Ver hojas reimpresas y motivos',
        };
    }

    public function route(): string
    {
        return match ($this) {
            self::Counter => 'operator.print-jobs.index',
            self::Pdf => 'operator.pdf-tools.index',
            default => 'operator.print-jobs.'.$this->value,
        };
    }

    /**
     * Whether the shop has it to begin with: the same menus its operators see.
     */
    public function isOfferedBy(Business $business): bool
    {
        return match ($this) {
            self::Translations => $business->translates(),
            self::Logos => $business->sellsLogos(),
            self::Guests => $business->sender()->whatsapp_phone_number_id !== null,
            default => true,
        };
    }

    /**
     * Whether a page or action belongs to this menu.
     */
    public function opens(string $route): bool
    {
        return Str::is(match ($this) {
            self::Counter => [
                'operator.print-jobs.index', 'operator.print-jobs.list', 'operator.print-jobs.store', 'operator.print-jobs.queue',
                'operator.print-jobs.reprint', 'operator.print-jobs.download', 'operator.print-jobs.qr', 'operator.print-jobs.images*', 'operator.orders.*',
            ],
            self::Guests => ['operator.print-jobs.guests', 'operator.print-jobs.guests.store', 'operator.print-jobs.guests.renew', 'operator.print-jobs.guests.card'],
            self::Translations => ['operator.print-jobs.translations', 'operator.print-jobs.translations.*'],
            self::Logos => ['operator.print-jobs.logos', 'operator.print-jobs.logos.*'],
            // Only to look: who may write to the bot is up to the shop.
            self::Cash => ['operator.print-jobs.cash'],
            self::Reports => ['operator.print-jobs.reports', 'operator.print-jobs.images.thumb'],
            self::Waste => ['operator.print-jobs.waste'],
            // Its result can be printed.
            self::Pdf => ['operator.pdf-tools.*', 'operator.print-jobs.store'],
        }, $route);
    }
}
