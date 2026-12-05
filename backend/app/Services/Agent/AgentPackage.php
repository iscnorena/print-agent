<?php

namespace App\Services\Agent;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * The print agent as a zip, for the counter's download and for the agents'
 * updater. Its version is a hash of its files, so it changes only when the agent
 * does. Never includes a computer's own settings: config.yaml, .env, logs, state.
 */
class AgentPackage
{
    /** Folders that belong to one computer or to development. */
    private const SKIP_DIRS = ['tests', '__pycache__', 'logs', 'downloads', '.venv', '.pytest_cache'];

    /** Files that belong to one computer. */
    private const SKIP_FILES = ['config.yaml', 'state.json', 'agent.lock', 'VERSION'];

    private ?array $files = null;

    public function __construct(private ?string $dir = null)
    {
        $this->dir = rtrim($dir ?? (string) config('agent.package_dir'), '/');
    }

    public function available(): bool
    {
        return is_file($this->dir.'/agent.py');
    }

    /**
     * E.g. "3f9a1c2b7d": the same files give the same version on every server.
     */
    public function version(): string
    {
        $hash = hash_init('sha256');
        foreach ($this->files() as $name => $path) {
            hash_update($hash, $name."\0".hash_file('sha256', $path)."\n");
        }

        return substr(hash_final($hash), 0, 10);
    }

    /**
     * Path of the zip for the current version, built once.
     */
    public function zip(): string
    {
        if (! $this->available()) {
            throw new RuntimeException('The print agent package is not on this server.');
        }

        $version = $this->version();
        $dir = storage_path('app/private/agent');
        $path = "{$dir}/agente-impresion-{$version}.zip";
        if (is_file($path)) {
            return $path;
        }

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        foreach (glob("{$dir}/agente-impresion-*.zip") ?: [] as $old) {
            unlink($old);
        }

        $part = "{$path}.part";
        $zip = new ZipArchive;
        $zip->open($part, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($this->files() as $name => $file) {
            $zip->addFile($file, $name);
        }
        $zip->addFromString('VERSION', $version."\n");
        $zip->close();
        rename($part, $path);

        return $path;
    }

    /**
     * Files to ship, by their name inside the zip, sorted.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }
        if (! is_dir($this->dir)) {
            return $this->files = [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($this->dir) + 1));
            $parts = explode('/', $name);
            $base = end($parts);
            if (array_intersect(array_slice($parts, 0, -1), self::SKIP_DIRS) !== []
                || in_array($base, self::SKIP_FILES, true)
                || str_starts_with($base, '.env')
                || str_ends_with($base, '.pyc')) {
                continue;
            }
            $files[$name] = $file->getPathname();
        }
        ksort($files);

        return $this->files = $files;
    }
}
