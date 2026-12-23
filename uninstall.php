<?php
// Runs when the plugin is deleted from the Plugins screen. Generated posts and images are kept.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-gap-db.php';
require_once __DIR__ . '/includes/class-gap-jobs.php';

wp_unschedule_hook( 'gap_run_task' );
wp_unschedule_hook( 'gap_run_task_now' );
wp_unschedule_hook( 'gap_translate_post' );
wp_unschedule_hook( 'gap_image_post' );
GAP_DB::uninstall();
GAP_Jobs::uninstall();
delete_option( 'gap_settings' );
delete_site_transient( 'gap_update_release' );
