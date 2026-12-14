<?php

use Omnidesk\Export\AttachmentExtension;
use Omnidesk\Export\ExportClient;
use Omnidesk\Export\ExportFiles;
use Omnidesk\Export\ExportService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../ExportCommand.php';

final class ShortCsvStream
{
    public $context;
    private $written = false;

    public function stream_open($path, $mode, $options, &$openedPath): bool
    {
        return true;
    }

    public function stream_stat(): array
    {
        return ['size' => 0];
    }

    public function stream_write($data): int
    {
        if ($this->written) {
            return 0;
        }
        $this->written = true;

        return 3;
    }
}

function checkExport(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new LogicException($reason);
    }
}

function exportPage(int $count, array $rows): Response
{
    return new Response(200, [], json_encode($rows + ['total_count' => $count], JSON_THROW_ON_ERROR));
}

function exportMock(array $responses, array &$requests, array &$delays, $rpm = 10): ExportService
{
    $handler = new MockHandler($responses);
    $http = new Client([
        'handler' => static function ($request, $options) use ($handler, &$requests) {
            $requests[] = (string)$request->getUri();
            return $handler($request, $options);
        },
    ]);

    return new ExportService(new ExportClient($http, $rpm, static function ($delay) use (&$delays) {
        $delays[] = $delay;
    }, ['files.example.invalid']));
}

$command = new ExportCommand();
$dates = ['--from=2025-01-01', '--to=2025-01-02'];
foreach (['--metadata-only=1', '--unknown=42', 'unexpected', '--from=2024-01-01'] as $argument) {
    try {
        $command->parse([...$dates, $argument]);
        throw new LogicException('Ignored argument');
    } catch (InvalidArgumentException $error) {
        checkExport(strpos($error->getMessage(), 'Unexpected argument') === 0, 'Wrong CLI diagnostic');
    }
}
$parsed = $command->parse([...$dates, '--metadataOnly=1', '--group=42', '--rpm=30%']);
checkExport($parsed['rpm'] === '30%' && $parsed['group'] === '42', 'CLI filters');

$emptyPage = exportPage(0, []);
$account = $emptyPage->withHeader('rate_limit_per_minute', '260');
$http = new Client(['handler' => new MockHandler([
    $account,
    $emptyPage,
    $emptyPage->withHeader('rate_limit_per_minute', '101'),
    $account->withHeader('api_calls_left', '52')->withHeader('retry_after', '25'),
    new Response(429, ['Retry-After' => '40']),
    $account,
])]);
$pauses = [];
$limited = new ExportClient($http, '30%', static function (float $seconds) use (&$pauses): void {
    $pauses[] = $seconds;
});
for ($page = 1; $page <= 5; $page++) {
    $limited->page('cases.json', ['page' => $page], 'case');
}
checkExport(count($pauses) === 5, 'Unexpected number of rate limit pauses');
checkExport(abs($pauses[0] - 60 / 78) < 0.1, 'Expected 78 rpm');
checkExport(abs($pauses[1] - 60 / 78) < 0.1, 'Lost previous limit');
checkExport(abs($pauses[2] - 2) < 0.1, 'Changed limit or rounding ignored');
checkExport($pauses[3] > 25 && $pauses[4] > 40, 'Support reserve or HTTP 429 ignored');

$http = new Client(['handler' => new MockHandler([$emptyPage])]);
foreach (['0%', '101%', '0.5%', '30%%', '0', '1501'] as $invalidRate) {
    try {
        new ExportClient($http, $invalidRate);
        throw new LogicException('Invalid rpm accepted');
    } catch (InvalidArgumentException $error) {
        checkExport(strpos($error->getMessage(), 'rpm') === 0, 'Invalid rate diagnostic');
    }
}
try {
    (new ExportClient($http, '30%'))->page('cases.json', ['page' => 1], 'case');
    throw new LogicException('Unknown account limit accepted');
} catch (RuntimeException $error) {
    checkExport(strpos($error->getMessage(), 'Missing rate_limit_per_minute') === 0, 'Missing limit diagnostic');
}

function checkPackage(string $directory): string
{
    $zip = new ZipArchive();
    checkExport($zip->open("$directory/export.zip") === true, 'Missing package');
    try {
        $json = $zip->getFromName('manifest.json');
        checkExport($json === file_get_contents("$directory/manifest.json"), 'Different packaged manifest');
        $manifest = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        checkExport($manifest['schema_version'] === '1.7', 'Wrong package schema');
        checkExport($zip->numFiles === count($manifest['files']) + 1, 'Unexpected package entries');
        $log = file_get_contents("$directory/export.log");
        checkExport(strpos($log, " PACKAGE_READY files={$zip->numFiles} sha256=ok") !== false, 'ZIP entry count');
        foreach (['index.jsonl', 'state.json', 'export.log', 'export.zip'] as $name) {
            checkExport($zip->locateName($name) === false, 'Service file in archive');
        }
        foreach (array_merge($manifest['files'], ['manifest.json']) as $name) {
            $entry = $zip->statName($name);
            $method = $name === 'attachments.tar' ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE;
            checkExport($entry['comp_method'] === $method, "Wrong compression for $name");
        }
        foreach ($manifest['files'] as $name) {
            $bytes = $zip->getFromName($name);
            checkExport($bytes !== false && hash('sha256', $bytes) === $manifest['sha256'][$name], "ZIP checksum: $name");
        }
        $snapshot = $zip->getFromName('export.snapshot.log');
        checkExport($snapshot !== false && strpos($snapshot, ' PACKAGE_START') !== false, 'Missing package log');
        checkExport(strpos(file_get_contents("$directory/export.log"), $snapshot) === 0, 'Different log snapshot');
        checkExport((fileperms("$directory/export.snapshot.log") & 0777) === 0600, 'Snapshot permissions');
        $readme = $zip->getFromName('readme.md');
        checkExport($readme !== false && $readme === file_get_contents("$directory/readme.md"), 'Missing README');
        checkExport(strpos($readme, $manifest['filters']['from']) !== false, 'README period');
        checkExport(strpos($readme, 'Обращений — ' . $manifest['statistics']['tickets'] . '.') !== false, 'README totals');
        foreach (['messages.csv', 'tickets.csv', 'tickets.jsonl', 'dictionaries.json', 'attachments.tar'] as $name) {
            checkExport((strpos($readme, $name) !== false) === in_array($name, $manifest['files'], true), "README: $name");
        }

        return $readme;
    } finally {
        $zip->close();
    }
}

function checkIndexTampering(string $job, array $options): void
{
    $path = "$job/index.jsonl";
    $original = file_get_contents($path);
    $changed = str_replace('"case_id":1,', '"case_id":9,', $original);
    checkExport($changed !== $original && strlen($changed) === strlen($original), 'Index fixture');
    file_put_contents($path, $changed);
    $requests = [];
    $delays = [];
    try {
        exportMock([], $requests, $delays)->run($job, $options, static function (string $line): void {
        });
        throw new LogicException('Changed case ID accepted');
    } catch (RuntimeException $error) {
        checkExport(strpos($error->getMessage(), 'Checksum mismatch for index.jsonl') === 0, 'Index checksum');
        checkExport(!$requests && !is_file("$job/manifest.json"), 'Used a corrupted index');
        checkExport(file_get_contents($path) === $changed, 'Modified index before verification');
    } finally {
        file_put_contents($path, $original);
    }
}

$requests = [];
$delays = [];
$progress = static function (string $message): void {
};
$options = [
    'host' => 'example.invalid',
    'dictionaries' => false,
    'query' => ['from_time' => 1, 'to_time' => 20, 'labels' => ['3', '4']],
    'format' => 'jsonl',
    'notes' => false,
    'metadataOnly' => false,
];
$first = ['case' => [
    'case_id' => 1,
    'subject' => '=formula',
    'created_at' => gmdate(DATE_RFC2822, 1),
    'labels' => [4],
    'group_id' => 42,
    'channel' => 'email',
    'status' => 'open',
]];
$second = ['case' => ['case_id' => 2, 'created_at' => gmdate(DATE_RFC2822, 20), 'labels' => ['3']]];
$note = ['message' => ['message_id' => 10, 'note' => true, 'content' => 'private']];
$reply = ['message' => ['message_id' => 11, 'note' => false, 'staff_id' => 7, 'content_html' => '<b>Reply</b>']];
$dir = sys_get_temp_dir() . '/test-omni-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$root = $dir;
$dir .= '/main';
mkdir($dir, 0700);
try {
    $service = exportMock([
        new Response(429, ['retry_after' => '80']),
        exportPage(2, [$first]),
        exportPage(2, [$second]),
        exportPage(2, [$note]),
        exportPage(2, [$reply]),
        new Response(403),
    ], $requests, $delays);
    try {
        $service->run($dir, $options, $progress);
        throw new LogicException('403 must fail');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Omnidesk HTTP 403 cases/2/messages.json page=1 attempts=1', 'Unexpected HTTP error');
    }
    checkExport($delays[0] > 80, 'Ignored reset time');
    checkExport(strpos($requests[0], 'labels%5B%5D=3') !== false, 'Label encoding');
    checkExport(strpos($requests[4], 'page=2') !== false, 'Missing message page');
    checkIndexTampering($dir, $options);
    $index = file_get_contents("$dir/index.jsonl");
    file_put_contents("$dir/index.jsonl", "
", FILE_APPEND);
    $requests = [];
    try {
        exportMock([], $requests, $delays)->run($dir, $options, $progress);
        throw new LogicException('Unexpected tail accepted on a completed index');
    } catch (RuntimeException $error) {
        checkExport(!$requests && $error->getMessage() === 'Invalid index.jsonl size', 'Completed index size');
    } finally {
        file_put_contents("$dir/index.jsonl", $index);
    }
    file_put_contents("$dir/tickets.jsonl", 'torn write', FILE_APPEND);
    $service = exportMock([exportPage(0, [])], $requests, $delays);
    $service->run($dir, $options, $progress);
    checkExport(strpos(end($requests), 'cases/2/messages.json') !== false, 'Wrong resume request');
    $lines = file("$dir/tickets.jsonl");
    $ticket = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
    checkExport(count($lines) === 2 && count($ticket['messages']) === 1, 'Invalid resume or note leak');
    checkExport($ticket['messages'][0]['content'] === 'Reply', 'HTML fallback');
    checkExport($ticket['messages'][0]['author'] === 'staff', 'Author mapping');
    checkExport(json_decode(file_get_contents("$dir/state.json"), true)['complete'], 'Not marked complete');

    foreach (['tickets.jsonl' => 'delete', 'tickets.csv' => 'replace', 'messages.csv' => 'truncate'] as $name => $mode) {
        $job = "$dir/output-$mode";
        mkdir($job, 0700);
        $format = $name === 'tickets.jsonl' ? 'jsonl' : 'csv';
        $jobOptions = ['format' => $format] + $options;
        $tamper = static function (string $line) use ($job, $name, $mode): void {
            if (strpos($line, 'Cases 1/1') !== 0) {
                return;
            }
            $path = "$job/$name";
            if ($mode === 'delete') {
                unlink($path);
            } elseif ($mode === 'replace') {
                rename($path, "$path.original");
                file_put_contents($path, str_repeat('x', filesize("$path.original")));
            } else {
                file_put_contents($path, '');
            }
        };
        $responses = [exportPage(1, [$first]), exportPage(1, [$reply])];
        try {
            exportMock($responses, $requests, $delays)->run($job, $jobOptions, $tamper);
            throw new LogicException("Accepted $mode on $name");
        } catch (RuntimeException $error) {
            checkExport($error->getMessage() === "Missing or changed output: $name", 'Output verification');
        }
        checkExport(!is_file("$job/manifest.json"), 'Published invalid output');
        try {
            exportMock([], $requests, $delays)->run($job, $jobOptions, $progress);
            throw new LogicException("Resumed with invalid $name");
        } catch (RuntimeException $error) {
            checkExport(strpos($error->getMessage(), 'output') !== false, 'Resume output verification');
        }
    }

    foreach (['tickets.jsonl', 'tickets.csv', 'messages.csv'] as $name) {
        foreach (['truncate', 'overwrite'] as $damage) {
            $job = "$dir/$damage-$name";
            mkdir($job, 0700);
            $jobOptions = ['format' => $name === 'tickets.jsonl' ? 'jsonl' : 'csv'] + $options;
            $tamper = static function (string $line) use ($job, $name, $damage): void {
                if (strpos($line, 'Cases 1/2') === 0) {
                    $path = "$job/$name";
                    file_put_contents($path, $damage === 'truncate' ? '' : str_repeat('x', filesize($path)));
                }
            };
            $responses = [exportPage(2, [$first, $second]), exportPage(1, [$reply]), exportPage(1, [$reply])];
            try {
                exportMock($responses, $requests, $delays)->run($job, $jobOptions, $tamper);
                throw new LogicException("Accepted $damage on $name");
            } catch (RuntimeException $error) {
                checkExport($error->getMessage() === "Missing or changed output: $name", 'Mid-export damage');
            }
            $state = json_decode(file_get_contents("$job/state.json"), true, 512, JSON_THROW_ON_ERROR);
            checkExport($state['done'] === ($damage === 'truncate' ? 1 : 2), 'Unexpected checkpoint');
            checkExport(!is_file("$job/manifest.json"), 'Published corrupted data');
            $requests = [];
            try {
                exportMock([], $requests, $delays)->run($job, $jobOptions, $progress);
                throw new LogicException("Resumed corrupted $name");
            } catch (RuntimeException $error) {
                checkExport(!$requests && strpos($error->getMessage(), 'output') !== false, 'Resume checksum');
            }
        }
    }

    foreach (['state', 'manifest'] as $target) {
        $job = "$dir/fail-$target";
        mkdir($job, 0700);
        $block = static function (string $line) use ($job, $target): void {
            if (strpos($line, 'Cases 1/1') === 0) {
                mkdir("$job/$target.json.tmp", 0700);
            }
        };
        $responses = [exportPage(1, [$first]), exportPage(1, [$reply])];
        set_error_handler(static function (int $level, string $message) use ($target): bool {
            return strpos($message, "/$target.json.tmp") !== false;
        }, E_WARNING);
        try {
            exportMock($responses, $requests, $delays)->run($job, $options, $block);
            throw new LogicException("Ignored $target write error");
        } catch (RuntimeException $error) {
            checkExport($error->getMessage() === "Cannot save $target.json", 'Final write diagnostics');
        } finally {
            restore_error_handler();
            rmdir("$job/$target.json.tmp");
        }
        checkExport(!is_file("$job/manifest.json") && is_file("$job/index.jsonl"), 'Premature publication');
        $requests = [];
        exportMock([], $requests, $delays)->run($job, $options, $progress);
        checkExport(!$requests && is_file("$job/manifest.json") && !is_file("$job/index.jsonl"), 'Finish retry');
        checkExport(count(file("$job/tickets.jsonl")) === 1, 'Duplicate ticket after finish retry');
    }

    checkPackage($dir);
    $job = "$dir/package-failure";
    mkdir($job, 0700);
    mkdir("$job/export.zip", 0700);
    $responses = [exportPage(1, [$first]), exportPage(1, [$reply])];
    set_error_handler(static function (int $level, string $message): bool {
        return strpos($message, 'export.zip') !== false;
    }, E_WARNING);
    try {
        exportMock($responses, $requests, $delays)->run($job, $options, $progress);
        throw new LogicException('Failed ZIP publication ignored');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Cannot publish export.zip', 'Wrong packaging error');
    } finally {
        restore_error_handler();
        rmdir("$job/export.zip");
    }
    checkExport(!file_exists("$job/manifest.json") && !file_exists("$job/export.zip.tmp"), 'Early package publication');
    $requests = [];
    $original = file_get_contents("$job/state.json");
    $invalid = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
    unset($invalid['stateSha256']);
    $invalid['sha256']['index.jsonl'] = hash_file('sha256', "$job/index.jsonl");
    $invalid['stateSha256'] = hash('sha256', json_encode($invalid, JSON_THROW_ON_ERROR));
    file_put_contents("$job/state.json", json_encode($invalid, JSON_THROW_ON_ERROR));
    try {
        exportMock([], $requests, $delays)->run($job, $options, $progress);
        throw new LogicException('Unexpected package entry accepted');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Invalid package file list or checksums', 'Package allowlist');
    }
    checkExport(!is_file("$job/export.zip") && !is_file("$job/manifest.json"), 'Unlisted file published');
    file_put_contents("$job/state.json", $original);

    // The verified ZIP may be the only copy after interruption before manifest publication.
    copy("$dir/export.zip", "$job/export.zip");
    $originalZipHash = hash_file('sha256', "$job/export.zip");
    rename("$job/tickets.jsonl", "$job/saved.jsonl");
    try {
        exportMock([], $requests, $delays)->run($job, $options, $progress);
        throw new LogicException('Existing ZIP reopened');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Export already complete', 'Existing ZIP guard');
    }
    checkExport(!$requests && hash_file('sha256', "$job/export.zip") === $originalZipHash, 'Lost verified ZIP');
    rename("$job/saved.jsonl", "$job/tickets.jsonl");
    unlink("$job/export.zip");

    // With no published ZIP, an interrupted temporary package can be discarded.
    file_put_contents("$job/export.zip.tmp", 'partial');
    try {
        exportMock([], $requests, $delays)->run($job, $options, $progress, 60, 1000000);
        throw new LogicException('Expected disk limit during recovery');
    } catch (RuntimeException $error) {
        checkExport(strpos($error->getMessage(), 'Insufficient disk') === 0, 'Wrong recovery failure');
    }
    checkExport(!file_exists("$job/export.zip") && !file_exists("$job/export.zip.tmp"), 'Stale package left behind');
    exportMock([], $requests, $delays)->run($job, $options, $progress);
    checkExport(!$requests, 'Packaging retry called Omni');
    checkPackage($job);
    $snapshot = file_get_contents("$job/export.snapshot.log");
    checkExport(strpos($snapshot, ' ERROR DISK_LIMIT ') !== false, 'Previous error lost on resume');
    checkExport(substr_count($snapshot, ' PACKAGE_START') >= 2, 'Packaging retry missing from log');
    $published = hash_file('sha256', "$job/export.zip");
    try {
        exportMock([], $requests, $delays)->run($job, $options, $progress);
        throw new LogicException('Published export reopened');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Export already complete', 'Published package guard');
    }
    checkExport(hash_file('sha256', "$job/export.zip") === $published, 'Published archive changed');

    $history = file_get_contents("$dir/export.log");
    foreach ([
        ' START ',
        ' RATE_LIMIT_WAIT status=429 delay_s=81',
        ' RATE_LIMIT_RESUMED',
        ' HTTP_RETRY resource=case status=429 attempt=1 delay_s=81',
        ' HTTP_RECOVERED ',
        ' EXPORT_FAILED stage=messages case=2 reason=http page=1 status=403',
        ' CHECKPOINT indexed=2 saved=1',
        ' RESUME ',
        ' EXPORT_COMPLETE tickets=2',
        ' RESULT errors=0',
    ] as $event) {
        checkExport(strpos($history, $event) !== false, "Missing log event $event");
    }
    checkExport(substr_count($history, ' START ') === 1 && strpos($history, ' PROGRESS ') === false, 'Log spam');
    checkExport((fileperms("$dir/export.log") & 0777) === 0600, 'Log permissions');
    checkExport(strpos(file_get_contents("$dir/manifest.json"), 'export.log') === false, 'Log published');

    $job = "$dir/log-interval";
    mkdir($job, 0700);
    $clocked = static function (string $message): void {
        if (strpos($message, 'Cases 0/2') === 0) {
            usleep(1050000);
        }
    };
    $responses = [exportPage(2, [$first, $second]), exportPage(0, []), exportPage(0, [])];
    exportMock($responses, $requests, $delays)->run($job, $options, $clocked, 1, 1);
    $history = file_get_contents("$job/export.log");
    checkExport(substr_count($history, ' PROGRESS ') === 1 && strpos($history, 'eta=') !== false, 'Log interval');

    $job = "$dir/disk";
    mkdir($job, 0700);
    $requests = [];
    try {
        exportMock([], $requests, $delays)->run($job, $options, $progress, 30, 1000000);
        throw new LogicException('Ignored disk reserve');
    } catch (RuntimeException $error) {
        checkExport(!$requests && strpos($error->getMessage(), 'Insufficient disk') === 0, 'Disk guard');
    }
    checkExport(strpos(file_get_contents("$job/export.log"), ' ERROR DISK_LIMIT ') !== false, 'Disk log');

    $preview = "$dir/preview";
    mkdir($preview, 0700);
    $requests = [];
    $service = exportMock([
        exportPage(2, [$first, $second])->withHeader('rate_limit_per_minute', '260'),
        exportPage(2, [$note]),
        exportPage(2, [$reply]),
        exportPage(0, []),
    ], $requests, $delays, '30%');
    $estimate = $service->estimate($preview, $options, $progress);
    checkExport($estimate === [
        'cases' => 2,
        'sample' => 2,
        'messages' => 1,
        'attachmentCount' => 0,
        'attachmentBytes' => 0,
        'requests' => 4,
        'seconds' => 4,
    ], 'Wrong filtered estimate for paginated messages');
    checkExport(strpos($requests[0], 'labels%5B%5D=4') !== false, 'Estimate lost filters');
    checkExport(!glob("$preview/*"), 'Estimate wrote export files');

    $service = exportMock([exportPage(0, [])], $requests, $delays);
    $estimate = $service->estimate($preview, $options, $progress);
    checkExport($estimate['cases'] === 0 && $estimate['messages'] === 0, 'Empty estimate');

    $pages = [];
    for ($i = 1; $i <= 200; $i++) {
        $pages[] = ['case' => ['case_id' => $i] + $first['case']];
    }
    $requests = [];
    $responses = [
        exportPage(200, array_slice($pages, 0, 100)),
        exportPage(200, array_slice($pages, 100)),
    ];
    for ($i = 0; $i < 100; $i++) {
        $responses[] = exportPage(2, [$note, $reply]);
    }
    $service = exportMock($responses, $requests, $delays);
    $estimate = $service->estimate($preview, ['notes' => true] + $options, $progress);
    checkExport($estimate['cases'] === 200 && $estimate['sample'] === 100, 'Wrong sample size');
    checkExport($estimate['messages'] === 400 && $estimate['requests'] === 202, 'Estimate scaling or notes');
    checkExport(count(array_unique($requests)) === 102, 'Unexpected sampling cost');
    checkExport(!glob("$preview/*"), 'Preview persisted ticket data');

    // With 150 cases the 100 slices alternate between one and two cases.
    $responses = [
        exportPage(150, array_slice($pages, 0, 100)),
        exportPage(150, array_slice($pages, 100, 50)),
    ];
    $long = [];
    for ($i = 1; $i <= 10; $i++) {
        $long[] = ['message' => ['message_id' => $i] + $reply['message']];
    }
    for ($i = 0; $i < 50; $i++) {
        $responses[] = exportPage(1, [$reply]);
        $responses[] = exportPage(10, array_slice($long, 0, 5));
        $responses[] = exportPage(10, array_slice($long, 5));
    }
    $stages = [];
    $service = exportMock($responses, $requests, $delays);
    $estimate = $service->estimate($preview, $options, static function (string $line) use (&$stages): void {
        $stages[] = $line;
    });
    checkExport($estimate['messages'] === 1050, 'Unequal slices biased message estimate');
    checkExport($estimate['requests'] === 252, 'Unequal slices biased request estimate');
    $log = implode("\n", $stages);
    foreach (['[1/3] Counting', '[2/3] Selected 50/100', '[3/3] Sample 100/100, messages 550'] as $stage) {
        checkExport(strpos($log, $stage) !== false, "Missing estimate progress: $stage");
    }

    $sampledIds = [];
    $http = new Client([
        'handler' => static function ($request) use (&$sampledIds, $first, $reply) {
            $uri = $request->getUri();
            parse_str($uri->getQuery(), $params);
            if ($uri->getPath() === 'cases.json') {
                $both = $params['from_time'] === '1' && $params['to_time'] === '20';
                $late = $params['from_time'] === '11';
                $offset = ($late ? 30000 : 0) + ($params['page'] - 1) * 100;
                $rows = [];
                for ($i = 1; $i <= 100; $i++) {
                    $rows[] = ['case' => [
                        'case_id' => $offset + $i,
                        'created_at' => gmdate(DATE_RFC2822, $late ? 11 : 1),
                    ] + $first['case']];
                }
                $response = exportPage($both ? 60000 : 30000, $rows);
            } else {
                $sampledIds[] = (int)explode('/', $uri->getPath())[1];
                $response = exportPage(1, [$reply]);
            }

            return new GuzzleHttp\Promise\FulfilledPromise($response);
        },
    ]);
    $service = new ExportService(new ExportClient($http, 10, static function (float $seconds): void {
    }));
    $estimate = $service->estimate($preview, $options, $progress);
    checkExport($estimate['cases'] === 60000 && $estimate['messages'] === 60000, 'Large estimate');
    checkExport(count($sampledIds) === 100 && $sampledIds[49] <= 30000 && $sampledIds[50] > 30000, 'Sample split');

    $requests = [];
    $mismatch = ['query' => ['group_id' => '999'] + $options['query']] + $options;
    try {
        exportMock([exportPage(1, [$first])], $requests, $delays)->estimate($preview, $mismatch, $progress);
        throw new LogicException('Estimate ignored group');
    } catch (RuntimeException $error) {
        checkExport(count($requests) === 1 && strpos($error->getMessage(), 'Filter mismatch') === 0, 'Sample filter');
    }

    mkdir("$dir/progress", 0700);
    $lines = [];
    $service = exportMock([
        exportPage(1, [$first]),
        exportPage(1, [$reply])->withHeader('rate_limit_per_minute', '260')->withHeader('api_calls_left', '180'),
    ], $requests, $delays);
    $service->run("$dir/progress", $options, static function (string $line) use (&$lines): void {
        $lines[] = $line;
    });
    foreach (['1/1 (100%)', 'messages 1', '2 requests', 'rpm', '180/260', 'elapsed', 'ETA ~00:00:00'] as $part) {
        checkExport(strpos(end($lines), $part) !== false, "Missing progress: $part");
    }

    mkdir("$dir/paused", 0700);
    $lines = [];
    $service = exportMock([
        exportPage(1, [$first])->withHeader('rate_limit_per_minute', '260')
            ->withHeader('api_calls_left', '5')->withHeader('retry_after', '45'),
        exportPage(0, []),
    ], $requests, $delays, '30%');
    $service->run("$dir/paused", ['host' => 'paused.invalid'] + $options, static function (string $line) use (&$lines): void {
        $lines[] = $line;
    });
    $log = implode("\n", $lines);
    checkExport(strpos($log, 'ETA ~00:00:46') !== false, 'Pending pause missing from ETA');
    checkExport(strpos($log, 'Waiting for API limit reset: 00:00:46') !== false, 'Missing wait notification');
    checkExport(strpos(end($lines), 'ETA ~00:00:00') !== false, 'Wait charged after completion');

    $extra = [
        'case_number' => '001-000042',
        'closed_at' => gmdate(DATE_RFC2822, 60),
        'labels' => [4, 17],
        'priority' => 'high',
        'rating' => 'middle',
        'staff_id' => 73,
        'first_response_speed' => 2.5,
    ];
    $closed = ['case' => [
        'status' => 'closed',
        'rating_comment' => 'Спасибо',
        'user_id' => '101',
        'rated_staff_id' => 7,
        'staff_id' => '73',
        'labels' => ['4', 17],
        'first_response_speed' => '2.5',
    ] + $extra + $first['case']];
    $open = ['case' => [
        'status' => 'open',
        'closed_at' => '-',
        'staff_id' => 0,
        'first_response_speed' => 0,
    ] + $second['case']];
    $requests = [];
    mkdir("$dir/details", 0700);
    $service = exportMock([exportPage(2, [$closed, $open]), exportPage(1, [$reply]), exportPage(0, [])], $requests, $delays);
    $service->run("$dir/details", $options, $progress);
    checkExport(count($requests) === 3 && strpos($requests[0], 'show_first_response_time=true') !== false, 'Missing response time flag');
    $lines = file("$dir/details/tickets.jsonl");
    $ticket = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
    checkExport(array_intersect_key($ticket, $extra) === $extra, 'Missing or altered ticket metadata');
    checkExport($ticket['rating_comment'] === 'Спасибо' && $ticket['user_id'] === 101, 'Missing rating or client');
    checkExport($ticket['rated_staff_id'] === 7 && $ticket['messages'][0]['staff_id'] === 7, 'Wrong operator');
    $ticket = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
    checkExport($ticket['closed_at'] === null && $ticket['rating'] === null, 'Open case defaults');
    checkExport($ticket['staff_id'] === 0 && $ticket['first_response_speed'] === 0, 'Lost zero values');

    $plain = json_decode(file_get_contents("$dir/details/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    checkExport($plain['files'] === ['tickets.jsonl', 'export.snapshot.log', 'readme.md'] && !is_file("$dir/details/dictionaries.json"), 'Dictionary opt-out');
    checkExport($plain['statistics']['staff_messages'] === 1 && $plain['statistics']['notes'] === 0, 'Message totals');

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIW2P4//8/AwAI/AL+KDvSAAAAAElFTkSuQmCC');
    foreach ([
        ['../image.PNG', 'image/png', $png, '.PNG'],
        ['photo.tmp', 'image/png', $png, '.tmp'],
        ['photo', 'image/png', $png, '.png'],
        ['image.png.exe', 'image/png', $png, '.exe.blocked'],
        ['run.CMD', 'text/plain', 'echo example', '.CMD.blocked'],
        ['run.sh', 'text/plain', '#!/bin/sh', '.sh.blocked'],
        ['page.html', 'text/html', '<html></html>', '.html.blocked'],
        ['script.js', 'text/plain', 'example', '.js.blocked'],
        ['fake.png', 'image/png', 'plain text', '.png.blocked'],
        ['fake.pdf', 'application/pdf', $png, '.pdf.blocked'],
        ['fake.png', 'text/html', $png, '.png.blocked'],
        ['file.unknown', null, 'example', '.unknown.blocked'],
        ['bad.txt ', 'text/plain', 'example', '.blocked'],
        ['file', null, '', '.blocked'],
    ] as [$name, $mime, $prefix, $suffix]) {
        checkExport(AttachmentExtension::resolve($name, $mime, $prefix) === $suffix, "Wrong extension: $name");
    }

    $attachmentHttp = new Client([
        'auth' => ['example', 'unused'],
        'handler' => static function ($request, $options) {
            $sameOrigin = $request->getUri()->getHost() === 'example.invalid';
            checkExport($request->hasHeader('Authorization') === $sameOrigin, 'Attachment authentication scope');
            checkExport($options['allow_redirects'] === false, 'Attachment redirects enabled');

            return (new MockHandler([new Response(200, [], 'hello')]))($request, $options);
        },
    ]);
    $downloader = new ExportClient($attachmentHttp, 10, static function (float $seconds): void {
        // Skip pacing between local mock requests.
    }, ['files.example.invalid'], ExportClient::attachmentAliases('faq.invalid=example.invalid', 'example.invalid'));
    foreach (['/api/users', '/attachment/', '/attachment/../api', '/attachment/%2e%2e%2fapi', '/attachment/%5cfile'] as $path) {
        try {
            $downloader->download('https://faq.invalid' . $path, 'example.invalid', 5);
            throw new LogicException('Invalid alias path accepted');
        } catch (RuntimeException $error) {
            checkExport($error->getMessage() === 'Invalid mapped attachment path', 'Alias path check');
        }
    }
    foreach ([
        'https://faq.invalid:8443/attachment/a',
        'http://example.invalid/a',
        'https://example.invalid.other/a',
        'https://example.invalid@other/a',
        'https://files.example.invalid@other/a',
        'https://files.example.invalid.other/a',
        'https://files.example.invalid:8443/a',
    ] as $url) {
        try {
            $downloader->download($url, 'example.invalid', 5);
            throw new LogicException('Foreign attachment URL accepted');
        } catch (RuntimeException $error) {
            checkExport(strpos($error->getMessage(), 'Invalid attachment URL') === 0, 'Attachment URL check');
        }
    }
    $downloader->download('https://example.invalid/file/345', 'example.invalid', 5)->close();

    $downloader->download('https://example.invalid:443/file/345', 'example.invalid', 5)->close();
    $downloader->download('https://files.example.invalid/file/345', 'example.invalid', 5)->close();

    $attempts = 0;
    $waits = [];
    $retryHttp = new Client([
        'handler' => static function ($request, $options) use (&$attempts) {
            $attempts++;
            $limited = $attempts === 1;
            $wire = $limited ? 'Too many requests' : gzencode('hello');
            if (isset($options['progress'])) {
                $options['progress'](strlen($wire), strlen($wire), 0, 0);
            }
            checkExport($options['decode_content'] === true, 'Attachment decoding disabled');
            $sink = $options['sink'];
            checkExport($sink->tell() === 0, 'Reused previous attachment response');
            $bytes = $limited ? $wire : gzdecode($wire);
            checkExport($sink->write($bytes) === strlen($bytes), 'Attachment transfer aborted');
            checkExport($sink->getMetadata('decoded_bytes') === strlen($bytes), 'Decoded size lost on overflow');
            checkExport($sink->getSize() <= 6, 'Unbounded attachment buffer');
            $headers = $limited ? ['Retry-After' => '90'] : [];

            return new FulfilledPromise(new Response($limited ? 429 : 200, $headers, $sink));
        },
    ]);
    $retryClient = new ExportClient($retryHttp, 10, static function (float $seconds) use (&$waits): void {
        $waits[] = $seconds;
    });
    $decoded = $retryClient->download('https://example.invalid/file/345', 'example.invalid', 5);
    checkExport($attempts === 2 && count($waits) === 1 && $waits[0] >= 89, 'Attachment Retry-After ignored');
    checkExport($decoded->getContents() === 'hello', 'Wrong decoded attachment after retry');
    $decoded->close();

    $attachment = [
        'file_id' => 345,
        'file_name' => '../sample.txt',
        'file_size' => 5,
        'mime_type' => 'text/plain',
        'url' => 'https://example.invalid/file/345?token=hidden',
    ];
    $withFile = ['message' => [
        'message_id' => 12, 'note' => false, 'user_id' => '101', 'staff_id' => 0,
        'attachments' => [$attachment],
    ]];
    $privateFile = $note;
    $privateFile['message']['attachments'] = [$attachment];
    $filePages = [exportPage(1, [$closed]), exportPage(2, [$privateFile, $withFile])];
    $requests = [];
    $downloadOptions = ['attachments' => true] + $options;
    try {
        $service = exportMock([], $requests, $delays);
        $service->run("$dir/invalid-files", ['metadataOnly' => true] + $downloadOptions, $progress);
        throw new LogicException('Attachments allowed in metadata mode');
    } catch (RuntimeException $error) {
        checkExport(!$requests && $error->getMessage() === 'Attachments require message content', 'Metadata guard');
    }
    $service = exportMock($filePages, $requests, $delays);
    $estimate = $service->estimate($preview, $downloadOptions, $progress);
    checkExport($estimate['attachmentCount'] === 1 && $estimate['attachmentBytes'] === 5, 'Note attachment included');
    checkExport($estimate['requests'] === 3, 'Missing download request in estimate');
    checkExport(count($requests) === 2, 'Estimate downloaded attachments');

    mkdir("$dir/no-files", 0700);
    exportMock($filePages, $requests, $delays)->run("$dir/no-files", $options, $progress);
    checkExport(!file_exists("$dir/no-files/attachments.tar"), 'Unrequested download');
    foreach (['jsonl', 'csv'] as $format) {
        $job = "$dir/mismatch-$format";
        mkdir($job, 0700);
        $fileOptions = ['attachments' => true, 'format' => $format] + $options;
        $mixed = $withFile;
        $mixed['message']['attachments'] = [
            ['file_id' => 343, 'url' => 'https://files.example.invalid/a b#1%20c?key=a%2Bb'] + $attachment,
            ['file_id' => 344] + $attachment,
            $attachment,
        ];
        $requests = [];
        $responses = [
            exportPage(1, [$closed]), exportPage(1, [$mixed]),
            new Response(200, [], 'much longer'), new Response(200, [], 'bad'), new Response(200, [], 'hello'),
        ];
        exportMock($responses, $requests, $delays)->run($job, $fileOptions, $progress);
        checkExport($requests[2] === 'https://files.example.invalid/a%20b%231%20c?key=a%2Bb', 'Encoded attachment URL');
        $stats = json_decode(file_get_contents("$job/manifest.json"), true)['statistics'];
        checkExport($stats['attachments'] === 1 && $stats['attachments_skipped'] === 2, 'Mismatch counts');
        $snapshot = file_get_contents("$job/export.snapshot.log");
        checkExport(strpos($snapshot, 'file=343 reason=size_mismatch expected=5 actual=11') !== false, 'Mismatch log');
        checkExport(strpos($snapshot, 'key=') === false, 'Signed query in log');
        $archive = new PharData("$job/attachments.tar");
        checkExport(count($archive) === 1 && $archive['1/12/345.txt']->getContent() === 'hello', 'Damaged TAR');
        unset($archive);
        if ($format === 'jsonl') {
            $entries = json_decode(file_get_contents("$job/tickets.jsonl"), true)['messages'][0]['attachments'];
            checkExport($entries[0]['path'] === null && $entries[0]['error'] === 'size_mismatch', 'Invalid skip');
            checkExport($entries[1]['actual_size'] === 3 && $entries[1]['file_size'] === 5, 'Short file sizes');
        }
        checkPackage($job);

        $job = "$dir/files-$format";
        mkdir($job, 0700);
        $requests = [];
        $responses = $filePages;
        $responses[] = new Response(200, [], 'hello');
        exportMock($responses, $requests, $delays)->run($job, $fileOptions, $progress);
        checkExport(count($requests) === 3 && $requests[2] === $attachment['url'], 'Wrong attachment URL or note leak');
        $manifest = json_decode(file_get_contents("$job/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
        checkExport($manifest['statistics']['attachments'] === 1, 'Wrong attachment count');
        checkExport($manifest['sha256']['attachments.tar'] === hash_file('sha256', "$job/attachments.tar"), 'TAR checksum');
        if ($format === 'jsonl') {
            $row = json_decode(file_get_contents("$job/tickets.jsonl"), true, 512, JSON_THROW_ON_ERROR)['messages'][0];
        } else {
            $csv = fopen("$job/messages.csv", 'rb');
            $row = array_combine(fgetcsv($csv, 0, ',', '"', ''), fgetcsv($csv, 0, ',', '"', ''));
            fclose($csv);
            $row['attachments'] = json_decode($row['attachments'], true, 512, JSON_THROW_ON_ERROR);
        }
        $file = $row['attachments'][0];
        checkExport((int)$row['user_id'] === 101 && (int)$row['staff_id'] === 0, 'Wrong sender');
        checkExport($file['path'] === '1/12/345.txt' && !isset($file['url']), 'Unsafe attachment metadata');
        $readme = checkPackage($job);
        checkExport(strpos($readme, 'sample.txt') === false && strpos($readme, 'Спасибо') === false, 'README copied content');
        $archive = new PharData("$job/attachments.tar");
        checkExport(count($archive) === 1 && $archive[$file['path']]->getContent() === 'hello', 'Archive content');
        unset($archive);
    }

    $job = "$dir/disk-attachments";
    mkdir($job, 0700);
    $large = $withFile;
    $large['message']['attachments'][0]['file_size'] = 8000000000;
    $requests = [];
    $minimum = max(1, (int)floor(disk_free_space($job) / 1073741824) - 1);
    $responses = [exportPage(1, [$closed]), exportPage(1, [$large])];
    try {
        exportMock($responses, $requests, $delays)->run($job, $downloadOptions, $progress, 60, $minimum);
        throw new LogicException('Downloaded an attachment larger than available space');
    } catch (RuntimeException $error) {
        checkExport(count($requests) === 2 && strpos($error->getMessage(), 'Insufficient disk') === 0, 'Attachment reserve');
    }
    $history = file_get_contents("$job/export.log");
    checkExport(strpos($history, 'file=345 reason=disk_limit') !== false, 'Disk failure context');

    $job = "$dir/log-attachments";
    mkdir($job, 0700);
    $requests = [];
    $responses = array_merge($filePages, [new Response(503), new Response(404)]);
    try {
        exportMock($responses, $requests, $delays)->run($job, $downloadOptions, $progress);
        throw new LogicException('Expected attachment failure');
    } catch (RuntimeException $error) {
        checkExport($error->getCode() === 404, 'Wrong attachment failure');
    }
    $history = file_get_contents("$job/export.log");
    checkExport(strpos($history, 'HTTP_RETRY resource=attachment status=503') !== false, 'Attachment retry');
    checkExport(strpos($history, 'EXPORT_FAILED stage=attachment case=1 message=12 file=345 reason=http status=404') !== false, 'Missing attachment context');
    foreach (['sample.txt', 'hidden', 'https://', 'example.invalid', 'Спасибо', 'private', 'formula'] as $secret) {
        checkExport(strpos($history, $secret) === false, 'Sensitive log entry');
    }
    $requests = [];
    try {
        exportMock([], $requests, $delays)->run($job, $downloadOptions, $progress, 15, 1000000);
        throw new LogicException('Disk guard skipped on resume');
    } catch (RuntimeException $error) {
        checkExport(!$requests && strpos($error->getMessage(), 'Insufficient disk') === 0, 'Resume disk guard');
    }
    $responses = [exportPage(1, [$withFile]), new Response(503), new Response(200, [], 'hello')];
    exportMock($responses, $requests, $delays)->run($job, $downloadOptions, $progress, 15, 1);
    $history = file_get_contents("$job/export.log");
    checkExport(strpos($history, 'HTTP_RECOVERED resource=attachment attempts=2 case=1 message=12 file=345') !== false, 'Recovery context');
    checkExport(strpos($history, 'API requests=3 retries=1 recovered=1') !== false, 'Retry totals');
    checkExport(
        strpos($history, 'REQUESTS total=3 cases=0 messages=1 history=0 profiles=0 dictionaries=0 attachments=2 retries=1') !== false,
        'Attachment retry breakdown'
    );
    checkExport(strpos($history, 'replayed_cases=1') !== false, 'Missing interrupted case counter');

    // The second author is only known after reading messages. Both names were on page one.
    $sameClient = $first;
    $sameClient['case']['user_id'] = 101;
    $sameClient['case']['staff_id'] = 73;
    $again = $sameClient;
    $again['case']['case_id'] = 2;
    $cachedOptions = ['includeClients' => true, 'dictionaries' => true, 'resolveNames' => true] + $options;
    $cachePages = [
        exportPage(2, [$sameClient, $again]),
        exportPage(0, []),
        exportPage(0, []),
        exportPage(3, [
            ['staff' => ['staff_id' => 73, 'staff_full_name' => 'Assigned']],
            ['staff' => ['staff_id' => 7, 'staff_full_name' => 'Reply author']],
            ['staff' => ['staff_id' => 98, 'staff_full_name' => 'Unused']],
        ]),
        exportPage(1, [$reply]),
        new Response(200, [], '{"user":{"user_id":101,"user_full_name":"Client","user_email":"omit-me"}}'),
        exportPage(1, [$reply]),
    ];
    $requests = [];
    $service = exportMock(array_merge($cachePages, $cachePages), $requests, $delays);
    foreach (['cache-first', 'cache-second'] as $name) {
        $cacheDir = "$dir/$name";
        mkdir($cacheDir, 0700);
        $requests = [];
        $service->run($cacheDir, $cachedOptions, $progress);
        checkExport(count($requests) === 7, 'Cache leaked across runs or missed a hit');
        $rows = file("$cacheDir/tickets.jsonl");
        $one = json_decode($rows[0], true, 512, JSON_THROW_ON_ERROR);
        $two = json_decode($rows[1], true, 512, JSON_THROW_ON_ERROR);
        checkExport($one['client'] === $two['client'] && !isset($two['client']['user_email']), 'Profile projection');
        $dict = json_decode(file_get_contents("$cacheDir/dictionaries.json"), true, 512, JSON_THROW_ON_ERROR);
        checkExport($dict['staff'][7]['name'] === 'Reply author' && !isset($dict['staff'][98]), 'Staff page reuse');
        $summary = file_get_contents("$cacheDir/export.snapshot.log");
    checkExport(
        strpos($summary, 'REQUESTS total=7 cases=1 messages=2 history=0 profiles=1 dictionaries=3 attachments=0') !== false,
        'Cache request breakdown'
    );
    checkExport(
        strpos($summary, 'profile_hits=1 staff_page_hits=1 replayed_cases=0') !== false,
        'Cache counters'
    );
        checkExport(!file_exists("$cacheDir/active-case"), 'Stale case marker');
    }

    $custom = $closed;
    $custom['case']['channel'] = 'cch123';
    $custom['case']['labels'][] = 98;
    $customOptions = ['resolveNames' => true, 'notes' => true] + $options;
    unset($customOptions['dictionaries']);
    $lookupPages = [
        exportPage(2, [['group' => ['group_id' => 999, 'group_title' => 'unused']]]),
        exportPage(2, [
            ['group' => ['group_id' => 999, 'group_title' => 'unused']],
            ['group' => ['group_id' => 42, 'group_title' => 'Поддержка']],
        ]),
        exportPage(2, [
            ['label' => ['label_id' => 17, 'label_title' => 'Вопрос']],
            ['label' => ['label_id' => 4, 'label_title' => 'Карты']],
        ]),
        exportPage(1, [['staff' => [
            'staff_id' => 73, 'staff_full_name' => 'Оператор', 'staff_email' => 'unused@example.invalid',
        ]]]),
        exportPage(1, [['custom_channel' => [
            'channel_id' => 123, 'channel_api_key' => 'cch123', 'title' => 'Канал', 'webhook_url' => 'unused',
        ]]]),
    ];
    $user = ['message' => ['message_id' => 12, 'note' => false, 'content' => 'Test']];
    $internal = $note;
    $internal['message']['staff_id'] = 73;
    $requests = [];
    mkdir("$dir/names", 0700);
    $responses = array_merge([exportPage(2, [$custom, $open])], $lookupPages, [
        exportPage(2, [$reply, $internal]),
        new Response(403),
    ]);
    try {
        exportMock($responses, $requests, $delays)->run("$dir/names", $customOptions, $progress);
        throw new LogicException('Expected an interrupted named export');
    } catch (RuntimeException $error) {
        checkExport($error->getCode() === 403, 'Wrong interruption');
    }
    checkExport(!file_exists("$dir/names/manifest.json"), 'Premature manifest');
    checkExport(strpos($requests[2], 'page=2') !== false && $requests[5] === 'custom_channels.json', 'Lookup paging');
    $snapshot = file_get_contents("$dir/names/dictionaries.json");
    checkExport(strpos($snapshot, 'unused') === false && strpos($snapshot, 'staff_email') === false, 'Unrelated data leaked');
    $dict = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
    checkExport($dict['staff'][73] === ['name' => 'Оператор'] && !isset($dict['staff'][0]), 'Staff fields');
    checkExport(!isset($dict['statuses']['waiting']), 'Unused status');
    file_put_contents("$dir/names/dictionaries.json", '{}');
    $requests = [];
    try {
        exportMock([], $requests, $delays)->run("$dir/names", $customOptions, $progress);
        throw new LogicException('Changed snapshot accepted');
    } catch (RuntimeException $error) {
        checkExport(strpos($error->getMessage(), 'Missing or changed') === 0 && !$requests, 'Snapshot integrity');
    }
    file_put_contents("$dir/names/dictionaries.json", $snapshot);
    exportMock([exportPage(1, [$user])], $requests, $delays)->run("$dir/names", $customOptions, $progress);
    checkExport(count($requests) === 1, 'Resume reloaded dictionaries');
    checkExport(strpos(checkPackage("$dir/names"), 'label_names') !== false, 'README resolved names');
    $manifest = json_decode(file_get_contents("$dir/names/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    foreach ($manifest['files'] as $name) {
        checkExport($manifest['sha256'][$name] === hash_file('sha256', "$dir/names/$name"), 'Manifest checksum');
    }
    checkExport($manifest['statistics'] === [
        'tickets' => 2, 'messages' => 3, 'user_messages' => 0, 'staff_messages' => 2,
        'automation_messages' => 0, 'unknown_messages' => 1, 'notes' => 1, 'attachments' => 0,
        'inline_images' => 0, 'attachments_size_mismatch_saved' => 0, 'attachments_skipped' => 0,
    ], 'Resume statistics');
    checkExport($manifest['unresolved']['labels'] === [98, 3], 'Unresolved labels');
    checkExport($manifest['files'] === ['tickets.jsonl', 'dictionaries.json', 'export.snapshot.log', 'readme.md'], 'Manifest files');
    checkExport($manifest['filters']['labels'] === ['3', '4'] && $manifest['filters']['include_notes'], 'Manifest filters');
    $named = json_decode(file("$dir/names/tickets.jsonl")[0], true, 512, JSON_THROW_ON_ERROR);
    checkExport($named['label_names'] === ['Карты', 'Вопрос', null], 'Label names order');
    checkExport($named['group_name'] === 'Поддержка' && $named['channel_name'] === 'Канал', 'Group and channel');
    checkExport($named['staff_name'] === 'Оператор' && $named['status_name'] === 'Закрыт', 'Staff and status');

    mkdir("$dir/contact", 0700);
    $lookupPages[3] = exportPage(1, [['staff' => [
        'staff_id' => 73,
        'staff_full_name' => "+0\u{00a0}000\u{202f}000\u{2011}00-00",
    ]]]);
    $responses = array_merge([exportPage(1, [$custom])], $lookupPages, [exportPage(0, [])]);
    exportMock($responses, $requests, $delays)->run("$dir/contact", $customOptions, $progress);
    $dict = json_decode(file_get_contents("$dir/contact/dictionaries.json"), true, 512, JSON_THROW_ON_ERROR);
    $ticket = json_decode(file_get_contents("$dir/contact/tickets.jsonl"), true, 512, JSON_THROW_ON_ERROR);
    checkExport($dict['staff'][73]['name'] === null && $ticket['staff_name'] === null, 'Staff phone leaked');

    foreach (['changed', 'deleted'] as $mode) {
        $job = "$dir/$mode";
        mkdir($job, 0700);
        $tamper = static function (string $line) use ($job, $mode): void {
            if (strpos($line, 'Cases 0/1') !== 0) {
                return;
            }
            if ($mode === 'deleted') {
                unlink("$job/dictionaries.json");
            } else {
                file_put_contents("$job/dictionaries.json", '{}');
            }
        };
        $responses = array_merge([exportPage(1, [$custom])], $lookupPages, [exportPage(0, [])]);
        try {
            exportMock($responses, $requests, $delays)->run($job, $customOptions, $tamper);
            throw new LogicException("Accepted $mode dictionary at finish");
        } catch (RuntimeException $error) {
            checkExport(strpos($error->getMessage(), 'Missing or changed') === 0, 'Unexpected finish error');
        }
        $state = json_decode(file_get_contents("$job/state.json"), true, 512, JSON_THROW_ON_ERROR);
        checkExport(empty($state['complete']) && !is_file("$job/manifest.json"), 'Invalid export marked complete');
    }

    mkdir("$dir/named-csv", 0700);
    $lookupPages[3] = new Response(403);
    $responses = array_merge([exportPage(1, [$custom])], $lookupPages, [exportPage(0, [])]);
    exportMock($responses, $requests, $delays)->run("$dir/named-csv", ['format' => 'csv'] + $customOptions, $progress);
    $csvManifest = json_decode(file_get_contents("$dir/named-csv/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    foreach ($csvManifest['files'] as $name) {
        checkExport($csvManifest['sha256'][$name] === hash_file('sha256', "$dir/named-csv/$name"), 'CSV checksum');
    }
    $csv = fopen("$dir/named-csv/tickets.csv", 'rb');
    $header = fgetcsv($csv, 0, ',', '"', '');
    $named = array_combine($header, fgetcsv($csv, 0, ',', '"', ''));
    fclose($csv);
    checkExport($named['staff_id'] === '73' && $named['staff_name'] === '', 'Unavailable staff fallback');
    checkExport(json_decode($named['label_names'], true) === ['Карты', 'Вопрос', null], 'CSV label names');
    checkExport($named['priority_name'] === 'Высокий' && $named['rating_name'] === 'Нормально', 'CSV names');

    foreach (['includeHtml', 'includeSource', 'includeClients', 'customFields'] as $sensitive) {
        $requests = [];
        $value = $sensitive === 'customFields' ? ['cf_123'] : true;
        try {
            $unsafe = ['metadataOnly' => true, $sensitive => $value] + $options;
            exportMock([], $requests, $delays)->run("$dir/unsafe", $unsafe, $progress);
            throw new LogicException("Accepted $sensitive with metadataOnly");
        } catch (RuntimeException $error) {
            checkExport(!$requests && strpos($error->getMessage(), '--metadataOnly=0') !== false, 'Metadata guard');
        }
    }

    $timeline = [
        ['author' => 'user', 'note' => 0, 'created_at' => gmdate(DATE_RFC2822, 1)],
        ['author' => 'automation', 'note' => 0, 'created_at' => gmdate(DATE_RFC2822, 10)],
        ['author' => 'staff', 'note' => 1, 'created_at' => gmdate(DATE_RFC2822, 20)],
        ['author' => 'staff', 'note' => 0, 'created_at' => gmdate(DATE_RFC2822, 131)],
    ];
    checkExport(ExportService::firstStaffReplySeconds($timeline) === 130, 'First human response');
    $outbound = $timeline;
    $outbound[0]['created_at'] = gmdate(DATE_RFC2822, 200);
    checkExport(ExportService::firstStaffReplySeconds($outbound) === null, 'Outbound conversation');
    $timeline[3]['sent_at'] = gmdate(DATE_RFC2822, time() + 3600);
    checkExport(ExportService::firstStaffReplySeconds($timeline) === null, 'Unsent reply');
    $timeline[3]['sent_at'] = gmdate(DATE_RFC2822, 301);
    checkExport(ExportService::firstStaffReplySeconds($timeline) === 300, 'Scheduled reply');
    $timeline[] = ['author' => 'staff', 'note' => 0, 'created_at' => gmdate(DATE_RFC2822, 201)];
    checkExport(ExportService::firstStaffReplySeconds($timeline) === 200, 'Earlier delivery wins');
    checkExport(ExportService::firstStaffReplySeconds(array_slice($timeline, 0, 3)) === null, 'Missing staff response');

    foreach (['jsonl', 'csv'] as $format) {
        $job = "$dir/enriched-$format";
        mkdir($job, 0700);
        $extended = [
            'format' => $format, 'history' => true, 'includeClients' => true, 'includeHtml' => true,
            'includeSource' => true, 'customFields' => ['cf_123'], 'dictionaries' => true, 'resolveNames' => true,
        ] + $options;
        $example = ['case' => [
            'language_id' => 1, 'channel_source' => 'example', 'custom_fields' => ['cf_123' => 'yes', 'cf_999' => 'private'],
            'updated_at' => gmdate(DATE_RFC2822, 10), 'deleted' => false, 'spam' => true,
        ] + $closed['case']];
        $messages = [
            ['message' => ['message_id' => 1, 'note' => false, 'staff_id' => 0, 'user_id' => 0, 'sent_via_rule' => true]],
            ['message' => ['message_id' => 2, 'note' => false, 'staff_id' => 99, 'content_html' => '<b>ok</b>']],
            ['message' => ['message_id' => 3, 'note' => false, 'user_id' => 101]],
            ['message' => ['message_id' => 4, 'note' => false]],
        ];
        $events = [
            ['event' => 'status', 'done_by' => 'staff_99', 'created_at' => 'test', 'old_value' => 'open', 'value' => 'closed'],
            ['event' => 'custom_field_999', 'created_at' => 'test', 'value' => 'private'],
        ];
        $responses = [
            exportPage(1, [$example]), exportPage(0, []), exportPage(0, []),
            exportPage(3, [
                ['staff' => ['staff_id' => 73, 'staff_full_name' => 'Assigned']],
                ['staff' => ['staff_id' => 7, 'staff_full_name' => 'Rated']],
            ]),
            exportPage(1, [['language' => ['language_id' => 1, 'title' => 'Русский']]]),
            exportPage(4, $messages),
            exportPage(2, ['changelog' => [$events[0]]]),
            exportPage(2, ['changelog' => [$events[1]]]),
            new Response(200, [], json_encode(['user' => ['user_id' => 101, 'type' => 'email', 'user_email' => 'private']])),
            exportPage(3, [['staff' => ['staff_id' => 99, 'staff_full_name' => 'Other']]]),
        ];
        if ($format === 'jsonl') {
            $third = ['created_at' => 'later'] + $events[0];
            $fourth = ['created_at' => 'last'] + $events[0];
            $nested = [
                'event' => 'rules',
                'created_at' => 'test',
                'value' => [['id' => 1, 'steps' => [2, 1]]],
            ];
            $reordered = array_reverse($nested, true);
            $reordered['value'][0] = array_reverse($nested['value'][0], true);
            $overlap = array_slice($responses, 0, 6);
            $overlap[] = exportPage(4, ['changelog' => [$events[0], $nested]]);
            $overlap[] = exportPage(4, ['changelog' => [$reordered, $third]]);
            $overlap[] = exportPage(4, ['changelog' => [$nested, $fourth]]);
            mkdir("$dir/history-overlap", 0700);
            try {
                exportMock($overlap, $requests, $delays)->run("$dir/history-overlap", $extended, $progress);
                throw new LogicException('Overlapping history published');
            } catch (RuntimeException $error) {
                checkExport(strpos($error->getMessage(), 'Repeated history page') === 0, 'Overlap diagnostics');
            }
            checkExport(!file_exists("$dir/history-overlap/export.zip"), 'Overlap ZIP');
            $retryLog = file_get_contents("$dir/history-overlap/export.log");
            checkExport(substr_count($retryLog, ' HISTORY_RETRY ') === 1, 'Overlap retry count');

            foreach ([false, true] as $onRetry) {
                $drift = array_slice($overlap, 0, 7);
                $drift[] = exportPage($onRetry ? 4 : 5, ['changelog' => [$nested, $third]]);
                $drift[] = exportPage($onRetry ? 5 : 4, ['changelog' => [$third, $fourth]]);
                $driftDir = $onRetry ? "$dir/history-drift-retry" : "$dir/history-drift";
                mkdir($driftDir, 0700);
                $requests = [];
                try {
                    exportMock($drift, $requests, $delays)->run($driftDir, $extended, $progress);
                    throw new LogicException('Changed history count accepted');
                } catch (RuntimeException $error) {
                    checkExport(strpos($error->getMessage(), 'Unexpected history count') === 0, 'History count diagnostics');
                }
                checkExport(count($requests) === ($onRetry ? 9 : 8), 'Retried history after count changed');
                checkExport(!file_exists("$driftDir/export.zip"), 'Changed history published');
                $driftLog = file_get_contents("$driftDir/export.log");
                checkExport(strpos($driftLog, 'reason=history_count page=2') !== false, 'History count log');
            }

            $different = $nested;
            $different['value'][0]['steps'] = [1, 2];
            $ordered = $responses;
            $ordered[6] = exportPage(2, ['changelog' => [$nested]]);
            $ordered[7] = exportPage(2, ['changelog' => [$different]]);
            mkdir("$dir/history-lists", 0700);
            exportMock($ordered, $requests, $delays)->run("$dir/history-lists", $extended, $progress);
            $ticket = json_decode(file_get_contents("$dir/history-lists/tickets.jsonl"), true, 512, JSON_THROW_ON_ERROR);
            checkExport(array_column($ticket['history'], 'value') === [$nested['value'], $different['value']], 'List order');

            $duplicate = array_slice($responses, 0, 7);
            $duplicate[] = $responses[6];
            $duplicate[] = $responses[6];
            mkdir("$dir/history-repeat", 0700);
            try {
                exportMock($duplicate, $requests, $delays)->run("$dir/history-repeat", $extended, $progress);
                throw new LogicException('Repeated page accepted');
            } catch (RuntimeException $error) {
                checkExport(strpos($error->getMessage(), 'Repeated history page') === 0, 'History diagnostics');
            }
            checkExport(!file_exists("$dir/history-repeat/export.zip"), 'Duplicate history published');
        } else {
            array_splice($responses, 7, 0, [$responses[6]]);
        }
        $requests = [];
        if ($format === 'jsonl') {
            $staffResponse = array_pop($responses);
            $responses[] = new Response(401);
            try {
                exportMock($responses, $requests, $delays)->run($job, $extended, $progress);
                throw new LogicException('Missing staff lookup failure');
            } catch (RuntimeException $error) {
                checkExport($error->getCode() === 401, 'Unexpected staff error');
            }
            checkExport(!is_file("$job/manifest.json"), 'Unfinished dictionary published');
            $requests = [];
            exportMock([$staffResponse], $requests, $delays)->run($job, $extended, $progress);
            checkExport(count($requests) === 1 && strpos($requests[0], 'staff.json') === 0, 'Staff resume');
        } else {
            exportMock($responses, $requests, $delays)->run($job, $extended, $progress);
        }
        checkPackage($job);
        $dict = json_decode(file_get_contents("$job/dictionaries.json"), true, 512, JSON_THROW_ON_ERROR);
        checkExport($dict['staff'][99]['name'] === 'Other' && $dict['staff'][7]['name'] === 'Rated', 'Staff coverage');
        $stats = json_decode(file_get_contents("$job/manifest.json"), true, 512, JSON_THROW_ON_ERROR)['statistics'];
        foreach (['user', 'staff', 'automation', 'unknown'] as $type) {
            checkExport($stats[$type . '_messages'] === 1, 'Author statistics');
        }
        if ($format === 'csv') {
            $stream = fopen("$job/tickets.csv", 'rb');
            $record = array_combine(fgetcsv($stream, 0, ',', '"', ''), fgetcsv($stream, 0, ',', '"', ''));
            fclose($stream);
            foreach (['history', 'custom_fields', 'client'] as $field) {
                $record[$field] = json_decode($record[$field], true, 512, JSON_THROW_ON_ERROR);
            }
        } else {
            $record = json_decode(file_get_contents("$job/tickets.jsonl"), true, 512, JSON_THROW_ON_ERROR);
            checkExport($record['messages'][1]['content_html'] === '<b>ok</b>', 'Original HTML');
        }
        checkExport($record['language_name'] === 'Русский' && $record['rated_staff_name'] === 'Rated', 'Names');
        checkExport($record['history'][0]['value'] === 'closed' && $record['history'][1]['value'] === null, 'History');
        checkExport($record['custom_fields'] === ['cf_123' => 'yes'] && !isset($record['client']['user_email']), 'Profile fields');
    }

    mkdir("$dir/empty-names", 0700);
    exportMock([exportPage(0, [])], $requests, $delays)->run("$dir/empty-names", $customOptions, $progress);
    checkPackage("$dir/empty-names");
    $empty = json_decode(file_get_contents("$dir/empty-names/dictionaries.json"), false, 512, JSON_THROW_ON_ERROR);
    checkExport($empty->staff instanceof stdClass, 'Empty dictionary must be an object');

    foreach ([
        'staff_id' => ['invalid', true, -1, 0.5, '99999999999999999999999'],
        'rating' => [42, 'excellent', false],
        'updated_at' => ['bad date', 123],
        'language_id' => ['bad id', -1],
        'spam' => ['malformed', 3],
        'deleted' => ['malformed', 3],
        'priority' => ['urgent', 1],
        'closed_at' => ['yesterday', 'Sat, 31 Feb 2024 00:00:00 +0000'],
        'case_number' => [123, "bad\nnumber"],
        'labels' => [[4, true], [4, 0], [4, 'broken']],
        'first_response_speed' => [true, 'unknown', '-1', -0.5, '2,5', '1e2', '1_0', '0x1p3', str_repeat('9', 400)],
    ] as $field => $values) {
        foreach ($values as $index => $value) {
            $job = "$dir/bad-$field-$index";
            mkdir($job, 0700);
            $invalid = $closed;
            $invalid['case'][$field] = $value;
            $requests = [];
            try {
                exportMock([exportPage(1, [$invalid])], $requests, $delays)->run($job, $options, $progress);
                throw new LogicException("Accepted invalid $field");
            } catch (RuntimeException $error) {
                checkExport($error->getMessage() === "Invalid $field case=1", "Unexpected error for $field");
                checkExport(count($requests) === 1, 'Invalid metadata fetched messages');
            }
        }
    }

    mkdir("$dir/speed", 0700);
    $cases = [];
    foreach ([null, '-', '', '0', 2, 1.25, '3.75'] as $index => $value) {
        $cases[] = ['case' => ['case_id' => $index + 1, 'first_response_speed' => $value] + $first['case']];
    }
    $responses = array_merge([exportPage(count($cases), $cases)], array_fill(0, count($cases), exportPage(0, [])));
    exportMock($responses, $requests, $delays)->run("$dir/speed", $options, $progress);
    $speeds = [];
    foreach (file("$dir/speed/tickets.jsonl") as $line) {
        $speeds[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR)['first_response_speed'];
    }
    checkExport($speeds === [null, null, null, 0, 2, 1.25, 3.75], 'Inconsistent response speed type');

    mkdir("$dir/csv", 0700);
    $options['format'] = 'csv';
    $options['notes'] = true;
    $service = exportMock([exportPage(1, [$first]), exportPage(1, [$note])], $requests, $delays);
    $service->run("$dir/csv", $options, $progress);
    checkExport(strpos(file_get_contents("$dir/csv/tickets.csv"), "'=formula") !== false, 'CSV injection');
    checkExport(strpos(file_get_contents("$dir/csv/messages.csv"), 'private') !== false, 'Missing explicit notes');

    mkdir("$dir/meta", 0700);
    $options['metadataOnly'] = true;
    $service = exportMock([exportPage(1, [$closed]), exportPage(1, [$note])], $requests, $delays);
    $service->run("$dir/meta", $options, $progress);
    checkExport(strpos(file_get_contents("$dir/meta/tickets.csv"), 'formula') === false, 'Subject leak');
    checkExport(strpos(file_get_contents("$dir/meta/messages.csv"), 'private') === false, 'Content leak');

    checkExport(strpos(checkPackage("$dir/meta"), 'Режим метаданных') !== false, 'README metadata');
    $csv = fopen("$dir/meta/tickets.csv", 'rb');
    $header = fgetcsv($csv, 0, ',', '"', '');
    $values = fgetcsv($csv, 0, ',', '"', '');
    fclose($csv);
    $columns = ['case_id', 'created_at', 'channel', 'group_id', 'status', 'subject'];
    checkExport($header === array_merge($columns, array_keys($extra), ['user_id', 'rated_staff_id', 'rating_comment', 'updated_at', 'language_id', 'deleted', 'spam', 'first_staff_reply_seconds']), 'CSV column order');
    $ticket = array_combine($header, $values);
    checkExport($ticket['rating_comment'] === '' && $ticket['user_id'] === '101', 'Metadata rating leak');
    foreach ($extra as $field => $value) {
        $expected = $field === 'labels' ? '[4,17]' : (string)$value;
        checkExport($ticket[$field] === $expected, "Wrong CSV value for $field");
    }

    mkdir("$dir/split", 0700);
    $requests = [];
    $service = exportMock([
        exportPage(50001, []), exportPage(0, []), exportPage(0, []),
        exportPage(50001, []), exportPage(0, []), exportPage(0, []),
        exportPage(50001, []), exportPage(0, []), exportPage(0, []),
    ], $requests, $delays);
    try {
        $service->run("$dir/split", $options, $progress);
        throw new LogicException('Must reject a partial result');
    } catch (RuntimeException $error) {
        checkExport(strpos($error->getMessage(), 'across intervals') !== false, 'Unexpected split error');
    }
    checkExport(strpos($requests[1], 'to_time=10') !== false && strpos($requests[2], 'from_time=11') !== false, 'Split bounds');
    checkExport(count($requests) === 9, 'Interval retries must be bounded');

    mkdir("$dir/invalid", 0700);
    $options['format'] = 'jsonl';
    $options['notes'] = false;
    $options['metadataOnly'] = false;
    $bad = $note;
    $bad['message']['note'] = '';
    $service = exportMock([exportPage(1, [$first]), exportPage(1, [$bad])], $requests, $delays);
    try {
        $service->run("$dir/invalid", $options, $progress);
        throw new LogicException('Empty note flag accepted');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Invalid note flag case=1 page=1', 'Note diagnostics');
    }
    checkExport(file_get_contents("$dir/invalid/tickets.jsonl") === '', 'Invalid note leaked');

    mkdir("$dir/days", 0700);
    $options['query']['to_time'] = 86401;
    $second['case']['created_at'] = gmdate(DATE_RFC2822, 86401);
    $service = exportMock([
        exportPage(1, [$first]),
        exportPage(2, [$second]),
        new Response(403),
    ], $requests, $delays);
    try {
        $service->run("$dir/days", $options, $progress);
        throw new LogicException('Expected an interrupted index');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Omnidesk HTTP 403 cases.json page=2 attempts=1', 'Index diagnostics');
    }
    checkIndexTampering("$dir/days", $options);
    $statePath = "$dir/days/state.json";
    $savedState = file_get_contents($statePath);
    $broken = json_decode($savedState, true, 512, JSON_THROW_ON_ERROR);
    $broken['nextFrom'] = 86402;
    $journal = file_get_contents("$dir/days/export.log");
    foreach (['Invalid state checksum', 'Invalid saved index cursor'] as $reason) {
        file_put_contents($statePath, json_encode($broken, JSON_THROW_ON_ERROR));
        $requests = [];
        try {
            exportMock([], $requests, $delays)->run("$dir/days", $options, $progress);
            throw new LogicException('Skipped uncommitted interval');
        } catch (RuntimeException $error) {
            checkExport($error->getMessage() === $reason, 'Wrong state diagnostics');
        }
        checkExport(!$requests && $journal === file_get_contents("$dir/days/export.log"), 'Changed job on invalid state');
        unset($broken['stateSha256']);
        $broken['stateSha256'] = hash('sha256', json_encode($broken, JSON_THROW_ON_ERROR));
    }
    file_put_contents($statePath, $savedState);
    $requests = [];
    $reply['message']['content_html'] = '<p>One</p><p>Two<br>Three</p><ul><li>A</li><li>B</li></ul>';
    $service = exportMock([
        exportPage(2, [$second]),
        exportPage(1, []),
        exportPage(1, [$second]),
        exportPage(1, [$reply]),
        exportPage(0, []),
    ], $requests, $delays);
    $service->run("$dir/days", $options, $progress);
    foreach (array_slice($requests, 0, 3) as $url) {
        checkExport(strpos($url, 'from_time=86401') !== false, 'Repeated completed day');
    }
    $lines = file("$dir/days/tickets.jsonl");
    checkExport(count($lines) === 2, 'Retry duplicated rows');
    $ticket = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
    checkExport($ticket['messages'][0]['content'] === "One\nTwo\nThree\n- A\n- B", 'HTML layout');

    mkdir("$dir/html", 0700);
    $options['query']['to_time'] = 20;
    $html = '<p>Начало</p><style>' . str_repeat('a', 1100000) . '</style>'
        . "<table><tr>\n<th>А</th>\n<th>Б</th></tr><tr><td>1</td><td>2</td></tr></table>"
        . '<script>ignored</script><p>Конец &amp; итог</p>';
    $reply['message']['content_html'] = $html;
    $service = exportMock([
        exportPage(1, [['case' => ['case_id' => '42'] + $first['case']]]),
        exportPage(1, [$reply]),
    ], $requests, $delays);
    $service->run("$dir/html", $options, $progress);
    $ticket = json_decode(file_get_contents("$dir/html/tickets.jsonl"), true, 512, JSON_THROW_ON_ERROR);
    checkExport($ticket['case_id'] === 42, 'Decimal string ID');
    checkExport($ticket['messages'][0]['content'] === "Начало\nА\tБ\n1\t2\nКонец & итог", 'Large HTML or table layout');

    mkdir("$dir/mail", 0700);
    $mail = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=windows-1251">'
        . '</head><body>Привет 👋</body></html>';
    $messages = [
        ['message' => ['message_id' => 1, 'note' => false, 'content_html' => $mail]],
        ['message' => ['message_id' => 2, 'note' => false, 'content' => " \t\r\n", 'content_html' => '<b>Текст</b>']],
        ['message' => ['message_id' => 3, 'note' => false, 'content_html' => "<p>До</p>\0<p>После</p>"]],
        ['message' => ['message_id' => 4, 'note' => false, 'content' => '  Original  ', 'content_html' => $mail]],
    ];
    $service = exportMock([exportPage(1, [$first]), exportPage(count($messages), $messages)], $requests, $delays);
    $service->run("$dir/mail", $options, $progress);
    $ticket = json_decode(file_get_contents("$dir/mail/tickets.jsonl"), true, 512, JSON_THROW_ON_ERROR);
    checkExport(
        array_column($ticket['messages'], 'content') === ['Привет 👋', 'Текст', "До\nПосле", '  Original  '],
        'HTML charset, whitespace fallback, NUL or plain text preservation'
    );

    mkdir("$dir/deep", 0700);
    $reply['message']['content_html'] = '<p>before</p>' . str_repeat('<div>', 300) . 'after' . str_repeat('</div>', 300);
    $service = exportMock([exportPage(1, [$first]), exportPage(1, [$reply])], $requests, $delays);
    try {
        $service->run("$dir/deep", $options, $progress);
        $ticket = json_decode(file_get_contents("$dir/deep/tickets.jsonl"), true, 512, JSON_THROW_ON_ERROR);
        checkExport(strpos($ticket['messages'][0]['content'], 'after') !== false, 'Truncated HTML');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Cannot parse HTML for message 11', 'HTML parse diagnostics');
        checkExport(file_get_contents("$dir/deep/tickets.jsonl") === '', 'Partial HTML persisted');
    }

    foreach (['case_id', 'message_id', 'total_count'] as $field) {
        foreach ([true, false, 1.0, null, [], '1e0', '9999999999999999999999999'] as $index => $invalid) {
            $job = "$dir/$field-$index";
            mkdir($job, 0700);
            $requests = [];
            $key = $field === 'message_id' ? 'message' : 'case';
            $body = ['total_count' => 1, 0 => [$key => [$key . '_id' => 1, 'note' => false]]];
            if ($field === 'total_count') {
                $body[$field] = $invalid;
            } else {
                $body[0][$key][$field] = $invalid;
            }
            $responses = $key === 'message' ? [exportPage(1, [$first])] : [];
            $responses[] = new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $service = exportMock($responses, $requests, $delays);
            try {
                $service->run($job, $options, $progress);
                throw new LogicException("Accepted invalid $field");
            } catch (RuntimeException $error) {
                checkExport(strpos($error->getMessage(), "Invalid $field ") === 0, "Wrong error for $field");
                checkExport(count($requests) === count($responses), "Unexpected request after invalid $field");
            }
        }
    }

    $filtered = $options;
    $filtered['query'] += ['group_id' => '42', 'channel' => 'email', 'status' => 'open'];
    foreach ([
        'group_id' => 99,
        'channel' => 'chat',
        'status' => 'closed',
        'labels' => [5, 6],
        'created_at' => gmdate(DATE_RFC2822, 21),
    ] as $field => $wrong) {
        foreach (['wrong', 'missing'] as $mode) {
            $job = "$dir/$field-$mode";
            mkdir($job, 0700);
            $requests = [];
            $badCase = $first;
            if ($mode === 'missing') {
                unset($badCase['case'][$field]);
            } else {
                $badCase['case'][$field] = $wrong;
            }
            $service = exportMock([exportPage(1, [$badCase])], $requests, $delays);
            try {
                $service->run($job, $filtered, $progress);
                throw new LogicException("Accepted $mode $field");
            } catch (RuntimeException $error) {
                checkExport($error->getMessage() === "Filter mismatch: $field case=1", 'Filter diagnostics');
                checkExport(count($requests) === 1, 'Fetched messages outside filters');
                checkExport(file_get_contents("$job/index.jsonl") === '', 'Indexed an unrelated case');
            }
        }
    }

    mkdir("$dir/unicode", 0700);
    $unicode = ['message' => [
        'message_id' => 8,
        'note' => false,
        'content' => "\u{00a0}\u{202f}\u{2003}",
        'content_html' => '<b>Текст</b>',
    ]];
    $service = exportMock([exportPage(1, [$first]), exportPage(1, [$unicode])], $requests, $delays);
    $service->run("$dir/unicode", $filtered, $progress);
    $ticket = json_decode(file_get_contents("$dir/unicode/tickets.jsonl"), true, 512, JSON_THROW_ON_ERROR);
    checkExport($ticket['messages'][0]['content'] === 'Текст', 'Unicode whitespace fallback');

    mkdir("$dir/aggregate", 0700);
    $filtered['query']['channel'] = 'async';
    $service = exportMock([exportPage(1, [$first]), exportPage(0, [])], $requests, $delays);
    $service->run("$dir/aggregate", $filtered, $progress);

    mkdir("$dir/legacy", 0700);
    file_put_contents("$dir/legacy/state.json", json_encode(['indexVersion' => 2, 'options' => $options], JSON_THROW_ON_ERROR));
    $requests = [];
    try {
        exportMock([], $requests, $delays)->run("$dir/legacy", $options, $progress);
        throw new LogicException('Unverified index accepted');
    } catch (RuntimeException $error) {
        checkExport(strpos($error->getMessage(), 'Incompatible index') === 0, 'Legacy resume diagnostics');
        checkExport(!$requests, 'Unexpected request with unverified index');
    }

    foreach ([
        'retry-standard' => new Response(503, ['Retry-After' => '90', 'rate_limit_per_minute' => '260']),
        'retry-underscore' => new Response(503, ['retry_after' => '90', 'rate_limit_per_minute' => '260']),
        'retry' => new Response(429, ['Retry-After' => '45']),
        'reserve' => exportPage(1, [$first])->withHeader('rate_limit_per_minute', '260')
            ->withHeader('api_calls_left', '5')->withHeader('retry_after', '45'),
    ] as $scenario => $response) {
        $job = "$dir/$scenario";
        mkdir($job, 0700);
        $limitedOptions = ['host' => "$scenario.invalid"] + $options;
        $http = new Client(['handler' => new MockHandler([$response])]);
        $client = new ExportClient($http, '30%', static function (float $seconds): void {
            checkExport($seconds > 45, 'Missing initial account pause');
            throw new RuntimeException('Simulated interruption');
        });
        try {
            (new ExportService($client))->run($job, $limitedOptions, $progress);
            throw new LogicException('Expected an interruption during rate wait');
        } catch (RuntimeException $error) {
            checkExport($error->getMessage() === 'Simulated interruption', 'Unexpected rate failure');
        }

        $waits = [];
        $requests = [];
        $resumed = exportMock([$emptyPage->withHeader('rate_limit_per_minute', '260')
            ->withHeader('api_calls_left', '5')->withHeader('retry_after', '45')], $requests, $waits);
        $resumed->run($job, $limitedOptions, $progress);
        checkExport(count($waits) === 1 && $waits[0] > 44, 'Resume ignored account pause');

        mkdir("$job-new", 0700);
        $waits = [];
        exportMock([$emptyPage], $requests, $waits)->run("$job-new", $limitedOptions, $progress);
        checkExport(count($waits) === 1 && $waits[0] > 44, 'New export ignored account pause');

        mkdir("$job-other", 0700);
        $waits = [];
        $other = ['host' => "other-$scenario.invalid"] + $options;
        exportMock([$emptyPage], $requests, $waits)->run("$job-other", $other, $progress);
        checkExport(!$waits, 'Unrelated account inherited a pause');
    }

    mkdir("$dir/lock1", 0700);
    mkdir("$dir/lock2", 0700);
    $held = new ExportFiles("$dir/lock1", $options);
    try {
        new ExportFiles("$dir/lock2", $options);
        throw new LogicException('Concurrent exports accepted');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Export already running', 'Account lock');
    }
    unset($held);
    new ExportFiles("$dir/lock2", $options);

    mkdir("$dir/short", 0700);
    $options['format'] = 'csv';
    $output = new ExportFiles("$dir/short", $options);
    stream_wrapper_register('shortcsv', ShortCsvStream::class);
    try {
        $streams = new ReflectionProperty(ExportFiles::class, 'outputs');
        $streams->setValue($output, ['tickets.csv' => fopen('shortcsv://tickets', 'wb')]);
        $output->append(['case_id' => 1, 'subject' => 'example'], []);
        throw new LogicException('Accepted a short CSV write');
    } catch (RuntimeException $error) {
        checkExport($error->getMessage() === 'Cannot write CSV', 'Short write diagnostics');
        $state = json_decode(file_get_contents("$dir/short/state.json"), true, 512, JSON_THROW_ON_ERROR);
        checkExport($state['done'] === 0, 'Short CSV write advanced checkpoint');
    } finally {
        $output->close();
        stream_wrapper_unregister('shortcsv');
    }

    echo "Omnidesk export OK\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($root);
}
