<?php
/**
 * Plugin Name:       HDGM Importer
 * Plugin URI:        https://hdgmvietnam.com
 * Description:       Tự động lấy bài viết từ hdgmvietnam.com theo danh mục đã chọn và map vào category WordPress, chống lấy trùng, tải ảnh về thư viện media, cấu hình hashtag, số bài mỗi lượt và cron.
 * Version:           0.6.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Nguyễn Tài
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hdgm-importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HDGM_IMPORTER_VERSION', '0.6.2' );
define( 'HDGM_IMPORTER_FILE', __FILE__ );
define( 'HDGM_IMPORTER_DIR', plugin_dir_path( __FILE__ ) );
define( 'HDGM_IMPORTER_OPTION', 'hdgm_importer_settings' );
define( 'HDGM_IMPORTER_LOG_OPTION', 'hdgm_importer_last_run' );
define( 'HDGM_IMPORTER_CRON_HOOK', 'hdgm_importer_cron_run' );

require_once HDGM_IMPORTER_DIR . 'includes/class-hdgm-api.php';
require_once HDGM_IMPORTER_DIR . 'includes/class-hdgm-ai.php';
require_once HDGM_IMPORTER_DIR . 'includes/class-hdgm-importer.php';
require_once HDGM_IMPORTER_DIR . 'includes/class-hdgm-admin.php';
require_once HDGM_IMPORTER_DIR . 'includes/class-hdgm-updater.php';
HDGM_Updater::init();

/**
 * Default settings.
 */
function hdgm_importer_defaults() {
	return array(
		'post_status'     => 'draft',
		'per_run'         => 5,
		'cron_interval'   => 'off',
		'author_id'       => 0,
		'keep_date'       => 0,
		'intro_line'      => 1,
		'purge_cache'     => 1,
		'source_credit'   => 1,
		'justify_content' => 1,
		'featured_top'    => 1,
		'author_line'     => 1,
		'tag_from_source' => 1,
		'fixed_tags'      => '',
		'excluded_tags'   => '',
		'max_tags'        => 0,
		'category_map'    => array(),
		'ai_enabled'      => 0,
		'ai_api_key'      => '',
		'ai_model'        => 'gemini-2.5-flash',
		'ai_summary'      => 1,
		'ai_tags'         => 1,
		'ai_seo'          => 1,
		'ai_alt'          => 1,
		'ai_category'     => 1,
		'ai_format'       => 1,
		'update_manifest_url' => '',
	);
}

function hdgm_importer_migrate() {
	if ( get_option( 'hdgm_importer_date_migrated' ) ) {
		return;
	}
	$saved = get_option( HDGM_IMPORTER_OPTION, array() );
	if ( is_array( $saved ) && ! empty( $saved ) ) {
		$saved['keep_date'] = 0; // Publish date = moment of importing/publishing.
		update_option( HDGM_IMPORTER_OPTION, $saved );
	}
	update_option( 'hdgm_importer_date_migrated', 1 );
}
add_action( 'admin_init', 'hdgm_importer_migrate' );

function hdgm_importer_settings() {
	$saved = get_option( HDGM_IMPORTER_OPTION, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return array_merge( hdgm_importer_defaults(), $saved );
}

function hdgm_importer_table() {
	global $wpdb;
	return $wpdb->prefix . 'hdgm_imported';
}

function hdgm_importer_activate() {
	global $wpdb;
	$table   = hdgm_importer_table();
	$charset = $wpdb->get_charset_collate();
	$sql     = "CREATE TABLE {$table} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		source_id VARCHAR(64) NOT NULL,
		post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		source_url VARCHAR(500) NOT NULL DEFAULT '',
		category_code VARCHAR(191) NOT NULL DEFAULT '',
		status VARCHAR(20) NOT NULL DEFAULT 'imported',
		imported_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY source_id (source_id),
		KEY post_id (post_id)
	) {$charset};";
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );

	if ( false === get_option( HDGM_IMPORTER_OPTION, false ) ) {
		add_option( HDGM_IMPORTER_OPTION, hdgm_importer_defaults() );
	}
	hdgm_importer_reschedule_cron();
}

function hdgm_importer_deactivate() {
	wp_clear_scheduled_hook( HDGM_IMPORTER_CRON_HOOK );
}

register_activation_hook( __FILE__, 'hdgm_importer_activate' );
register_deactivation_hook( __FILE__, 'hdgm_importer_deactivate' );

/**
 * Custom cron schedules.
 */
function hdgm_importer_cron_schedules( $schedules ) {
	$schedules['hdgm_15min'] = array( 'interval' => 15 * MINUTE_IN_SECONDS, 'display' => __( 'Mỗi 15 phút (HDGM Importer)', 'hdgm-importer' ) );
	$schedules['hdgm_30min'] = array( 'interval' => 30 * MINUTE_IN_SECONDS, 'display' => __( 'Mỗi 30 phút (HDGM Importer)', 'hdgm-importer' ) );
	$schedules['hdgm_3hours'] = array( 'interval' => 3 * HOUR_IN_SECONDS, 'display' => __( 'Mỗi 3 giờ (HDGM Importer)', 'hdgm-importer' ) );
	$schedules['hdgm_6hours'] = array( 'interval' => 6 * HOUR_IN_SECONDS, 'display' => __( 'Mỗi 6 giờ (HDGM Importer)', 'hdgm-importer' ) );
	$schedules['hdgm_12hours'] = array( 'interval' => 12 * HOUR_IN_SECONDS, 'display' => __( 'Mỗi 12 giờ (HDGM Importer)', 'hdgm-importer' ) );
	return $schedules;
}
add_filter( 'cron_schedules', 'hdgm_importer_cron_schedules' );

function hdgm_importer_cron_intervals() {
	return array(
		'off'         => __( 'Tắt (chỉ chạy tay)', 'hdgm-importer' ),
		'hdgm_15min'  => __( 'Mỗi 15 phút', 'hdgm-importer' ),
		'hdgm_30min'  => __( 'Mỗi 30 phút', 'hdgm-importer' ),
		'hourly'      => __( 'Mỗi 1 giờ', 'hdgm-importer' ),
		'hdgm_3hours' => __( 'Mỗi 3 giờ', 'hdgm-importer' ),
		'hdgm_6hours' => __( 'Mỗi 6 giờ', 'hdgm-importer' ),
		'hdgm_12hours' => __( 'Mỗi 12 giờ', 'hdgm-importer' ),
		'daily'       => __( 'Hằng ngày', 'hdgm-importer' ),
	);
}

/**
 * (Re)schedule the cron event to match current settings.
 */
function hdgm_importer_reschedule_cron() {
	$settings = hdgm_importer_settings();
	$interval = $settings['cron_interval'];
	$current  = wp_get_schedule( HDGM_IMPORTER_CRON_HOOK );

	if ( 'off' === $interval || ! array_key_exists( $interval, hdgm_importer_cron_intervals() ) ) {
		if ( $current ) {
			wp_clear_scheduled_hook( HDGM_IMPORTER_CRON_HOOK );
		}
		return;
	}
	if ( $current !== $interval ) {
		wp_clear_scheduled_hook( HDGM_IMPORTER_CRON_HOOK );
		wp_schedule_event( time() + MINUTE_IN_SECONDS, $interval, HDGM_IMPORTER_CRON_HOOK );
	}
}
add_action( 'update_option_' . HDGM_IMPORTER_OPTION, 'hdgm_importer_reschedule_cron' );

add_action(
	HDGM_IMPORTER_CRON_HOOK,
	static function () {
		HDGM_Importer::instance()->run( 'cron' );
	}
);

add_action(
	'plugins_loaded',
	static function () {
		load_plugin_textdomain( 'hdgm-importer', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
		if ( is_admin() ) {
			HDGM_Importer_Admin::instance()->init();
		}
	}
);
