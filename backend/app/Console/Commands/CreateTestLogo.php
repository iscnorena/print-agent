<?php

namespace App\Console\Commands;

use App\Enums\LogoAnimation;
use App\Enums\LogoOrderStatus;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Services\Logos\LogoDesk;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('logo:create-test
    {file : Path to a local SVG, PNG, JPG or WebP}
    {--animation=piezas : trazo (SVG only), piezas, caida, revelado or brillo}
    {--final : As if it were paid: without the watermark}
    {--business= : Subdomain of the business (optional when there is only one)}')]
#[Description('Queue a logo to animate from a local file, skipping the customer flow')]
class CreateTestLogo extends Command
{
    public function handle(LogoDesk $desk): int
    {
        $business = Business::forCommand($this->option('business'));
        $animation = LogoAnimation::tryFrom($this->option('animation'));
        $file = $this->argument('file');
        $error = match (true) {
            $business === null => 'Business not found. Pass --business=<subdomain>.',
            $animation === null => '--animation must be trazo, piezas, caida, revelado or brillo.',
            ! is_file($file) => "File not found: {$file}",
            default => null,
        };
        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }

        $order = $desk->start($business, null);
        try {
            $desk->keepLogo($order, (string) file_get_contents($file), basename($file));
        } catch (MediaRejected $e) {
            $order->delete();
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($animation->needsSvg() && ! $order->isSvg()) {
            $desk->deleteFiles($order);
            $order->delete();
            $this->error('That animation needs an SVG.');

            return self::FAILURE;
        }

        $final = (bool) $this->option('final');
        if ($final) {
            $order->update(['status' => LogoOrderStatus::Paid, 'animation' => $animation, 'paid_at' => now()]);
        }
        $render = $desk->request($order, $animation, $final);
        $this->info("Logo order #{$order->id}, render #{$render->id} queued.");

        return self::SUCCESS;
    }
}
