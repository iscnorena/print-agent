<?php

namespace App\Console\Commands;

use App\Models\Business;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('business:create
    {name : Shown on every page, e.g. "Papelería Gabbana"}
    {subdomain : Its address, e.g. "gabbana" for gabbana.<base domain>}
    {--color=#C8157A : Primary color, #RRGGBB}')]
#[Description('Register a print shop on the platform')]
class CreateBusiness extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $data = [
            'name' => $this->argument('name'),
            'subdomain' => strtolower($this->argument('subdomain')),
            'primary_color' => strtoupper($this->option('color')),
        ];

        $validator = Validator::make($data, Business::rules());
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $business = Business::create($data);

        $this->info("Business \"{$business->name}\" created at {$business->url()}");
        if (! $business->hasReadableButtons()) {
            $this->warn("White text is hard to read on {$business->primary_color}; consider a darker color.");
        }

        return self::SUCCESS;
    }
}
