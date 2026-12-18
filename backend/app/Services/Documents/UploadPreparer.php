<?php

namespace App\Services\Documents;

use App\Enums\OrderFileKind;
use App\Exceptions\MediaRejected;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Files uploaded from a web page (customers or the counter): one document, or
 * several photos that become sheets. It runs while the person waits, so it
 * converts one document at a time and gives up before the web server does (60 s).
 */
class UploadPreparer
{
    private const CONVERT_SECONDS = 30;

    private const WAIT_SECONDS = 8;

    public function __construct(private FilePreparer $files, private ImageSheetComposer $composer) {}

    /**
     * @param  non-empty-list<UploadedFile>  $uploads
     *
     * @throws MediaRejected when something cannot be printed
     */
    public function prepare(array $uploads, int $imagesPerSheet, int $copies = 1): PreparedUpload
    {
        set_time_limit(60);

        $photos = [];
        foreach ($uploads as $upload) {
            $mime = self::mime((string) $upload->getContent());

            if (count($uploads) > 1 && OrderFileKind::fromMime($mime, $upload->getClientOriginalName()) !== OrderFileKind::Image) {
                throw MediaRejected::oneDocumentAtATime();
            }

            $file = $this->prepareFile($upload);

            if ($file->pdf !== null) {
                return new PreparedUpload(
                    self::cleanName($upload),
                    $file->pdf,
                    $file->areas ?? [],
                    $file->isConverted() ? ['contents' => $file->contents, 'extension' => $file->extension] : null,
                    pageSize: $file->pageSize,
                );
            }

            $photos[] = $file;
        }

        $name = ImageSheetComposer::label(self::cleanName($uploads[0]), count($photos), $imagesPerSheet, max(1, $copies));

        return $this->sheets($name, $photos, $imagesPerSheet, max(1, $copies));
    }

    /**
     * One file as it is, without putting photos on sheets.
     *
     * @throws MediaRejected when it cannot be read
     */
    public function prepareFile(UploadedFile $upload): PreparedFile
    {
        $contents = (string) $upload->getContent();

        return $this->prepareOne($contents, self::mime($contents), $upload->getClientOriginalName());
    }

    private function prepareOne(string $contents, string $mime, string $name): PreparedFile
    {
        if (OrderFileKind::fromMime($mime, $name) !== OrderFileKind::Document) {
            return $this->files->prepare($contents, $mime, $name);
        }

        try {
            return Cache::lock('web-document-conversion', self::CONVERT_SECONDS + 10)
                ->block(self::WAIT_SECONDS, fn (): PreparedFile => $this->files->prepare($contents, $mime, $name, self::CONVERT_SECONDS));
        } catch (LockTimeoutException) {
            throw MediaRejected::busy();
        }
    }

    /**
     * @param  non-empty-list<PreparedFile>  $photos
     */
    private function sheets(string $name, array $photos, int $perSheet, int $copies): PreparedUpload
    {
        $dir = storage_path('app/tmp/upload-'.Str::uuid());
        File::ensureDirectoryExists($dir);

        try {
            $paths = [];
            foreach ($photos as $index => $photo) {
                $paths[] = $path = "{$dir}/{$index}.{$photo->extension}";
                File::put($path, $photo->contents);
            }

            $pdf = $this->composer->compose(ImageSheetComposer::layout($paths, $perSheet, $copies), $perSheet);
        } finally {
            File::deleteDirectory($dir);
        }

        $blurry = array_filter($photos, fn (PreparedFile $photo): bool => ImageSheetComposer::isBlurry((int) $photo->width, (int) $photo->height, $perSheet));

        return new PreparedUpload($name, $pdf, $this->files->measure($pdf)[1], null, count($photos), count($blurry));
    }

    /**
     * Browsers and phones name types as they like, so PDFs and photos go by their
     * bytes; office files by their name (the generic type), then by their signature.
     */
    private static function mime(string $contents): string
    {
        return match (true) {
            str_starts_with($contents, '%PDF-') => 'application/pdf',
            ImageNormalizer::detect($contents) !== null => 'image/'.ImageNormalizer::detect($contents),
            default => 'application/octet-stream',
        };
    }

    private static function cleanName(UploadedFile $upload): string
    {
        return mb_substr(basename($upload->getClientOriginalName()), 0, 255);
    }
}
