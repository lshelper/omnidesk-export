<?php

namespace Omnidesk\Export;

use RuntimeException;
use ZipArchive;

final class ExportPackage
{
    private $directory;
    private $disk;

    public function __construct(string $directory, ExportDisk $disk)
    {
        $this->directory = $directory;
        $this->disk = $disk;
    }

    public function discardUnpublished(): void
    {
        foreach (['export.zip.tmp', 'manifest.json.tmp', 'readme.md.tmp', 'export.snapshot.log'] as $name) {
            $path = $this->directory . '/' . $name;
            clearstatcache(true, $path);
            if (is_link($path) || (file_exists($path) && (!is_file($path) || !unlink($path)))) {
                throw new RuntimeException("Cannot remove unpublished $name");
            }
        }
    }

    public function publish(array $manifest): int
    {
        $allowed = $manifest['format'] === 'csv' ? ['tickets.csv', 'messages.csv'] : ['tickets.jsonl'];
        if ($manifest['filters']['include_attachments']) {
            $allowed[] = 'attachments.tar';
        }
        if ($manifest['dictionaries']) {
            $allowed[] = 'dictionaries.json';
        }
        if ($manifest['files'] !== $allowed || count($manifest['sha256']) !== count($allowed)
            || array_diff($allowed, array_keys($manifest['sha256']))) {
            throw new RuntimeException('Invalid package file list or checksums');
        }

        // The live log continues to change after the ZIP is published.
        $source = $this->directory . '/export.log';
        $snapshot = $this->directory . '/export.snapshot.log';
        clearstatcache(true, $source);
        if (is_link($source) || !is_file($source) || !($size = filesize($source))) {
            throw new RuntimeException('Missing or empty export.log');
        }
        $this->disk->check($size);
        if (is_link($snapshot) || file_exists($snapshot) || !copy($source, $snapshot)
            || !chmod($snapshot, 0600) || !($checksum = hash_file('sha256', $snapshot))
            || $checksum !== hash_file('sha256', $source)) {
            throw new RuntimeException('Cannot snapshot export.log');
        }
        $allowed[] = 'export.snapshot.log';
        $manifest['files'][] = 'export.snapshot.log';
        $manifest['sha256']['export.snapshot.log'] = $checksum;

        $readme = ExportReadme::render($manifest);
        $manifest['files'][] = 'readme.md';
        $manifest['sha256']['readme.md'] = hash('sha256', $readme);
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $checksums = $manifest['sha256'] + ['manifest.json' => hash('sha256', $json)];
        $archive = $this->directory . '/export.zip';
        $temporary = $archive . '.tmp';
        $marker = $this->directory . '/manifest.json';
        $this->disk->check(strlen($readme) + strlen($json));
        $this->write($this->directory . '/readme.md.tmp', $readme);
        if (!rename($this->directory . '/readme.md.tmp', $this->directory . '/readme.md')) {
            throw new RuntimeException('Cannot save readme.md');
        }
        $this->write("$marker.tmp", $json);
        try {
            $paths = [];
            $required = 65536;
            foreach (array_merge($allowed, ['readme.md', 'manifest.json']) as $name) {
                $path = $name === 'manifest.json' ? "$marker.tmp" : $this->directory . '/' . $name;
                clearstatcache(true, $path);
                if (is_link($path) || !is_file($path) || ($size = filesize($path)) === false) {
                    throw new RuntimeException("Missing or changed output: $name");
                }
                $paths[$name] = $path;
                $required += $size;
                if ($name !== 'attachments.tar') {
                    // Allow for DEFLATE expansion on incompressible data.
                    $required += (int)ceil($size / 100);
                }
            }
            $this->disk->check($required);
            $this->create($temporary, $paths);
            $this->verify($temporary, $checksums);
            if (file_exists($archive) || is_link($archive) || !rename($temporary, $archive)) {
                throw new RuntimeException('Cannot publish export.zip');
            }
            if (!rename("$marker.tmp", $marker)) {
                unlink($archive);
                throw new RuntimeException('Cannot save manifest.json');
            }
        } finally {
            foreach ([$temporary, "$marker.tmp"] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }

        return count($checksums);
    }

    private function write(string $path, string $contents): void
    {
        if (is_link($path) || file_put_contents($path, $contents) !== strlen($contents)) {
            throw new RuntimeException('Cannot save ' . basename($path, '.tmp'));
        }
    }

    private function create(string $path, array $files): void
    {
        $zip = new ZipArchive();
        if (is_link($path) || $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create export.zip');
        }
        foreach ($files as $name => $source) {
            $method = $name === 'attachments.tar' ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE;
            if (!$zip->addFile($source, $name) || !$zip->setCompressionName($name, $method)) {
                throw new RuntimeException("Cannot archive $name");
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot save export.zip');
        }
    }

    private function verify(string $path, array $checksums): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true || $zip->numFiles !== count($checksums)) {
            throw new RuntimeException('Invalid export.zip');
        }
        try {
            foreach ($checksums as $name => $expected) {
                $stream = $zip->getStream($name);
                if (!$stream) {
                    throw new RuntimeException("Missing archive entry: $name");
                }
                try {
                    $hash = hash_init('sha256');
                    hash_update_stream($hash, $stream);
                    if (hash_final($hash) !== $expected) {
                        throw new RuntimeException("Checksum mismatch for archive entry: $name");
                    }
                } finally {
                    fclose($stream);
                }
            }
        } finally {
            $zip->close();
        }
    }
}
