<?php

namespace Omnidesk\Export;

use RuntimeException;

final class ExportService
{
    private $client;

    public function __construct(ExportClient $client)
    {
        $this->client = $client;
    }

    public function run(
        string $directory,
        array $options,
        callable $progress,
        int $logInterval = 60,
        int $minFreeGb = 5,
        bool $createDirectory = false
    ): void
    {
        $options += ['dictionaries' => true, 'resolveNames' => false, 'attachments' => false];
        $options += [
            'history' => false,
            'includeHtml' => false,
            'includeClients' => false,
            'includeSource' => false,
            'customFields' => [],
        ];
        if ($options['metadataOnly'] && ($options['includeHtml'] || $options['includeClients']
            || $options['includeSource'] || $options['customFields'])) {
            throw new RuntimeException('HTML, client details, channel source and custom fields require --metadataOnly=0');
        }
        if ($options['attachments'] && $options['metadataOnly']) {
            throw new RuntimeException('Attachments require message content');
        }
        if ($options['resolveNames'] && !$options['dictionaries']) {
            throw new RuntimeException('Name resolution requires dictionaries');
        }
        if ($logInterval < 1 || $logInterval > 86400 || $minFreeGb < 1 || $minFreeGb > 1000000) {
            throw new RuntimeException('Invalid export log interval or disk reserve');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required for export.zip');
        }
        $log = new ExportLog($logInterval);
        $files = null;
        $success = false;
        try {
            $files = new ExportFiles($directory, $options, $log, $minFreeGb, $createDirectory);
            $progress("Directory: $directory");
            $this->client->useRateState($files->rateState(), $progress, $log);
            if (!$files->hasIndex()) {
                $log->stage('index');
                $log->event('INDEX_START');
                $this->index($files, $options, $progress, $log);
                $log->event('INDEX_DONE', ['tickets' => $files->counts()['total']]);
            }

            $log->stage('dictionaries');
            $data = $files->dictionaries($this->client, $progress);
            if ($data) {
                $log->event('DICTIONARIES', array_map('count', $data));
            }
            $log->stage('outputs');
            $log->event('EXPORT_START', $files->counts());
            $progress($files->summary($this->client));
            foreach ($files->pending() as $case) {
                $log->stage('messages', ['case' => $case['case_id']]);
                $files->checkDisk();
                $messages = $this->messages($case['case_id'], $options, $options['attachments'] ? $files : null);
                $case['first_staff_reply_seconds'] = self::firstStaffReplySeconds($messages);
                if ($options['resolveNames']) {
                    $case += ExportDictionaries::names($case, $data);
                }
                if ($options['history']) {
                    $log->stage('history', ['case' => $case['case_id']]);
                    $case['history'] = $this->history($case['case_id'], $options['customFields'], $log);
                }
                if ($options['includeClients']) {
                    $log->stage('profile', ['case' => $case['case_id']]);
                    $case['client'] = $case['user_id'] ? $this->client->profile($case['user_id']) : null;
                }
                $log->stage('write', ['case' => $case['case_id']]);
                $files->append($case, $messages);
                $progress($files->summary($this->client));
            }
            $log->stage('dictionaries');
            $data = $files->completeMessageDictionaries($data, $this->client, $progress);
            $unresolved = ExportDictionaries::unresolved($data);
            foreach ($unresolved as $section => $ids) {
                $log->event('UNRESOLVED', ['section' => $section, 'count' => count($ids)], 'WARN');
                $progress("Unresolved $section: " . count($ids));
            }
            $skipped = $files->totals()['files_skipped'];
            if ($skipped) {
                $progress("Skipped attachments: $skipped (size mismatch)");
            }
            $log->stage('finalize');
            $files->finish($unresolved);
            $success = true;
            $log->event('EXPORT_COMPLETE', $files->totals() + ['unresolved' => array_sum(array_map('count', $unresolved))]);
        } catch (\Throwable $error) {
            $log->failed($error);
            throw $error;
        } finally {
            $log->result($files ? $this->client->requests() : 0, $success);
            $this->client->useRateState(null);
            $log->close();
            if ($files) {
                $files->close();
            }
        }
    }

    public function estimate(string $root, array $options, callable $progress): array
    {
        $options += ['metadataOnly' => false, 'includeSource' => false, 'customFields' => []];
        $state = new ExportRateState($root, $options['host']);
        try {
            $this->client->useRateState($state, $progress);
            $query = $options['query'];
            $progress('[1/3] Counting cases');
            [$total, $first] = $this->samplePage($query, 1);
            $sample = min(100, $total);
            $progress("[2/3] Cases $total, selecting 0/$sample | " . $this->client->statistics());
            $positions = [];
            $weights = [];
            for ($i = 0; $i < $sample; $i++) {
                $start = intdiv($i * $total, $sample);
                $end = intdiv(($i + 1) * $total, $sample);
                $positions[] = random_int($start, $end - 1);
                $weights[] = $end - $start;
            }

            // The generator visits both halves in order, preserving the slice weights.
            $ids = [];
            $profileWeights = [];
            foreach ($this->sampleCases($query, $positions, $total, $first) as $case) {
                $id = (int)$case['case_id'];
                $ticket = $this->ticket($id, $case, $options);
                if (isset($ids[$id])) {
                    throw new RuntimeException('Sample changed. Repeat the estimate.');
                }
                if (!empty($options['includeClients'])) {
                    $userId = $ticket['user_id'];
                    if ($userId) {
                        // Only extrapolate clients seen once. Repeated IDs share one profile.
                        $profileWeights[$userId] = isset($profileWeights[$userId]) ? 1 : $weights[count($ids)];
                    }
                }
                $ids[$id] = true;
                $selected = count($ids);
                if ($selected % 5 === 0 || $selected === $sample) {
                    $progress("[2/3] Selected $selected/$sample | " . $this->client->statistics());
                }
            }
            if (count($ids) !== $sample) {
                throw new RuntimeException('Incomplete sample');
            }

            $progress("[3/3] Reading messages 0/$sample");
            $messages = 0;
            $sampleMessages = 0;
            $messageRequests = 0;
            $attachmentCount = 0;
            $attachmentBytes = 0;
            foreach (array_keys($ids) as $i => $id) {
                $before = $this->client->requests();
                $rows = $this->messages($id, $options, estimate: true);
                $count = count($rows);
                foreach ($rows as $row) {
                    foreach ($row['attachmentSizes'] ?? [] as $size) {
                        if ($size > intdiv(PHP_INT_MAX - $attachmentBytes, $weights[$i])) {
                            throw new RuntimeException('Attachment estimate too large');
                        }
                        $attachmentCount += $weights[$i];
                        $attachmentBytes += $size * $weights[$i];
                    }
                }
                $sampleMessages += $count;
                $messages += $count * $weights[$i];
                $messageRequests += ($this->client->requests() - $before) * $weights[$i];
                $done = $i + 1;
                if ($done % 10 === 0 || $done === $sample) {
                    $progress("[3/3] Sample $done/$sample, messages $sampleMessages | " . $this->client->statistics());
                }
            }

            $days = intdiv($query['to_time'] - $query['from_time'], 86400) + 1;
            // Each UTC day needs at least one list page, including empty days.
            $listPages = $days + intdiv(max(0, $total - 1), 100);
            $requests = $listPages + $messageRequests;
            if (!empty($options['history'])) {
                $requests += $total;
            }
            $requests += array_sum($profileWeights) + $attachmentCount;

            return [
                'cases' => $total,
                'sample' => $sample,
                'messages' => $messages,
                'attachmentCount' => $attachmentCount,
                'attachmentBytes' => $attachmentBytes,
                'requests' => $requests,
                'seconds' => $this->client->projectedSeconds($requests),
            ];
        } finally {
            $this->client->useRateState(null);
            $state->close();
        }
    }

    private function sampleCases(array $query, array $positions, int $total, array $first): iterable
    {
        if (!$positions) {
            return;
        }
        if ($total > 50000) {
            $start = $query['from_time'];
            $end = $query['to_time'];
            if ($start >= $end) {
                throw new RuntimeException('Too many cases in one second');
            }
            $mid = $start + intdiv($end - $start, 2);
            $left = ['to_time' => $mid] + $query;
            $right = ['from_time' => $mid + 1] + $query;
            [$leftCount, $leftRows] = $this->samplePage($left, 1);
            [$rightCount, $rightRows] = $this->samplePage($right, 1);
            if ($leftCount + $rightCount !== $total) {
                throw new RuntimeException('Case count changed. Repeat the estimate.');
            }
            $early = [];
            $late = [];
            foreach ($positions as $position) {
                if ($position < $leftCount) {
                    $early[] = $position;
                } else {
                    $late[] = $position - $leftCount;
                }
            }

            yield from $this->sampleCases($left, $early, $leftCount, $leftRows);
            yield from $this->sampleCases($right, $late, $rightCount, $rightRows);
            return;
        }

        $page = 1;
        $rows = array_values($first);
        foreach ($positions as $position) {
            $target = intdiv($position, 100) + 1;
            if ($target !== $page) {
                $page = $target;
                [$size, $items] = $this->samplePage($query, $page);
                if ($size !== $total) {
                    throw new RuntimeException('Case count changed. Repeat the estimate.');
                }
                $rows = array_values($items);
            }
            $case = $rows[$position % 100] ?? null;
            if (!$case) {
                throw new RuntimeException('Incomplete sample page');
            }
            $this->checkFilters($case, $query);
            yield $case;
        }
    }

    private function samplePage(array $query, int $page): array
    {
        [$total, $rows] = $this->casePage($query, $page);
        $remaining = $total - ($page - 1) * 100;
        if (count($rows) > min(100, $remaining)) {
            throw new RuntimeException('Inconsistent sample size');
        }

        return [$total, $rows];
    }

    private function casePage(array $query, int $page): array
    {
        return $this->client->page('cases.json', $query + [
            'page' => $page,
            'sort' => 'created_at_asc',
            'show_first_response_time' => 'true',
        ], 'case');
    }

    private function index(ExportFiles $files, array $options, callable $progress, ExportLog $log): void
    {
        [$start, $seen] = $files->restoreIndex();
        $query = $options['query'];
        while ($start <= $query['to_time']) {
            $end = min($start + 86400 - 1, $query['to_time']);
            $interval = ['from_time' => $start, 'to_time' => $end] + $query;
            $log->stage('index', ['day' => gmdate('Y-m-d', $start)]);
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $current = [];
                try {
                    foreach ($this->cases($interval) as $id => $case) {
                        if (isset($seen[$id]) || isset($current[$id])) {
                            throw new UnstableCaseList('Duplicate case');
                        }
                        $current[$id] = true;
                        $files->addCase($this->ticket($id, $case, $options));
                    }
                    break;
                } catch (UnstableCaseList $error) {
                    $files->rollbackInterval();
                    $reason = sprintf('%s interval=%d..%d attempt=%d', $error->getMessage(), $start, $end, $attempt);
                    if ($attempt === 3) {
                        throw new RuntimeException($reason);
                    }
                    $log->event('INDEX_RETRY', ['from' => $start, 'attempt' => $attempt], 'WARN');
                    $progress($reason);
                }
            }
            $seen += $current;
            $start = $end + 1;
            $files->commitInterval($start, count($seen));
            $log->progress(['indexed' => count($seen), 'through' => gmdate('Y-m-d', $end)]);
            $progress('Indexed ' . count($seen) . ' through ' . gmdate('Y-m-d', $end) . ' | ' . $this->client->statistics());
        }
        $files->finishIndex(count($seen));
    }

    private function ticket(int $id, array $case, array $options): array
    {
        $metadataOnly = $options['metadataOnly'];
        foreach (['channel', 'status', 'subject'] as $field) {
            if (isset($case[$field]) && !is_string($case[$field])) {
                throw new RuntimeException("Invalid $field case=$id");
            }
        }
        $labels = $case['labels'] ?? [];
        if (!is_array($labels) || array_values($labels) !== $labels) {
            throw new RuntimeException("Invalid labels case=$id");
        }
        foreach ($labels as $key => $label) {
            $labels[$key] = $this->numericId($label, 'labels', $id, 1);
        }

        $number = $this->optionalValue($case, 'case_number');
        if ($number !== null && (!is_string($number) || trim($number) === '' || preg_match('/[\x00-\x1f]/', $number))) {
            throw new RuntimeException("Invalid case_number case=$id");
        }
        $closed = $this->optionalValue($case, 'closed_at');
        if ($closed !== null && !self::parseDate($closed)) {
            throw new RuntimeException("Invalid closed_at case=$id");
        }
        $priority = $this->optionalValue($case, 'priority');
        if (!in_array($priority, [null, 'low', 'normal', 'high', 'critical'], true)) {
            throw new RuntimeException("Invalid priority case=$id");
        }
        [$rating, $comment] = $this->rating($case, $id, $metadataOnly);
        $updated = $this->optionalValue($case, 'updated_at');
        if ($updated !== null && !self::parseDate($updated)) {
            throw new RuntimeException("Invalid updated_at case=$id");
        }
        foreach (['deleted', 'spam'] as $field) {
            if (!in_array($case[$field] ?? null, [null, true, false, 1, 0, '1', '0'], true)) {
                throw new RuntimeException("Invalid $field case=$id");
            }
        }
        $ticket = [
            'case_id' => $id,
            'created_at' => $case['created_at'] ?? '',
            'channel' => $case['channel'] ?? '',
            'group_id' => $this->participantId($case, 'group_id', $id),
            'status' => $case['status'] ?? '',
            'subject' => $metadataOnly ? '' : ($case['subject'] ?? ''),
            'case_number' => $number,
            'closed_at' => $closed,
            'labels' => $labels,
            'priority' => $priority,
            'rating' => $rating,
            'staff_id' => $this->participantId($case, 'staff_id', $id),
            'first_response_speed' => $this->responseMinutes($this->optionalValue($case, 'first_response_speed'), $id),
            'user_id' => $this->participantId($case, 'user_id', $id),
            'rated_staff_id' => $this->participantId($case, 'rated_staff_id', $id),
            'rating_comment' => $comment,
            'updated_at' => $updated,
            'language_id' => $this->participantId($case, 'language_id', $id),
            'deleted' => isset($case['deleted']) ? (int)$case['deleted'] : null,
            'spam' => isset($case['spam']) ? (int)$case['spam'] : null,
        ];
        if ($options['includeSource']) {
            if (isset($case['channel_source']) && !is_string($case['channel_source'])) {
                throw new RuntimeException("Invalid channel_source case=$id");
            }
            $ticket['channel_source'] = $this->optionalValue($case, 'channel_source');
        }
        if ($options['customFields']) {
            $fields = $case['custom_fields'] ?? [];
            if ($fields !== [] && !($fields instanceof \stdClass)) {
                throw new RuntimeException("Invalid custom_fields case=$id");
            }
            $ticket['custom_fields'] = (object)array_intersect_key((array)$fields, array_flip($options['customFields']));
        }

        return $ticket;
    }

    private function rating(array $case, int $id, bool $metadataOnly): array
    {
        $rating = $this->optionalValue($case, 'rating');
        if (!in_array($rating, [null, 'low', 'middle', 'high'], true)) {
            throw new RuntimeException("Invalid rating case=$id");
        }
        $comment = $metadataOnly ? null : $this->optionalValue($case, 'rating_comment');
        if ($comment !== null && !is_string($comment)) {
            throw new RuntimeException("Invalid rating_comment case=$id");
        }

        return [$rating, $comment];
    }

    private function participantId(array $row, string $field, int $caseId): ?int
    {
        $value = $this->optionalValue($row, $field);

        return $value === null ? null : $this->numericId($value, $field, $caseId, 0);
    }

    private function optionalValue(array $case, string $field)
    {
        $value = $case[$field] ?? null;

        return $value === '-' || $value === '' ? null : $value;
    }

    private function numericId($value, string $field, int $caseId, int $minimum): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new RuntimeException("Invalid $field case=$caseId");
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false || $number < $minimum) {
            throw new RuntimeException("Invalid $field case=$caseId");
        }

        return $number;
    }

    private function responseMinutes($value, int $caseId): ?float
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $value)) {
            $value = (float)$value;
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0) {
            throw new RuntimeException("Invalid first_response_speed case=$caseId");
        }

        return (float)$value;
    }

    private static function parseDate($value): ?\DateTimeImmutable
    {
        if (!is_string($value) || strpos($value, "\0") !== false) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat(DATE_RFC2822, $value);

        return $date && $date->format(DATE_RFC2822) === $value ? $date : null;
    }

    private function cases(array $query): iterable
    {
        $total = null;
        $count = 0;
        for ($page = 1; $page <= 500; $page++) {
            [$size, $rows] = $this->casePage($query, $page);
            if ($size > 50000 && $page === 1) {
                $start = $query['from_time'];
                $end = $query['to_time'];
                if ($start >= $end) {
                    throw new RuntimeException('Too many cases in one second');
                }
                $mid = $start + intdiv($end - $start, 2);
                foreach ([['to_time' => $mid], ['from_time' => $mid + 1]] as $bounds) {
                    foreach ($this->cases($bounds + $query) as $id => $case) {
                        $count++;
                        yield $id => $case;
                    }
                }
                if ($count !== $size) {
                    throw new UnstableCaseList('Case count changed across intervals');
                }
                return;
            }
            $total = $total ?? $size;
            $count += count($rows);
            if ($total !== $size || $count > $size || (!$rows && $count < $size)) {
                throw new UnstableCaseList("Inconsistent case page=$page");
            }
            foreach ($rows as $id => $case) {
                $this->checkFilters($case, $query);
                yield $id => $case;
            }
            if ($count === $size) {
                return;
            }
        }
        throw new RuntimeException('Case page limit reached');
    }

    private function checkFilters(array $case, array $query): void
    {
        $id = $case['case_id'];
        $date = self::parseDate($case['created_at'] ?? null);
        if (!$date || $date->getTimestamp() < $query['from_time'] || $date->getTimestamp() > $query['to_time']) {
            throw new RuntimeException("Filter mismatch: created_at case=$id");
        }

        if (isset($query['group_id']) && !$this->matchesId($case['group_id'] ?? null, [$query['group_id']])) {
            throw new RuntimeException("Filter mismatch: group_id case=$id");
        }
        if (isset($query['status']) && ($case['status'] ?? null) !== $query['status']) {
            throw new RuntimeException("Filter mismatch: status case=$id");
        }
        // Omni resolves aggregate channel selectors to individual channels.
        $channel = $query['channel'] ?? null;
        if ($channel !== null) {
            $actual = $case['channel'] ?? null;
            $aggregate = in_array($channel, ['sync', 'async'], true);
            if (!is_string($actual) || $actual === '' || (!$aggregate && $actual !== $channel)) {
                throw new RuntimeException("Filter mismatch: channel case=$id");
            }
        }
        if (isset($query['labels'])) {
            $labels = $case['labels'] ?? null;
            if (is_array($labels)) {
                foreach ($labels as $label) {
                    if ($this->matchesId($label, $query['labels'])) {
                        return;
                    }
                }
            }
            throw new RuntimeException("Filter mismatch: labels case=$id");
        }
    }

    private function matchesId($value, array $expected): bool
    {
        return (is_int($value) || is_string($value)) && in_array((string)$value, $expected, true);
    }

    public static function firstStaffReplySeconds(array $messages): ?int
    {
        // A scheduled reply may be sent after a later-created message.
        $first = [];
        $now = time();
        $staffFirst = false;
        foreach ($messages as $message) {
            $author = $message['author'];
            if ($message['note'] || !in_array($author, ['user', 'staff'], true)) {
                continue;
            }
            $date = self::parseDate($message['sent_at'] ?? $message['created_at']);
            if (!$date) {
                return null;
            }
            $time = $date->getTimestamp();
            if (isset($message['sent_at']) && $time > $now) {
                continue;
            }
            if (!isset($first[$author]) || $time < $first[$author]) {
                $first[$author] = $time;
                if ($author === 'staff') {
                    $staffFirst = !isset($first['user']) || $time < $first['user'];
                }
            }
        }
        if (!isset($first['staff'], $first['user']) || $first['staff'] < $first['user']
            || ($first['staff'] === $first['user'] && $staffFirst)) {
            return null;
        }

        return $first['staff'] - $first['user'];
    }

    private function historyPagesOverlap(array $previous, array $current): bool
    {
        // Compare only the boundary. Identical events elsewhere may be legitimate.
        $limit = min(count($previous), count($current));
        for ($length = 1; $length <= $limit; $length++) {
            if ($previous[count($previous) - $length] === $current[0]
                && array_slice($previous, -$length) === array_slice($current, 0, $length)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeHistoryKeys(mixed $value): mixed
    {
        $object = $value instanceof \stdClass;
        if ($object) {
            $value = (array)$value;
        } elseif (!is_array($value)) {
            return $value;
        }
        if ($object || !array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->normalizeHistoryKeys($item);
        }

        return $object ? (object)$value : $value;
    }

    private function history(int $id, array $customFields, ExportLog $log): array
    {
        $result = [];
        $total = null;
        $seen = [];
        $previous = [];
        for ($page = 1; ; $page++) {
            for ($attempt = 0; ; $attempt++) {
                [$count, $events] = $this->client->page("cases/$id/changelog.json", ['page' => $page], 'changelog');
                $total = $total ?? $count;
                if ($total !== $count || (!$events && count($result) < $total)
                    || count($result) + count($events) > $total) {
                    throw new RuntimeException("Unexpected history count case=$id page=$page");
                }

                $current = [];
                foreach ($events as $event) {
                    if (!is_string($event['event'] ?? null) || !is_string($event['created_at'] ?? null)) {
                        throw new RuntimeException("Invalid history case=$id page=$page");
                    }
                    $current[] = hash('sha256', serialize($this->normalizeHistoryKeys($event)));
                }
                $digest = hash('sha256', implode('', $current));
                if (!isset($seen[$digest]) && !$this->historyPagesOverlap($previous, $current)) {
                    $seen[$digest] = true;
                    $previous = $current;
                    break;
                }
                if ($attempt > 0) {
                    throw new RuntimeException("Repeated history page case=$id page=$page");
                }
                $log->event('HISTORY_RETRY', ['case' => $id, 'page' => $page], 'WARN');
            }
            foreach ($events as $event) {
                $type = $event['event'];
                $values = in_array($type, ['status', 'staff', 'group', 'labels', 'priority', 'fixed_chat', 'rules'], true)
                    || (preg_match('/^custom_field_([0-9]+)$/D', $type, $match)
                        && in_array('cf_' . $match[1], $customFields, true));
                $actor = $event['done_by'] ?? '';
                $result[] = [
                    'created_at' => $event['created_at'],
                    'event' => $type,
                    'done_by' => is_string($actor) && preg_match('/^[a-z_]+[0-9]*$/iD', $actor) ? $actor : null,
                    'old_value' => $values ? ($event['old_value'] ?? null) : null,
                    'value' => $values ? ($event['value'] ?? null) : null,
                ];
            }
            if (count($result) === $total) {
                return $result;
            }
        }
    }

    private function messages(int $id, array $options, ?ExportFiles $files = null, bool $estimate = false): array
    {
        $messages = [];
        $seen = [];
        $total = null;
        $page = 1;
        do {
            [$size, $rows] = $this->client->page("cases/$id/messages.json", [
                'page' => $page,
                'order' => 'asc',
            ], 'message');
            $total = $total ?? $size;
            if ($size !== $total || (!$rows && count($seen) < $size) || array_intersect_key($rows, $seen)) {
                throw new RuntimeException("Message list changed case=$id page=$page. Resume to retry.");
            }
            foreach ($rows as $messageId => $row) {
                if (array_key_exists('case_id', $row) && !$this->matchesId($row['case_id'], [(string)$id])) {
                    throw new RuntimeException("Message case_id mismatch case=$id page=$page");
                }
                $seen[$messageId] = true;
                $flag = $row['note'] ?? null;
                if (!in_array($flag, [true, false, 1, 0, '1', '0', 'true', 'false'], true)) {
                    throw new RuntimeException("Invalid note flag case=$id page=$page");
                }
                $note = in_array($flag, [true, 1, '1', 'true'], true);
                if ($note && !$options['notes']) {
                    continue;
                }
                $staffId = $this->participantId($row, 'staff_id', $id);
                $userId = $this->participantId($row, 'user_id', $id);
                $viaRule = array_key_exists('sent_via_rule', $row) ? $row['sent_via_rule'] : false;
                if (!in_array($viaRule, [true, false, 1, 0, '1', '0', 'true', 'false'], true)) {
                    throw new RuntimeException("Invalid sent_via_rule case=$id message=$messageId");
                }
                $rule = in_array($viaRule, [true, 1, '1', 'true'], true)
                    || ($row['message_type'] ?? null) === 'reply_rule';
                $author = 'unknown';
                if ($rule) {
                    $author = 'automation';
                } elseif ($staffId) {
                    $author = 'staff';
                } elseif ($userId) {
                    $author = 'user';
                }
                $created = $this->optionalValue($row, 'created_at');
                if ($created !== null && !self::parseDate($created)) {
                    throw new RuntimeException("Invalid created_at case=$id message=$messageId");
                }
                $sent = $this->optionalValue($row, 'sent_at');
                if ($sent !== null && !self::parseDate($sent)) {
                    throw new RuntimeException("Invalid sent_at case=$id message=$messageId");
                }
                [$rating, $comment] = $this->rating($row, $id, $options['metadataOnly']);
                if (!$options['metadataOnly']) {
                    foreach (['content', 'content_html'] as $field) {
                        if (isset($row[$field]) && !is_string($row[$field])) {
                            throw new RuntimeException("Invalid $field case=$id message=$messageId");
                        }
                    }
                }
                $message = [
                    'message_id' => $messageId,
                    'created_at' => $created ?? '',
                    'sent_at' => $sent,
                    'author' => $author,
                    'note' => (int)$note,
                    'content' => ($estimate || $options['metadataOnly']) ? '' : $this->text($row),
                    'staff_id' => $staffId,
                    'user_id' => $userId,
                    'rating' => $rating,
                    'rating_comment' => $comment,
                    'rated_staff_id' => $this->participantId($row, 'rated_staff_id', $id),
                ];
                if (!$estimate && !empty($options['includeHtml']) && !$options['metadataOnly']) {
                    $message['content_html'] = $row['content_html'] ?? '';
                }
                if (!empty($options['attachments'])) {
                    $attachments = $row['attachments'] ?? [];
                    if (!is_array($attachments)) {
                        throw new RuntimeException("Invalid attachments case=$id message=$messageId");
                    }
                    $html = $row['content_html'] ?? '';
                    if ($files !== null) {
                        $message['attachments'] = $files->attachments(
                            $this->client, $id, $messageId, $attachments, $html
                        );
                    } else {
                        $prepared = AttachmentArchive::prepare(
                            $this->client,
                            $options['host'],
                            $id,
                            $messageId,
                            $attachments,
                            html: $html
                        );
                        foreach ($prepared as $item) {
                            if ($item['download'] === null) {
                                continue;
                            }
                            $message['attachmentSizes'][] = $item['file_size'];
                        }
                    }
                }
                $messages[] = $message;
            }
            $page++;
        } while (count($seen) < $total);

        if (count($seen) !== $total) {
            throw new RuntimeException("Unexpected message count case=$id");
        }

        return $messages;
    }

    private function text(array $row): string
    {
        $content = $row['content'] ?? '';
        if (preg_match('/\S/u', $content) === 1) {
            return $content;
        }

        $html = str_replace("\0", '', $row['content_html'] ?? '');
        if ($html === '') {
            return '';
        }

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            // JSON already supplied UTF-8. libxml honours the first HTML charset declaration.
            $loaded = $document->loadHTML(
                '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">' . $html,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
            );
            foreach (libxml_get_errors() as $error) {
                if ($error->level === LIBXML_ERR_FATAL) {
                    $loaded = false;
                    break;
                }
            }
            if (!$loaded) {
                throw new RuntimeException('Cannot parse HTML for message ' . $row['message_id']);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $parts = [];
        $text = '';
        $this->appendText($document, $text, $parts);
        $this->flushText($text, $parts);

        return implode("\n", $parts);
    }

    private function flushText(string &$text, array &$parts): void
    {
        $normalized = preg_replace('/ *\R(?: *\R)* */u', "\n", $text);
        if ($normalized === null) {
            throw new RuntimeException('Cannot normalize message text');
        }
        $normalized = trim($normalized);
        if ($normalized !== '') {
            $parts[] = $normalized;
        }
        $text = '';
    }

    private function appendText(\DOMNode $node, string &$text, array &$parts, bool $pre = false): void
    {
        if ($node instanceof \DOMText) {
            if ($node->parentNode->nodeName === 'tr' && trim($node->data) === '') {
                return;
            }
            $text .= $node->data;
            return;
        }
        $tag = $node->nodeName;
        if ($tag === 'img' && $node instanceof \DOMElement) {
            $alt = $node->getAttribute('alt');
            if (preg_match('/\S/u', $alt)) {
                $text .= $alt;
            }
            return;
        }
        if (in_array($tag, ['head', 'script', 'style', 'template'], true)) {
            return;
        }
        if ($tag === 'pre' && !$pre) {
            $this->flushText($text, $parts);
            $code = '';
            $this->appendText($node, $code, $parts, true);
            // Match HTML5 parsing, which ignores one newline immediately after <pre>.
            $code = str_replace(["\r\n", "\r"], "\n", $code);
            if ($node->firstChild instanceof \DOMText && str_starts_with($code, "\n")) {
                $code = substr($code, 1);
            }
            if ($code !== '') {
                $parts[] = $code;
            }
            return;
        }
        $block = in_array($tag, [
            'p', 'div', 'ul', 'ol', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'blockquote', 'section', 'article', 'header', 'footer', 'aside', 'main', 'nav',
            'address', 'figure', 'figcaption', 'hr', 'dl', 'dt', 'dd', 'table', 'caption',
        ], true);
        if ($tag === 'li') {
            $text .= "\n- ";
        } elseif ($block || $tag === 'br') {
            $text .= "\n";
        }

        $hasCell = false;
        foreach ($node->childNodes as $child) {
            if ($child->nodeName === 'td' || $child->nodeName === 'th') {
                if ($hasCell) {
                    $text .= "\t";
                }
                $hasCell = true;
            }
            $this->appendText($child, $text, $parts, $pre);
        }
        if ($block) {
            $text .= "\n";
        }
    }
}
