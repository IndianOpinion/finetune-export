<?php

declare(strict_types=1);

namespace IndianOpinion\FinetuneExport\Admin;

use IndianOpinion\FinetuneExport\Jobs\Job;
use IndianOpinion\FinetuneExport\Plugin;

/**
 * Personal data exporter and eraser for the job records (Tools > Export
 * Personal Data and Erase Personal Data).
 *
 * A job record holds user ids in four places: `created_by`, the `user` of
 * history entries (created, link issued, cancel, resume, file removal), the
 * `user` of download entries (with the IP address when the
 * `finetune_export_log_download_ip` filter turned it on) and the `user` of
 * issued links. Export files and post content are not personal data of the
 * requester and are not touched.
 *
 * The eraser anonymises: every reference to the user becomes user 0, the IP
 * addresses of their downloads are dropped and their links are revoked. The
 * job record itself, with its counts and history, stays. A site that must
 * keep the user ids as an audit trail can return false from the filter
 * `finetune_export_privacy_erase`; the eraser then retains them and says so.
 */
final class Privacy
{
    public const EXPORTER = 'finetune-export';
    public const PER_PAGE = 20;

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'exporters']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'erasers']);
    }

    /**
     * @param array<string, mixed> $exporters
     * @return array<string, mixed>
     */
    public function exporters(array $exporters): array
    {
        $exporters[self::EXPORTER] = [
            'exporter_friendly_name' => __('Fine-tune export jobs', 'finetune-export'),
            'callback' => [$this, 'export'],
        ];
        return $exporters;
    }

    /**
     * @param array<string, mixed> $erasers
     * @return array<string, mixed>
     */
    public function erasers(array $erasers): array
    {
        $erasers[self::EXPORTER] = [
            'eraser_friendly_name' => __('Fine-tune export jobs', 'finetune-export'),
            'callback' => [$this, 'erase'],
        ];
        return $erasers;
    }

    /**
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function export(string $email, int $page = 1): array
    {
        $userId = self::userId($email);
        if ($userId === 0) {
            return ['data' => [], 'done' => true];
        }
        [$jobs, $done] = $this->page($page);
        $data = [];
        foreach ($jobs as $job) {
            $item = $this->item($job, $userId);
            if ($item !== null) {
                $data[] = $item;
            }
        }
        return ['data' => $data, 'done' => $done];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function erase(string $email, int $page = 1): array
    {
        $out = ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        $userId = self::userId($email);
        if ($userId === 0) {
            return $out;
        }
        [$jobs, $done] = $this->page($page);
        $out['done'] = $done;
        $erase = (bool) apply_filters('finetune_export_privacy_erase', true, $userId);
        foreach ($jobs as $job) {
            if (!self::mentions($job, $userId)) {
                continue;
            }
            if (!$erase) {
                $out['items_retained'] = true;
                continue;
            }
            self::anonymise($job, $userId);
            $this->plugin->jobs()->save($job);
            $out['items_removed'] = true;
        }
        if ($out['items_retained']) {
            $out['messages'][] = __('Fine-tune export job records that name this user were kept as an audit trail.', 'finetune-export');
        }
        return $out;
    }

    /**
     * True when the job names the user anywhere.
     */
    public static function mentions(Job $job, int $userId): bool
    {
        if ($job->createdBy === $userId) {
            return true;
        }
        foreach ([$job->history, $job->downloads, array_values($job->links)] as $entries) {
            foreach ($entries as $entry) {
                if ((int) ($entry['user'] ?? 0) === $userId) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Replaces every reference to the user with user 0, drops the IP of their
     * downloads and revokes their links.
     */
    public static function anonymise(Job $job, int $userId): void
    {
        if ($job->createdBy === $userId) {
            $job->createdBy = 0;
        }
        foreach ($job->history as $i => $entry) {
            if ((int) ($entry['user'] ?? 0) === $userId) {
                $job->history[$i]['user'] = 0;
            }
        }
        foreach ($job->downloads as $i => $entry) {
            if ((int) ($entry['user'] ?? 0) === $userId) {
                $job->downloads[$i]['user'] = 0;
                unset($job->downloads[$i]['ip']);
            }
        }
        foreach ($job->links as $nonce => $link) {
            if ((int) $link['user'] === $userId) {
                unset($job->links[$nonce]);
            }
        }
    }

    /**
     * @return array{0: list<Job>, 1: bool} The jobs of this page and whether it is the last.
     */
    private function page(int $page): array
    {
        $offset = (max(1, $page) - 1) * self::PER_PAGE;
        $jobs = $this->plugin->jobs()->all(self::PER_PAGE + 1, $offset);
        $done = count($jobs) <= self::PER_PAGE;
        return [array_slice($jobs, 0, self::PER_PAGE), $done];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function item(Job $job, int $userId): ?array
    {
        if (!self::mentions($job, $userId)) {
            return null;
        }
        $date = static fn (mixed $at): string => gmdate('Y-m-d H:i:s', (int) $at) . ' UTC';
        $data = [
            ['name' => __('Job', 'finetune-export'), 'value' => (string) $job->id],
            ['name' => __('Kind', 'finetune-export'), 'value' => $job->kind],
            ['name' => __('State', 'finetune-export'), 'value' => $job->state],
            ['name' => __('Created', 'finetune-export'), 'value' => $date($job->createdAt)],
            [
                'name' => __('Created by you', 'finetune-export'),
                'value' => $job->createdBy === $userId ? __('Yes', 'finetune-export') : __('No', 'finetune-export'),
            ],
        ];
        $actions = [];
        foreach ($job->history as $entry) {
            if ((int) ($entry['user'] ?? 0) === $userId) {
                $actions[] = (string) ($entry['event'] ?? '') . ' ' . $date($entry['at'] ?? 0);
            }
        }
        if ($actions !== []) {
            $data[] = ['name' => __('Your actions', 'finetune-export'), 'value' => implode('; ', $actions)];
        }
        $downloads = [];
        foreach ($job->downloads as $entry) {
            if ((int) ($entry['user'] ?? 0) === $userId) {
                $line = (string) ($entry['outcome'] ?? '') . ' ' . $date($entry['at'] ?? 0);
                if (isset($entry['ip']) && is_string($entry['ip'])) {
                    $line .= ' ' . sprintf(__('from IP %s', 'finetune-export'), $entry['ip']);
                }
                $downloads[] = $line;
            }
        }
        if ($downloads !== []) {
            $data[] = ['name' => __('Your downloads', 'finetune-export'), 'value' => implode('; ', $downloads)];
        }
        $links = [];
        foreach ($job->links as $link) {
            if ((int) $link['user'] === $userId) {
                $links[] = $link['kind'] . ' ' . sprintf(__('expires %s', 'finetune-export'), $date($link['expires']));
            }
        }
        if ($links !== []) {
            $data[] = ['name' => __('Your download links', 'finetune-export'), 'value' => implode('; ', $links)];
        }
        return [
            'group_id' => 'finetune-export-jobs',
            'group_label' => __('Fine-tune export jobs', 'finetune-export'),
            'item_id' => 'finetune-export-job-' . $job->id,
            'data' => $data,
        ];
    }

    private static function userId(string $email): int
    {
        $user = get_user_by('email', $email);
        return $user instanceof \WP_User ? (int) $user->ID : 0;
    }
}
