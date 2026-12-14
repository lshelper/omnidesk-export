<?php

namespace Omnidesk\Export;

use RuntimeException;

final class ExportDictionaries
{
    private const CHANNELS = [
        'email' => 'Email',
        'web' => 'Веб-форма',
        'call' => 'Звонок',
        'chat' => 'Чат',
        'facebook' => 'Facebook',
        'fb_chat' => 'Facebook Messenger',
        'vkontakte' => 'ВКонтакте',
        'vk_chat' => 'ВКонтакте (чат)',
        'max' => 'MAX',
        'instagram_posts' => 'Instagram (публикации)',
        'instagram_chat' => 'Instagram (чат)',
        'ok_chat' => 'Одноклассники (чат)',
        'telegram' => 'Telegram',
        'slack' => 'Slack',
        'mattermost' => 'Mattermost',
        'viber' => 'Viber',
        'line' => 'LINE',
        'wa_chat' => 'WhatsApp',
        'youscan' => 'YouScan',
        'avito' => 'Авито',
        'idea' => 'Идеи',
    ];

    private const SOURCES = [
        'groups' => ['groups.json', 'group', 'group_title'],
        'labels' => ['labels.json', 'label', 'label_title'],
        'staff' => ['staff.json', 'staff', 'staff_full_name'],
        'languages' => ['languages.json', 'language', 'title'],
        'channels' => ['custom_channels.json', 'custom_channel', 'title'],
    ];

    private const VALUES = [
        'statuses' => ['open' => 'Открыт', 'waiting' => 'В ожидании', 'closed' => 'Закрыт'],
        'priorities' => ['low' => 'Низкий', 'normal' => 'Обычный', 'high' => 'Высокий', 'critical' => 'Критический'],
        'ratings' => ['low' => 'Плохо', 'middle' => 'Нормально', 'high' => 'Хорошо'],
    ];

    public const COLUMNS = [
        'language_name', 'rated_staff_name', 'group_name', 'channel_name', 'label_names',
        'staff_name', 'status_name', 'priority_name', 'rating_name',
    ];

    private $data = [
        'groups' => [],
        'labels' => [],
        'staff' => [],
        'languages' => [],
        'channels' => [],
        'statuses' => [],
        'priorities' => [],
        'ratings' => [],
    ];

    public function collect(array $case): void
    {
        $this->collectStaff($case['rated_staff_id']);
        foreach (['groups' => 'group_id', 'staff' => 'staff_id', 'languages' => 'language_id'] as $section => $field) {
            $id = $case[$field];
            if ($id !== null && $id !== 0 && $id !== '0') {
                $this->data[$section][$id] = ['name' => null];
            }
        }
        foreach ($case['labels'] as $id) {
            $this->data['labels'][$id] = ['name' => null];
        }
        $channel = $case['channel'];
        if ($channel !== '') {
            $this->data['channels'][$channel] = ['name' => self::CHANNELS[$channel] ?? null];
        }
        foreach (['statuses' => 'status', 'priorities' => 'priority', 'ratings' => 'rating'] as $section => $field) {
            $code = $case[$field];
            if ($code !== null && $code !== '') {
                $this->data[$section][$code] = self::VALUES[$section][$code] ?? null;
            }
        }
    }

    public function collectRating(string $code): void
    {
        $this->data['ratings'][$code] = self::VALUES['ratings'][$code] ?? null;
    }

    public function collectStaff(?int $id): void
    {
        if ($id) {
            $this->data['staff'][$id] = ['name' => null];
        }
    }

    public function load(ExportClient $client, callable $progress, ExportLog $log): array
    {
        foreach (self::SOURCES as $section => [$path, $key, $field]) {
            $pending = [];
            foreach ($this->data[$section] as $id => $entry) {
                if ($entry['name'] === null && ($section !== 'channels' || preg_match('/^cch[0-9]+$/D', $id))) {
                    $pending[$id] = true;
                }
            }
            if (!$pending) {
                continue;
            }

            $seen = [];
            $page = 1;
            do {
                $log->stage('dictionaries', ['section' => $section, 'page' => $page]);
                $progress("Dictionary $section, page $page");
                try {
                    [$total, $items] = $key === 'staff'
                        ? $client->staffPage($page)
                        : $client->page($path, ['page' => $page], $key);
                } catch (RuntimeException $error) {
                    if (!in_array($error->getCode(), [403, 404], true)) {
                        throw $error;
                    }
                    $log->event('DICTIONARY_UNAVAILABLE', ['section' => $section, 'status' => $error->getCode()], 'WARN');
                    $progress("Dictionary $section unavailable (HTTP " . $error->getCode() . ')');
                    break;
                }
                $items = array_diff_key($items, $seen);
                if (!$items) {
                    break;
                }
                foreach ($items as $id => $item) {
                    $seen[$id] = true;
                    $code = $section === 'channels' ? ($item['channel_api_key'] ?? null) : $id;
                    if (!isset($pending[$code])) {
                        continue;
                    }
                    $name = $item[$field] ?? null;
                    if (is_string($name) && trim($name) !== '') {
                        if ($section !== 'staff' || !self::containsContact($name)) {
                            $this->data[$section][$code]['name'] = trim($name);
                        }
                    }
                    unset($pending[$code]);
                }
                $page++;
            } while ($pending && count($seen) < $total && !in_array($section, ['channels', 'languages'], true));
        }

        return $this->data;
    }

    private static function containsContact(string $name): bool
    {
        return strpos($name, '@') !== false
            || preg_match('/(?:\p{Nd}[\s\p{Z}\p{Pd}\p{Cf}.()+]*){7,}/u', $name) !== 0;
    }

    public static function names(array $case, array $data): array
    {
        $labels = [];
        foreach ($case['labels'] as $id) {
            $labels[] = $data['labels'][$id]['name'] ?? null;
        }

        return [
            'language_name' => $data['languages'][$case['language_id'] ?? '']['name'] ?? null,
            'rated_staff_name' => $data['staff'][$case['rated_staff_id'] ?? '']['name'] ?? null,
            'group_name' => $data['groups'][$case['group_id'] ?? '']['name'] ?? null,
            'channel_name' => $data['channels'][$case['channel'] ?? '']['name'] ?? null,
            'label_names' => $labels,
            'staff_name' => $data['staff'][$case['staff_id'] ?? '']['name'] ?? null,
            'status_name' => $data['statuses'][$case['status'] ?? ''] ?? null,
            'priority_name' => $data['priorities'][$case['priority'] ?? ''] ?? null,
            'rating_name' => $data['ratings'][$case['rating'] ?? ''] ?? null,
        ];
    }

    public static function unresolved(array $data): array
    {
        $missing = [];
        foreach ($data as $section => $entries) {
            foreach ($entries as $id => $entry) {
                if ($entry === null || (is_array($entry) && $entry['name'] === null)) {
                    $missing[$section][] = $id;
                }
            }
        }

        return $missing;
    }
}
