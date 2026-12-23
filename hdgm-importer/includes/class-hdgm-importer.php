<?php
/**
 * Import engine: fetch -> dedupe -> clean -> sideload images -> insert post.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HDGM_Importer {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Append one timestamped line to a run summary. */
	private function log_line( &$summary, $message ) {
		$summary['lines'][] = '[' . current_time( 'H:i:s' ) . '] ' . $message;
	}

	/** Persist last run + keep the last 20 runs as history. */
	private function save_log( $summary ) {
		$summary['finished'] = current_time( 'mysql' );
		update_option( HDGM_IMPORTER_LOG_OPTION, $summary, false );
		$history   = get_option( 'hdgm_importer_log_history', array() );
		$history[] = $summary;
		update_option( 'hdgm_importer_log_history', array_slice( $history, -20 ), false );
	}

	/**
	 * Run one import pass.
	 *
	 * @param string $trigger 'cron' or 'manual'.
	 * @return array Summary: imported (list), skipped, errors, message.
	 */
	public function run( $trigger = 'cron' ) {
		$summary = array(
			'time'     => current_time( 'mysql' ),
			'trigger'  => $trigger,
			'imported' => array(),
			'skipped'  => 0,
			'errors'   => array(),
			'lines'    => array(),
		);
		$this->log_line( $summary, sprintf( __( 'Bắt đầu lượt lấy bài (%s).', 'hdgm-importer' ), $trigger ) );

		if ( get_transient( 'hdgm_importer_lock' ) ) {
			$summary['errors'][] = __( 'Một lượt lấy bài khác đang chạy, bỏ qua lượt này.', 'hdgm-importer' );
			$this->log_line( $summary, __( 'Dừng: một lượt khác đang chạy (khóa chống chồng lượt).', 'hdgm-importer' ) );
			$this->save_log( $summary );
			return $summary;
		}
		set_transient( 'hdgm_importer_lock', 1, 10 * MINUTE_IN_SECONDS );

		try {
			$settings = hdgm_importer_settings();
			$enabled  = $this->enabled_categories( $settings );
			if ( empty( $enabled ) ) {
				$summary['errors'][] = __( 'Chưa bật danh mục nào để lấy bài.', 'hdgm-importer' );
				$this->log_line( $summary, __( 'Dừng: chưa có dòng map danh mục nào được bật. Kiểm tra tab Danh mục & Hashtag.', 'hdgm-importer' ) );
				return $summary;
			}
			$per_run = max( 1, min( 50, (int) $settings['per_run'] ) );
			$this->log_line(
				$summary,
				sprintf(
					/* translators: 1: category count, 2: per-run quota, 3: post status */
					__( 'Cấu hình: %1$d danh mục đang bật, tối đa %2$d bài/lượt, trạng thái bài: %3$s.', 'hdgm-importer' ),
					count( $enabled ),
					$per_run,
					'publish' === $settings['post_status'] ? __( 'đăng thẳng', 'hdgm-importer' ) : __( 'nháp', 'hdgm-importer' )
				)
			);

			// Collect fresh candidates per category.
			$queues = array();
			foreach ( $enabled as $code => $map ) {
				$queues[ $code ] = $this->fresh_candidates( $code, $per_run, $summary );
			}

			// Round-robin across categories until the per-run quota is filled.
			$selected = array();
			$seen     = array();
			while ( count( $selected ) < $per_run ) {
				$progress = false;
				foreach ( $queues as $code => &$queue ) {
					if ( count( $selected ) >= $per_run ) {
						break;
					}
					while ( ! empty( $queue ) ) {
						$item = array_shift( $queue );
						if ( isset( $seen[ $item['id'] ] ) ) {
							continue;
						}
						$seen[ $item['id'] ]       = true;
						$item['_source_category']  = $code;
						$selected[]                = $item;
						$progress                  = true;
						break;
					}
				}
				unset( $queue );
				if ( ! $progress ) {
					break;
				}
			}

			// Oldest first so the local timeline keeps source order.
			usort(
				$selected,
				static function ( $a, $b ) {
					return strcmp( (string) ( $a['publishDate'] ?? '' ), (string) ( $b['publishDate'] ?? '' ) );
				}
			);

			$this->log_line( $summary, sprintf( __( 'Chọn %d bài mới để nhập.', 'hdgm-importer' ), count( $selected ) ) );
			if ( empty( $selected ) ) {
				$this->log_line( $summary, __( 'Không có bài mới: mọi bài mới nhất của các danh mục đã bật đều đã lấy trước đó, hoặc nguồn không trả bài.', 'hdgm-importer' ) );
			}
			foreach ( $selected as $item ) {
				$result = $this->import_article( $item, $settings, $enabled );
				if ( is_wp_error( $result ) ) {
					$summary['errors'][] = sprintf( '%s: %s', $item['title'] ?? $item['id'], $result->get_error_message() );
					$this->log_line( $summary, sprintf( __( 'LỖI nhập "%1$s": %2$s', 'hdgm-importer' ), $item['title'] ?? $item['id'], $result->get_error_message() ) );
				} else {
					$summary['imported'][] = $result;
					$this->log_line(
						$summary,
						sprintf(
							/* translators: 1: title, 2: post ID, 3: status, 4: categories */
							__( 'Đã nhập "%1$s" → bài #%2$d (%3$s), danh mục: %4$s.', 'hdgm-importer' ),
							$result['title'],
							$result['post_id'],
							$result['status'] ?? '',
							! empty( $result['categories'] ) ? implode( ', ', $result['categories'] ) : __( '(chưa có danh mục)', 'hdgm-importer' )
						)
					);
				}
			}
			$this->log_line(
				$summary,
				sprintf(
					/* translators: 1: imported, 2: skipped, 3: errors */
					__( 'Kết thúc: nhập %1$d bài, bỏ qua %2$d bài đã có, %3$d lỗi.', 'hdgm-importer' ),
					count( $summary['imported'] ),
					(int) $summary['skipped'],
					count( $summary['errors'] )
				)
			);
		} finally {
			delete_transient( 'hdgm_importer_lock' );
			$this->save_log( $summary );
		}

		return $summary;
	}

	private function enabled_categories( $settings ) {
		$enabled = array();
		foreach ( (array) $settings['category_map'] as $code => $map ) {
			if ( ! empty( $map['enabled'] ) ) {
				$enabled[ sanitize_key( $code ) ] = $map;
			}
		}
		return $enabled;
	}

	/**
	 * New (not yet imported) article summaries in one category.
	 * Pages newest-first and stops once a whole page is already imported.
	 */
	private function fresh_candidates( $code, $limit, &$summary ) {
		$fresh    = array();
		$fetched  = 0;
		$existing = 0;
		for ( $page = 1; $page <= 5 && count( $fresh ) < $limit; $page++ ) {
			$items = HDGM_API::articles_by_category( $code, $page, 20 );
			if ( is_wp_error( $items ) ) {
				$summary['errors'][] = sprintf( '[%s] %s', $code, $items->get_error_message() );
				$this->log_line( $summary, sprintf( __( 'Danh mục %1$s: LỖI gọi nguồn — %2$s', 'hdgm-importer' ), $code, $items->get_error_message() ) );
				break;
			}
			$fetched += count( $items );
			if ( empty( $items ) ) {
				break;
			}
			$new_on_page = 0;
			foreach ( $items as $item ) {
				if ( empty( $item['id'] ) || empty( $item['link'] ) ) {
					continue;
				}
				if ( $this->already_imported( $item['id'] ) ) {
					$summary['skipped']++;
					$existing++;
					continue;
				}
				$new_on_page++;
				if ( count( $fresh ) < $limit ) {
					$fresh[] = $item;
				}
			}
			if ( 0 === $new_on_page ) {
				break; // Everything older is imported too.
			}
		}
		$this->log_line(
			$summary,
			sprintf(
				/* translators: 1: category code, 2: fetched, 3: already imported, 4: fresh */
				__( 'Danh mục %1$s: nguồn trả %2$d bài, %3$d bài đã lấy trước đó, giữ %4$d bài mới để nhập.', 'hdgm-importer' ),
				$code,
				$fetched,
				$existing,
				count( $fresh )
			)
		);
		return $fresh;
	}

	public function already_imported( $source_id ) {
		global $wpdb;
		$table = hdgm_importer_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE source_id = %s", $source_id ) );
		if ( $found ) {
			return true;
		}
		$by_meta = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_hdgm_source_id',
				'meta_value'     => $source_id,
			)
		);
		return ! empty( $by_meta );
	}

	/**
	 * Post ID previously imported from this source article, or 0.
	 */
	public function existing_post_id( $source_id ) {
		global $wpdb;
		$table = hdgm_importer_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$post_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE source_id = %s", $source_id ) );
		if ( $post_id && get_post( $post_id ) ) {
			return $post_id;
		}
		$by_meta = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_hdgm_source_id',
				'meta_value'     => $source_id,
			)
		);
		return ! empty( $by_meta ) ? (int) $by_meta[0] : 0;
	}

	/**
	 * Extract the article slug from a pasted source link (or bare slug).
	 * Returns slug string or WP_Error for anything that is not an
	 * hdgmvietnam.com article link.
	 */
	public static function slug_from_link( $link ) {
		$link = trim( (string) $link );
		if ( preg_match( '~^https?://(?:www\.)?vaticannews\.va/vi/[^\s]+\.html~i', $link ) ) {
			return $link;
		}
		if ( preg_match( '~^https?://(?:www\.)?hdgmvietnam\.com/chi-tiet/([^/?#\s]+)~i', $link, $m ) ) {
			// Keep the slug byte-for-byte (source slugs contain double hyphens
			// that sanitize_title() would collapse and break the API lookup).
			$slug = urldecode( $m[1] );
			return preg_match( '/^[A-Za-z0-9_-]+$/', $slug ) ? $slug : new WP_Error( 'hdgm_bad_link', __( 'Link bài viết không hợp lệ.', 'hdgm-importer' ) );
		}
		if ( preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)+$/', $link ) ) {
			return $link;
		}
		return new WP_Error(
			'hdgm_bad_link',
			sprintf(
				/* translators: %s: pasted link */
				__( 'Không phải link bài viết hdgmvietnam.com hoặc vaticannews.va: %s', 'hdgm-importer' ),
				$link
			)
		);
	}

	/**
	 * Import specific articles pasted as source links.
	 *
	 * Options: wp_cat ('' = follow configured mappings, 'auto' = auto-create
	 * from the article's own category, int = that WP category),
	 * extra_tags (string), post_status ('' = general setting, draft, publish),
	 * update_existing (bool: refresh the already-imported post instead of skipping).
	 */
	public function import_by_links( $links, $options = array() ) {
		$summary = array(
			'time'     => current_time( 'mysql' ),
			'trigger'  => 'link',
			'imported' => array(),
			'skipped'  => 0,
			'errors'   => array(),
			'lines'    => array(),
		);
		$this->log_line( $summary, sprintf( __( 'Bắt đầu lấy bài theo link (%d link).', 'hdgm-importer' ), count( (array) $links ) ) );
		if ( get_transient( 'hdgm_importer_lock' ) ) {
			$summary['errors'][] = __( 'Một lượt lấy bài khác đang chạy, bỏ qua lượt này.', 'hdgm-importer' );
			return $summary;
		}
		set_transient( 'hdgm_importer_lock', 1, 10 * MINUTE_IN_SECONDS );
		try {
			$settings = hdgm_importer_settings();
			$enabled  = $this->enabled_categories( $settings );
			$links    = array_values( array_filter( array_map( 'trim', (array) $links ) ) );
			if ( count( $links ) > 20 ) {
				$summary['errors'][] = __( 'Mỗi lần dán tối đa 20 link, phần thừa đã bỏ qua.', 'hdgm-importer' );
				$links = array_slice( $links, 0, 20 );
			}
			$seen_slugs = array();
			foreach ( $links as $link ) {
				$slug = self::slug_from_link( $link );
				if ( is_wp_error( $slug ) ) {
					$summary['errors'][] = $slug->get_error_message();
					continue;
				}
				if ( isset( $seen_slugs[ $slug ] ) ) {
					$summary['skipped']++;
					continue;
				}
				$seen_slugs[ $slug ] = true;

				$detail = HDGM_API::article_detail( $slug );
				if ( is_wp_error( $detail ) ) {
					$summary['errors'][] = sprintf( '%s: %s', $link, $detail->get_error_message() );
					continue;
				}
				$existing_id = $this->existing_post_id( $detail['id'] );
				if ( $existing_id && empty( $options['update_existing'] ) ) {
					$summary['skipped']++;
					$summary['errors'][] = sprintf(
						/* translators: 1: article title, 2: existing post ID */
						__( 'Đã lấy trước đó, bỏ qua: %1$s (bài #%2$d)', 'hdgm-importer' ),
						$detail['title'] ?? $slug,
						$existing_id
					);
					continue;
				}
				$item = array(
					'id'               => $detail['id'],
					'link'             => $detail['link'] ?? $slug,
					'title'            => $detail['title'] ?? '',
					'photo'            => $detail['photoUrl'] ?? '',
					'_source_category' => sanitize_key( $detail['categoryCode'] ?? '' ),
					'_detail'          => $detail,
					'_existing_id'     => $existing_id,
				);
				$result = $this->import_article( $item, $settings, $enabled, $options );
				if ( is_wp_error( $result ) ) {
					$summary['errors'][] = sprintf( '%s: %s', $link, $result->get_error_message() );
				} else {
					$summary['imported'][] = $result;
				}
			}
		} finally {
			delete_transient( 'hdgm_importer_lock' );
			$this->save_log( $summary );
		}
		return $summary;
	}

	/**
	 * Import one article. Returns array(post_id, title) or WP_Error.
	 */
	private function import_article( $summary_item, $settings, $enabled, $options = array() ) {
		$detail = $summary_item['_detail'] ?? HDGM_API::article_detail( $summary_item['link'] );
		if ( is_wp_error( $detail ) ) {
			return $detail;
		}
		$source_id  = sanitize_text_field( $detail['id'] );
		$source_url = HDGM_API::article_url( $detail['link'] ?? $summary_item['link'] );
		$title      = sanitize_text_field( $detail['title'] ?? $summary_item['title'] ?? '' );
		if ( '' === $title ) {
			return new WP_Error( 'hdgm_no_title', __( 'Bài nguồn không có tiêu đề.', 'hdgm-importer' ) );
		}

		$content = $this->clean_content( (string) ( $detail['content'] ?? '' ) );
		if ( ! empty( $settings['source_credit'] ) ) {
			$content = $this->strip_body_source_lines( $content );
		}
		$content = $this->localize_content_images( $content );
		if ( ! empty( $settings['justify_content'] ) ) {
			$content = $this->justify_content( $content );
		}

		// Optional AI enrichment: metadata around the article only, never a
		// rewrite of the body. Failure is noted and import continues.
		$ai       = array();
		$ai_error = '';
		if ( HDGM_AI::enabled( $settings ) || has_filter( 'hdgm_ai_enrich' ) ) {
			$paths = array();
			foreach ( get_categories( array( 'hide_empty' => false ) ) as $term ) {
				$paths[ (int) $term->term_id ] = $term->name;
			}
			$result = HDGM_AI::enrich( $settings, $title, wp_strip_all_tags( $content ), $paths );
			if ( is_wp_error( $result ) ) {
				$ai_error = $result->get_error_message();
			} else {
				$ai = $result;
			}
		}
		// Right-align signature lines the AI spotted verbatim in the body.
		if ( ! empty( $ai['signature_lines'] ) ) {
			$content = $this->align_signature_lines( $content, $ai['signature_lines'] );
		}

		// Italic intro (sapo) shown at the top on the source site lives in
		// metaDescription, not in the body: prepend it so it is not lost.
		$intro = sanitize_textarea_field( $detail['metaDescription'] ?? '' );
		if ( $intro && ! empty( $settings['intro_line'] )
			&& false === mb_stripos( mb_substr( wp_strip_all_tags( $content ), 0, 600 ), mb_substr( $intro, 0, 60 ) ) ) {
			$content = '<p style="text-align:justify;"><em>' . esc_html( $intro ) . '</em></p>' . "\n" . $content;
		}

		// Featured image first so it can also sit at the top of the content.
		$photo         = $detail['photoUrl'] ?? ( $summary_item['photo'] ?? '' );
		$attachment_id = $photo ? $this->sideload_image( $photo, 0, $title ) : 0;
		if ( $attachment_id && ! empty( $settings['featured_top'] ) ) {
			$img_url = wp_get_attachment_url( $attachment_id );
			// Skip when the body already shows this same image.
			if ( $img_url && false === strpos( $content, basename( (string) wp_parse_url( $photo, PHP_URL_PATH ) ) ) ) {
				$content = sprintf(
					'<!-- wp:image {"id":%1$d,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="%2$s" alt="%3$s" class="wp-image-%1$d"/></figure><!-- /wp:image -->',
					$attachment_id,
					esc_url( $img_url ),
					esc_attr( $title )
				) . "\n" . $content;
			}
		}

		// Author / translator + source credit, right-aligned at the end.
		// The translator often lives only in authorName ("Chuyển ngữ: ...")
		// and never appears in the body, so it must be added here.
		$footer = array();
		$author = sanitize_text_field( $detail['authorName'] ?? '' );
		if ( $author && ! empty( $settings['author_line'] )
			&& mb_strtolower( $author ) !== mb_strtolower( $this->source_display_name( $source_url ) ) ) {
			$bare = trim( preg_replace( '/^(chuyển ngữ|tác giả|nguồn)\s*:\s*/iu', '', $author ) );
			$tail = mb_substr( wp_strip_all_tags( $content ), -800 );
			if ( '' === $bare || false === mb_stripos( $tail, $bare ) ) {
				$footer[] = '<strong>' . esc_html( $author ) . '</strong>';
			}
		}
		if ( ! empty( $settings['source_credit'] ) ) {
			$footer[] = sprintf(
				'<em>%s <a href="%s" target="_blank" rel="noopener">%s</a></em>',
				esc_html__( 'Nguồn:', 'hdgm-importer' ),
				esc_url( $source_url ),
				esc_html( $this->source_display_name( $source_url ) )
			);
		}
		if ( $footer ) {
			$content .= '<p style="text-align:right;">' . implode( '<br>', $footer ) . '</p>';
		}

		$author_id = (int) $settings['author_id'];
		if ( $author_id <= 0 || ! get_userdata( $author_id ) ) {
			$author_id = get_current_user_id() > 0 ? get_current_user_id() : 1;
		}

		$postarr = array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => ! empty( $ai['excerpt'] ) ? sanitize_textarea_field( $ai['excerpt'] ) : sanitize_textarea_field( $detail['metaDescription'] ?? '' ),
			'post_status'  => in_array( $options['post_status'] ?? '', array( 'publish', 'draft' ), true ) ? $options['post_status'] : ( 'publish' === $settings['post_status'] ? 'publish' : 'draft' ),
			'post_author'  => $author_id,
			'post_name'    => sanitize_title( $detail['slug'] ?? $detail['link'] ?? $title ),
			'post_category' => $this->resolve_categories_with_ai( $detail, $summary_item, $enabled, $options, $ai ),
			'tags_input'   => $this->resolve_tags( $detail, $summary_item, $settings, $enabled, array_merge( $options, array( 'ai_tags' => $ai['tags'] ?? array() ) ) ),
		);

		if ( ! empty( $settings['keep_date'] ) && ! empty( $detail['publishDate'] ) ) {
			$date = $this->parse_source_date( $detail['publishDate'] );
			if ( $date ) {
				$postarr['post_date']     = $date;
				$postarr['post_date_gmt'] = get_gmt_from_date( $date );
			}
		} else {
			// Own publish moment (site clock), not the source date.
			$postarr['post_date']     = current_time( 'mysql' );
			$postarr['post_date_gmt'] = current_time( 'mysql', true );
		}

		$final_status = $postarr['post_status'];
		if ( 'publish' === $final_status ) {
			$postarr['post_status'] = 'draft';
		}
		$existing_id = (int) ( $summary_item['_existing_id'] ?? 0 );
		if ( $existing_id && get_post( $existing_id ) ) {
			$postarr['ID'] = $existing_id;
			unset( $postarr['post_name'] ); // Keep the existing slug.
			$post_id = wp_update_post( $postarr, true );
		} else {
			$post_id = wp_insert_post( $postarr, true );
		}
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, '_hdgm_source_id', $source_id );
		update_post_meta( $post_id, '_hdgm_source_url', $source_url );
		if ( ! empty( $detail['authorName'] ) ) {
			update_post_meta( $post_id, '_hdgm_author_name', sanitize_text_field( $detail['authorName'] ) );
		}

		if ( ! empty( $ai['seo_title'] ) ) {
			update_post_meta( $post_id, '_hdgm_seo_title', $ai['seo_title'] );
			update_post_meta( $post_id, '_yoast_wpseo_title', $ai['seo_title'] );
			update_post_meta( $post_id, 'rank_math_title', $ai['seo_title'] );
		}
		if ( ! empty( $ai['meta_description'] ) ) {
			update_post_meta( $post_id, '_hdgm_meta_description', $ai['meta_description'] );
			update_post_meta( $post_id, '_yoast_wpseo_metadesc', $ai['meta_description'] );
			update_post_meta( $post_id, 'rank_math_description', $ai['meta_description'] );
		}
		if ( ! empty( $ai['format_issues'] ) ) {
			update_post_meta( $post_id, '_hdgm_ai_format_issues', $ai['format_issues'] );
		}
		if ( $ai ) {
			update_post_meta( $post_id, '_hdgm_ai_enriched', current_time( 'mysql' ) );
		}

		if ( $attachment_id ) {
			wp_update_post(
				array(
					'ID'          => $attachment_id,
					'post_parent' => $post_id,
				)
			);
			set_post_thumbnail( $post_id, $attachment_id );
			if ( ! empty( $ai['alt_text'] ) ) {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', $ai['alt_text'] );
			}
		}

		if ( 'publish' === $final_status ) {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				)
			);
		}

		if ( 'publish' === $final_status && ! empty( $settings['purge_cache'] ) ) {
			$this->purge_caches( $post_id );
		}

		global $wpdb;
		$row = array(
			'source_id'     => $source_id,
			'post_id'       => $post_id,
			'source_url'    => $source_url,
			'category_code' => sanitize_key( $summary_item['_source_category'] ?? '' ),
			'status'        => 'imported',
			'imported_at'   => current_time( 'mysql' ),
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$known = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . hdgm_importer_table() . ' WHERE source_id = %s', $source_id ) );
		if ( $known ) {
			$wpdb->update( hdgm_importer_table(), $row, array( 'source_id' => $source_id ), array( '%s', '%d', '%s', '%s', '%s', '%s' ), array( '%s' ) );
		} else {
			$wpdb->insert( hdgm_importer_table(), $row, array( '%s', '%d', '%s', '%s', '%s', '%s' ) );
		}

		return array(
			'post_id'    => $post_id,
			'title'      => $title,
			'categories' => wp_list_pluck( get_the_category( $post_id ), 'name' ),
			'status'     => get_post_status( $post_id ),
			'permalink'  => get_permalink( $post_id ),
			'ai'      => $ai ? array(
				'tokens'        => (int) ( $ai['_usage']['tokens'] ?? 0 ),
				'format_issues' => $ai['format_issues'] ?? array(),
			) : null,
			'ai_error' => $ai_error,
		);
	}

	/**
	 * Purge page/object caches after publishing so homepage blocks show the
	 * new post (with thumbnail) immediately instead of a stale snapshot.
	 * WP Rocket and Redis object cache are used when present; harmless no-op
	 * on sites without them.
	 */
	private function purge_caches( $post_id ) {
		// WP Rocket: the post itself, the homepage and its category archives.
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
		}
		if ( function_exists( 'rocket_clean_home' ) ) {
			rocket_clean_home();
		}
		// Static front page (e.g. page ID 1061 on giaophanbaria.org).
		$front_page_id = (int) get_option( 'page_on_front' );
		if ( $front_page_id && function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $front_page_id );
		}
		if ( function_exists( 'rocket_clean_files' ) ) {
			$urls = array();
			foreach ( wp_get_post_categories( $post_id ) as $term_id ) {
				$link = get_category_link( $term_id );
				if ( $link && ! is_wp_error( $link ) ) {
					$urls[] = $link;
				}
			}
			if ( $urls ) {
				rocket_clean_files( $urls );
			}
		}
		// Redis / object cache: drop the post and term caches WordPress keeps.
		clean_post_cache( $post_id );
		if ( function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'posts' );
			wp_cache_flush_group( 'terms' );
		}
		/**
		 * Action: fired after an imported post is published, for sites with
		 * other cache layers to hook their own purge.
		 */
		do_action( 'hdgm_importer_published', $post_id );
	}

	private function resolve_categories_with_ai( $detail, $summary_item, $enabled, $options, $ai ) {
		$cats = $this->resolve_categories( $detail, $summary_item, $enabled, $options );
		if ( ! $cats && ! empty( $ai['suggested_category'] ) ) {
			$term = get_term_by( 'name', $ai['suggested_category'], 'category' );
			if ( $term ) {
				$cats = array( (int) $term->term_id );
			}
		}
		return $cats;
	}

	/**
	 * Right-align paragraphs whose exact text the AI identified as a
	 * signature/translator/source line. Only verbatim matches are touched.
	 */
	private function align_signature_lines( $content, $lines ) {
		$wanted = array();
		foreach ( $lines as $line ) {
			$wanted[ mb_strtolower( trim( $line ) ) ] = true;
		}
		return preg_replace_callback(
			'#<p(\s[^>]*)?>(.*?)</p>#is',
			static function ( $m ) use ( $wanted ) {
				$text = mb_strtolower( trim( wp_strip_all_tags( $m[2] ) ) );
				if ( ! isset( $wanted[ $text ] ) || false !== stripos( $m[1] ?? '', 'text-align' ) ) {
					return $m[0];
				}
				return '<p' . ( $m[1] ?? '' ) . ' style="text-align:right;">' . $m[2] . '</p>';
			},
			$content
		);
	}

	/**
	 * Justify body paragraphs/list items, leaving already-aligned
	 * (right/center) and image-only paragraphs untouched.
	 */
	private function justify_content( $content ) {
		return preg_replace_callback(
			'#<(p|li)(\s[^>]*)?>(.*?)</\1>#is',
			static function ( $m ) {
				$attrs = $m[2] ?? '';
				if ( false !== stripos( $attrs, 'text-align' ) || false !== stripos( $m[3], '<img' ) ) {
					return $m[0];
				}
				return '<' . $m[1] . $attrs . ' style="text-align:justify;">' . $m[3] . '</' . $m[1] . '>';
			},
			$content
		);
	}

	private function parse_source_date( $value ) {
		try {
			// Source dates carry no timezone; they are Vietnam local time.
			$dt = new DateTimeImmutable( $value, new DateTimeZone( 'Asia/Ho_Chi_Minh' ) );
			return $dt->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Map the article's source categories (only enabled ones) to WP categories.
	 */
	/**
	 * Remove the Vatican News newsletter promo line from already-imported
	 * posts. Returns number of posts cleaned. Revisions keep the old text.
	 */
	public function clean_vatican_newsletter() {
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_hdgm_source_url',
						'value'   => 'vaticannews.va',
						'compare' => 'LIKE',
					),
				),
			)
		);
		$cleaned = 0;
		foreach ( $posts as $post ) {
			if ( false === strpos( $post->post_content, 'Cảm ơn bạn đã đọc bài viết này' ) ) {
				continue;
			}
			$doc = new DOMDocument();
			libxml_use_internal_errors( true );
			$doc->loadHTML( '<?xml encoding="UTF-8"><div id="hdgm-root">' . $post->post_content . '</div>' );
			libxml_clear_errors();
			$xpath   = new DOMXPath( $doc );
			$removed = 0;
			foreach ( iterator_to_array( $xpath->query( '//p[contains(.,"Cảm ơn bạn đã đọc bài viết này")]|//div[contains(@class,"promotion_nl")]' ) ) as $node ) {
				$node->parentNode->removeChild( $node );
				$removed++;
			}
			if ( ! $removed ) {
				continue;
			}
			$root    = $doc->getElementById( 'hdgm-root' );
			$content = '';
			foreach ( $root->childNodes as $child ) {
				$content .= $doc->saveHTML( $child );
			}
			wp_update_post(
				array(
					'ID'           => $post->ID,
					'post_content' => $content,
				)
			);
			$cleaned++;
		}
		return $cleaned;
	}

	/** Display name of the site an article was actually taken from. */
	private function source_display_name( $source_url ) {
		return false !== strpos( (string) $source_url, 'vaticannews.va' )
			? __( 'Vatican News', 'hdgm-importer' )
			: __( 'Hội Đồng Giám Mục Việt Nam', 'hdgm-importer' );
	}

	/**
	 * Drop "Nguồn: ..." credit paragraphs already inside the body (e.g. an
	 * HDGM article crediting vaticannews.va). The plugin footer credits the
	 * site the article was actually taken from, so keeping both shows two
	 * sources. Only short paragraphs that are just a source line go.
	 */
	private function strip_body_source_lines( $content ) {
		if ( false === mb_stripos( $content, 'Nguồn' ) ) {
			return $content;
		}
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"><div id="hdgm-root">' . $content . '</div>' );
		libxml_clear_errors();
		$xpath = new DOMXPath( $doc );
		foreach ( iterator_to_array( $xpath->query( '//p' ) ) as $node ) {
			$text = trim( preg_replace( '/\s+/u', ' ', $node->textContent ) );
			if ( preg_match( '/^Nguồn\s*:/iu', $text ) && mb_strlen( $text ) < 120 ) {
				$node->parentNode->removeChild( $node );
			}
		}
		$root = $doc->getElementById( 'hdgm-root' );
		$out  = '';
		foreach ( $root->childNodes as $child ) {
			$out .= $doc->saveHTML( $child );
		}
		return $out;
	}

	/**
	 * Fix already-imported posts showing two sources: remove body source
	 * lines, correct the footer source to the site the article was taken
	 * from (by _hdgm_source_url), and drop a bold author line that merely
	 * repeats the source name. Returns number of posts changed.
	 */
	public function fix_duplicate_sources() {
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'meta_key'       => '_hdgm_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		$changed = 0;
		foreach ( $posts as $post ) {
			$source_url = (string) get_post_meta( $post->ID, '_hdgm_source_url', true );
			$name       = $this->source_display_name( $source_url );
			$content    = $post->post_content;
			// Split off the plugin footer (last right-aligned paragraph with Nguồn:).
			$footer = '';
			if ( preg_match( '#<p style="text-align:right;">(?:(?!</p>).)*Nguồn:(?:(?!</p>).)*</p>\s*$#s', $content, $m ) ) {
				$footer  = $m[0];
				$content = substr( $content, 0, -strlen( $m[0] ) );
			}
			$body    = $this->strip_body_source_lines( $content );
			$newfoot = $footer;
			if ( '' !== $newfoot ) {
				// Correct the credited source name + link target.
				$newfoot = preg_replace(
					'#(<em>Nguồn:\s*<a href=")[^"]*("[^>]*>)[^<]*(</a></em>)#u',
					'$1' . esc_url( $source_url ) . '$2' . esc_html( $name ) . '$3',
					$newfoot
				);
				// Bold author repeating the source name is redundant.
				$newfoot = preg_replace( '#<strong>' . preg_quote( $name, '#' ) . '</strong><br>#u', '', $newfoot );
				$newfoot = preg_replace( '#<br><strong>' . preg_quote( $name, '#' ) . '</strong>#u', '', $newfoot );
			}
			$new = $body . $newfoot;
			if ( $new !== $post->post_content ) {
				wp_update_post( array( 'ID' => $post->ID, 'post_content' => $new ) );
				$changed++;
			}
		}
		return $changed;
	}

	/**
	 * Backfill hero YouTube video into already-imported Vatican posts that
	 * were imported before video extraction existed. Returns posts changed.
	 */
	public function backfill_vatican_videos() {
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_hdgm_source_url',
						'value'   => 'vaticannews.va',
						'compare' => 'LIKE',
					),
				),
			)
		);
		$changed = 0;
		foreach ( $posts as $post ) {
			if ( false !== strpos( $post->post_content, 'youtube.com/watch?v=' ) || false !== strpos( $post->post_content, 'youtu.be/' ) ) {
				continue;
			}
			$detail = HDGM_API::article_detail( (string) get_post_meta( $post->ID, '_hdgm_source_url', true ) );
			if ( is_wp_error( $detail ) || ! preg_match( '#https://www\.youtube\.com/watch\?v=([A-Za-z0-9_-]{6,})#', (string) ( $detail['content'] ?? '' ), $m ) ) {
				continue;
			}
			wp_update_post(
				array(
					'ID'           => $post->ID,
					'post_content' => '<p>https://www.youtube.com/watch?v=' . $m[1] . '</p>' . "\n" . $post->post_content,
				)
			);
			$changed++;
		}
		return $changed;
	}

	private function resolve_categories( $detail, $summary_item, $enabled, $options = array() ) {
		// Multiple explicit destinations win over everything else.
		$multi = array();
		foreach ( (array) ( $options['wp_cats'] ?? array() ) as $cat_id ) {
			if ( (int) $cat_id > 0 && term_exists( (int) $cat_id, 'category' ) ) {
				$multi[] = (int) $cat_id;
			}
		}
		if ( ! empty( $multi ) ) {
			return array_values( array_unique( $multi ) );
		}
		$override = $options['wp_cat'] ?? '';
		if ( '' !== $override && 'auto' !== (string) $override && (int) $override > 0 && term_exists( (int) $override, 'category' ) ) {
			return array( (int) $override );
		}
		if ( 'auto' === (string) $override ) {
			$name = sanitize_text_field( $detail['category']['name'] ?? '' );
			if ( '' === $name && ! empty( $detail['categories'] ) ) {
				$last = end( $detail['categories'] );
				$name = sanitize_text_field( $last['name'] ?? '' );
			}
			if ( '' !== $name ) {
				$term = get_term_by( 'name', $name, 'category' );
				if ( $term ) {
					return array( (int) $term->term_id );
				}
				$created = wp_insert_term( $name, 'category' );
				return is_wp_error( $created ) ? array() : array( (int) $created['term_id'] );
			}
			return array();
		}
		$codes = array();
		if ( ! empty( $summary_item['_source_category'] ) ) {
			$codes[] = $summary_item['_source_category'];
		}
		foreach ( (array) ( $detail['categories'] ?? array() ) as $cat ) {
			if ( ! empty( $cat['code'] ) ) {
				$codes[] = sanitize_key( $cat['code'] );
			}
		}
		$wp_cats = array();
		foreach ( array_unique( $codes ) as $code ) {
			if ( ! isset( $enabled[ $code ] ) ) {
				continue;
			}
			$target = $enabled[ $code ]['wp_cat'] ?? 'auto';
			if ( 'auto' === (string) $target ) {
				$name = sanitize_text_field( $enabled[ $code ]['name'] ?? $code );
				$term = get_term_by( 'name', $name, 'category' );
				if ( ! $term ) {
					$created = wp_insert_term( $name, 'category' );
					if ( ! is_wp_error( $created ) ) {
						$wp_cats[] = (int) $created['term_id'];
					}
				} else {
					$wp_cats[] = (int) $term->term_id;
				}
			} elseif ( (int) $target > 0 && term_exists( (int) $target, 'category' ) ) {
				$wp_cats[] = (int) $target;
			}
		}
		return array_values( array_unique( $wp_cats ) );
	}

	/**
	 * Hashtags: source tags (optional) + fixed + per-category, minus exclusions.
	 */
	private function resolve_tags( $detail, $summary_item, $settings, $enabled, $options = array() ) {
		$tags = array();

		if ( ! empty( $settings['tag_from_source'] ) ) {
			foreach ( (array) ( $detail['tags'] ?? array() ) as $tag ) {
				if ( ! empty( $tag['name'] ) ) {
					$tags[] = $tag['name'];
				}
			}
		}
		$tags = array_merge( $tags, $this->split_tags( $settings['fixed_tags'] ?? '' ) );
		$tags = array_merge( $tags, $this->split_tags( $options['extra_tags'] ?? '' ) );
		$tags = array_merge( $tags, (array) ( $options['ai_tags'] ?? array() ) );

		$codes = array();
		if ( ! empty( $summary_item['_source_category'] ) ) {
			$codes[] = $summary_item['_source_category'];
		}
		foreach ( (array) ( $detail['categories'] ?? array() ) as $cat ) {
			if ( ! empty( $cat['code'] ) ) {
				$codes[] = sanitize_key( $cat['code'] );
			}
		}
		foreach ( array_unique( $codes ) as $code ) {
			if ( isset( $enabled[ $code ]['tags'] ) ) {
				$tags = array_merge( $tags, $this->split_tags( $enabled[ $code ]['tags'] ) );
			}
		}

		$excluded = array_map(
			static function ( $t ) {
				return mb_strtolower( trim( $t ) );
			},
			$this->split_tags( $settings['excluded_tags'] ?? '' )
		);

		$clean = array();
		$seen  = array();
		foreach ( $tags as $tag ) {
			$tag = sanitize_text_field( trim( (string) $tag ) );
			if ( '' === $tag || mb_strlen( $tag ) > 60 ) {
				continue;
			}
			$key = mb_strtolower( $tag );
			if ( isset( $seen[ $key ] ) || in_array( $key, $excluded, true ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$clean[]      = $tag;
		}

		$max = (int) ( $settings['max_tags'] ?? 0 );
		if ( $max > 0 ) {
			$clean = array_slice( $clean, 0, $max );
		}
		return $clean;
	}

	public function split_tags( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		$parts = preg_split( '/[,;\n]+/u', (string) $value );
		return array_values( array_filter( array_map( 'trim', $parts ) ) );
	}

	/**
	 * Strip editor junk from source HTML, then whitelist-sanitize.
	 */
	private function clean_content( $html ) {
		// Preserve YouTube/Vimeo embeds: wp_kses_post() strips iframes, so
		// convert known embeds to a bare URL paragraph for WordPress oEmbed.
		// Any other iframe is still stripped by the whitelist below.
		$html = preg_replace_callback(
			'#<iframe[^>]+src=["\']https?://(?:www\.)?(?:youtube\.com|youtube-nocookie\.com)/embed/([A-Za-z0-9_-]{6,})[^"\']*["\'][^>]*>.*?</iframe>#is',
			static function ( $m ) {
				return '<p>https://www.youtube.com/watch?v=' . $m[1] . '</p>';
			},
			$html
		);
		$html = preg_replace_callback(
			'#<iframe[^>]+src=["\']https?://player\.vimeo\.com/video/(\d+)[^"\']*["\'][^>]*>.*?</iframe>#is',
			static function ( $m ) {
				return '<p>https://vimeo.com/' . $m[1] . '</p>';
			},
			$html
		);
		// Strip inline styles (fonts/sizes from the source editor) but keep
		// text-align: signature/author paragraphs are right-aligned at source.
		$html = preg_replace_callback(
			'/\sstyle="([^"]*)"/i',
			static function ( $m ) {
				return preg_match( '/text-align\s*:\s*(left|right|center|justify)/i', $m[1], $a )
					? ' style="text-align:' . strtolower( $a[1] ) . ';"'
					: '';
			},
			$html
		);
		$html = preg_replace_callback(
			"/\sstyle='([^']*)'/i",
			static function ( $m ) {
				return preg_match( '/text-align\s*:\s*(left|right|center|justify)/i', $m[1], $a )
					? ' style="text-align:' . strtolower( $a[1] ) . ';"'
					: '';
			},
			$html
		);
		$html = preg_replace( '/\sdata-mce-[a-z\-]+="[^"]*"/i', '', $html );
		$html = preg_replace( '/\ssrcset="[^"]*"/i', '', $html );
		// Make relative links/images absolute against the source site.
		$html = preg_replace( '#(href|src)="/content/#i', '$1="https://www.vaticannews.va/content/', $html );
		$html = preg_replace( '#(href|src)="/(?!/)#i', '$1="' . HDGM_API::SITE_URL . '/', $html );
		return wp_kses_post( $html );
	}

	/**
	 * Download every content image into the media library and rewrite URLs.
	 */
	private function localize_content_images( $content ) {
		if ( ! preg_match_all( '/<img[^>]+src=["\']([^"\']+)["\']/i', $content, $matches ) ) {
			return $content;
		}
		foreach ( array_unique( $matches[1] ) as $src ) {
			$src = html_entity_decode( $src, ENT_QUOTES );
			if ( ! preg_match( '#^https?://#i', $src ) ) {
				continue;
			}
			$attachment_id = $this->sideload_image( $src, 0, '' );
			if ( $attachment_id ) {
				$local = wp_get_attachment_url( $attachment_id );
				if ( $local ) {
					$content = str_replace( $src, $local, $content );
				}
			}
		}
		return $content;
	}

	/**
	 * Sideload an image, reusing a previous download of the same source URL.
	 *
	 * @return int Attachment ID or 0 on failure.
	 */
	private function sideload_image( $url, $post_id, $title ) {
		$url = esc_url_raw( $url );
		if ( ! $url || ! preg_match( '#^https?://#i', $url ) ) {
			return 0;
		}
		$existing = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_hdgm_source_image_url',
				'meta_value'     => $url,
			)
		);
		if ( ! empty( $existing ) ) {
			return (int) $existing[0];
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			return 0;
		}
		$filename = sanitize_file_name( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		if ( '' === $filename || false === strpos( $filename, '.' ) ) {
			$filename = 'hdgm-' . md5( $url ) . '.jpg';
		}
		$file = array(
			'name'     => $filename,
			'tmp_name' => $tmp,
		);
		$attachment_id = media_handle_sideload( $file, $post_id, $title );
		if ( is_wp_error( $attachment_id ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return 0;
		}
		// Only keep real images.
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			wp_delete_attachment( $attachment_id, true );
			return 0;
		}
		update_post_meta( $attachment_id, '_hdgm_source_image_url', $url );
		return (int) $attachment_id;
	}
}
