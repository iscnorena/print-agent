<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Printer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('printer:create
    {name : Printer name, e.g. "Brother casa"}
    {--business= : Subdomain of the business (optional when there is only one)}
    {--location=Matriz : Location name; created if it does not exist}
    {--color : The printer can print in color}
    {--duplex : The printer prints both sides by itself}')]
#[Description('Register a printer and print its agent token (shown only once)')]
class CreatePrinter extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $business = Business::forCommand($this->option('business'));
        if ($business === null) {
            $this->error('Business not found. Pass --business=<subdomain> (php artisan business:create creates one).');

            return self::FAILURE;
        }

        $location = $business->locations()->firstOrCreate(['name' => $this->option('location')]);

        $printer = new Printer([
            'location_id' => $location->id,
            'name' => $this->argument('name'),
            'supports_color' => (bool) $this->option('color'),
            'supports_duplex' => (bool) $this->option('duplex'),
        ]);
        $token = $printer->issueToken();

        $this->info("Printer #{$printer->id} \"{$printer->name}\" created at {$business->name} / {$location->name}.");
        $this->newLine();
        $this->line('Agent token (copy it now, it will not be shown again):');
        $this->line($token);

        return self::SUCCESS;
    }
}
