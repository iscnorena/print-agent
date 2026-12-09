<?php

namespace App\Services\Images;

use App\Models\BankImage;
use Illuminate\Support\Facades\Storage;

/**
 * One result of an image search: from the bank ("b12"), or still on Pixabay ("p345") or Wikimedia Commons ("w678").
 */
final readonly class ImageChoice
{
    /**
     * @param  array{id: int, type: string, thumb: string, image: string, width: int, height: int, tags: string, user: string, page: string}|null  $hit
     */
    public function __construct(
        public string $key,
        public string $tags,
        public int $recentUses = 0,
        public ?BankImage $bank = null,
        public ?array $hit = null,
    ) {}

    /**
     * The small copy, to show it (the counter page or the bot's numbered sheet).
     */
    public function thumbContents(): string
    {
        return match (true) {
            $this->bank !== null => (string) Storage::disk(config('printing.disk'))->get($this->bank->thumb_path),
            str_starts_with($this->key, 'w') => app(WikimediaClient::class)->fetch($this->hit['thumb'] ?? ''),
            default => app(PixabayClient::class)->fetch($this->hit['thumb'] ?? ''),
        };
    }
}
