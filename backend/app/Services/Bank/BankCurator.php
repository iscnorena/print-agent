<?php

namespace App\Services\Bank;

use App\Exceptions\MediaRejected;
use App\Models\BankImage;
use App\Models\SavedTopic;
use App\Services\Documents\ImageNormalizer;
use App\Services\Images\ImageBank;
use App\Services\Topics\TopicBank;
use App\Services\Topics\TopicText;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The changes the superadmin makes to the bank by hand.
 */
class BankCurator
{
    /** Source of the images uploaded from the admin. */
    public const OWN = 'own';

    /** Enough for a whole letter sheet. */
    private const MAX_PIXELS = 2400;

    public function __construct(private ImageNormalizer $normalizer, private TopicBank $topics) {}

    /**
     * @throws MediaRejected when it is not a picture
     */
    public function addImage(string $contents, string $tags, string $kind): BankImage
    {
        $jpeg = $this->jpeg($contents);

        return BankImage::create([
            'source' => self::OWN,
            'source_id' => (string) Str::ulid(),
            'kind' => $kind,
            'tags' => $tags,
            'keywords' => ImageBank::keywords($tags),
            'reviewed_at' => now(),
            ...$this->store($jpeg),
        ]);
    }

    /**
     * The same entry with another file: searches and orders find the new one from now on.
     *
     * @throws MediaRejected when it is not a picture
     */
    public function replaceImage(BankImage $image, string $contents): void
    {
        $old = [$image->path, $image->thumb_path];
        // It is no longer that author's image.
        $image->update([...$this->store($this->jpeg($contents)), 'author' => null, 'page_url' => null, 'edited_at' => now()]);
        Storage::disk(config('printing.disk'))->delete($old);
    }

    public function describeImage(BankImage $image, string $tags, string $kind): void
    {
        $image->fill(['tags' => $tags, 'keywords' => ImageBank::keywords($tags), 'kind' => $kind]);
        if ($image->isDirty()) {
            $image->fill(['edited_at' => now()])->save();
        }
    }

    public function editTopic(SavedTopic $topic, string $title, string $text): void
    {
        // Saving without changes is not an edit (the sheet's credit would say it is).
        if ($title === $topic->title && TopicText::plain($text) === TopicText::plain(TopicText::from($topic->blocks))) {
            return;
        }
        $topic->update(['title' => $title, 'blocks' => TopicText::blocks($text), 'edited_at' => now()]);
    }

    /**
     * @throws MediaRejected when it is not a picture
     */
    public function replacePicture(SavedTopic $topic, string $contents, ?string $credit): void
    {
        $this->topics->storePicture($topic, $this->jpeg($contents));
        $topic->update(['image_url' => null, 'image_credit' => $credit, 'edited_at' => now()]);
    }

    public function removePicture(SavedTopic $topic): void
    {
        $this->topics->deletePicture($topic);
        $topic->update(['image_url' => null, 'image_credit' => null, 'edited_at' => now()]);
    }

    /**
     * @return array{path: string, thumb_path: string, width: int, height: int}
     */
    private function store(string $jpeg): array
    {
        $disk = Storage::disk(config('printing.disk'));
        $name = 'bank/own-'.Str::ulid();
        $disk->put("{$name}.jpg", $jpeg);
        $disk->put("{$name}-thumb.jpg", ImageBank::thumbnail($jpeg));
        [$width, $height] = getimagesizefromstring($jpeg) ?: throw MediaRejected::damaged();

        return ['path' => "{$name}.jpg", 'thumb_path' => "{$name}-thumb.jpg", 'width' => $width, 'height' => $height];
    }

    /**
     * Any photo as an upright JPEG on white, whole.
     */
    public function jpeg(string $contents): string
    {
        ImageNormalizer::allowMemory();
        $contents = $this->normalizer->normalize($contents)['contents'];
        $source = @imagecreatefromstring($contents) ?: throw MediaRejected::damaged();
        $turn = [3 => 180, 6 => 270, 8 => 90][ImageNormalizer::orientation($contents)] ?? 0;
        if ($turn !== 0) {
            $source = imagerotate($source, $turn, 0) ?: $source;
        }

        $scale = min(1, self::MAX_PIXELS / max(imagesx($source), imagesy($source)));
        $width = max(1, (int) round(imagesx($source) * $scale));
        $height = max(1, (int) round(imagesy($source) * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        ob_start();
        imagejpeg($canvas, null, 90);

        return (string) ob_get_clean();
    }
}
