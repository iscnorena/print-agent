<?php

namespace App\Enums;

enum OrderFileKind: string
{
    case Pdf = 'pdf';

    /** Photos and pictures, placed N per sheet. */
    case Image = 'image';

    /** Word, Excel, PowerPoint, Publisher and the like: converted to PDF to print. */
    case Document = 'document';

    /**
     * Office formats by extension, with the MIME types phones send for them.
     */
    public const DOCUMENT_TYPES = [
        'doc' => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls' => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'ppt' => ['application/vnd.ms-powerpoint'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'pps' => ['application/vnd.ms-powerpoint.slideshow'],
        'ppsx' => ['application/vnd.openxmlformats-officedocument.presentationml.slideshow'],
        'pub' => ['application/vnd.ms-publisher', 'application/x-mspublisher'],
        'odt' => ['application/vnd.oasis.opendocument.text'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet'],
        'odp' => ['application/vnd.oasis.opendocument.presentation'],
        'rtf' => ['application/rtf', 'text/rtf'],
    ];

    /**
     * Photo formats by extension, with their MIME types. All but JPEG and PNG
     * are turned into JPEG when they arrive (see ImageNormalizer).
     */
    public const IMAGE_TYPES = [
        'jpg' => ['image/jpeg', 'image/jpg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'heic' => ['image/heic', 'image/heic-sequence'],
        'heif' => ['image/heif', 'image/heif-sequence'],
        'avif' => ['image/avif'],
    ];

    /** MIME types that say nothing about the file; then the file name decides. */
    private const GENERIC_MIMES = ['application/octet-stream', 'application/zip', 'application/x-zip-compressed', 'binary/octet-stream'];

    /**
     * Kind of file for a MIME type (and the name the customer gave it), or null
     * when it cannot be printed.
     */
    public static function fromMime(string $mime, ?string $filename = null): ?self
    {
        $mime = self::cleanMime($mime);

        return match (true) {
            $mime === 'application/pdf' => self::Pdf,
            self::isImage($mime, $filename) => self::Image,
            self::documentExtension($mime, $filename) !== null => self::Document,
            default => null,
        };
    }

    /**
     * The office extension of a file: from its name when that is a known one
     * (phones often send Publisher or Word as a generic type), else from its MIME type.
     */
    public static function documentExtension(string $mime, ?string $filename): ?string
    {
        $mime = self::cleanMime($mime);
        $fromName = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        $documentMimes = array_merge(...array_values(self::DOCUMENT_TYPES));

        if (array_key_exists($fromName, self::DOCUMENT_TYPES)
            && (in_array($mime, self::GENERIC_MIMES, true) || in_array($mime, $documentMimes, true))) {
            return $fromName;
        }

        foreach (self::DOCUMENT_TYPES as $extension => $mimes) {
            if (in_array($mime, $mimes, true)) {
                return $extension;
            }
        }

        return null;
    }

    /**
     * A photo by its MIME type, or by its name when the phone sent a generic type
     * (iPhone HEIC often arrives as application/octet-stream).
     */
    private static function isImage(string $mime, ?string $filename): bool
    {
        $imageMimes = array_merge(...array_values(self::IMAGE_TYPES));
        $fromName = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));

        return in_array($mime, $imageMimes, true)
            || (array_key_exists($fromName, self::IMAGE_TYPES) && in_array($mime, self::GENERIC_MIMES, true));
    }

    public function extension(string $mime, ?string $filename = null): string
    {
        return match ($this) {
            self::Pdf => 'pdf',
            self::Image => str_contains($mime, 'png') ? 'png' : 'jpg',
            self::Document => self::documentExtension($mime, $filename) ?? 'doc',
        };
    }

    /**
     * What the customer calls it, for messages: "Word", "Excel"…
     */
    public static function documentLabel(string $extension): string
    {
        return match (strtolower($extension)) {
            'doc', 'docx', 'odt', 'rtf' => 'Word',
            'xls', 'xlsx', 'ods' => 'Excel',
            'ppt', 'pptx', 'pps', 'ppsx', 'odp' => 'PowerPoint',
            'pub' => 'Publisher',
            default => 'documento',
        };
    }

    private static function cleanMime(string $mime): string
    {
        return strtolower(trim(explode(';', $mime)[0]));
    }
}
