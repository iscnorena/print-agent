<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('logo:token')]
#[Description('Make a token for the worker that animates logos (shown only once, stored nowhere)')]
class CreateLogoToken extends Command
{
    public function handle(): int
    {
        $token = 'lg_'.Str::random(48);

        $this->line('In this project\'s .env (then php artisan config:cache):');
        $this->line('LOGOS_TOKEN_HASH='.hash('sha256', $token));
        $this->newLine();
        $this->line('In the worker\'s logos.env (copy it now, it will not be shown again):');
        $this->line('LOGOS_URL='.rtrim((string) config('app.url'), '/').'/api/logos');
        $this->line("LOGOS_TOKEN={$token}");

        return self::SUCCESS;
    }
}
