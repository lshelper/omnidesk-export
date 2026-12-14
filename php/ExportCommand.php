<?php

use Omnidesk\Export\ExportClient;
use Omnidesk\Export\ExportService;
use GuzzleHttp\Client;

final class ExportCommand
{
    public function parse(array $arguments): array
    {
        $parameters = (new ReflectionMethod($this, 'run'))->getParameters();
        $allowed = array_column($parameters, 'name');
        $options = [];
        foreach ($arguments as $argument) {
            if (!preg_match('/^--([A-Za-z]+)=(.+)$/D', $argument, $parts)
                || !in_array($parts[1], $allowed, true) || isset($options[$parts[1]])) {
                throw new InvalidArgumentException('Unexpected argument. Use unique --name=value options.');
            }
            $options[$parts[1]] = $parts[2];
        }
        if (!isset($options['from'], $options['to'])) {
            throw new InvalidArgumentException('Use --from=YYYY-MM-DD --to=YYYY-MM-DD');
        }

        return $options;
    }

    public function run(
        $from,
        $to,
        $channel = null,
        $group = null,
        $status = null,
        $labels = null,
        $format = 'jsonl',
        $notes = '0',
        $metadataOnly = '0',
        $rpm = '10',
        $resume = null,
        $estimate = '0',
        $dictionaries = '1',
        $resolveNames = '0',
        $attachments = '0',
        $logInterval = '60',
        $minFreeGb = '5',
        $history = '0',
        $includeHtml = '0',
        $includeClients = '0',
        $includeSource = '0',
        $customFields = null,
        $includeActiveChats = '0',
        $includeMergedCases = '0'
    ): int {
        $mask = umask(0077);
        try {
            foreach (func_get_args() as $value) {
                if ($value !== null && !is_string($value)) {
                    throw new InvalidArgumentException('Each option requires an explicit --name=value');
                }
            }
            if (!in_array($estimate, ['0', '1'], true) || ($estimate === '1' && $resume !== null)) {
                throw new InvalidArgumentException('Use --estimate=0 or --estimate=1 without --resume');
            }
            if (!in_array($dictionaries, ['0', '1'], true) || !in_array($resolveNames, ['0', '1'], true)) {
                throw new InvalidArgumentException('Use 0 or 1 for dictionaries and resolveNames');
            }
            if ($resolveNames === '1' && $dictionaries === '0') {
                throw new InvalidArgumentException('--resolveNames=1 requires --dictionaries=1');
            }
            if (!in_array($attachments, ['0', '1'], true) || ($attachments === '1' && $metadataOnly === '1')) {
                throw new InvalidArgumentException('Use --attachments=0 or 1. Downloads require --metadataOnly=0');
            }
            if (!preg_match('/^[1-9][0-9]{0,4}$/D', $logInterval) || (int)$logInterval > 86400) {
                throw new InvalidArgumentException('Use --logInterval=1..86400 seconds');
            }
            if (!preg_match('/^[1-9][0-9]{0,6}$/D', $minFreeGb) || (int)$minFreeGb > 1000000) {
                throw new InvalidArgumentException('Use --minFreeGb=1..1000000 GiB');
            }
            foreach (['history', 'includeHtml', 'includeClients', 'includeSource', 'includeActiveChats', 'includeMergedCases'] as $name) {
                if (!in_array($$name, ['0', '1'], true)) {
                    throw new InvalidArgumentException("Use --$name=0 or 1");
                }
            }
            if ($customFields !== null && !preg_match('/^cf_[1-9][0-9]*(,cf_[1-9][0-9]*){0,19}$/D', $customFields)) {
                throw new InvalidArgumentException('Use --customFields=cf_123,cf_456 (up to 20 fields)');
            }
            if ($metadataOnly === '1' && ($includeHtml === '1' || $includeClients === '1'
                || $includeSource === '1' || $customFields !== null)) {
                throw new InvalidArgumentException('Content options require --metadataOnly=0');
            }
            $start = $this->date($from);
            $end = $this->date($to) + 86399;
            if ($start > $end || !in_array($format, ['jsonl', 'csv'], true)) {
                throw new InvalidArgumentException('Invalid period or format');
            }
            if (!in_array($notes, ['0', '1'], true) || !in_array($metadataOnly, ['0', '1'], true)) {
                throw new InvalidArgumentException('Use 0 or 1 for notes and metadataOnly');
            }
            $query = ['from_time' => $start, 'to_time' => $end];
            if ($channel !== null) {
                if (!preg_match('/^[a-z][a-z0-9_]*$/D', $channel)) {
                    throw new InvalidArgumentException('Invalid channel code');
                }
                $query['channel'] = $channel;
            }
            if ($group !== null) {
                if (!preg_match('/^[1-9][0-9]*$/D', $group)) {
                    throw new InvalidArgumentException('Invalid group ID');
                }
                $query['group_id'] = $group;
            }
            if ($status !== null) {
                if (!in_array($status, ['open', 'waiting', 'closed'], true)) {
                    throw new InvalidArgumentException('Invalid status');
                }
                $query['status'] = $status;
            }
            if ($includeActiveChats === '1') {
                $query['show_active_chats'] = 'true';
            }
            if ($includeMergedCases === '1') {
                $query['show_merged_cases'] = 'true';
            }
            if ($labels !== null) {
                if (!preg_match('/^[1-9][0-9]*(,[1-9][0-9]*){0,19}$/D', $labels)) {
                    throw new InvalidArgumentException('Expected 1 to 20 comma-separated label IDs');
                }
                $query['labels'] = explode(',', $labels);
            }

            $host = strtolower((string)getenv('OMNIDESK_HOST'));
            $email = getenv('OMNIDESK_EMAIL');
            $key = getenv('OMNIDESK_API_KEY');
            $hosts = array_filter(explode(',', strtolower((string)getenv('OMNIDESK_ATTACHMENT_HOSTS'))));
            foreach (array_merge([$host], $hosts) as $domain) {
                if (!preg_match('/^[a-z0-9][a-z0-9.-]*(?::[0-9]{1,5})?$/D', $domain)) {
                    throw new InvalidArgumentException('Expected a hostname without scheme or path');
                }
            }
            if (!$email || !$key) {
                throw new InvalidArgumentException('Set OMNIDESK_EMAIL and OMNIDESK_API_KEY');
            }
            $http = new Client([
                'base_uri' => "https://$host/api/",
                'auth' => [$email, $key],
                'verify' => getenv('SSL_CERT_FILE') ?: true,
                'timeout' => 120,
                'connect_timeout' => 10,
            ]);
            $service = new ExportService(new ExportClient(
                $http,
                $rpm,
                null,
                $hosts,
                ExportClient::attachmentAliases((string)getenv('OMNIDESK_ATTACHMENT_HOST_MAP'), $host)
            ));
            $options = [
                'host' => $host,
                'accountHash' => hash('sha256', $host . "\0" . $email),
                'query' => $query,
                'format' => $format,
                'notes' => $notes === '1',
                'metadataOnly' => $metadataOnly === '1',
                'dictionaries' => $dictionaries === '1',
                'resolveNames' => $resolveNames === '1',
                'attachments' => $attachments === '1',
                'history' => $history === '1',
                'includeHtml' => $includeHtml === '1',
                'includeClients' => $includeClients === '1',
                'includeSource' => $includeSource === '1',
                'customFields' => $customFields === null ? [] : explode(',', $customFields),
            ];
            $interactive = stream_isatty(STDOUT);
            $lastProgress = 0;
            $progress = static function (string $message) use ($interactive, &$lastProgress, $logInterval): void {
                if (strpos($message, 'Cases ') === 0) {
                    if ($interactive) {
                        echo "\r\033[K" . $message;
                        return;
                    }
                    if (time() - $lastProgress < (int)$logInterval && strpos($message, '(100%)') === false) {
                        return;
                    }
                    $lastProgress = time();
                }
                echo ($interactive ? "\r\033[K" : '') . $message . PHP_EOL;
            };
            $root = $this->rootDirectory();
            if ($estimate === '1') {
                printf(
                    "Estimate %s to %s UTC | channel %s, group %s, status %s, labels %s, notes %s, rpm %s\n",
                    $from,
                    $to,
                    $channel ?? 'all',
                    $group ?? 'all',
                    $status ?? 'all',
                    $labels ?? 'all',
                    $notes,
                    $rpm
                );
                $result = $service->estimate($root, $options, $progress);
                $mark = $result['sample'] < $result['cases'] ? '~' : '';
                if ($options['attachments']) {
                    printf(
                        "Attachments %s%d, download requests %s%d, size %s%d bytes (%.3f GiB)\n",
                        $mark,
                        $result['attachmentCount'],
                        $mark,
                        $result['attachmentCount'],
                        $mark,
                        $result['attachmentBytes'],
                        $result['attachmentBytes'] / 1073741824
                    );
                }
                printf(
                    "Cases %d, messages %s%d (sample %d), full export ~%d requests, ETA ~%s\n",
                    $result['cases'],
                    $mark,
                    $result['messages'],
                    $result['sample'],
                    $result['requests'],
                    ExportClient::duration($result['seconds'])
                );
                echo "No export files created.\n";
                return 0;
            }

            $directory = $this->directoryPath($root, $resume);
            try {
                $service->run(
                    $directory,
                    $options,
                    $progress,
                    (int)$logInterval,
                    (int)$minFreeGb,
                    createDirectory: $resume === null
                );
            } finally {
                if ($interactive) {
                    echo PHP_EOL;
                }
            }
            echo "Archive: $directory/export.zip\n";
            echo "Export complete\n";
            return 0;
        } catch (Throwable $e) {
            $error = in_array(get_class($e), [InvalidArgumentException::class, RuntimeException::class], true)
                ? $e->getMessage()
                : get_class($e);
            fwrite(STDERR, "Export failed: $error\n");
            return 1;
        } finally {
            umask($mask);
        }
    }

    private function date(string $value): int
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Expected a valid YYYY-MM-DD date');
        }

        return $date->getTimestamp();
    }

    private function rootDirectory(): string
    {
        $root = getenv('OMNIDESK_OUTPUT') ?: 'exports';
        if (is_link($root) || (!is_dir($root) && !mkdir($root, 0700, true)) || (fileperms($root) & 0077) !== 0) {
            throw new RuntimeException('Output must be a private directory (0700)');
        }
        return $root;
    }

    private function directoryPath(string $root, ?string $resume): string
    {
        if ($resume !== null) {
            if (!preg_match('/^[a-f0-9]{16}$/D', $resume) || is_link("$root/$resume") || !is_file("$root/$resume/state.json")) {
                throw new InvalidArgumentException('Unknown export ID');
            }
            if ((fileperms("$root/$resume") & 0077) !== 0) {
                throw new RuntimeException('Resume directory must be private');
            }
            foreach (new DirectoryIterator("$root/$resume") as $entry) {
                if ($entry->isLink()) {
                    throw new RuntimeException('Unexpected symlink in export directory');
                }
            }
            return "$root/$resume";
        }

        return $root . '/' . bin2hex(random_bytes(8));
    }
}
