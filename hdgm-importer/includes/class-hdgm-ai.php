<?php
/**
 * Optional AI enrichment (Gemini): summary, hashtags, SEO fields, image alt
 * text, category suggestion and format-issue detection.
 *
 * Guardrail: the AI never rewrites the article body. It only produces
 * metadata around the article and flags formatting problems for review.
 * Any AI failure returns WP_Error and the import continues without it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HDGM_AI {

	const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/';

	public static function enabled( $settings ) {
		return ! empty( $settings['ai_enabled'] ) && '' !== trim( (string) ( $settings['ai_api_key'] ?? '' ) );
	}

	/**
	 * One combined call per article. Returns associative array with any of:
	 * excerpt, seo_title, meta_description, tags[], alt_text,
	 * suggested_category, signature_lines[], format_issues[].
	 */
	public static function enrich( $settings, $title, $plain_text, $wp_category_paths ) {
		$payload = array(
			'title'       => $title,
			'text'        => mb_substr( $plain_text, 0, 12000 ),
			'categories'  => array_values( $wp_category_paths ),
			'want'        => array(
				'summary'  => ! empty( $settings['ai_summary'] ),
				'tags'     => ! empty( $settings['ai_tags'] ),
				'seo'      => ! empty( $settings['ai_seo'] ),
				'alt'      => ! empty( $settings['ai_alt'] ),
				'category' => ! empty( $settings['ai_category'] ),
				'format'   => ! empty( $settings['ai_format'] ),
			),
		);

		/**
		 * Filter: return an array to supply AI enrichment without calling
		 * Gemini (used by tests and alternative providers).
		 */
		$filtered = apply_filters( 'hdgm_ai_enrich', null, $payload, $settings );
		if ( is_array( $filtered ) ) {
			$result = self::sanitize_result( $filtered );
			if ( isset( $filtered['_usage'] ) ) {
				$result['_usage'] = $filtered['_usage'];
			}
			return $result;
		}

		if ( ! self::enabled( $settings ) ) {
			return new WP_Error( 'hdgm_ai_off', __( 'AI chưa bật hoặc chưa có API key.', 'hdgm-importer' ) );
		}

		$prompt   = self::build_prompt( $payload );
		$response = null;
		$model    = '';
		$code     = 0;
		foreach ( self::models( $settings ) as $model ) {
			$url = self::ENDPOINT . rawurlencode( $model ) . ':generateContent';
			for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
				$response = wp_remote_post(
					$url,
					array(
						'timeout' => 60,
						'headers' => array(
							'Content-Type'   => 'application/json',
							'x-goog-api-key' => trim( (string) $settings['ai_api_key'] ),
						),
						'body'    => wp_json_encode(
							array(
								'contents'         => array(
									array( 'parts' => array( array( 'text' => $prompt ) ) ),
								),
								'generationConfig' => array(
									'temperature'      => 0.3,
									'responseMimeType' => 'application/json',
								),
							)
						),
					)
				);
				$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
				if ( 200 === $code ) {
					break 2;
				}
				if ( in_array( $code, array( 429, 503 ), true ) && $attempt < 3 ) {
					sleep( 2 * $attempt );
					continue;
				}
				break;
			}
			if ( ! in_array( $code, array( 429, 503 ), true ) ) {
				break;
			}
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code ) {
			$message = $data['error']['message'] ?? sprintf( 'HTTP %d', $code );
			return new WP_Error( 'hdgm_ai_http', sprintf( 'Gemini: %s', $message ) );
		}
		$text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
		$json = json_decode( $text, true );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'hdgm_ai_parse', __( 'AI trả về dữ liệu không đọc được.', 'hdgm-importer' ) );
		}
		$result           = self::sanitize_result( $json );
		$result['_usage'] = array(
			'model'  => $model,
			'tokens' => (int) ( $data['usageMetadata']['totalTokenCount'] ?? 0 ),
		);
		return $result;
	}


	/** Models this key may use (ListModels), configured first, Flash before Pro. */
	public static function models( $settings ) {
		$configured = sanitize_text_field( $settings['ai_model'] ?? 'gemini-2.5-flash' );
		$cached     = get_transient( 'hdgm_ai_models' );
		if ( is_array( $cached ) && $cached ) {
			$models = $cached;
		} else {
			$models   = array();
			$response = wp_remote_get(
				'https://generativelanguage.googleapis.com/v1beta/models?pageSize=100',
				array(
					'timeout' => 20,
					'headers' => array( 'x-goog-api-key' => trim( (string) $settings['ai_api_key'] ) ),
				)
			);
			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$data = json_decode( wp_remote_retrieve_body( $response ), true );
				foreach ( (array) ( $data['models'] ?? array() ) as $model ) {
					$name = str_replace( 'models/', '', (string) ( $model['name'] ?? '' ) );
					if ( $name && in_array( 'generateContent', (array) ( $model['supportedGenerationMethods'] ?? array() ), true )
						&& false !== strpos( $name, 'gemini' ) && false === strpos( $name, 'embedding' ) ) {
						$models[] = $name;
					}
				}
			}
			if ( ! $models ) {
				$models = array( 'gemini-2.5-flash', 'gemini-2.5-flash-lite', 'gemini-2.0-flash', 'gemini-2.5-pro' );
			}
			usort(
				$models,
				static function ( $a, $b ) {
					$rank = static function ( $m ) {
						if ( false !== strpos( $m, 'flash-lite' ) ) {
							return 1;
						}
						return false !== strpos( $m, 'flash' ) ? 0 : 2;
					};
					return $rank( $a ) <=> $rank( $b );
				}
			);
			set_transient( 'hdgm_ai_models', $models, 12 * HOUR_IN_SECONDS );
		}
		return apply_filters( 'hdgm_ai_models', array_values( array_unique( array_merge( array( $configured ), $models ) ) ) );
	}

	/**
	 * Tiny live call to verify the saved key/model. Returns true or WP_Error.
	 */
	public static function test_key( $settings ) {
		if ( '' === trim( (string) ( $settings['ai_api_key'] ?? '' ) ) ) {
			return new WP_Error( 'hdgm_ai_no_key', __( 'Chưa nhập API key.', 'hdgm-importer' ) );
		}
		$model    = sanitize_text_field( $settings['ai_model'] ?? 'gemini-2.5-flash' );
		$response = wp_remote_post(
			self::ENDPOINT . rawurlencode( $model ) . ':generateContent',
			array(
				'timeout' => 30,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => trim( (string) $settings['ai_api_key'] ),
				),
				'body'    => wp_json_encode(
					array(
						'contents'         => array(
							array( 'parts' => array( array( 'text' => 'Trả lời đúng một từ: OK' ) ) ),
						),
						'generationConfig' => array( 'maxOutputTokens' => 10 ),
						)
					),
				)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return true;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return new WP_Error( 'hdgm_ai_http', sprintf( 'Gemini HTTP %d: %s', $code, $data['error']['message'] ?? '' ) );
	}

	private static function build_prompt( $payload ) {
		$want = $payload['want'];
		$asks = array();
		if ( $want['summary'] ) {
			$asks[] = '"excerpt": tóm tắt bài 2-3 câu tiếng Việt, trung thành nội dung, không thêm ý mới';
		}
		if ( $want['tags'] ) {
			$asks[] = '"tags": mảng 3-6 hashtag tiếng Việt ngắn gọn, không dấu #, bám sát chủ đề bài';
		}
		if ( $want['seo'] ) {
			$asks[] = '"seo_title": tiêu đề SEO tối đa 60 ký tự; "meta_description": mô tả tối đa 155 ký tự';
		}
		if ( $want['alt'] ) {
			$asks[] = '"alt_text": mô tả ngắn cho hình đại diện của bài, tối đa 120 ký tự';
		}
		if ( $want['category'] && $payload['categories'] ) {
			$asks[] = '"suggested_category": chọn đúng một tên trong danh sách category sau, hoặc chuỗi rỗng nếu không hợp: '
				. implode( ' | ', array_slice( $payload['categories'], 0, 100 ) );
		}
		if ( $want['format'] ) {
			$asks[] = '"signature_lines": mảng các dòng nguyên văn trong bài là chữ ký tác giả/người chuyển ngữ/nguồn trích dẫn ở cuối bài (chép đúng từng chữ, không tự chế); "format_issues": mảng mô tả ngắn các lỗi định dạng thấy được (đoạn dính chùm, mất dấu, bảng vỡ...), rỗng nếu không có';
		}
		return "Bạn là trợ lý biên tập cho một trang tin Công giáo. Đọc bài viết dưới đây và trả về DUY NHẤT một JSON object với các trường:\n- "
			. implode( "\n- ", $asks )
			. "\nTuyệt đối không viết lại nội dung bài, không bịa thông tin ngoài bài.\n\nTiêu đề: "
			. $payload['title'] . "\n\nNội dung:\n" . $payload['text'];
	}

	private static function sanitize_result( $json ) {
		$out = array();
		foreach ( array( 'excerpt', 'seo_title', 'meta_description', 'alt_text', 'suggested_category' ) as $key ) {
			if ( ! empty( $json[ $key ] ) && is_string( $json[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( $json[ $key ] );
			}
		}
		foreach ( array( 'tags', 'signature_lines', 'format_issues' ) as $key ) {
			if ( ! empty( $json[ $key ] ) && is_array( $json[ $key ] ) ) {
				$out[ $key ] = array_values(
					array_filter(
						array_map(
							static function ( $v ) {
								return is_string( $v ) ? sanitize_text_field( $v ) : '';
							},
							$json[ $key ]
						)
					)
				);
			}
		}
		return $out;
	}
}
