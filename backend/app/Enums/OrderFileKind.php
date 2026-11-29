<?php

namespace App\Enums;

enum OrderFileKind: string
{
    case Pdf = 'pdf';

    /** Photos and pictures, placed N per sheet. */
    case Image = 'image';

    /**
     * Kind of file for a MIME type, or null when the bot does not accept it yet
     * (Word, Excel and PowerPoint come later).
     */
    public static function fromMime(string $mime): ?self
    {
        return match (strtolower(trim(explode(';', $mime)[0]))) {
            'application/pdf' => self::Pdf,
            'image/jpeg', 'image/png' => self::Image,
            default => null,
        };
    }

    public function extension(string $mime): string
    {
        return match ($this) {
            self::Pdf => 'pdf',
            self::Image => str_contains($mime, 'png') ? 'png' : 'jpg',
        };
    }
}
