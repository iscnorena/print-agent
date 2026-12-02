<?php

namespace App\Services\Documents;

use App\Enums\OrderFileKind;
use App\Exceptions\MediaRejected;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Word, Excel, PowerPoint and Publisher files to PDF with LibreOffice, without a screen.
 * Each conversion gets its own profile folder, so a stuck one never blocks the next.
 */
class DocumentConverter
{
    /**
     * @param  ?int  $timeout  seconds it may take, or null for the configured limit
     *
     * @throws MediaRejected when LibreOffice cannot open or convert it
     */
    public function toPdf(string $contents, string $extension, ?int $timeout = null): string
    {
        $extension = strtolower($extension);
        if (! array_key_exists($extension, OrderFileKind::DOCUMENT_TYPES)) {
            throw MediaRejected::unsupported();
        }

        $dir = storage_path('app/tmp/convert-'.Str::uuid());
        File::ensureDirectoryExists($dir);
        $source = "{$dir}/documento.{$extension}";
        $target = "{$dir}/documento.pdf";
        File::put($source, $contents);

        try {
            $result = Process::path($dir)
                ->timeout($timeout ?? (int) config('documents.convert_timeout'))
                ->env(['HOME' => $dir])
                ->run([
                    config('documents.soffice'),
                    '-env:UserInstallation=file://'.$dir.'/perfil',
                    '--headless', '--invisible', '--norestore', '--nolockcheck', '--nodefault',
                    '--convert-to', 'pdf', '--outdir', $dir, $source,
                ]);

            if (! $result->successful() || ! is_file($target) || filesize($target) === 0) {
                logger()->warning('Document conversion failed', ['extension' => $extension, 'exit' => $result->exitCode(), 'error' => Str::limit($result->errorOutput(), 300)]);

                throw MediaRejected::notConverted(OrderFileKind::documentLabel($extension));
            }

            return (string) file_get_contents($target);
        } catch (ProcessTimedOutException) {
            logger()->warning('Document conversion timed out', ['extension' => $extension]);

            throw MediaRejected::notConverted(OrderFileKind::documentLabel($extension));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Cheap check that the bytes are an office file of that kind: the newer
     * formats are ZIP files, the older ones OLE files, RTF is text.
     */
    public static function looksLike(string $extension, string $contents): bool
    {
        return match (strtolower($extension)) {
            'docx', 'xlsx', 'pptx', 'ppsx', 'odt', 'ods', 'odp' => str_starts_with($contents, "PK\x03\x04"),
            'doc', 'xls', 'ppt', 'pps', 'pub' => str_starts_with($contents, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
            'rtf' => str_starts_with($contents, '{\rtf'),
            default => false,
        };
    }
}
