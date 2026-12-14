<?php

namespace Omnidesk\Export;

use RuntimeException;

final class ExportRateState
{
    private $lock;
    private $rateFile;

    public function __construct(string $root, string $host)
    {
        // Normalize only the shared lock and rate key, preserving existing resume signatures.
        [$domain, $port] = array_pad(explode(':', strtolower($host), 2), 2, '443');
        $identity = rtrim($domain, '.');
        if ((int)$port !== 443) {
            $identity .= ':' . (int)$port;
        }
        $account = hash('sha256', $identity);
        $prefix = $root . "/.account-$account";
        $this->rateFile = $prefix . '.rate';
        $this->lock = fopen($prefix . '.lock', 'c');
        if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Export already running');
        }
    }

    public function close(): void
    {
        fclose($this->lock);
    }

    public function nextRequestTime(): float
    {
        if (!is_file($this->rateFile)) {
            return 0.0;
        }

        $value = file_get_contents($this->rateFile);
        if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
            throw new RuntimeException('Invalid account rate state');
        }

        return (float)$value;
    }

    public function saveNextRequestTime(float $timestamp): void
    {
        $value = json_encode($timestamp, JSON_THROW_ON_ERROR);
        $temporary = $this->rateFile . '.tmp';
        if (file_put_contents($temporary, $value) !== strlen($value) || !rename($temporary, $this->rateFile)) {
            throw new RuntimeException('Cannot save account rate state');
        }
    }
}
