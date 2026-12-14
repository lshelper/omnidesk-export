<?php

namespace Omnidesk\Export;

use RuntimeException;

final class AttachmentArchive
{
    private $stream;
    private $hash;
    private $disk;
    private $log;

    public function __construct($stream, $hash, ExportDisk $disk, ExportLog $log)
    {
        $this->stream = $stream;
        $this->hash = $hash;
        $this->disk = $disk;
        $this->log = $log;
    }

    public static function prepare(
        ExportClient $client,
        string $host,
        int $caseId,
        int $messageId,
        array $items,
        ?ExportLog $log = null
    ): array {
        $files = [];
        foreach ($items as $item) {
            $context = ['case' => $caseId, 'message' => $messageId];
            $log?->stage('attachment', $context);
            $id = self::number($item['file_id'] ?? null, 1);
            $log?->stage('attachment', $context + ['file' => $id]);
            $size = self::number($item['file_size'] ?? null, 0);
            if (isset($files[$id]) || !is_string($item['url'] ?? null)
                || !is_string($item['file_name'] ?? null) || !is_string($item['mime_type'] ?? '')) {
                throw new RuntimeException("Invalid attachment case=$caseId message=$messageId");
            }
            if ($size > 077777777777) {
                throw new RuntimeException('Attachment exceeds ustar size limit');
            }
            $files[$id] = [
                'file_name' => $item['file_name'],
                'file_size' => $size,
                'mime_type' => $item['mime_type'] ?? null,
                'download' => $client->prepareDownload($item['url'], $host, $size),
            ];
        }

        return $files;
    }

    public function add(ExportClient $client, string $host, int $caseId, int $messageId, array $items): array
    {
        $files = [];
        $context = ['case' => $caseId, 'message' => $messageId];
        $prepared = self::prepare($client, $host, $caseId, $messageId, $items, $this->log);
        foreach ($prepared as $id => $item) {
            $this->log->stage('attachment', $context + ['file' => $id]);
            $path = "$caseId/$messageId/$id";
            $size = $item['file_size'];
            $this->disk->beforeDownload($size);
            $files[$id] = [
                'file_id' => $id,
                'file_name' => $item['file_name'],
                'file_size' => $size,
                'mime_type' => $item['mime_type'] ?? null,
                'path' => null,
            ];
            $body = ($item['download'])();
            try {
                $actual = $body->getMetadata('decoded_bytes') ?? $body->getSize();
                if ($actual !== null && $actual !== $size) {
                    $files[$id]['error'] = 'size_mismatch';
                    $files[$id]['actual_size'] = $actual;
                    $this->log->event('ATTACHMENT_SKIPPED', $context + [
                        'file' => $id,
                        'reason' => 'size_mismatch',
                        'expected' => $size,
                        'actual' => $actual,
                    ], 'WARN');
                    continue;
                }
                $this->disk->check($size + 2048);
                $prefix = $size > 0 ? $body->read(min(65536, $size)) : '';
                $path .= AttachmentExtension::resolve($item['file_name'], $item['mime_type'] ?? null, $prefix);
                $this->header($path, $size);
                if ($prefix !== '') {
                    $this->write($prefix);
                }
                $remaining = $size - strlen($prefix);
                while ($remaining > 0) {
                    $chunk = $body->read(min(65536, $remaining));
                    if ($chunk === '') {
                        throw new RuntimeException("Incomplete attachment $path");
                    }
                    $this->write($chunk);
                    $remaining -= strlen($chunk);
                }
                if ($body->read(1) !== '') {
                    throw new RuntimeException("Oversized attachment $path");
                }
                if ($size % 512 !== 0) {
                    $this->write(str_repeat("\0", 512 - $size % 512));
                }
            } finally {
                $body->close();
            }
            $files[$id]['path'] = $path;
        }

        return array_values($files);
    }

    public function finish(): void
    {
        $this->disk->check(1024);
        $this->write(str_repeat("\0", 1024));
    }

    private static function number($value, int $minimum): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new RuntimeException('Invalid attachment ID or size');
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false || $number < $minimum) {
            throw new RuntimeException('Invalid attachment ID or size');
        }

        return $number;
    }

    private function header(string $path, int $size): void
    {
        // POSIX ustar. The checksum field must contain spaces during summation.
        $header = str_pad($path, 100, "\0")
            . sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", 0600, 0, 0, $size, time())
            . '        0' . str_repeat("\0", 100) . "ustar\0" . '00';
        $header = str_pad($header, 512, "\0");
        $checksum = array_sum(unpack('C*', $header));
        $this->write(substr_replace($header, sprintf("%06o\0 ", $checksum), 148, 8));
    }

    private function write(string $bytes): void
    {
        if (fwrite($this->stream, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot write attachments.tar');
        }
        hash_update($this->hash, $bytes);
    }
}
