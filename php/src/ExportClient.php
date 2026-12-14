<?php

namespace Omnidesk\Export;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class ExportClient
{
    private $http;
    private $interval;
    private $percent;
    private $accountLimit;
    private $nextRequest = 0;
    private $sleep;
    private $rateState;
    private $requests = 0;
    private $profiles = [];
    private $staffPages = [];
    private $started;
    private $left;
    private $firstRequest;
    private $progress;
    private $log;
    private $waitingForReset = false;
    private $extraWait = 0.0;

    private array $attachmentHosts;

    /** @param int|string $rpm Fixed requests per minute or a share such as "30%". */
    public function __construct(
        ClientInterface $http,
        $rpm,
        ?callable $sleep = null,
        array $attachmentHosts = [],
        private array $attachmentAliases = []
    )
    {
        $this->http = $http;
        $this->attachmentHosts = $attachmentHosts;
        if (is_string($rpm) && preg_match('/^([1-9][0-9]?|100)%$/D', $rpm, $matches)) {
            $this->percent = (int)$matches[1];
            // Pace transport retries conservatively until Omni reports the account limit.
            $this->interval = 60;
        } elseif ((is_int($rpm) || (is_string($rpm) && preg_match('/^[1-9][0-9]{0,3}$/D', $rpm))) && $rpm >= 1 && $rpm <= 1500) {
            $this->interval = 60 / (int)$rpm;
        } else {
            throw new \InvalidArgumentException('rpm must be 1..1500 or 1%..100% without leading zeros');
        }
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int)ceil($seconds * 1000000));
        };
    }

    public function useRateState(?ExportRateState $files, ?callable $progress = null, ?ExportLog $log = null): void
    {
        $this->profiles = [];
        $this->staffPages = [];
        $this->log = $log;
        $this->rateState = $files;
        $this->progress = $progress;
        $this->waitingForReset = false;
        $this->extraWait = 0.0;
        if ($files !== null) {
            if ($log) {
                $log->event('RATE_CONFIG', ['rpm' => $this->percent === null ? $this->rate() : $this->percent . '%']);
            }
            $this->started = microtime(true);
            $this->requests = 0;
            $this->firstRequest = null;
            $this->nextRequest = $files->nextRequestTime();
        }
    }

    public function requests(): int
    {
        return $this->requests;
    }

    public function rate(): float
    {
        return min(60 / $this->interval, $this->accountLimit ?? PHP_INT_MAX);
    }

    public static function duration(float $seconds): string
    {
        $time = (int)ceil($seconds);

        return sprintf('%02d:%02d:%02d', intdiv($time, 3600), intdiv($time, 60) % 60, $time % 60);
    }

    public function extraWait(): float
    {
        return $this->extraWait;
    }

    public function pendingWait(): float
    {
        // The base ETA already includes one normal interval before the next request.
        return max(0, $this->nextRequest - microtime(true) - 60 / $this->rate());
    }

    private function delaySeconds(): int
    {
        return (int)ceil(max(0, $this->nextRequest - microtime(true)));
    }

    public function projectedSeconds(int $requests): int
    {
        $interval = 60 / $this->rate();
        if ($this->requests > 1) {
            $interval = max($interval, (microtime(true) - $this->firstRequest) / ($this->requests - 1));
        }

        return (int)ceil($requests * $interval + $this->pendingWait());
    }

    public function statistics(): string
    {
        $elapsed = microtime(true) - $this->started;
        $speed = $this->requests > 1 && $elapsed > 0
            ? sprintf('%.1f', ($this->requests - 1) * 60 / $elapsed)
            : '-';

        return sprintf(
            '%d requests, %s rpm (cap %s), Omni left %s/%s, elapsed %s',
            $this->requests,
            $speed,
            round($this->rate(), 2),
            $this->left ?? '?',
            $this->accountLimit ?? '?',
            self::duration(floor($elapsed))
        );
    }

    private function saveRateState(): void
    {
        if ($this->rateState !== null) {
            $this->rateState->saveNextRequestTime($this->nextRequest);
        }
    }

    public function page(string $path, array $query, string $key): array
    {
        $context = sprintf('%s page=%d', $path, $query['page']);
        $query['limit'] = 100;
        if (in_array($key, ['custom_channel', 'language'], true)) {
            $query = [];
        }
        $params = preg_replace('/%5B\d+%5D/', '%5B%5D', http_build_query($query));
        return $this->request($path, $context, ['query' => $params], $key);
    }

    /** Only retain the two fields needed by the dictionary, never the raw staff records. */
    public function staffPage(int $page): array
    {
        if (isset($this->staffPages[$page])) {
            if ($this->log) {
                $this->log->cacheHit('staff_page_hits');
            }
            return $this->staffPages[$page];
        }

        [$total, $items] = $this->page('staff.json', ['page' => $page], 'staff');
        $names = [];
        foreach ($items as $id => $item) {
            $names[$id] = ['staff_full_name' => $item['staff_full_name'] ?? null];
        }
        $this->staffPages[$page] = [$total, $names];

        return $this->staffPages[$page];
    }

    public function profile(int $id): array
    {
        if (isset($this->profiles[$id])) {
            if ($this->log) {
                $this->log->cacheHit('profile_hits');
            }
            return $this->profiles[$id];
        }
        $data = $this->request("users/$id.json", 'user profile', [], 'profile');
        if ($this->integer($data['user_id'] ?? null, 'user_id', 1) !== $id) {
            throw new RuntimeException('Unexpected user profile');
        }

        $profile = ['user_id' => $id];
        foreach (['user_full_name', 'type'] as $field) {
            if (array_key_exists($field, $data)) {
                if ($data[$field] !== null && !is_string($data[$field])) {
                    throw new RuntimeException("Invalid $field in user profile");
                }
                $profile[$field] = $data[$field];
            }
        }
        if (array_key_exists('language_id', $data)) {
            $language = $data['language_id'];
            $profile['language_id'] = in_array($language, [null, '', '-'], true)
                ? null
                : $this->integer($language, 'language_id', 0);
        }
        $this->profiles[$id] = $profile;

        return $this->profiles[$id];
    }

    public static function attachmentAliases(string $raw, string $account): array
    {
        $aliases = [];
        if ($raw === '') {
            return $aliases;
        }
        $account = preg_replace('/:443$/D', '', strtolower($account));
        foreach (explode(',', strtolower($raw)) as $entry) {
            if (!preg_match('/^([a-z0-9][a-z0-9.-]*(?::[0-9]{1,5})?)=(.+)$/D', $entry, $parts)
                || preg_replace('/:443$/D', '', $parts[2]) !== $account
                || preg_replace('/:443$/D', '', $parts[1]) === $account) {
                throw new \InvalidArgumentException('Invalid OMNIDESK_ATTACHMENT_HOST_MAP');
            }
            $aliases[preg_replace('/:443$/D', '', $parts[1])] = true;
        }

        return $aliases;
    }

    public function accountAttachment(string $url, string $host): bool
    {
        if (!preg_match('~^https://([^/]+)/attachment/~i', $url, $parts)) {
            return false;
        }
        $authority = preg_replace('/:443$/D', '', strtolower($parts[1]));

        return $authority === preg_replace('/:443$/D', '', strtolower($host))
            || isset($this->attachmentAliases[$authority]);
    }

    public function download(string $url, string $host, int $size): StreamInterface
    {
        return $this->prepareDownload($url, $host, $size)();
    }

    public function prepareDownload(string $url, string $host, int $size): \Closure
    {
        // A tab may be part of the filename, never the authority or signed query.
        $path = explode('?', $url, 2)[0];
        $slash = strrpos($path, '/');
        if ($slash !== false && str_contains($path, "\t")) {
            $url = substr($path, 0, $slash + 1)
                . str_replace("\t", '%09', substr($path, $slash + 1))
                . substr($url, strlen($path));
        }
        if (!preg_match('~^https://([^/]+)/([^?]*)(.*)$~iD', $url, $parts)
            || strpos($url, '\\') !== false || preg_match('/[\x00-\x1f\x7f]/', $url)
            || strpbrk($parts[3], ' #') !== false) {
            throw new InvalidAttachmentUrl('Invalid attachment URL or unexpected host');
        }
        $authority = strtolower($parts[1]);
        if (isset($this->attachmentAliases[preg_replace('/:443$/D', '', $authority)])) {
            $decoded = rawurldecode($parts[2]);
            if (!str_starts_with($parts[2], 'attachment/') || $decoded === 'attachment/'
                || preg_match('~(^|/)[.]{1,2}(/|$)~', $decoded) || strpbrk($decoded, "\\\0\r\n") !== false) {
                throw new InvalidAttachmentUrl('Invalid mapped attachment path');
            }
            $parts[1] = $authority = $host;
        }
        $sameOrigin = preg_replace('/:443$/D', '', $authority) === preg_replace('/:443$/D', '', strtolower($host));
        $options = ['decode_content' => true];
        if (!$sameOrigin) {
            if (!in_array($authority, $this->attachmentHosts, true)) {
                throw new InvalidAttachmentUrl('Invalid attachment URL or unexpected host');
            }
            $options['auth'] = null;
        }
        // Omni may return literal spaces and hashes in filenames. Preserve signed queries.
        $path = str_replace([' ', '#'], ['%20', '%23'], $parts[2]);
        $url = 'https://' . $parts[1] . '/' . $path . $parts[3];

        return fn(): StreamInterface => $this->request($url, 'attachment', $options, null, $size, $sameOrigin);
    }

    private function attachmentSink(int $size): StreamInterface
    {
        // Keep one extra decoded byte for the archive's overflow check. Drain error
        // responses so their HTTP status and Retry-After reach the rate limiter.
        $buffer = Utils::streamFor();
        $received = 0;

        return FnStream::decorate($buffer, [
            'getMetadata' => static function ($key = null) use ($buffer, &$received) {
                return $key === 'decoded_bytes' ? $received : $buffer->getMetadata($key);
            },
            'write' => static function (string $chunk) use ($buffer, $size, &$received): int {
                $received += strlen($chunk);
                $length = strlen($chunk);
                $keep = min($length, $size + 1 - $buffer->tell());
                if ($keep > 0 && $buffer->write(substr($chunk, 0, $keep)) !== $keep) {
                    throw new RuntimeException('Cannot buffer attachment');
                }

                return $length;
            },
        ]);
    }

    /** @return array|StreamInterface */
    private function request(
        string $path,
        string $context,
        array $options,
        ?string $key,
        ?int $attachmentSize = null,
        bool $accountRequest = true
    ) {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $delay = $this->nextRequest - microtime(true);
            if ($delay > 0) {
                if ($this->progress && ($this->waitingForReset || $delay >= 10 || $this->pendingWait() > 0)) {
                    $reason = $this->waitingForReset ? 'API limit reset' : 'next API request';
                    ($this->progress)("Waiting for $reason: " . self::duration($delay));
                }
                $beforeWait = microtime(true);
                ($this->sleep)($delay);
                $this->extraWait += max(0, microtime(true) - $beforeWait - 60 / $this->rate());
            }
            if ($this->log && $this->waitingForReset) {
                $this->log->event('RATE_LIMIT_RESUMED');
            }
            $this->waitingForReset = false;
            $started = microtime(true);
            $this->nextRequest = $started + 60 / $this->rate();
            // Reserve the interval even if the process stops during the request.
            $this->saveRateState();
            $status = 0;
            $fileWait = 0;
            try {
                if ($this->requests === 0) {
                    $this->firstRequest = $started;
                }
                if ($attachmentSize !== null) {
                    $options['sink'] = $this->attachmentSink($attachmentSize);
                }
                $this->requests++;
                if ($this->log) {
                    $this->log->request($key ?? 'attachment', $attempt > 0);
                }
                $response = $this->send($path, $options, $accountRequest, $started);
                $status = $response->getStatusCode();
                if (!$accountRequest && $status >= 400) {
                    $fileWait = $this->retryAfter($response);
                    if ($status === 429 && $fileWait <= 0) {
                        $fileWait = 60;
                    }
                }
                if ($status === 200) {
                    if ($this->log && $attempt > 0) {
                        $this->log->recovered(['resource' => $key ?? 'attachment', 'attempts' => $attempt + 1]);
                    }
                    if ($key === null) {
                        $body = $response->getBody();
                        if ($body->isSeekable()) {
                            $body->rewind();
                        }

                        return FnStream::decorate($body, [
                            'getMetadata' => static fn($key = null) => match ($key) {
                                'response_type' => strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0])),
                                'disposition' => strtolower(trim(explode(';', $response->getHeaderLine('Content-Disposition'))[0])),
                                default => $body->getMetadata($key),
                            },
                        ]);
                    }
                    try {
                        return $this->decode((string)$response->getBody(), $key);
                    } catch (\JsonException | RuntimeException $error) {
                        $reason = $error instanceof \JsonException ? 'Invalid JSON' : $error->getMessage();
                        throw new RuntimeException(sprintf('%s %s attempts=%d', $reason, $context, $attempt + 1));
                    }
                }
                if (!in_array($status, [408, 429, 500, 502, 503, 504], true)) {
                    break;
                }
            } catch (TransferException $e) {
                // Transport errors may contain credentials or response data. Do not print them.
            }
            $backoff = max($fileWait, 2 ** $attempt + random_int(0, 1000) / 1000);
            $this->nextRequest = max($this->nextRequest, microtime(true) + $backoff);
            // Keep file server delays local to this download.
            if ($accountRequest) {
                $this->saveRateState();
            }
            if ($this->log && $attempt < 3) {
                $this->log->retry([
                    'resource' => $key ?? 'attachment',
                    'status' => $status ?: 'connection',
                    'attempt' => $attempt + 1,
                    'delay_s' => $this->delaySeconds(),
                ]);
            }
        }

        $reason = $status ? "Omnidesk HTTP $status" : 'Omnidesk connection failed';
        throw new RuntimeException(sprintf('%s %s attempts=%d', $reason, $context, min(4, $attempt + 1)), $status);
    }

    private function send(string $path, array $options, bool $accountRequest, float $started): ResponseInterface
    {
        $headers = null;
        $headerError = null;
        try {
            $result = $this->http->request('GET', $path, $options + [
                'http_errors' => false,
                'allow_redirects' => false,
                'on_headers' => function (ResponseInterface $response) use (
                    &$headers, &$headerError, $accountRequest, $started
                ): void {
                    $headers = $response;
                    if ($accountRequest) {
                        // Persist the deadline before the body can block or the process can stop.
                        try {
                            $this->applyLimits($response, $started);
                        } catch (\Throwable $error) {
                            $headerError = $error;
                            throw $error;
                        }
                    }
                },
            ]);
            if ($accountRequest && $headers === null) {
                // Some transports return a response without invoking on_headers.
                $this->applyLimits($result, $started);
            }
            return $result;
        } catch (TransferException $error) {
            // Guzzle wraps callback failures as transport errors. Never retry a failed state write.
            if ($headerError !== null) {
                throw $headerError;
            }
            if ($headers !== null && $headers->getStatusCode() >= 400) {
                return $headers;
            }
            if (!$accountRequest && $headers !== null) {
                // A file server's retry delay stays local to the current download.
                $this->nextRequest = max($this->nextRequest, microtime(true) + $this->retryAfter($headers));
            }
            throw $error;
        }
    }

    private function retryAfter(ResponseInterface $response): int
    {
        $retry = $response->getHeaderLine('Retry-After') ?: $response->getHeaderLine('retry_after');
        return is_numeric($retry) ? (int)$retry : (int)strtotime($retry) - time();
    }

    private function applyLimits(ResponseInterface $response, float $started): void
    {
        $status = $response->getStatusCode();
        $previousLimit = $this->accountLimit;
        $header = $response->getHeaderLine('rate_limit_per_minute');
        if (ctype_digit($header) && (int)$header > 0) {
            $this->accountLimit = (int)$header;
        }
        $limit = $this->accountLimit;
        if ($this->percent !== null && $limit !== null) {
            $share = $limit * $this->percent / 100;
            $this->interval = 60 / ($share < 1 ? $share : floor($share));
            $this->nextRequest = $started + 60 / $this->rate();
        }
        if ($this->log && $previousLimit !== $limit) {
            $this->log->event('RATE_LIMIT', ['account' => $limit, 'effective' => round($this->rate(), 2)]);
        }
        $left = $response->getHeaderLine('api_calls_left');
        $this->left = ctype_digit($left) ? (int)$left : null;
        $wait = $this->retryAfter($response);
        if ($this->percent === null && $limit > 0) {
            $this->nextRequest = max($this->nextRequest, microtime(true) + 60 / $limit);
        }
        if ($status === 429 || ($left !== '' && (int)$left <= max(1, ceil(($limit ?? 0) / 5)))) {
            $this->waitingForReset = true;
            $this->nextRequest = max($this->nextRequest, microtime(true) + ($wait > 0 ? $wait : 60) + 1);
        }
        if ($status >= 400 && $wait > 0) {
            $this->nextRequest = max($this->nextRequest, microtime(true) + $wait);
        }
        $this->saveRateState();
        if ($this->log && $this->waitingForReset) {
            $this->log->rateLimit($status, $this->delaySeconds());
        }
        if ($this->percent !== null && $limit === null && $status === 200) {
            throw new RuntimeException('Missing rate_limit_per_minute. Set a fixed --rpm to continue.');
        }
    }

    private function decode(string $body, string $key): array
    {
        // Convert only the API envelope and record fields consumed by the exporter.
        // Arbitrary field values must retain their JSON object/list distinction.
        $data = (array)json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if ($key === 'profile') {
            if (!(($data['user'] ?? null) instanceof \stdClass)) {
                throw new RuntimeException('Invalid user profile');
            }

            return (array)$data['user'];
        }
        $total = $this->integer($data['total_count'] ?? null, 'total_count', 0);
        if ($key === 'changelog') {
            if (!is_array($data['changelog'] ?? null)) {
                throw new RuntimeException('Invalid changelog');
            }

            $events = [];
            foreach ($data['changelog'] as $event) {
                if (!$event instanceof \stdClass) {
                    throw new RuntimeException('Invalid history event');
                }
                $events[] = (array)$event;
            }

            return [$total, $events];
        }
        unset($data['total_count']);
        $items = [];
        foreach ($data as $row) {
            $item = (array)($row->{$key} ?? null);
            if ($key === 'message' && is_array($item['attachments'] ?? null)) {
                foreach ($item['attachments'] as $index => $attachment) {
                    $item['attachments'][$index] = (array)$attachment;
                }
            }
            $idField = $key === 'custom_channel' ? 'channel_id' : $key . '_id';
            $id = $this->integer($item[$idField] ?? null, $idField, 1);
            if (isset($items[$id])) {
                throw new RuntimeException("Duplicate $key");
            }
            $items[$id] = $item;
        }

        return [$total, $items];
    }

    private function integer($value, string $field, int $minimum): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new RuntimeException("Invalid $field");
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false || $number < $minimum) {
            throw new RuntimeException("Invalid $field");
        }

        return $number;
    }
}
