<?php
/**
 * OTA self-update: checks a small JSON manifest and plugs into the normal
 * WordPress update flow (Dashboard > Updates, one-click "Update now"),
 * so new versions never need delete + reinstall.
 *
 * Manifest format:
 * {
 *   "version": "0.6.0",
 *   "download_url": "https://.../hdgm-importer-0.6.0.zip",
 *   "changelog": "What changed",
 *   "requires": "6.0",
 *   "tested": "7.2",
 *   "requires_php": "7.4"
 * }
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HDGM_Updater {

	const DEFAULT_MANIFEST = 'https://raw.githubusercontent.com/tientaisv/hdgm-importer/main/update.json';
	const CACHE_KEY        = 'hdgm_importer_update_manifest';

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 10, 3 );
	}

	private static function manifest_url() {
		$settings = hdgm_importer_settings();
		$url      = trim( (string) ( $settings['update_manifest_url'] ?? '' ) );
		return '' !== $url ? $url : self::DEFAULT_MANIFEST;
	}

	public static function manifest( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		/**
		 * Filter: supply the update manifest array without an HTTP fetch
		 * (tests / alternative hosting).
		 */
		$filtered = apply_filters( 'hdgm_update_manifest', null );
		if ( is_array( $filtered ) ) {
			return $filtered;
		}
		$response = wp_remote_get( self::manifest_url(), array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['version'] ) || empty( $data['download_url'] ) ) {
			return null;
		}
		set_transient( self::CACHE_KEY, $data, 30 * MINUTE_IN_SECONDS );
		return $data;
	}

	public static function check_update( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}
		$manifest = self::manifest();
		if ( ! $manifest ) {
			return $transient;
		}
		$basename = plugin_basename( HDGM_IMPORTER_FILE );
		if ( version_compare( $manifest['version'], HDGM_IMPORTER_VERSION, '>' ) ) {
			$transient->response[ $basename ] = (object) array(
				'slug'         => 'hdgm-importer',
				'plugin'       => $basename,
				'new_version'  => $manifest['version'],
				'url'          => $manifest['homepage'] ?? '',
				'package'      => $manifest['download_url'],
				'requires'     => $manifest['requires'] ?? '6.0',
				'tested'       => $manifest['tested'] ?? '',
				'requires_php' => $manifest['requires_php'] ?? '7.4',
			);
		} else {
			$transient->no_update[ $basename ] = (object) array(
				'slug'        => 'hdgm-importer',
				'plugin'      => $basename,
				'new_version' => HDGM_IMPORTER_VERSION,
				'url'         => $manifest['homepage'] ?? '',
				'package'     => '',
			);
		}
		return $transient;
	}

	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'hdgm-importer' !== $args->slug ) {
			return $result;
		}
		$manifest = self::manifest();
		if ( ! $manifest ) {
			return $result;
		}
		return (object) array(
			'name'          => 'HDGM Importer',
			'slug'          => 'hdgm-importer',
			'version'       => $manifest['version'],
			'author'        => 'HDGM Importer',
			'homepage'      => $manifest['homepage'] ?? '',
			'requires'      => $manifest['requires'] ?? '6.0',
			'tested'        => $manifest['tested'] ?? '',
			'requires_php'  => $manifest['requires_php'] ?? '7.4',
			'download_link' => $manifest['download_url'],
			'sections'      => array(
				'changelog' => wp_kses_post( wpautop( $manifest['changelog'] ?? '' ) ),
			),
		);
	}
}
