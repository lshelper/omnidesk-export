#!/usr/bin/env php
<?php

if ($argc === 1 || in_array('--help', $argv, true)) {
    echo <<<'HELP'
Usage: php export.php --from=YYYY-MM-DD --to=YYYY-MM-DD [--name=value ...]
Required environment: OMNIDESK_HOST OMNIDESK_EMAIL OMNIDESK_API_KEY
Optional: OMNIDESK_OUTPUT OMNIDESK_ATTACHMENT_HOSTS OMNIDESK_ATTACHMENT_HOST_MAP
Filters: channel group status labels customFields
Options: format=jsonl|csv rpm=10|30% resume=ID minFreeGb=5 logInterval=60
Flags (0 or 1): notes metadataOnly estimate dictionaries (default 1) resolveNames
                attachments history includeHtml includeClients includeSource
                includeActiveChats includeMergedCases

HELP;
    exit($argc === 1 ? 1 : 0);
}
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/ExportCommand.php';

try {
    $command = new ExportCommand();
    exit($command->run(...$command->parse(array_slice($argv, 1))));
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
