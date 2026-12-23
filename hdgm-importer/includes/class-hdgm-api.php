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
	const CATS_TRANSIENT = 'hdgm_importer_categories_v2';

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
		foreach ( self::vatican_sections() as $code => $name ) {
			$flat[] = array(
				'code'  => $code,
				'name'  => $name,
				'depth' => 0,
				'path'  => 'Vatican News › ' . $name,
			);
		}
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
		if ( 0 === strpos( $code, 'vatican-' ) ) {
			return 1 === (int) $page ? self::vatican_articles( substr( $code, 8 ) ) : array();
		}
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
		if ( preg_match( '#^https?://(?:www\.)?vaticannews\.va/#i', (string) $slug ) ) {
			return self::vatican_detail( $slug );
		}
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
		return preg_match( '#^https?://#i', (string) $slug ) ? $slug : self::SITE_URL . '/chi-tiet/' . $slug;
	}

	/** Vatican News (Vietnamese) sections available as source categories. */
	public static function vatican_sections() {
		return array(
			'vatican-pope'            => 'Đức Giáo Hoàng',
			'vatican-church'          => 'Giáo Hội',
			'vatican-world'           => 'Thế giới',
			'vatican-vatican-city'    => 'Vatican',
			'vatican-loi-chua-hang-ngay' => 'Lời Chúa hằng ngày',
			'vatican-kinh-nguyen'     => 'Kinh nguyện',
		);
	}

	private static function get_text( $url ) {
		/** Filter: supply response body without HTTP (tests). */
		$filtered = apply_filters( 'hdgm_http_get_text', null, $url );
		if ( is_string( $filtered ) ) {
			return $filtered;
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => 60,
				'user-agent' => 'HDGM-Importer/' . HDGM_IMPORTER_VERSION . ' (+' . home_url( '/' ) . ')',
			)
		);
		if ( is_wp_error( $response ) ) {
			// One retry: Vatican News can be slow to first byte.
			$response = wp_remote_get(
				$url,
				array(
					'timeout'    => 60,
					'user-agent' => 'HDGM-Importer/' . HDGM_IMPORTER_VERSION . ' (+' . home_url( '/' ) . ')',
				)
			);
			if ( is_wp_error( $response ) ) {
				return $response;
			}
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'hdgm_vatican_http', sprintf( 'Vatican News HTTP %d: %s', wp_remote_retrieve_response_code( $response ), $url ) );
		}
		return wp_remote_retrieve_body( $response );
	}

	/** Latest Vatican News articles in a section, via its public RSS feed. */
	private static function vatican_articles( $section ) {
		$xml = self::get_text( 'https://www.vaticannews.va/vi/' . sanitize_key( $section ) . '.rss.xml' );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}
		$items = array();
		if ( preg_match_all( '#<item>(.*?)</item>#s', $xml, $matches ) ) {
			foreach ( $matches[1] as $item_xml ) {
				$title = '';
				$link  = '';
				$date  = '';
				$photo = '';
				if ( preg_match( '#<title>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?</title>#s', $item_xml, $m ) ) {
					$title = trim( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
				}
				if ( preg_match( '#<link>([^<]+)</link>#', $item_xml, $m ) ) {
					$link = trim( $m[1] );
				}
				if ( preg_match( '#<pubDate>([^<]+)</pubDate>#', $item_xml, $m ) ) {
					$date = gmdate( 'Y-m-d\TH:i:s', strtotime( $m[1] ) );
				}
				if ( preg_match( '#<media:content[^>]+url="([^"]+)"#', $item_xml, $m ) ) {
					$photo = $m[1];
				}
				if ( $link && $title ) {
					$items[] = array(
						'id'          => 'vn-' . md5( $link ),
						'title'       => $title,
						'link'        => $link,
						'photo'       => $photo,
						'publishDate' => $date,
					);
				}
			}
		}
		return $items;
	}

	/** Full Vatican News article scraped from its public page. */
	private static function vatican_detail( $url ) {
		$html = self::get_text( $url );
		if ( is_wp_error( $html ) ) {
			return $html;
		}
		$title = '';
		if ( preg_match( '#<h1[^>]*class="[^"]*article__title[^"]*"[^>]*>(.*?)</h1>#s', $html, $m ) ) {
			$title = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
		}
		$subtitle = '';
		if ( preg_match( '#<div class="article__subTitle">(.*?)</div>#s', $html, $m ) ) {
			$subtitle = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
		}
		$photo = '';
		if ( preg_match( '#property="og:image" content="([^"]+)"#', $html, $m ) ) {
			$photo = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
		}
		$date = '';
		if ( preg_match( '#article:published_time" content="([^"]+)"#', $html, $m ) ) {
			$date = $m[1];
		}
		$content = '';
		$doc     = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();
		$xpath = new DOMXPath( $doc );
		$nodes = $xpath->query( '//div[contains(concat(" ", normalize-space(@class), " "), " article__text ")]' );
		if ( $nodes && $nodes->length ) {
			$node = $nodes->item( 0 );
			foreach ( iterator_to_array( $xpath->query( './/script|.//noscript|.//style|.//div[contains(@class,"promotion_nl")]|.//div[contains(@class,"title__separator")]', $node ) ) as $junk ) {
				$junk->parentNode->removeChild( $junk );
			}
			foreach ( $xpath->query( './/img', $node ) as $img ) {
				$src = $img->getAttribute( 'src' );
				if ( '' === $src && $img->getAttribute( 'data-original' ) ) {
					$img->setAttribute( 'src', $img->getAttribute( 'data-original' ) );
				}
			}
			foreach ( $node->childNodes as $child ) {
				$content .= $doc->saveHTML( $child );
			}
		}
		if ( '' === $title || '' === trim( wp_strip_all_tags( $content ) ) ) {
			return new WP_Error( 'hdgm_vatican_parse', __( 'Không đọc được nội dung bài Vatican News.', 'hdgm-importer' ) );
		}
		// Hero video sits outside article__text (mediaContent embed iframe
		// with data-src, plus og:video). Prepend its YouTube URL so
		// WordPress oEmbed renders the player in the imported post.
		$video_id = '';
		if ( preg_match( '#property="og:video" content="https?://(?:www\.)?(?:youtube\.com/watch\?v=|youtu\.be/)([A-Za-z0-9_-]{6,})#', $html, $m ) ) {
			$video_id = $m[1];
		} elseif ( preg_match( '#<iframe[^>]+data-src="(?:https?:)?//(?:www\.)?youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{6,})#', $html, $m ) ) {
			$video_id = $m[1];
		}
		if ( '' !== $video_id && false === strpos( $content, $video_id ) ) {
			$content = '<p>https://www.youtube.com/watch?v=' . $video_id . '</p>' . "\n" . $content;
		}
		$slug = basename( (string) wp_parse_url( $url, PHP_URL_PATH ), '.html' );
		return array(
			'id'              => 'vn-' . md5( $url ),
			'title'           => $title,
			'link'            => $url,
			'slug'            => $slug,
			'content'         => $content,
			'photoUrl'        => $photo,
			'metaDescription' => $subtitle,
			'authorName'      => 'Vatican News',
			'publishDate'     => $date,
			'tags'            => array(),
			'categories'      => array(),
			'categoryCode'    => '',
		);
	}
}
