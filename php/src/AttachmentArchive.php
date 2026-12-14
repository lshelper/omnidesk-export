<?php

namespace Omnidesk\Export;

use RuntimeException;

final class AttachmentArchive
{
    private const INLINE_LIMIT = 16777216;
    private const MAIL_ALLOWANCE = 1048576;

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
        ?ExportLog $log = null,
        string $html = ''
    ): array {
        $files = [];
        foreach ($items as $item) {
            $context = ['case' => $caseId, 'message' => $messageId];
            $log?->stage('attachment', $context);
            $id = self::number($item['file_id'] ?? null, 1);
            $log?->stage('attachment', $context + ['file' => $id]);
            $size = self::number($item['file_size'] ?? null, 0);
            if (isset($files[$id])
                || !is_string($item['file_name'] ?? null) || !is_string($item['mime_type'] ?? '')) {
                throw new RuntimeException("Invalid attachment case=$caseId message=$messageId");
            }
            if ($size > 077777777777) {
                throw new RuntimeException('Attachment exceeds ustar size limit');
            }
            $url = is_string($item['url'] ?? null) ? $item['url'] : '';
            $mail = $item['file_name'] === 'email_html_version.html'
                && ($item['mime_type'] ?? null) === 'text/html'
                && $client->accountAttachment($url, $host);
            $limit = $mail ? $size + self::MAIL_ALLOWANCE : $size;
            try {
                $download = $client->prepareDownload($url, $host, $limit);
            } catch (InvalidAttachmentUrl) {
                $download = null;
            }
            $files[$id] = [
                'mail' => $mail,
                'limit' => $limit,
                'file_name' => $item['file_name'],
                'file_size' => $size,
                'mime_type' => $item['mime_type'] ?? null,
                'download' => $download,
            ];
        }

        if (stripos($html, '<img') !== false) {
            self::addInlineImages($files, $client, $host, $html);
        }

        return $files;
    }

    private static function addInlineImages(array &$files, ExportClient $client, string $host, string $html): void
    {
        $doc = new \DOMDocument();
        $doc->loadHTML(
            '<meta charset="utf-8">' . str_replace("\0", '', $html),
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        foreach ($doc->getElementsByTagName('img') as $image) {
            $src = $image->getAttribute('src');
            if (str_starts_with($src, '/attachment/download/')) {
                $src = "https://$host" . $src;
            }
            if (!$client->accountAttachment($src, $host) || strpbrk($src, '?#') !== false) {
                continue;
            }
            $path = rawurldecode((string)parse_url($src, PHP_URL_PATH));
            if (!preg_match('~^/attachment/download/(?<token>[0-9a-f]{32})/(?<id>[1-9][0-9]{0,18})/(?<name>[^/]+[.](?:png|jpe?g|gif|webp))$~iD', $path, $parts)
                || preg_match('/[\x00-\x1f\x7f]|%[0-9a-f]{2}/i', $path) || str_contains($path, "\\")
                || !mb_check_encoding($path, 'UTF-8')) {
                continue;
            }
            $id = filter_var($parts['id'], FILTER_VALIDATE_INT);
            if (!$id || isset($files[$id])) {
                continue;
            }
            $url = "https://$host/attachment/download/{$parts['token']}/$id/" . rawurlencode($parts['name']);
            $files[$id] = [
                'file_name' => $parts['name'],
                'file_size' => 0,
                'inline' => true,
                'limit' => self::INLINE_LIMIT,
                'download' => $client->prepareDownload($url, $host, self::INLINE_LIMIT),
            ];
        }
    }

    private static function validMailResponse(string $prefix, ?string $type, ?string $disposition): bool
    {
        if ($type !== 'text/html' || $disposition !== 'attachment'
            || !preg_match('~<[a-z][a-z0-9:-]*(?:\s[^<>]*)?/?>~i', $prefix)) {
            return false;
        }
        return !self::unavailablePage($prefix);
    }

    private static function unavailablePage(string $prefix): bool
    {
        // A customer can quote the error in a support email.
        return (bool)preg_match(
            '~<(?:html|title|body|h1)\b[^>]*>\s*(?:Файл недоступен|File not available|File unavailable)\s*</(?:html|title|body|h1)>~i',
            $prefix
        );
    }

    public function add(
        ExportClient $client,
        string $host,
        int $caseId,
        int $messageId,
        array $items,
        string $html = ''
    ): array {
        $files = [];
        $context = ['case' => $caseId, 'message' => $messageId];
        $prepared = self::prepare($client, $host, $caseId, $messageId, $items, $this->log, $html);
        foreach ($prepared as $id => $item) {
            $this->log->stage('attachment', $context + ['file' => $id]);
            $path = "$caseId/$messageId/$id";
            $size = $item['file_size'];
            $files[$id] = [
                'file_id' => $id,
                'file_name' => $item['file_name'],
                'file_size' => $size,
                'mime_type' => $item['mime_type'] ?? null,
                'path' => null,
            ];
            if ($item['download'] === null) {
                $files[$id]['error'] = 'invalid_attachment_url';
                $this->log->event('ATTACHMENT_SKIPPED', $context + [
                    'file' => $id,
                    'reason' => 'invalid_attachment_url',
                ], 'WARN');
                continue;
            }
            $this->disk->beforeDownload($item['limit']);
            $inline = !empty($item['inline']);
            if ($inline) {
                $files[$id]['inline'] = true;
                $files[$id]['file_size'] = null;
            }
            try {
                $body = ($item['download'])();
            } catch (RuntimeException $error) {
                if (!$inline || !in_array($error->getCode(), [404, 410], true)) {
                    throw $error;
                }
                $files[$id]['error'] = 'inline_not_found';
                $files[$id]['http_status'] = $error->getCode();
                $this->log->event('ATTACHMENT_SKIPPED', $context + [
                    'file' => $id, 'reason' => 'inline_not_found', 'status' => $error->getCode(),
                ], 'WARN');
                continue;
            }
            try {
                $actual = $body->getMetadata('decoded_bytes') ?? $body->getSize();
                $type = $body->getMetadata('response_type');
                $prefix = $actual ? $body->read(min(65536, $actual)) : '';
                $extension = AttachmentExtension::resolve($item['file_name'], $inline ? $type : $item['mime_type'], $prefix);
                $reason = null;
                if ($inline) {
                    $files[$id]['actual_size'] = $actual;
                    if (!$actual || $actual > $item['limit'] || !str_starts_with((string)$type, 'image/')
                        || str_ends_with($extension, '.blocked')) {
                        $reason = 'invalid_inline_image';
                    } else {
                        $files[$id]['mime_type'] = $type;
                        $files[$id]['file_size'] = $actual;
                        $size = $actual;
                    }
                } elseif (empty($item['mail']) && $actual === $size && $type === 'text/html'
                    && self::unavailablePage($prefix)) {
                    $files[$id]['actual_size'] = $actual;
                    $reason = 'attachment_unavailable';
                } elseif (!empty($item['mail'])
                    && !self::validMailResponse($prefix, $type, $body->getMetadata('disposition'))) {
                    $files[$id]['actual_size'] = $actual;
                    $reason = $actual === $size ? 'invalid_mail_response' : 'size_mismatch';
                } elseif ($actual !== null && $actual !== $size) {
                    $files[$id]['actual_size'] = $actual;
                    if (!empty($item['mail']) && $actual > $size && $actual <= $item['limit']) {
                        $files[$id]['size_mismatch'] = true;
                        $extension = '.html.blocked';
                        $this->log->event('ATTACHMENT_SIZE_MISMATCH_SAVED', $context + [
                            'file' => $id, 'expected' => $size, 'actual' => $actual,
                        ]);
                        $size = $actual;
                    } else {
                        $reason = 'size_mismatch';
                    }
                }
                if ($reason !== null) {
                    $files[$id]['error'] = $reason;
                    $this->log->event('ATTACHMENT_SKIPPED', $context + [
                        'file' => $id, 'reason' => $reason, 'expected' => $size, 'actual' => $actual,
                    ], 'WARN');
                    continue;
                }
                $this->disk->check($size + 2048);
                $path .= $extension;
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
