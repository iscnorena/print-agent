<?php

namespace App\Services\Images;

use App\Models\BankImage;
use Illuminate\Support\Facades\Storage;

/**
 * One result of an image search: from the bank ("b12") or still on Pixabay ("p345").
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
    public function thumbContents(PixabayClient $pixabay): string
    {
        return $this->bank !== null
            ? (string) Storage::disk(config('printing.disk'))->get($this->bank->thumb_path)
            : $pixabay->fetch($this->hit['thumb'] ?? '');
    }
}
