<?php

namespace App\Console\Commands;

use App\Models\LogoRender;
use App\Services\Logos\LogoDesk;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('logo:review
    {render : Number of the sample, from the Telegram notice}
    {--send : Send it to the customer as it is}
    {--reject= : Tell the customer why it could not be done}')]
#[Description('See a logo sample waiting for a person, and send it or reject it')]
class ReviewLogo extends Command
{
    public function handle(LogoDesk $desk): int
    {
        $render = LogoRender::with('order.business')->find($this->argument('render'));
        if ($render === null) {
            $this->error('Sample not found.');

            return self::FAILURE;
        }
        $reason = filled($this->option('reject')) ? $this->option('reject') : null;
        if (! $this->option('send') && $reason === null) {
            $this->line("{$render->status->label()}: {$render->message}");
            $this->line('Video: '.($render->video_path !== null ? Storage::disk(config('printing.disk'))->path($render->video_path) : 'none'));

            return self::SUCCESS;
        }
        if (! $desk->resolve($render, $reason)) {
            $this->error('It is not waiting for review, or it has no video to send (use --reject="...").');

            return self::FAILURE;
        }
        $this->info('Done.');

        return self::SUCCESS;
    }
}
