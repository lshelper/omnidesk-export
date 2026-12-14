<?php

namespace Omnidesk\Export;

use RuntimeException;
use Throwable;

final class ExportLog
{
    private $stream;
    private $directory;
    private $interval;
    private $started;
    private $lastProgress;
    private $warnings = 0;
    private $retries = 0;
    private $recovered = 0;
    private $limits = 0;
    private $stage = 'initialize';
    private $context = [];
    private $checkpoint = [];
    private $reported = false;
    private $requests = [
        'cases' => 0,
        'messages' => 0,
        'history' => 0,
        'profiles' => 0,
        'dictionaries' => 0,
        'attachments' => 0,
    ];
    private $extra = [
        'retries' => 0,
        'profile_hits' => 0,
        'staff_page_hits' => 0,
        'replayed_cases' => 0,
    ];

    public function __construct(int $interval = 60)
    {
        $this->interval = $interval;
    }

    public function open(string $directory, array $options): void
    {
        $this->directory = $directory;
        $path = "$directory/export.log";
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Invalid export.log');
        }
        $this->stream = fopen($path, 'ab');
        if (!$this->stream || !chmod($path, 0600)) {
            throw new RuntimeException('Cannot open export.log');
        }
        $this->started = $this->lastProgress = microtime(true);
        $query = $options['query'];
        $this->event(is_file("$directory/state.json") ? 'RESUME' : 'START', [
            'from' => gmdate('Y-m-d', $query['from_time']),
            'to' => gmdate('Y-m-d', $query['to_time']),
            'format' => $options['format'],
            'channel' => $query['channel'] ?? 'all',
            'group' => $query['group_id'] ?? 'all',
            'status' => $query['status'] ?? 'all',
            'labels' => implode(',', $query['labels'] ?? []) ?: 'all',
            'attachments' => (int)!empty($options['attachments']),
            'notes' => (int)$options['notes'],
            'metadata_only' => (int)$options['metadataOnly'],
            'dictionaries' => (int)!empty($options['dictionaries']),
            'resolve_names' => (int)!empty($options['resolveNames']),
            'interval_s' => $this->interval,
        ]);
    }

    public function stage(string $stage, array $context = []): void
    {
        $this->stage = $stage;
        $this->context = $context;
    }

    public function saved(array $state): void
    {
        $this->checkpoint = [
            'indexed' => $state['indexed'] ?? 0,
            'saved' => $state['done'],
            'resume' => basename($this->directory),
        ];
    }

    public function progress(array $fields): void
    {
        $now = microtime(true);
        if ($now - $this->lastProgress >= $this->interval) {
            $this->lastProgress = $now;
            $this->event('PROGRESS', ['stage' => $this->stage] + $fields);
        }
    }

    public function retry(array $fields): void
    {
        $this->retries++;
        $this->event('HTTP_RETRY', $fields + $this->context, 'WARN');
    }

    public function recovered(array $fields): void
    {
        $this->recovered++;
        $this->event('HTTP_RECOVERED', $fields + $this->context);
    }

    public function rateLimit(int $status, int $seconds): void
    {
        $this->limits++;
        $this->event('RATE_LIMIT_WAIT', ['status' => $status, 'delay_s' => $seconds], 'WARN');
    }

    public function failed(Throwable $error): void
    {
        if (!$this->stream) {
            return;
        }
        // Never forward arbitrary exception messages, URLs or API response bodies.
        $fields = ['stage' => $this->stage] + $this->context;
        $message = $error->getMessage();
        $fields['reason'] = 'unexpected';
        foreach ([
            'Omnidesk HTTP' => 'http',
            'Omnidesk connection' => 'connection',
            'Insufficient disk' => 'disk_limit',
            'Cannot measure' => 'disk_unknown',
            'Incomplete attachment' => 'attachment_short',
            'Oversized attachment' => 'attachment_large',
            'Invalid attachment URL' => 'attachment_url',
            'Missing or changed' => 'integrity',
            'Missing or replaced' => 'integrity',
            'Checksum mismatch' => 'checksum',
            'Resume requires' => 'options_mismatch',
            'Incompatible index' => 'index_version',
            'Export already complete' => 'already_complete',
            'Filter mismatch' => 'filter_mismatch',
            'Message list changed' => 'messages_changed',
            'Unexpected history count' => 'history_count',
            'Repeated history page' => 'history_duplicate',
            'Unexpected message count' => 'message_count',
            'Missing rate_limit' => 'unknown_rate',
            'Invalid' => 'invalid_data',
            'Cannot' => 'io',
        ] as $prefix => $reason) {
            if (strpos($message, $prefix) === 0) {
                $fields['reason'] = $reason;
                break;
            }
        }
        if (preg_match('/\bcase=(\d+)\b/', $message, $case)) {
            $fields['case'] = $case[1];
        }
        if (preg_match('/\bmessage=(\d+)\b/', $message, $match)) {
            $fields['message'] = $match[1];
        }
        if (preg_match('/\bpage=(\d+)\b/', $message, $page)) {
            $fields['page'] = $page[1];
        }
        $knownFields = [
            'created_at', 'sent_at', 'closed_at', 'custom_fields', 'group_id', 'labels', 'staff_id', 'user_id', 'rated_staff_id',
            'subject', 'channel_source', 'content', 'content_html', 'sent_via_rule', 'user_full_name', 'type', 'language_id',
            'rating', 'rating_comment', 'case_number', 'first_response_speed', 'status', 'priority', 'channel',
        ];
        if (preg_match('/^(?:Invalid|Filter mismatch:) ([a-z_]+)\b/', $message, $field)
            && in_array($field[1], $knownFields, true)) {
            $fields['field'] = $field[1];
        }
        if ($error->getCode() >= 400 && $error->getCode() <= 599) {
            $fields['status'] = $error->getCode();
        }
        if (preg_match('/\b(export\.zip|readme\.md|index\.jsonl|tickets\.jsonl|tickets\.csv|messages\.csv|attachments\.tar|(?:state|manifest|dictionaries)\.json)\b/', $message, $match)) {
            $fields['output'] = $match[1];
        }
        $this->event('EXPORT_FAILED', $fields, 'ERROR');
        if ($this->checkpoint && !is_file($this->directory . '/manifest.json')) {
            $this->event('CHECKPOINT', $this->checkpoint);
        }
    }

    public function request(string $resource, bool $retry): void
    {
        $section = [
            'case' => 'cases',
            'message' => 'messages',
            'changelog' => 'history',
            'profile' => 'profiles',
            'attachment' => 'attachments',
        ][$resource] ?? 'dictionaries';
        $this->requests[$section]++;
        if ($retry) {
            $this->extra['retries']++;
        }
    }

    public function cacheHit(string $counter): void
    {
        $this->extra[$counter]++;
    }

    public function replayedCase(): void
    {
        $this->extra['replayed_cases']++;
    }

    public function requestSummary(): void
    {
        if (!$this->reported) {
            $this->event('REQUESTS', ['total' => array_sum($this->requests)] + $this->requests + $this->extra);
            $this->reported = true;
        }
    }

    public function result(int $requests, bool $success): void
    {
        if (!$this->stream) {
            return;
        }
        $this->requestSummary();
        $this->event('API', [
            'requests' => $requests,
            'retries' => $this->retries,
            'recovered' => $this->recovered,
            'rate_limits' => $this->limits,
        ]);
        $this->event('RESULT', [
            'errors' => (int)!$success,
            'warnings' => $this->warnings,
            'duration_s' => (int)(microtime(true) - $this->started),
        ]);
    }

    public function event(string $event, array $fields = [], string $level = 'INFO'): void
    {
        if (!$this->stream) {
            return;
        }
        if ($level === 'WARN') {
            $this->warnings++;
        }
        $line = gmdate('Y-m-d\TH:i:s\Z') . " $level $event";
        foreach ($fields as $key => $value) {
            $line .= " $key=" . preg_replace('/[^a-zA-Z0-9.,_:%\/-]/', '_', (string)$value);
        }
        $line .= "\n";
        if (@fwrite($this->stream, $line) !== strlen($line) || !@fflush($this->stream)) {
            $this->close();
            fwrite(STDERR, "Cannot write export.log\n");
        }
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }
}
