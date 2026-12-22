<?php
/**
 * Client for the public hdgmvietnam.com API.
 *
 * All source endpoints live here so that if the source site changes its
 * API structure, only this file needs updating.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HDGM_API {

	const SITE_URL   = 'https://hdgmvietnam.com';
	const API_BASE   = 'https://api.client.hdgmvietnam.com/api/v1';
	const CATS_TRANSIENT = 'hdgm_importer_categories';

	/**
	 * GET JSON from a URL. Returns decoded array or WP_Error.
	 */
	private static function get_json( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => 30,
				'user-agent' => 'HDGM-Importer/' . HDGM_IMPORTER_VERSION . ' (+' . home_url( '/' ) . ')',
				'headers'    => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $code ) {
			return new WP_Error(
				'hdgm_api_http',
				sprintf(
					/* translators: 1: HTTP status code, 2: URL */
					__( 'API nguồn trả về mã %1$d cho %2$s', 'hdgm-importer' ),
					(int) $code,
					$url
				)
			);
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( null === $data && JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error( 'hdgm_api_json', __( 'API nguồn trả về dữ liệu không phải JSON hợp lệ.', 'hdgm-importer' ) );
		}
		return $data;
	}

	/**
	 * Category tree, flattened with depth. Cached for 12 hours.
	 *
	 * Each item: code, name, depth, path (breadcrumb names joined by " / ").
	 *
	 * @param bool $force_refresh Bypass the cache.
	 * @return array|WP_Error
	 */
	public static function categories( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_transient( self::CATS_TRANSIENT );
			if ( is_array( $cached ) && ! empty( $cached ) ) {
				return $cached;
			}
		}
		$tree = self::get_json( self::SITE_URL . '/api/categories' );
		if ( is_wp_error( $tree ) ) {
			// Fall back to a stale cache rather than an empty settings page.
			$cached = get_transient( self::CATS_TRANSIENT );
			if ( is_array( $cached ) && ! empty( $cached ) ) {
				return $cached;
			}
			return $tree;
		}
		$flat = array();
		self::flatten_categories( is_array( $tree ) ? $tree : array(), 0, array(), $flat );
		set_transient( self::CATS_TRANSIENT, $flat, 12 * HOUR_IN_SECONDS );
		return $flat;
	}

	private static function flatten_categories( $nodes, $depth, $parents, &$flat ) {
		foreach ( $nodes as $node ) {
			if ( empty( $node['code'] ) || empty( $node['name'] ) ) {
				continue;
			}
			$path   = array_merge( $parents, array( $node['name'] ) );
			$flat[] = array(
				'code'  => sanitize_key( $node['code'] ),
				'name'  => sanitize_text_field( $node['name'] ),
				'depth' => $depth,
				'path'  => implode( ' › ', $path ),
			);
			if ( ! empty( $node['data'] ) && is_array( $node['data'] ) ) {
				self::flatten_categories( $node['data'], $depth + 1, $path, $flat );
			}
		}
	}

	/**
	 * Latest articles in a category, newest first.
	 *
	 * @return array|WP_Error List of article summary arrays.
	 */
	public static function articles_by_category( $code, $page = 1, $page_size = 20 ) {
		$url  = self::API_BASE . '/articles/category-codes/' . rawurlencode( $code );
		$url  = add_query_arg(
			array(
				'page'     => max( 1, (int) $page ),
				'pageSize' => max( 1, min( 50, (int) $page_size ) ),
			),
			$url
		);
		$data = self::get_json( $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['results'] ) || ! is_array( $data['results'] ) ) {
			return array();
		}
		return $data['results'];
	}

	/**
	 * Full article detail by its source slug ("link" field).
	 *
	 * @return array|WP_Error
	 */
	public static function article_detail( $slug ) {
		$url  = self::API_BASE . '/articles/links/' . rawurlencode( $slug );
		$data = self::get_json( $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! is_array( $data ) || empty( $data['id'] ) ) {
			return new WP_Error( 'hdgm_api_detail', __( 'Không đọc được chi tiết bài viết từ API nguồn.', 'hdgm-importer' ) );
		}
		return $data;
	}

	public static function article_url( $slug ) {
		return self::SITE_URL . '/chi-tiet/' . $slug;
	}
}
