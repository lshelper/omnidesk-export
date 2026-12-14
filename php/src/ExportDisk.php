<?php

namespace Omnidesk\Export;

use RuntimeException;

final class ExportDisk
{
    private const GIB = 1073741824;

    private $directory;
    private $reserve;
    private $log;
    private $low = [];
    private $checked = [];

    public function __construct(string $directory, int $minFreeGb, ExportLog $log)
    {
        $this->directory = $directory;
        $this->reserve = $minFreeGb * self::GIB;
        $this->log = $log;
    }

    public function beforeDownload(int $size): void
    {
        // Guzzle's php://temp buffer can coexist with the whole TAR entry.
        $temp = stat(sys_get_temp_dir());
        $export = stat($this->directory);
        if (!$temp || !$export) {
            throw new RuntimeException('Cannot measure attachment storage');
        }
        $shared = $temp['dev'] === $export['dev'];
        $this->check($size + 2048 + ($shared ? $size + 1 : 0));
        if (!$shared) {
            $this->check($size + 1, true);
        }
    }

    public function check(int $bytes = 0, bool $temporary = false): void
    {
        $target = $temporary ? 'temp' : 'export';
        $free = disk_free_space($temporary ? sys_get_temp_dir() : $this->directory);
        if ($free === false) {
            throw new RuntimeException('Cannot measure free disk space');
        }
        $fields = [
            'target' => $target,
            'available_gib' => round($free / self::GIB, 2),
            'minimum_gib' => $this->reserve / self::GIB,
            'required_bytes' => $bytes,
        ];
        if ($free - $bytes < $this->reserve) {
            $this->log->event('DISK_LIMIT', $fields, 'ERROR');
            throw new RuntimeException("Insufficient disk space for $target");
        }
        if (!isset($this->checked[$target])) {
            $this->log->event('DISK_CHECK', $fields);
            $this->checked[$target] = true;
        }
        $low = $free - $bytes < 2 * $this->reserve;
        if ($low && empty($this->low[$target])) {
            $this->log->event('DISK_LOW', $fields, 'WARN');
        }
        $this->low[$target] = $low;
    }
}
