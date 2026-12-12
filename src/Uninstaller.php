<?php

declare(strict_types=1);

namespace IndianOpinion\FinetuneExport;

/**
 * Removes what the plugin created in the database (case 102). Export files
 * are never touched here, because the job history that records removals
 * goes with the table.
 */
final class Uninstaller
{
    /** Prefixes of the transients the admin screen sets, one per user. */
    public const TRANSIENT_PREFIXES = ['finetune_export_link_', 'finetune_export_flash_'];

    public static function run(): void
    {
        if (is_multisite()) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
                switch_to_blog((int) $siteId);
                self::site();
                restore_current_blog();
            }
            return;
        }
        self::site();
    }

    public static function site(): void
    {
        global $wpdb;
        foreach (Settings::ALL_OPTIONS as $option) {
            delete_option($option);
        }
        foreach (['finetune_export_jobs', 'finetune_export_hashes'] as $table) {
            $wpdb->query((string) $wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $table));
        }
        delete_post_meta_by_key(Plugin::POST_OPTOUT_META);
        delete_metadata('term', 0, Plugin::TERM_OPTOUT_META, '', true);
        foreach (wp_roles()->role_objects as $role) {
            $role->remove_cap(Plugin::CAP_RUN);
            $role->remove_cap(Plugin::CAP_SENSITIVE);
        }
        wp_unschedule_hook(Plugin::CRON_STEP);
        wp_unschedule_hook(Plugin::CRON_DAILY);
        self::transients();
    }

    /**
     * Removes the per-user transients of the admin screen: the download link
     * shown once (`finetune_export_link_<user>`, five minutes) and the notice
     * (`finetune_export_flash_<user>`, one minute). They are found by prefix
     * in the options table; with a persistent object cache they are not
     * stored there and expire on their own within five minutes.
     */
    private static function transients(): void
    {
        global $wpdb;
        foreach (self::TRANSIENT_PREFIXES as $prefix) {
            $like = $wpdb->esc_like('_transient_' . $prefix) . '%';
            $names = $wpdb->get_col((string) $wpdb->prepare(
                'SELECT option_name FROM %i WHERE option_name LIKE %s',
                $wpdb->options,
                $like
            ));
            foreach ($names as $name) {
                delete_transient(substr((string) $name, strlen('_transient_')));
            }
            // A timeout row whose value row is already gone.
            $wpdb->query((string) $wpdb->prepare(
                'DELETE FROM %i WHERE option_name LIKE %s',
                $wpdb->options,
                $wpdb->esc_like('_transient_timeout_' . $prefix) . '%'
            ));
        }
    }
}
