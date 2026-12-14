<?php

namespace Omnidesk\Export;

use RuntimeException;

final class ExportFiles
{
    private const INDEX_VERSION = 12;

    private $dir;
    private $log;
    private $disk;
    private $rateState;
    private $index;
    private $indexHash;
    private $outputs = [];
    private $hashes = [];
    private $archive;
    private $state;
    private $format;
    private $started;
    private $initialCount;
    private $initialWait;

    public function __construct(
        string $directory,
        array $options,
        ?ExportLog $log = null,
        int $minFreeGb = 5,
        bool $createDirectory = false
    ) {
        $this->dir = $directory;
        $this->format = $options['format'];
        $this->rateState = new ExportRateState(dirname($directory), $options['host']);
        try {
            $this->log = $log ?? new ExportLog();
            if ($createDirectory) {
                // Check the parent under the account lock before creating any job files.
                $parentDisk = new ExportDisk(dirname($directory), $minFreeGb, $this->log);
                $parentDisk->check();
                if (!mkdir($directory, 0700)) {
                    throw new RuntimeException('Cannot create export');
                }
            }
            $this->disk = new ExportDisk($directory, $minFreeGb, $this->log);
            $this->initialize($directory, $options);
        } catch (\Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    private function initialize(string $directory, array $options): void
    {
        // The archive may have been published just before the process stopped.
        if (is_file("$directory/export.zip") || is_link("$directory/export.zip")) {
            throw new RuntimeException('Export already complete');
        }
        $this->state = [
            'indexVersion' => self::INDEX_VERSION,
            'attachmentPathVersion' => 3,
            'committedIntervals' => 0,
            'nextFrom' => $options['query']['from_time'],
            'indexOffset' => 0,
            'indexSha256' => hash('sha256', ''),
            'options' => $options,
            'done' => 0,
            'messages' => 0,
            'user_messages' => 0,
            'staff_messages' => 0,
            'automation_messages' => 0,
            'unknown_messages' => 0,
            'messageStaff' => [],
            'messageRatings' => [],
            'notes' => 0,
            'attachmentCount' => 0,
            'position' => 0,
            'offsets' => [],
        ];
        $resume = is_file("$directory/state.json");
        if ($resume) {
            $this->state = json_decode(file_get_contents("$directory/state.json"), true, 512, JSON_THROW_ON_ERROR);
            if (($this->state['indexVersion'] ?? null) !== self::INDEX_VERSION) {
                throw new RuntimeException('Incompatible index. Start a new export without --resume.');
            }
            $checksum = $this->state['stateSha256'] ?? null;
            unset($this->state['stateSha256']);
            if ($checksum !== $this->stateChecksum()) {
                throw new RuntimeException('Invalid state checksum');
            }
            if ($this->state['options'] !== $options) {
                throw new RuntimeException('Resume requires the original export parameters and account');
            }
            $this->validateCursor();
            if (!empty($this->state['complete'])
                && (is_file("$directory/manifest.json") || !is_file("$directory/index.jsonl"))) {
                throw new RuntimeException('Export already complete');
            }
            if (!empty($options['attachments']) && ($this->state['attachmentPathVersion'] ?? null) !== 3) {
                throw new RuntimeException('Incompatible index. Start a new attachment export without --resume.');
            }
        }

        $this->log->open($directory, $options);
        if ($resume) {
            $this->log->saved($this->state);
            $this->log->event('RESTORE', $this->counts() + ['indexed' => $this->state['indexed'] ?? 0]);
            if (!empty($this->state['complete'])) {
                // Only discard temporary packaging files when no ZIP exists.
                $this->log->stage('package');
                (new ExportPackage($directory, $this->disk))->discardUnpublished();
                $this->log->event('PACKAGE_REBUILD');
            }
            $this->checkDisk();
        } else {
            $this->save();
        }
        $this->index = fopen("$directory/index.jsonl", $this->hasIndex() ? 'rb' : 'c+b');
        if (!$this->index) {
            throw new RuntimeException('Cannot open case index');
        }
        if ($this->hasIndex()) {
            $this->verifyIndex(false);
        }
    }

    private function verifyIndex(bool $allowUncommittedTail): void
    {
        $offset = $this->state['indexOffset'];
        $stat = fstat($this->index);
        if (!$stat || $stat['size'] < $offset || (!$allowUncommittedTail && $stat['size'] !== $offset)) {
            throw new RuntimeException('Invalid index.jsonl size');
        }

        $hash = hash_init('sha256');
        if (!rewind($this->index) || ($offset > 0 && hash_update_stream($hash, $this->index, $offset) !== $offset)) {
            throw new RuntimeException('Cannot read index.jsonl');
        }
        if (hash_final(hash_copy($hash)) !== $this->state['indexSha256']) {
            throw new RuntimeException('Checksum mismatch for index.jsonl. Restore the original or start a new export.');
        }
        $this->indexHash = $hash;
    }

    public function close(): void
    {
        foreach ($this->outputs as $stream) {
            fclose($stream);
        }
        if (is_resource($this->index)) {
            fclose($this->index);
        }
        $this->rateState->close();
    }

    public function rateState(): ExportRateState
    {
        return $this->rateState;
    }

    public function hasIndex(): bool
    {
        return isset($this->state['total']);
    }

    public function restoreIndex(): array
    {
        $this->rollbackInterval();
        if (!rewind($this->index)) {
            throw new RuntimeException('Cannot rewind case index');
        }
        $seen = [];
        while (($line = fgets($this->index)) !== false) {
            $case = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $seen[$case['case_id']] = true;
        }
        if (count($seen) !== ($this->state['indexed'] ?? 0)
            || ftell($this->index) !== ($this->state['indexOffset'] ?? 0)) {
            throw new RuntimeException('Invalid saved index');
        }

        return [$this->state['nextFrom'], $seen];
    }

    public function rollbackInterval(): void
    {
        $this->verifyIndex(true);
        $offset = $this->state['indexOffset'];
        if (!ftruncate($this->index, $offset) || fseek($this->index, $offset) !== 0) {
            throw new RuntimeException('Cannot restore index');
        }
    }

    public function commitInterval(int $nextFrom, int $count): void
    {
        if (!fflush($this->index) || ($offset = ftell($this->index)) === false) {
            throw new RuntimeException('Cannot save index position');
        }
        $this->state['indexOffset'] = $offset;
        $this->state['indexSha256'] = hash_final(hash_copy($this->indexHash));
        $this->state['committedIntervals']++;
        $this->state['nextFrom'] = $nextFrom;
        $this->state['indexed'] = $count;
        $this->save();
    }

    public function addCase(array $case): void
    {
        hash_update($this->indexHash, $this->writeLine($this->index, $case));
    }

    public function finishIndex(int $total): void
    {
        if (!fflush($this->index)) {
            throw new RuntimeException('Cannot flush index');
        }
        $this->verifyIndex(false);
        $this->state['total'] = $total;
        $this->save();
    }

    public function dictionaries(ExportClient $client, callable $progress): array
    {
        if (empty($this->state['options']['dictionaries'])) {
            return [];
        }

        $path = $this->dir . '/dictionaries.json';
        if (isset($this->state['dictionaryHash'])) {
            return json_decode($this->verifiedDictionaryJson(), true, 512, JSON_THROW_ON_ERROR);
        }

        $builder = new ExportDictionaries();
        if (!rewind($this->index)) {
            throw new RuntimeException('Cannot read index for dictionaries');
        }
        $count = 0;
        while (($line = fgets($this->index)) !== false) {
            $builder->collect(json_decode($line, true, 512, JSON_THROW_ON_ERROR));
            $count++;
        }
        if ($count !== $this->state['total']) {
            throw new RuntimeException('Incomplete index for dictionaries');
        }
        $data = $builder->load($client, $progress, $this->log);
        $json = $this->writeJson($path, array_map(static function (array $entries): object {
            return (object)$entries;
        }, $data));
        $this->state['dictionaryHash'] = hash('sha256', $json);
        $this->save();

        return $data;
    }

    public function completeMessageDictionaries(array $data, ExportClient $client, callable $progress): array
    {
        $missing = array_diff_key($this->state['messageStaff'], $data['staff'] ?? []);
        $ratings = array_diff_key($this->state['messageRatings'], $data['ratings'] ?? []);
        if (!$missing && !$ratings) {
            return $data;
        }

        $builder = new ExportDictionaries();
        foreach (array_keys($missing) as $id) {
            $builder->collectStaff($id);
        }
        foreach (array_keys($ratings) as $code) {
            $builder->collectRating($code);
        }
        $extra = $builder->load($client, $progress, $this->log);
        $data['staff'] += $extra['staff'];
        $data['ratings'] += $extra['ratings'];
        $this->verifiedDictionaryJson();
        $sections = array_map(static function (array $entries): object {
            return (object)$entries;
        }, $data);
        // Keep both valid digests across the atomic dictionary replacement.
        $path = $this->dir . '/dictionaries.json';
        $json = $this->writeJson($path . '.next', $sections);
        $this->state['nextDictionaryHash'] = hash('sha256', $json);
        $this->save();
        if (!rename($path . '.next', $path)) {
            throw new RuntimeException('Cannot update dictionaries.json');
        }
        $this->state['dictionaryHash'] = $this->state['nextDictionaryHash'];
        unset($this->state['nextDictionaryHash']);
        $this->save();
        if ($missing) {
            $this->log->event('STAFF_ADDED', ['count' => count($missing)]);
        }

        return $data;
    }

    private function verifiedDictionaryJson(): string
    {
        $path = $this->dir . '/dictionaries.json';
        clearstatcache(true, $path);
        $json = is_file($path) ? file_get_contents($path) : false;
        if (isset($this->state['nextDictionaryHash']) && $json !== false
            && hash('sha256', $json) === $this->state['nextDictionaryHash']) {
            $this->state['dictionaryHash'] = $this->state['nextDictionaryHash'];
            unset($this->state['nextDictionaryHash']);
        }
        if ($json === false || hash('sha256', $json) !== $this->state['dictionaryHash']) {
            throw new RuntimeException('Missing or changed dictionaries.json. Restore the original or start a new export.');
        }

        return $json;
    }

    public function pending(): iterable
    {
        $this->started = microtime(true);
        $this->initialCount = $this->state['done'];
        $headers = $this->format === 'csv' ? [
            'tickets.csv' => [
                'case_id', 'created_at', 'channel', 'group_id', 'status', 'subject',
                'case_number', 'closed_at', 'labels', 'priority', 'rating', 'staff_id', 'first_response_speed',
                'user_id', 'rated_staff_id', 'rating_comment', 'updated_at', 'language_id', 'deleted', 'spam',
            ],
            'messages.csv' => [
                'case_id', 'message_id', 'created_at', 'sent_at', 'author', 'note', 'content', 'staff_id', 'user_id',
                'rating', 'rating_comment', 'rated_staff_id',
            ],
        ] : ['tickets.jsonl' => []];
        if ($this->format === 'csv') {
            $options = $this->state['options'];
            if (!empty($options['includeSource'])) {
                $headers['tickets.csv'][] = 'channel_source';
            }
            if (!empty($options['customFields'])) {
                $headers['tickets.csv'][] = 'custom_fields';
            }
            $headers['tickets.csv'][] = 'first_staff_reply_seconds';
            if (!empty($options['resolveNames'])) {
                $headers['tickets.csv'] = array_merge($headers['tickets.csv'], ExportDictionaries::COLUMNS);
            }
            if (!empty($options['history'])) {
                $headers['tickets.csv'][] = 'history';
            }
            if (!empty($options['includeClients'])) {
                $headers['tickets.csv'][] = 'client';
            }
            if (!empty($options['includeHtml'])) {
                $headers['messages.csv'][] = 'content_html';
            }
        }
        if (!empty($this->state['options']['attachments'])) {
            $headers['attachments.tar'] = [];
            if ($this->format === 'csv') {
                $headers['messages.csv'][] = 'attachments';
            }
        }
        $expected = $this->state['done'] > 0 || !empty($this->state['complete']) ? $headers : [];
        $checksums = $this->state['sha256'] ?? [];
        if (!is_array($checksums) || count($expected) !== count($checksums) || array_diff_key($expected, $checksums)) {
            throw new RuntimeException('Invalid package file list or checksums');
        }
        foreach ($headers as $name => $columns) {
            $path = $this->dir . '/' . $name;
            $offset = $this->state['offsets'][$name] ?? 0;
            $saved = $this->state['outputIds'][$name] ?? null;
            clearstatcache(true, $path);
            if (is_link($path) || (($saved !== null || $offset > 0) && !is_file($path))) {
                throw new RuntimeException("Missing or replaced output: $name");
            }
            $stream = fopen($path, 'c+b');
            if (!$stream) {
                throw new RuntimeException("Cannot open output: $name");
            }
            $this->outputs[$name] = $stream;
            $stat = fstat($stream);
            if (!$stat || ($saved !== null && $saved !== [$stat['dev'], $stat['ino']])) {
                throw new RuntimeException("Missing or replaced output: $name");
            }
            $this->state['outputIds'][$name] = [$stat['dev'], $stat['ino']];
            $hash = hash_init('sha256');
            if ($stat['size'] < $offset || ($offset > 0 && hash_update_stream($hash, $stream, $offset) !== $offset)) {
                throw new RuntimeException('Cannot restore output');
            }
            if ($saved !== null && hash_final(hash_copy($hash)) !== ($this->state['sha256'][$name] ?? null)) {
                throw new RuntimeException("Checksum mismatch for output: $name");
            }
            $this->hashes[$name] = $hash;
            if (!ftruncate($stream, $offset) || fseek($stream, $offset) !== 0) {
                throw new RuntimeException('Cannot restore output');
            }
            if (!$offset && $columns) {
                $this->csv($name, $columns);
            }
        }
        if (isset($this->outputs['attachments.tar'])) {
            $this->archive = new AttachmentArchive(
                $this->outputs['attachments.tar'],
                $this->hashes['attachments.tar'],
                $this->disk,
                $this->log
            );
        }
        $this->log->event('INTEGRITY_OK', [
            'index' => 'ok',
            'dictionaries' => isset($this->state['dictionaryHash']) ? 'ok' : 'off',
            'outputs' => count($this->outputs),
        ]);
        if (fseek($this->index, $this->state['position']) !== 0) {
            throw new RuntimeException('Cannot seek index');
        }
        // A saved ticket is skipped by position. Only an uncommitted ticket can match.
        $marker = $this->dir . '/active-case';
        $previous = is_file($marker) && !is_link($marker) ? file_get_contents($marker) : null;
        while (($line = fgets($this->index)) !== false) {
            // Keep nested JSON objects intact, including {} and numeric property names.
            $case = (array)json_decode($line, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            $id = (string)$case['case_id'];
            if ($previous === $id) {
                $this->log->replayedCase();
            }
            if (is_link("$marker.tmp") || file_put_contents("$marker.tmp", $id) !== strlen($id)
                || !rename("$marker.tmp", $marker)) {
                throw new RuntimeException('Cannot save active case');
            }
            yield $case;
        }
        if (is_file($marker) && !unlink($marker)) {
            throw new RuntimeException('Cannot clear active case');
        }
    }

    public function attachments(ExportClient $client, int $caseId, int $messageId, array $items, string $html = ''): array
    {
        $files = $this->archive->add($client, $this->state['options']['host'], $caseId, $messageId, $items, $html);
        $this->log->stage('messages', ['case' => $caseId]);

        return $files;
    }

    public function append(array $case, array $messages): void
    {
        foreach ($this->outputs as $name => $stream) {
            $stat = fstat($stream);
            if (!$stat || $stat['size'] !== ftell($stream)) {
                throw new RuntimeException("Missing or changed output: $name");
            }
        }

        if ($this->format === 'csv') {
            $case['labels'] = json_encode($case['labels'] ?? [], JSON_THROW_ON_ERROR);
            if (isset($case['label_names'])) {
                $case['label_names'] = json_encode($case['label_names'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            foreach (['history', 'client', 'custom_fields'] as $field) {
                if (isset($case[$field])) {
                    $case[$field] = json_encode($case[$field], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
            }
            $this->csv('tickets.csv', $case);
            foreach ($messages as $message) {
                if (isset($message['attachments'])) {
                    $message['attachments'] = json_encode($message['attachments'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
                $this->csv('messages.csv', ['case_id' => $case['case_id']] + $message);
            }
        } else {
            $line = $this->writeLine($this->outputs['tickets.jsonl'], $case + ['messages' => $messages]);
            hash_update($this->hashes['tickets.jsonl'], $line);
        }
        $this->state['done']++;
        $this->state['messages'] += count($messages);
        foreach ($messages as $message) {
            if ($this->state['options']['dictionaries']) {
                foreach (['staff_id', 'rated_staff_id'] as $field) {
                    if (!empty($message[$field])) {
                        $this->state['messageStaff'][$message[$field]] = true;
                    }
                }
                if (isset($message['rating'])) {
                    $this->state['messageRatings'][$message['rating']] = true;
                }
            }
            $this->state[$message['author'] . '_messages']++;
            $this->state['notes'] += $message['note'];
            foreach ($message['attachments'] ?? [] as $attachment) {
                if ($attachment['path'] === null) {
                    $this->state['skippedAttachments'] = ($this->state['skippedAttachments'] ?? 0) + 1;
                } else {
                    $this->state['attachmentCount']++;
                    if (!empty($attachment['inline'])) {
                        $this->state['inlineImages'] = ($this->state['inlineImages'] ?? 0) + 1;
                    }
                    if (!empty($attachment['size_mismatch'])) {
                        $this->state['savedMismatch'] = ($this->state['savedMismatch'] ?? 0) + 1;
                    }
                }
            }
        }
        $this->save();
    }

    public function checkDisk(): void
    {
        $this->disk->check();
    }

    public function counts(): array
    {
        return ['saved' => $this->state['done'], 'total' => $this->state['total'] ?? 0];
    }

    public function totals(): array
    {
        return [
            'tickets' => $this->state['done'],
            'total' => $this->state['total'] ?? 0,
            'messages' => $this->state['messages'],
            'notes' => $this->state['notes'],
            'user_messages' => $this->state['user_messages'],
            'staff_messages' => $this->state['staff_messages'],
            'automation_messages' => $this->state['automation_messages'],
            'unknown_messages' => $this->state['unknown_messages'],
            'attachment_mb' => round(($this->state['offsets']['attachments.tar'] ?? 0) / 1048576, 2),
            'files' => $this->state['attachmentCount'],
            'files_skipped' => $this->state['skippedAttachments'] ?? 0,
            'size_mb' => round(array_sum($this->state['offsets']) / 1048576, 2),
        ];
    }

    public function summary(ExportClient $client): string
    {
        $done = $this->state['done'];
        $total = $this->state['total'];
        $remaining = $total - $done;
        $secondsPerCase = 60 / $client->rate();
        if ($this->initialWait === null) {
            $this->initialWait = $client->extraWait();
        }
        if ($this->started && $done > $this->initialCount) {
            $elapsed = microtime(true) - $this->started - ($client->extraWait() - $this->initialWait);
            $secondsPerCase = max($secondsPerCase, $elapsed / ($done - $this->initialCount));
        }
        $eta = $remaining > 0 ? $remaining * $secondsPerCase + $client->pendingWait() : 0;

        $this->log->progress($this->counts() + [
            'messages' => $this->state['messages'],
            'files' => $this->state['attachmentCount'],
            'files_skipped' => $this->state['skippedAttachments'] ?? 0,
            'size_mb' => round(array_sum($this->state['offsets']) / 1048576, 2),
            'eta' => ExportClient::duration($eta),
            'requests' => $client->requests(),
        ]);

        return sprintf(
            'Cases %d/%d (%d%%), messages %d | %s | ETA ~%s',
            $done,
            $total,
            $total ? (int)floor(100 * $done / $total) : 100,
            $this->state['messages'],
            $client->statistics(),
            ExportClient::duration($eta)
        );
    }

    public function finish(array $unresolved): void
    {
        if ($this->state['done'] !== $this->state['total']) {
            throw new RuntimeException('Incomplete index');
        }
        $options = $this->state['options'];
        $query = $options['query'];
        $files = array_keys($this->outputs);
        if (!empty($options['dictionaries'])) {
            $this->verifiedDictionaryJson();
            $files[] = 'dictionaries.json';
        }
        if ($this->archive && empty($this->state['complete'])) {
            $this->archive->finish();
        }
        $this->verifyOutputs();
        $this->log->event('INTEGRITY_OK', ['files' => count($files), 'sha256' => 'ok']);
        $this->state['complete'] = true;
        $this->save();
        $checksums = $this->state['sha256'];
        if (!empty($options['dictionaries'])) {
            $checksums['dictionaries.json'] = $this->state['dictionaryHash'];
        }
        $this->log->stage('package');
        $this->log->requestSummary();
        $this->log->event('PACKAGE_START');
        $package = new ExportPackage($this->dir, $this->disk);
        $entryCount = $package->publish([
            'schema_version' => '1.7',
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'source' => 'omnidesk',
            'format' => $this->format,
            'dictionaries' => $options['dictionaries'],
            'resolve_names' => $options['resolveNames'],
            'filters' => [
                'from' => gmdate('Y-m-d', $query['from_time']),
                'to' => gmdate('Y-m-d', $query['to_time']),
                'timezone' => 'UTC',
                'channel' => $query['channel'] ?? null,
                'group' => $query['group_id'] ?? null,
                'status' => $query['status'] ?? null,
                'labels' => $query['labels'] ?? [],
                'include_active_chats' => isset($query['show_active_chats']),
                'include_merged_cases' => isset($query['show_merged_cases']),
                'include_notes' => $options['notes'],
                'metadata_only' => $options['metadataOnly'],
                'include_attachments' => $options['attachments'],
                'include_history' => $options['history'],
                'include_html' => $options['includeHtml'],
                'include_clients' => $options['includeClients'],
                'include_source' => $options['includeSource'],
                'custom_fields' => $options['customFields'],
            ],
            'statistics' => [
                'tickets' => $this->state['done'],
                'messages' => $this->state['messages'],
                'user_messages' => $this->state['user_messages'],
                'staff_messages' => $this->state['staff_messages'],
                'automation_messages' => $this->state['automation_messages'],
                'unknown_messages' => $this->state['unknown_messages'],
                'notes' => $this->state['notes'],
                'attachments' => $this->state['attachmentCount'],
                'inline_images' => $this->state['inlineImages'] ?? 0,
                'attachments_size_mismatch_saved' => $this->state['savedMismatch'] ?? 0,
                'attachments_skipped' => $this->state['skippedAttachments'] ?? 0,
            ],
            'unresolved' => (object)$unresolved,
            'files' => $files,
            'sha256' => $checksums,
        ]);
        $this->log->event('PACKAGE_READY', ['files' => $entryCount, 'sha256' => 'ok']);
        fclose($this->index);
        unlink($this->dir . '/index.jsonl');
    }

    private function verifyOutputs(): void
    {
        foreach ($this->outputs as $name => $stream) {
            if (!fflush($stream) || ($offset = ftell($stream)) === false) {
                throw new RuntimeException("Cannot flush output: $name");
            }
            $path = $this->dir . '/' . $name;
            clearstatcache(true, $path);
            $stat = is_file($path) && !is_link($path) ? stat($path) : false;
            if (!$stat || [$stat['dev'], $stat['ino']] !== $this->state['outputIds'][$name]
                || $stat['size'] !== $offset
                || hash_file('sha256', $path) !== hash_final(hash_copy($this->hashes[$name]))) {
                throw new RuntimeException("Missing or changed output: $name");
            }
        }
    }

    private function stateChecksum(): string
    {
        return hash('sha256', json_encode($this->state, JSON_THROW_ON_ERROR));
    }

    private function validateCursor(): void
    {
        $query = $this->state['options']['query'];
        $start = $query['from_time'];
        $end = $query['to_time'] + 1;
        $intervals = $this->state['committedIntervals'] ?? null;
        $days = intdiv($end - $start + 86399, 86400);
        if (!is_int($intervals) || $intervals < 0 || $intervals > $days
            || ($this->state['nextFrom'] ?? null) !== min($end, $start + $intervals * 86400)
            || ($this->hasIndex() && $intervals !== $days)) {
            throw new RuntimeException('Invalid saved index cursor');
        }
    }

    private function save(): void
    {
        foreach ($this->outputs as $name => $stream) {
            if (!fflush($stream) || ($offset = ftell($stream)) === false) {
                throw new RuntimeException('Cannot flush output');
            }
            $this->state['offsets'][$name] = $offset;
            $this->state['sha256'][$name] = hash_final(hash_copy($this->hashes[$name]));
        }
        if ($this->outputs) {
            $this->state['position'] = ftell($this->index);
            if ($this->state['position'] === false) {
                throw new RuntimeException('Cannot read index position');
            }
        }
        $this->validateCursor();
        $this->writeJson($this->dir . '/state.json', $this->state + ['stateSha256' => $this->stateChecksum()]);
        $this->log->saved($this->state);
    }

    private function writeJson(string $file, array $data): string
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $this->disk->check(strlen($json));
        if (file_put_contents("$file.tmp", $json) !== strlen($json) || !rename("$file.tmp", $file)) {
            throw new RuntimeException('Cannot save ' . basename($file));
        }

        return $json;
    }

    private function writeLine($stream, array $row): string
    {
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $this->disk->check(strlen($line));
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new RuntimeException('Cannot write JSONL');
        }

        return $line;
    }

    private function csv(string $name, array $row): void
    {
        foreach ($row as $key => $value) {
            if (is_string($value) && preg_match('/^(?:[\t\r\n]|[\s\x00-\x1f]*[=+@-])/u', $value)) {
                $row[$key] = "'" . $value;
            }
        }
        $buffer = fopen('php://memory', 'w+b');
        try {
            $size = fputcsv($buffer, $row, ',', '"', '');
            if ($size === false || !rewind($buffer)) {
                throw new RuntimeException('Cannot encode CSV');
            }
            $this->disk->check($size);
            $line = stream_get_contents($buffer);
            if ($line === false || strlen($line) !== $size || fwrite($this->outputs[$name], $line) !== $size) {
                throw new RuntimeException('Cannot write CSV');
            }
            hash_update($this->hashes[$name], $line);
        } finally {
            fclose($buffer);
        }
    }
}
