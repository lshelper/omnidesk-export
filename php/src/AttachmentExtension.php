<?php

namespace Omnidesk\Export;

final class AttachmentExtension
{
    private const TYPES = [
        'image/jpeg' => ['jpg', 'jpeg', 'jpe', 'jfif'],
        'image/png' => ['png'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'image/bmp' => ['bmp'],
        'image/tiff' => ['tif', 'tiff'],
        'image/heic' => ['heic'],
        'image/heif' => ['heif'],
        'image/avif' => ['avif'],
        'application/pdf' => ['pdf'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
        'text/plain' => ['txt'],
        'text/csv' => ['csv'],
        'audio/mpeg' => ['mp3'],
        'audio/ogg' => ['ogg', 'oga', 'opus'],
        'audio/wav' => ['wav'],
        'audio/mp4' => ['m4a'],
        'video/mp4' => ['mp4', 'm4v'],
        'video/quicktime' => ['mov'],
        'video/webm' => ['webm'],
        'application/zip' => ['zip'],
        'application/x-7z-compressed' => ['7z'],
        'application/vnd.rar' => ['rar'],
        'application/gzip' => ['gz'],
    ];

    public static function resolve(string $name, ?string $mime, string $prefix): string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        if ($extension !== '' && !preg_match('/^[a-zA-Z0-9]{1,16}$/D', $extension)) {
            return '.blocked';
        }
        $blocked = ($extension === '' ? '' : '.' . $extension) . '.blocked';
        if ($prefix === '' || !class_exists(\finfo::class)) {
            return $blocked;
        }

        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($prefix);
        $declared = strtolower(trim(explode(';', (string)$mime, 2)[0]));
        if ($declared === 'text/csv' && $detected === 'text/plain') {
            $detected = 'text/csv';
        }
        if (!isset(self::TYPES[$detected])
            || !in_array($declared, ['', 'application/octet-stream', $detected], true)) {
            return $blocked;
        }

        $allowed = self::TYPES[$detected];
        if ($extension === '') {
            return '.' . $allowed[0];
        }
        if (strtolower($extension) === 'tmp' && strpos($detected, 'image/') === 0) {
            return '.' . $extension;
        }

        return in_array(strtolower($extension), $allowed, true) ? '.' . $extension : $blocked;
    }
}
