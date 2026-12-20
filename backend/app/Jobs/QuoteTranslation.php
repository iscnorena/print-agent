<?php

namespace App\Jobs;

use App\Enums\TranslationStatus;
use App\Models\Translation;
use App\Services\Bot\TranslationConversation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Runs a few seconds after each file to translate: only the run after the last one gives the price.
 */
class QuoteTranslation implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public function __construct(public int $translationId) {}

    public function handle(TranslationConversation $conversation): void
    {
        $customer = Translation::with('customer')->find($this->translationId)?->customer;
        if ($customer === null) {
            return;
        }

        // Same lock as incoming messages, so an answer and the price never cross.
        Cache::lock("whatsapp-customer:{$customer->business_id}:{$customer->wa_id}", 150)->block(30, function () use ($conversation): void {
            $translation = Translation::with(['files', 'business', 'provider', 'customer'])->find($this->translationId);
            $quietSince = now()->subSeconds(max(0, config('whatsapp.collect_seconds') - 1));
            if ($translation?->status !== TranslationStatus::Collecting || $translation->last_file_at === null || $translation->last_file_at->gt($quietSince)) {
                return;
            }
            $conversation->quote($translation);
        });
    }
}
