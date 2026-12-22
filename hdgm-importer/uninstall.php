<?php
/**
 * Uninstall: remove plugin options, cron, transients and the dedupe table.
 * Imported posts and downloaded media belong to the site and are kept.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

delete_option( 'hdgm_importer_settings' );
delete_option( 'hdgm_importer_last_run' );
delete_transient( 'hdgm_importer_categories' );
delete_transient( 'hdgm_importer_lock' );
wp_clear_scheduled_hook( 'hdgm_importer_cron_run' );

$table = $wpdb->prefix . 'hdgm_imported';
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
