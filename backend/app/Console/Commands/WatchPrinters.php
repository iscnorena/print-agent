<?php

namespace App\Console\Commands;

use App\Enums\PrinterStatus;
use App\Models\Printer;
use App\Services\Alerts\PrinterWatch;
use App\Services\Alerts\TelegramLinker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('printers:watch')]
#[Description('Warn the shops by Telegram when a printer stops working or works again, and link new Telegram chats')]
class WatchPrinters extends Command
{
    public function handle(PrinterWatch $watch, TelegramLinker $linker): int
    {
        $linker->poll();

        Printer::query()->where('status', PrinterStatus::Active)->with('location.business')
            ->each(fn (Printer $printer) => $watch->check($printer));

        return self::SUCCESS;
    }
}
