<?php

namespace App\Console\Commands;

use App\Enums\Channel;
use App\Enums\Duplex;
use App\Exceptions\MediaRejected;
use App\Models\Printer;
use App\Services\Documents\FilePreparer;
use App\Services\Documents\PreparedUpload;
use App\Services\PrintJobService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('job:create-test
    {pdf : Path to a local PDF file}
    {--printer= : Printer id (defaults to the first printer)}
    {--copies=1}
    {--color : Print in color}
    {--duplex=simplex : simplex, long or short}
    {--pages= : Page range, e.g. "1-3,5"}')]
#[Description('Create a queued print job from a local PDF, skipping the customer flow')]
class CreateTestJob extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(PrintJobService $service, FilePreparer $files): int
    {
        $source = $this->argument('pdf');
        if (! is_file($source) || strtolower(pathinfo($source, PATHINFO_EXTENSION)) !== 'pdf') {
            $this->error("Not a PDF file: {$source}");

            return self::FAILURE;
        }

        $printer = $this->option('printer')
            ? Printer::find($this->option('printer'))
            : Printer::query()->orderBy('id')->first();
        if ($printer === null) {
            $this->error('Printer not found. Create one with: php artisan printer:create "<name>"');

            return self::FAILURE;
        }

        $duplex = Duplex::tryFrom($this->option('duplex'));
        if ($duplex === null) {
            $this->error('--duplex must be simplex, long or short.');

            return self::FAILURE;
        }

        if ($duplex !== Duplex::Simplex && ! $printer->supports_duplex) {
            $this->error("Printer \"{$printer->name}\" does not print both sides.");

            return self::FAILURE;
        }

        $color = (bool) $this->option('color');
        if ($color && ! $printer->supports_color) {
            $this->error("Printer \"{$printer->name}\" does not support color.");

            return self::FAILURE;
        }

        try {
            $pdf = (string) file_get_contents($source);
            $upload = new PreparedUpload(basename($source), $pdf, $files->measure($pdf)[1]);
        } catch (MediaRejected $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $job = $service->queueDirect($printer, $upload, Channel::Web, [
            'page_range' => $this->option('pages'),
            'copies' => (int) $this->option('copies'),
            'color' => $color,
            'duplex' => $duplex,
        ]);

        $this->info("Job #{$job->id} queued on printer \"{$printer->name}\".");

        return self::SUCCESS;
    }
}
