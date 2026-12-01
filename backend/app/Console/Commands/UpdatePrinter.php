<?php

namespace App\Console\Commands;

use App\Models\Printer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('printer:update
    {printer : Printer id (php artisan printer:update shows them when it is wrong)}
    {--name= : New name}
    {--color= : yes or no: the printer can print in color}
    {--duplex= : yes or no: the printer prints both sides by itself}')]
#[Description('Rename a printer or change what it can do (color, both sides)')]
class UpdatePrinter extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $printer = Printer::query()->with('location.business')->find($this->argument('printer'));
        if ($printer === null) {
            $this->error('Printer not found. Printers:');
            $this->table(['Id', 'Name', 'Business', 'Color', 'Both sides', 'Status'], Printer::query()->with('location.business')->orderBy('id')->get()
                ->map(fn (Printer $p) => [$p->id, $p->name, $p->location->business->name, $p->supports_color ? 'yes' : 'no', $p->supports_duplex ? 'yes' : 'no', $p->status->value]));

            return self::FAILURE;
        }

        $changes = [];
        if (filled($this->option('name'))) {
            $changes['name'] = trim($this->option('name'));
        }
        foreach (['color' => 'supports_color', 'duplex' => 'supports_duplex'] as $option => $column) {
            $value = $this->option($option);
            if ($value === null) {
                continue;
            }
            $flag = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                ?? match (mb_strtolower(trim($value))) {
                    'si', 'sí' => true,
                    default => null,
                };
            if ($flag === null) {
                $this->error("--{$option} must be yes or no.");

                return self::FAILURE;
            }
            $changes[$column] = $flag;
        }

        if ($changes === []) {
            $this->error('Nothing to change: pass --name, --color or --duplex.');

            return self::FAILURE;
        }

        $printer->update($changes);
        $this->info(sprintf(
            'Printer #%d "%s" (%s): color %s, both sides %s.',
            $printer->id, $printer->name, $printer->location->business->name,
            $printer->supports_color ? 'yes' : 'no', $printer->supports_duplex ? 'yes' : 'no',
        ));

        return self::SUCCESS;
    }
}
