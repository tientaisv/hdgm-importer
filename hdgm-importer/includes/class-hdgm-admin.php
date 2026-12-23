<?php
/**
 * Admin settings page: general settings, category mapping, hashtags, log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HDGM_Importer_Admin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function init() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_hdgm_importer_run', array( $this, 'handle_run' ) );
		add_action( 'admin_post_hdgm_importer_import_links', array( $this, 'handle_import_links' ) );
		add_action( 'admin_post_hdgm_importer_refresh_cats', array( $this, 'handle_refresh_cats' ) );
		add_action( 'admin_post_hdgm_importer_allow_reimport', array( $this, 'handle_allow_reimport' ) );
		add_action( 'admin_post_hdgm_importer_test_ai', array( $this, 'handle_test_ai' ) );
		add_action( 'admin_post_hdgm_importer_check_update', array( $this, 'handle_check_update' ) );
		add_action( 'admin_post_hdgm_importer_quick_link', array( $this, 'handle_quick_link' ) );
		add_action( 'admin_post_hdgm_importer_clean_newsletter', array( $this, 'handle_clean_newsletter' ) );
		add_action( 'admin_post_hdgm_importer_fix_sources', array( $this, 'handle_fix_sources' ) );
		add_action( 'admin_post_hdgm_importer_backfill_videos', array( $this, 'handle_backfill_videos' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'dashboard_widget' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( HDGM_IMPORTER_FILE ), array( $this, 'action_links' ) );
	}

	/** Select2 (bundled) for searchable multi-category pickers. */
	public function enqueue_assets( $hook ) {
		if ( 'index.php' !== $hook && 'toplevel_page_hdgm-importer' !== $hook ) {
			return;
		}
		$base = plugin_dir_url( HDGM_IMPORTER_FILE ) . 'assets/';
		wp_enqueue_style( 'hdgm-select2', $base . 'select2.min.css', array(), '4.1.0-rc.0' );
		wp_enqueue_script( 'hdgm-select2', $base . 'select2.min.js', array( 'jquery' ), '4.1.0-rc.0', true );
	}

	public function action_links( $links ) {
		$check_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=hdgm_importer_check_update' ),
			'hdgm_importer_check_update'
		);
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=hdgm-importer' ) ) . '">' . esc_html__( 'Cài đặt', 'hdgm-importer' ) . '</a>',
			'<a href="' . esc_url( $check_url ) . '">' . esc_html__( 'Kiểm tra cập nhật', 'hdgm-importer' ) . '</a>'
		);
		return $links;
	}

	public function menu() {
		add_menu_page(
			__( 'HDGM Importer', 'hdgm-importer' ),
			__( 'HDGM Importer', 'hdgm-importer' ),
			'manage_options',
			'hdgm-importer',
			array( $this, 'render_page' ),
			'dashicons-rss',
			81
		);
	}

	public function register_settings() {
		register_setting(
			'hdgm_importer',
			HDGM_IMPORTER_OPTION,
			array( 'sanitize_callback' => array( $this, 'sanitize_settings' ) )
		);
	}

	public function sanitize_settings( $input ) {
		$defaults = hdgm_importer_defaults();
		$input    = is_array( $input ) ? $input : array();
		$out      = $defaults;

		$out['post_status']   = isset( $input['post_status'] ) && 'publish' === $input['post_status'] ? 'publish' : 'draft';
		$out['per_run']       = max( 1, min( 50, absint( $input['per_run'] ?? $defaults['per_run'] ) ) );
		$intervals            = hdgm_importer_cron_intervals();
		$out['cron_interval'] = isset( $input['cron_interval'], $intervals[ $input['cron_interval'] ] ) ? $input['cron_interval'] : 'off';
		$out['author_id']     = absint( $input['author_id'] ?? 0 );
		$out['keep_date']     = empty( $input['keep_date'] ) ? 0 : 1;
		$out['intro_line']    = empty( $input['intro_line'] ) ? 0 : 1;
		$out['purge_cache']   = empty( $input['purge_cache'] ) ? 0 : 1;
		$out['source_credit'] = empty( $input['source_credit'] ) ? 0 : 1;
		$out['justify_content'] = empty( $input['justify_content'] ) ? 0 : 1;
		$out['featured_top']    = empty( $input['featured_top'] ) ? 0 : 1;
		$out['author_line']     = empty( $input['author_line'] ) ? 0 : 1;
		$out['tag_from_source'] = empty( $input['tag_from_source'] ) ? 0 : 1;
		$out['fixed_tags']    = sanitize_text_field( $input['fixed_tags'] ?? '' );
		$out['excluded_tags'] = sanitize_text_field( $input['excluded_tags'] ?? '' );
		$out['max_tags']      = max( 0, min( 50, absint( $input['max_tags'] ?? 0 ) ) );

		$out['ai_enabled']  = empty( $input['ai_enabled'] ) ? 0 : 1;
		$out['update_manifest_url'] = esc_url_raw( trim( (string) ( $input['update_manifest_url'] ?? '' ) ) );
		$out['ai_model']    = sanitize_text_field( $input['ai_model'] ?? $defaults['ai_model'] );
		foreach ( array( 'ai_summary', 'ai_tags', 'ai_seo', 'ai_alt', 'ai_category', 'ai_format' ) as $ai_key ) {
			$out[ $ai_key ] = empty( $input[ $ai_key ] ) ? 0 : 1;
		}
		// Blank key field keeps the saved key; explicit clear removes it.
		$saved              = get_option( HDGM_IMPORTER_OPTION, array() );
		$out['ai_api_key']  = ! empty( $input['ai_api_key_clear'] )
			? ''
			: ( '' !== trim( (string) ( $input['ai_api_key'] ?? '' ) )
				? sanitize_text_field( trim( (string) $input['ai_api_key'] ) )
				: (string) ( $saved['ai_api_key'] ?? '' ) );

		$map = array();
		if ( isset( $input['mappings'] ) && is_array( $input['mappings'] ) ) {
			// Current UI: one row per mapping the user explicitly created.
			foreach ( $input['mappings'] as $row ) {
				if ( ! is_array( $row ) || empty( $row['source_code'] ) ) {
					continue;
				}
				$code   = sanitize_key( $row['source_code'] );
				$wp_cat = $row['wp_cat'] ?? 'auto';
				$wp_cat = 'auto' === (string) $wp_cat ? 'auto' : absint( $wp_cat );
				if ( '' === $code || ( 'auto' !== $wp_cat && $wp_cat <= 0 ) ) {
					continue;
				}
				$map[ $code ] = array(
					'enabled' => 1,
					'wp_cat'  => $wp_cat,
					'name'    => sanitize_text_field( $row['source_name'] ?? $code ),
					'tags'    => sanitize_text_field( $row['tags'] ?? '' ),
				);
			}
		} else {
			// Legacy checkbox UI (kept so old saved forms still sanitize).
			foreach ( (array) ( $input['category_map'] ?? array() ) as $code => $row ) {
				$code = sanitize_key( $code );
				if ( '' === $code || ! is_array( $row ) ) {
					continue;
				}
				$wp_cat = $row['wp_cat'] ?? 'auto';
				$wp_cat = 'auto' === (string) $wp_cat ? 'auto' : absint( $wp_cat );
				$map[ $code ] = array(
					'enabled' => empty( $row['enabled'] ) ? 0 : 1,
					'wp_cat'  => $wp_cat,
					'name'    => sanitize_text_field( $row['name'] ?? $code ),
					'tags'    => sanitize_text_field( $row['tags'] ?? '' ),
				);
			}
		}
		$out['category_map'] = $map;
		return $out;
	}

	private function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền thực hiện thao tác này.', 'hdgm-importer' ) );
		}
	}


	/** Dashboard widget: paste article links and import without opening settings. */
	public function dashboard_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'hdgm_importer_quick_link',
			__( 'HDGM Importer — Lấy bài theo link', 'hdgm-importer' ),
			array( $this, 'render_dashboard_widget' )
		);
	}


	/** Parse "map,auto,12,34" picker value into import options. */
	private function parse_wp_cats( $raw ) {
		$ids  = array();
		$mode = '';
		$tokens = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		foreach ( $tokens as $token ) {
			$token = trim( $token );
			if ( 'map' === $token ) {
				$mode = '' === $mode ? 'map' : $mode;
			} elseif ( 'auto' === $token ) {
				$mode = 'auto';
			} elseif ( (int) $token > 0 ) {
				$ids[] = (int) $token;
			}
		}
		return array( 'wp_cats' => array_values( array_unique( $ids ) ), 'wp_cat' => 'auto' === $mode ? 'auto' : '' );
	}

	/**
	 * Searchable multi-category picker (Select2). Values: "map", "auto",
	 * or category IDs; specific categories replace map/auto and vice versa.
	 */
	private function render_multi_cat_picker( $field_name, $default_map = false, $required = false ) {
		$uid = 'hdgm-mc-' . wp_unique_id();
		?>
		<select id="<?php echo esc_attr( $uid ); ?>" class="hdgm-multi-cat" name="<?php echo esc_attr( $field_name ); ?>[]" multiple="multiple" style="width:100%">
			<option value="map" <?php selected( $default_map ); ?>><?php esc_html_e( 'Theo danh mục đã map', 'hdgm-importer' ); ?></option>
			<option value="auto"><?php esc_html_e( 'Tự tạo theo danh mục gốc của bài', 'hdgm-importer' ); ?></option>
			<?php foreach ( $this->wp_category_paths() as $term_id => $path ) : ?>
				<option value="<?php echo esc_attr( $term_id ); ?>"><?php echo esc_html( $path ); ?></option>
			<?php endforeach; ?>
		</select>
		<script>
		jQuery(function ($) {
			var $select = $('#<?php echo esc_js( $uid ); ?>');
			if (!$select.length) { return; }
			if ($.fn.select2) {
				$select.select2({
					width: '100%',
					placeholder: '<?php echo esc_js( __( 'Gõ để tìm và chọn category đích (chọn được nhiều)…', 'hdgm-importer' ) ); ?>',
					allowClear: true
				});
			}
			$select.on('change', function () {
				var values = $select.val() || [];
				var specific = values.filter(function (v) { return v !== 'map' && v !== 'auto'; });
				if (specific.length && values.length !== specific.length) {
					$select.val(specific).trigger('change.select2');
				} else if (values.indexOf('map') !== -1 && values.indexOf('auto') !== -1) {
					$select.val([values[values.length - 1]]).trigger('change.select2');
				}
			});
			<?php if ( $required ) : ?>
			$select.closest('form').on('submit', function (e) {
				if (!($select.val() || []).length) {
					e.preventDefault();
					alert('<?php echo esc_js( __( 'Hãy gõ tìm và chọn ít nhất một Category WordPress đích trước khi lấy bài.', 'hdgm-importer' ) ); ?>');
					$select.select2('open');
				}
			});
			<?php endif; ?>
		});
		</script>
		<?php
	}

	public function render_dashboard_widget() {
		$settings = hdgm_importer_settings();
		$result   = get_transient( 'hdgm_quick_result_' . get_current_user_id() );
		if ( is_array( $result ) ) {
			delete_transient( 'hdgm_quick_result_' . get_current_user_id() );
			foreach ( (array) $result['imported'] as $item ) {
				$cats = ! empty( $item['categories'] ) ? ' — ' . esc_html__( 'Danh mục:', 'hdgm-importer' ) . ' ' . esc_html( implode( ', ', (array) $item['categories'] ) ) : '';
				echo '<p style="color:#1a7f37">✓ ' . esc_html__( 'Đã lấy:', 'hdgm-importer' ) . ' <a href="' . esc_url( get_edit_post_link( $item['post_id'] ?? 0 ) ?: '#' ) . '">' . esc_html( $item['title'] ) . '</a>' . $cats . '</p>';
			}
			foreach ( (array) $result['errors'] as $error ) {
				echo '<p style="color:#b32d2e">✗ ' . esc_html( $error ) . '</p>';
			}
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="hdgm_importer_quick_link">
			<?php wp_nonce_field( 'hdgm_importer_quick_link' ); ?>
			<p>
				<textarea name="hdgm_quick_links" rows="3" class="widefat" placeholder="<?php esc_attr_e( 'Dán link bài hdgmvietnam.com hoặc vaticannews.va, mỗi dòng một link', 'hdgm-importer' ); ?>"></textarea>
			</p>
			<p>
				<strong><?php esc_html_e( 'Category WordPress đích (chọn được nhiều, bắt buộc)', 'hdgm-importer' ); ?></strong>
				<?php $this->render_multi_cat_picker( 'hdgm_quick_wp_cats', false, true ); ?>
				<span class="description"><?php esc_html_e( 'Gõ tìm và chọn từng category, bài sẽ vào tất cả category đã chọn; hoặc chọn "Theo danh mục đã map" / "Tự tạo theo danh mục gốc của bài".', 'hdgm-importer' ); ?></span>
			</p>
			<p>
				<label for="hdgm-quick-tags"><strong><?php esc_html_e( 'Hashtag bổ sung', 'hdgm-importer' ); ?></strong></label><br>
				<input type="text" id="hdgm-quick-tags" name="hdgm_quick_tags" class="widefat" placeholder="<?php esc_attr_e( 'vd: Tin Giáo Hội, HDGM (cách nhau dấu phẩy)', 'hdgm-importer' ); ?>">
			</p>
			<p>
				<select name="hdgm_quick_status">
					<option value=""><?php echo esc_html( sprintf( __( 'Theo cài đặt chung (%s)', 'hdgm-importer' ), 'publish' === $settings['post_status'] ? __( 'đăng thẳng', 'hdgm-importer' ) : __( 'nháp', 'hdgm-importer' ) ) ); ?></option>
					<option value="publish"><?php esc_html_e( 'Đăng thẳng', 'hdgm-importer' ); ?></option>
					<option value="draft"><?php esc_html_e( 'Lưu nháp', 'hdgm-importer' ); ?></option>
				</select>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Lấy bài ngay', 'hdgm-importer' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=hdgm-importer#tab-link' ) ); ?>"><?php esc_html_e( 'Tùy chọn thêm', 'hdgm-importer' ); ?></a>
			</p>
		</form>
		<?php
	}

	public function handle_quick_link() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền thực hiện thao tác này.', 'hdgm-importer' ) );
		}
		check_admin_referer( 'hdgm_importer_quick_link' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- links are validated per line in import_by_links().
		$links  = preg_split( '/\r\n|\r|\n/', (string) wp_unslash( $_POST['hdgm_quick_links'] ?? '' ) );
		$status = sanitize_key( wp_unslash( $_POST['hdgm_quick_status'] ?? '' ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- values validated in parse_wp_cats().
		$wp_cats_raw = isset( $_POST['hdgm_quick_wp_cats'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['hdgm_quick_wp_cats'] ) ) : array();
		if ( empty( $wp_cats_raw ) ) {
			set_transient(
				'hdgm_quick_result_' . get_current_user_id(),
				array(
					'imported' => array(),
					'errors'   => array( __( 'Chưa chọn Category WordPress đích. Hãy gõ tìm và chọn category trước khi lấy bài.', 'hdgm-importer' ) ),
				),
				5 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( admin_url( 'index.php#hdgm_importer_quick_link' ) );
			exit;
		}

		$cat_options = $this->parse_wp_cats( $wp_cats_raw );
		$result      = HDGM_Importer::instance()->import_by_links(
			array_filter( array_map( 'trim', (array) $links ) ),
			array(
				'post_status' => in_array( $status, array( 'publish', 'draft' ), true ) ? $status : '',
				'wp_cat'      => $cat_options['wp_cat'],
				'wp_cats'     => $cat_options['wp_cats'],
				'extra_tags'  => isset( $_POST['hdgm_quick_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['hdgm_quick_tags'] ) ) : '',
			)
		);
		set_transient( 'hdgm_quick_result_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'index.php#hdgm_importer_quick_link' ) );
		exit;
	}


	public function handle_clean_newsletter() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền thực hiện thao tác này.', 'hdgm-importer' ) );
		}
		check_admin_referer( 'hdgm_importer_clean_newsletter' );
		$cleaned = HDGM_Importer::instance()->clean_vatican_newsletter();
		set_transient( 'hdgm_clean_nl_' . get_current_user_id(), $cleaned, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_cleaned_nl=1#tab-log' ) );
		exit;
	}


	public function handle_fix_sources() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền thực hiện thao tác này.', 'hdgm-importer' ) );
		}
		check_admin_referer( 'hdgm_importer_fix_sources' );
		$changed = HDGM_Importer::instance()->fix_duplicate_sources();
		set_transient( 'hdgm_fix_src_' . get_current_user_id(), $changed, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_fixed_src=1#tab-log' ) );
		exit;
	}


	public function handle_backfill_videos() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền thực hiện thao tác này.', 'hdgm-importer' ) );
		}
		check_admin_referer( 'hdgm_importer_backfill_videos' );
		$changed = HDGM_Importer::instance()->backfill_vatican_videos();
		set_transient( 'hdgm_bf_video_' . get_current_user_id(), $changed, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_bf_video=1#tab-log' ) );
		exit;
	}

	public function handle_run() {
		$this->guard();
		check_admin_referer( 'hdgm_importer_run' );
		HDGM_Importer::instance()->run( 'manual' );
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_ran=1' ) );
		exit;
	}

	public function handle_import_links() {
		$this->guard();
		check_admin_referer( 'hdgm_importer_import_links' );
		$raw   = isset( $_POST['hdgm_links'] ) ? sanitize_textarea_field( wp_unslash( $_POST['hdgm_links'] ) ) : '';
		$links = preg_split( '/\s+/u', trim( $raw ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- values validated in parse_wp_cats().
		$cat_options = $this->parse_wp_cats( isset( $_POST['hdgm_link_wp_cats'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['hdgm_link_wp_cats'] ) ) : array( 'map' ) );
		$status      = isset( $_POST['hdgm_link_status'] ) ? sanitize_key( wp_unslash( $_POST['hdgm_link_status'] ) ) : '';
		HDGM_Importer::instance()->import_by_links(
			$links,
			array(
				'wp_cat'          => $cat_options['wp_cat'],
				'wp_cats'         => $cat_options['wp_cats'],
				'extra_tags'      => isset( $_POST['hdgm_link_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['hdgm_link_tags'] ) ) : '',
				'post_status'     => in_array( $status, array( 'draft', 'publish' ), true ) ? $status : '',
				'update_existing' => ! empty( $_POST['hdgm_link_update'] ),
			)
		);
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_ran=1' ) );
		exit;
	}

	public function handle_test_ai() {
		$this->guard();
		check_admin_referer( 'hdgm_importer_test_ai' );
		$result = HDGM_AI::test_key( hdgm_importer_settings() );
		$notice = is_wp_error( $result ) ? $result->get_error_message() : __( 'Key Gemini hoạt động tốt.', 'hdgm-importer' );
		set_transient( 'hdgm_ai_test_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_ai_test=1' ) );
		exit;
	}

	public function handle_check_update() {
		$this->guard();
		check_admin_referer( 'hdgm_importer_check_update' );
		delete_transient( HDGM_Updater::CACHE_KEY );
		$manifest = HDGM_Updater::manifest( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$notice = $manifest
			? sprintf(
				/* translators: 1: latest version, 2: installed version */
				__( 'Bản mới nhất trên máy chủ cập nhật: %1$s (đang dùng %2$s). Nếu có bản mới, vào Bảng tin > Cập nhật để cập nhật.', 'hdgm-importer' ),
				$manifest['version'],
				HDGM_IMPORTER_VERSION
			)
			: __( 'Không đọc được máy chủ cập nhật, thử lại sau.', 'hdgm-importer' );
		set_transient( 'hdgm_ai_test_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_ai_test=1' ) );
		exit;
	}

	public function handle_refresh_cats() {
		$this->guard();
		check_admin_referer( 'hdgm_importer_refresh_cats' );
		delete_transient( HDGM_API::CATS_TRANSIENT );
		HDGM_API::categories( true );
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_cats=1' ) );
		exit;
	}

	public function handle_allow_reimport() {
		global $wpdb;
		$this->guard();
		check_admin_referer( 'hdgm_importer_allow_reimport' );
		$id = absint( $_POST['imported_id'] ?? 0 );
		if ( $id ) {
			$wpdb->delete( hdgm_importer_table(), array( 'id' => $id ), array( '%d' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=hdgm-importer&hdgm_reimport=1' ) );
		exit;
	}

	/**
	 * WordPress categories as searchable "Parent › Child" paths keyed by term ID.
	 * Paths disambiguate same-named categories under different parents.
	 */
	private function wp_category_paths() {
		$cats  = get_categories( array( 'hide_empty' => false ) );
		$by_id = array();
		foreach ( $cats as $cat ) {
			$by_id[ (int) $cat->term_id ] = $cat;
		}
		$paths = array();
		foreach ( $cats as $cat ) {
			$names   = array( $cat->name );
			$parent  = (int) $cat->parent;
			$guard   = 0;
			while ( $parent && isset( $by_id[ $parent ] ) && $guard++ < 20 ) {
				array_unshift( $names, $by_id[ $parent ]->name );
				$parent = (int) $by_id[ $parent ]->parent;
			}
			$paths[ (int) $cat->term_id ] = implode( ' › ', $names );
		}
		// Same full path twice (should not happen, but stay unambiguous).
		$counts = array_count_values( $paths );
		foreach ( $paths as $id => $path ) {
			if ( $counts[ $path ] > 1 ) {
				$paths[ $id ] = $path . ' (#' . $id . ')';
			}
		}
		asort( $paths );
		return $paths;
	}

	/**
	 * One mapping row: source category (search) -> WP category (search) -> hashtags.
	 * $index is a placeholder replaced by JS for template rows.
	 */
	private function mapping_row_html( $index, $row, $source_label, $wp_cats ) {
		$base           = HDGM_IMPORTER_OPTION . '[mappings][' . $index . ']';
		$current_target = (string) ( $row['wp_cat'] ?? 'auto' );
		if ( 'auto' !== $current_target && ! isset( $wp_cats[ (int) $current_target ] ) ) {
			$current_target = 'auto';
		}
		$target_label = 'auto' === $current_target
			? __( 'Tự tạo trùng tên', 'hdgm-importer' )
			: $wp_cats[ (int) $current_target ];
		ob_start();
		?>
		<tr class="hdgm-mapping-row">
			<td>
				<input type="text" class="hdgm-source-search" style="width:100%" list="hdgm-source-categories"
					value="<?php echo esc_attr( $source_label ); ?>"
					placeholder="<?php esc_attr_e( 'Gõ để tìm danh mục HDGM…', 'hdgm-importer' ); ?>" autocomplete="off">
				<input type="hidden" class="hdgm-source-code" name="<?php echo esc_attr( $base ); ?>[source_code]" value="<?php echo esc_attr( $row['source_code'] ?? '' ); ?>">
				<input type="hidden" class="hdgm-source-name" name="<?php echo esc_attr( $base ); ?>[source_name]" value="<?php echo esc_attr( $row['name'] ?? '' ); ?>">
			</td>
			<td style="text-align:center;font-size:18px">→</td>
			<td>
				<input type="text" class="hdgm-cat-search" style="width:100%" list="hdgm-wp-categories"
					value="<?php echo esc_attr( $target_label ); ?>"
					placeholder="<?php esc_attr_e( 'Gõ để tìm category…', 'hdgm-importer' ); ?>" autocomplete="off">
				<input type="hidden" class="hdgm-cat-value" name="<?php echo esc_attr( $base ); ?>[wp_cat]" value="<?php echo esc_attr( $current_target ); ?>">
			</td>
			<td><input type="text" style="width:100%" name="<?php echo esc_attr( $base ); ?>[tags]" value="<?php echo esc_attr( $row['tags'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'vd: Lời Chúa, Suy Niệm', 'hdgm-importer' ); ?>"></td>
			<td><button type="button" class="button hdgm-remove-row" title="<?php esc_attr_e( 'Xóa dòng này', 'hdgm-importer' ); ?>">✕</button></td>
		</tr>
		<?php
		return ob_get_clean();
	}

	public function render_page() {
		$this->guard();
		$settings   = hdgm_importer_settings();
		$categories = HDGM_API::categories();
		$wp_cats    = $this->wp_category_paths();
		$last_run   = get_option( HDGM_IMPORTER_LOG_OPTION, array() );
		$next_cron  = wp_next_scheduled( HDGM_IMPORTER_CRON_HOOK );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'HDGM Importer', 'hdgm-importer' ); ?></h1>
			<p><?php esc_html_e( 'Tự động lấy bài viết từ hdgmvietnam.com theo danh mục đã chọn. Bài đã lấy sẽ không lấy lại.', 'hdgm-importer' ); ?></p>

			<?php if ( isset( $_GET['hdgm_ran'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$ran_imported = count( $last_run['imported'] ?? array() );
				$ran_errors   = count( $last_run['errors'] ?? array() );
				$ran_class    = $ran_errors ? 'notice-warning' : ( $ran_imported ? 'notice-success' : 'notice-info' );
				?>
				<div class="notice <?php echo esc_attr( $ran_class ); ?>"><p>
				<?php
				printf(
					/* translators: 1: imported, 2: skipped, 3: errors */
					esc_html__( 'Lượt chạy xong: nhập %1$d bài, bỏ qua %2$d bài đã có, %3$d lỗi. Chi tiết từng bước ở tab Chạy tay & Nhật ký.', 'hdgm-importer' ),
					$ran_imported,
					(int) ( $last_run['skipped'] ?? 0 ),
					$ran_errors
				);
				if ( ! $ran_imported && ! $ran_errors ) {
					echo ' ' . esc_html__( 'Không nhập bài nào vì không có bài mới (xem dòng nhật ký theo từng danh mục).', 'hdgm-importer' );
				}
				?>
				</p></div>
			<?php endif; ?>

			<h2 class="nav-tab-wrapper hdgm-tabs">
				<a href="#tab-general" class="nav-tab" data-tab="general"><?php esc_html_e( 'Cài đặt chung', 'hdgm-importer' ); ?></a>
				<a href="#tab-mapping" class="nav-tab" data-tab="mapping"><?php esc_html_e( 'Danh mục & Hashtag', 'hdgm-importer' ); ?></a>
				<a href="#tab-ai" class="nav-tab" data-tab="ai"><?php esc_html_e( 'AI & Cập nhật', 'hdgm-importer' ); ?></a>
				<a href="#tab-link" class="nav-tab" data-tab="link"><?php esc_html_e( 'Lấy theo link', 'hdgm-importer' ); ?></a>
				<a href="#tab-log" class="nav-tab" data-tab="log"><?php esc_html_e( 'Chạy tay & Nhật ký', 'hdgm-importer' ); ?></a>
			</h2>
			<style>.hdgm-tab-panel{display:none}.hdgm-tab-panel.active{display:block}.hdgm-tabs{margin-bottom:1em}</style>

			<form method="post" action="options.php">
				<?php settings_fields( 'hdgm_importer' ); ?>

				<div class="hdgm-tab-panel" data-panel="general">
				<h2><?php esc_html_e( 'Cài đặt chung', 'hdgm-importer' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Trạng thái bài khi nhập', 'hdgm-importer' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[post_status]" value="draft" <?php checked( $settings['post_status'], 'draft' ); ?>> <?php esc_html_e( 'Nháp (chờ duyệt)', 'hdgm-importer' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[post_status]" value="publish" <?php checked( $settings['post_status'], 'publish' ); ?>> <?php esc_html_e( 'Đăng thẳng (public)', 'hdgm-importer' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hdgm-per-run"><?php esc_html_e( 'Số bài mỗi lần lấy', 'hdgm-importer' ); ?></label></th>
						<td>
							<input type="number" id="hdgm-per-run" min="1" max="50" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[per_run]" value="<?php echo esc_attr( $settings['per_run'] ); ?>">
							<p class="description"><?php esc_html_e( 'Số bài mới tối đa nhập trong một lượt chạy, chia đều giữa các danh mục đã bật.', 'hdgm-importer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hdgm-cron"><?php esc_html_e( 'Cron tự động', 'hdgm-importer' ); ?></label></th>
						<td>
							<select id="hdgm-cron" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[cron_interval]">
								<?php foreach ( hdgm_importer_cron_intervals() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['cron_interval'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( $next_cron ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: next run time */
										esc_html__( 'Lượt chạy tiếp theo: %s', 'hdgm-importer' ),
										esc_html( wp_date( 'd/m/Y H:i', $next_cron ) )
									);
									?>
								</p>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Lưu ý: cron của WordPress chạy khi có người truy cập site. Site ít khách nên gắn cron thật từ server gọi wp-cron.php.', 'hdgm-importer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hdgm-author"><?php esc_html_e( 'Tác giả bài nhập', 'hdgm-importer' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'id'                => 'hdgm-author',
									'name'              => HDGM_IMPORTER_OPTION . '[author_id]',
									'selected'          => (int) $settings['author_id'],
									'show_option_none'  => __( 'Người chạy lượt lấy bài', 'hdgm-importer' ),
									'option_none_value' => 0,
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Tùy chọn khác', 'hdgm-importer' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[keep_date]" value="1" <?php checked( $settings['keep_date'], 1 ); ?>> <?php esc_html_e( 'Giữ ngày đăng gốc của bài (tắt = dùng ngày giờ lúc lấy/đăng bài trên site này)', 'hdgm-importer' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[source_credit]" value="1" <?php checked( $settings['source_credit'], 1 ); ?>> <?php esc_html_e( 'Ghi nguồn + link bài gốc ở cuối bài', 'hdgm-importer' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[intro_line]" value="1" <?php checked( $settings['intro_line'], 1 ); ?>> <?php esc_html_e( 'Lấy đoạn giới thiệu in nghiêng ở đầu bài', 'hdgm-importer' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[purge_cache]" value="1" <?php checked( $settings['purge_cache'], 1 ); ?>> <?php esc_html_e( 'Xóa cache trang chủ + bài viết sau khi đăng (WP Rocket / Redis)', 'hdgm-importer' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[justify_content]" value="1" <?php checked( $settings['justify_content'], 1 ); ?>> <?php esc_html_e( 'Canh đều hai lề trái phải cho nội dung', 'hdgm-importer' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[featured_top]" value="1" <?php checked( $settings['featured_top'], 1 ); ?>> <?php esc_html_e( 'Chèn hình đại diện lên đầu nội dung', 'hdgm-importer' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[author_line]" value="1" <?php checked( $settings['author_line'], 1 ); ?>> <?php esc_html_e( 'Ghi tác giả / người chuyển ngữ ở cuối bài (canh phải)', 'hdgm-importer' ); ?></label>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Lưu cài đặt', 'hdgm-importer' ) ); ?>
				</div>
				<div class="hdgm-tab-panel" data-panel="ai">
							<h2><?php esc_html_e( 'AI hỗ trợ (Gemini)', 'hdgm-importer' ); ?></h2>
			<p class="description"><?php esc_html_e( 'AI chỉ sinh phần phụ trợ quanh bài (tóm tắt, hashtag, SEO, alt ảnh, gợi ý category, phát hiện lỗi định dạng), không viết lại nội dung gốc. Lỗi AI không chặn việc lấy bài.', 'hdgm-importer' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Bật AI', 'hdgm-importer' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[ai_enabled]" value="1" <?php checked( $settings['ai_enabled'], 1 ); ?>> <?php esc_html_e( 'Dùng AI khi lấy bài', 'hdgm-importer' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="hdgm-ai-key"><?php esc_html_e( 'Gemini API key', 'hdgm-importer' ); ?></label></th>
					<td>
						<input type="password" id="hdgm-ai-key" class="regular-text" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[ai_api_key]" value="" autocomplete="off"
							placeholder="<?php echo '' !== $settings['ai_api_key'] ? esc_attr__( 'Đã lưu key — để trống để giữ nguyên', 'hdgm-importer' ) : esc_attr__( 'Dán API key vào đây', 'hdgm-importer' ); ?>">
						<?php if ( '' !== $settings['ai_api_key'] ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[ai_api_key_clear]" value="1"> <?php esc_html_e( 'Xóa key đã lưu', 'hdgm-importer' ); ?></label>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Lấy key miễn phí tại aistudio.google.com/app/apikey. Key chỉ lưu trên site này.', 'hdgm-importer' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hdgm-ai-model"><?php esc_html_e( 'Model', 'hdgm-importer' ); ?></label></th>
					<td><input type="text" id="hdgm-ai-model" class="regular-text" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[ai_model]" value="<?php echo esc_attr( $settings['ai_model'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="hdgm-update-url"><?php esc_html_e( 'URL kiểm tra cập nhật (OTA)', 'hdgm-importer' ); ?></label></th>
					<td>
						<input type="url" id="hdgm-update-url" class="large-text" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[update_manifest_url]" value="<?php echo esc_attr( $settings['update_manifest_url'] ); ?>" placeholder="<?php echo esc_attr( HDGM_Updater::DEFAULT_MANIFEST ); ?>">
						<p class="description"><?php esc_html_e( 'Để trống để dùng máy chủ cập nhật mặc định. Bản mới sẽ hiện trong mục Cập nhật của WordPress, bấm cập nhật một chạm, không cần xóa cài lại.', 'hdgm-importer' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Tính năng AI', 'hdgm-importer' ); ?></th>
					<td>
						<?php
						$ai_features = array(
							'ai_summary'  => __( 'Tóm tắt bài làm excerpt', 'hdgm-importer' ),
							'ai_tags'     => __( 'Gợi ý hashtag theo nội dung', 'hdgm-importer' ),
							'ai_seo'      => __( 'Tiêu đề SEO + mô tả meta (Yoast/RankMath)', 'hdgm-importer' ),
							'ai_alt'      => __( 'Alt text cho hình đại diện', 'hdgm-importer' ),
							'ai_category' => __( 'Gợi ý category đích khi chưa map', 'hdgm-importer' ),
							'ai_format'   => __( 'Nhận diện chữ ký/chuyển ngữ + báo lỗi định dạng', 'hdgm-importer' ),
						);
						foreach ( $ai_features as $ai_key => $ai_label ) :
							?>
							<label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[<?php echo esc_attr( $ai_key ); ?>]" value="1" <?php checked( $settings[ $ai_key ], 1 ); ?>> <?php echo esc_html( $ai_label ); ?></label><br>
						<?php endforeach; ?>
					</td>
				</tr>
			</table>

				<?php submit_button( __( 'Lưu cài đặt', 'hdgm-importer' ) ); ?>
				</div>
				<div class="hdgm-tab-panel" data-panel="mapping">
<h2><?php esc_html_e( 'Hashtag', 'hdgm-importer' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Hashtag từ bài gốc', 'hdgm-importer' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[tag_from_source]" value="1" <?php checked( $settings['tag_from_source'], 1 ); ?>> <?php esc_html_e( 'Lấy hashtag có sẵn của bài gốc', 'hdgm-importer' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="hdgm-fixed-tags"><?php esc_html_e( 'Hashtag cố định', 'hdgm-importer' ); ?></label></th>
						<td>
							<input type="text" id="hdgm-fixed-tags" class="regular-text" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[fixed_tags]" value="<?php echo esc_attr( $settings['fixed_tags'] ); ?>" placeholder="HDGM, Giáo Hội Việt Nam">
							<p class="description"><?php esc_html_e( 'Thêm vào mọi bài nhập, cách nhau dấu phẩy.', 'hdgm-importer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hdgm-excluded-tags"><?php esc_html_e( 'Hashtag loại trừ', 'hdgm-importer' ); ?></label></th>
						<td><input type="text" id="hdgm-excluded-tags" class="regular-text" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[excluded_tags]" value="<?php echo esc_attr( $settings['excluded_tags'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="hdgm-max-tags"><?php esc_html_e( 'Số hashtag tối đa mỗi bài', 'hdgm-importer' ); ?></label></th>
						<td><input type="number" id="hdgm-max-tags" min="0" max="50" name="<?php echo esc_attr( HDGM_IMPORTER_OPTION ); ?>[max_tags]" value="<?php echo esc_attr( $settings['max_tags'] ); ?>"> <span class="description"><?php esc_html_e( '0 = không giới hạn', 'hdgm-importer' ); ?></span></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Danh mục lấy bài', 'hdgm-importer' ); ?></h2>
				<?php if ( is_wp_error( $categories ) ) : ?>
					<div class="notice notice-error"><p>
						<?php
						printf(
							/* translators: %s: error message */
							esc_html__( 'Không load được danh mục từ hdgmvietnam.com: %s', 'hdgm-importer' ),
							esc_html( $categories->get_error_message() )
						);
						?>
					</p></div>
				<?php else : ?>
					<?php
					$source_by_code = array();
					foreach ( $categories as $cat ) {
						$source_by_code[ $cat['code'] ] = $cat;
					}
					$mappings = array();
					foreach ( (array) $settings['category_map'] as $code => $row ) {
						if ( ! empty( $row['enabled'] ) ) {
							$row['source_code'] = $code;
							$mappings[]         = $row;
						}
					}
					?>
					<p class="description"><?php esc_html_e( 'Thêm từng dòng: chọn danh mục HDGM muốn lấy, chọn category WordPress đích, hashtag riêng nếu muốn. Cả hai ô đều gõ để tìm.', 'hdgm-importer' ); ?></p>
					<datalist id="hdgm-source-categories">
						<?php foreach ( $categories as $cat ) : ?>
							<option value="<?php echo esc_attr( $cat['path'] ); ?>" data-code="<?php echo esc_attr( $cat['code'] ); ?>" data-name="<?php echo esc_attr( $cat['name'] ); ?>"></option>
						<?php endforeach; ?>
					</datalist>
					<datalist id="hdgm-wp-categories">
						<option value="<?php esc_attr_e( 'Tự tạo trùng tên', 'hdgm-importer' ); ?>" data-value="auto"></option>
						<?php foreach ( $wp_cats as $term_id => $path ) : ?>
							<option value="<?php echo esc_attr( $path ); ?>" data-value="<?php echo esc_attr( $term_id ); ?>"></option>
						<?php endforeach; ?>
					</datalist>
					<table class="widefat striped" id="hdgm-mappings">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Danh mục HDGM muốn lấy', 'hdgm-importer' ); ?></th>
								<th style="width:36px"></th>
								<th><?php esc_html_e( 'Category WordPress đích', 'hdgm-importer' ); ?></th>
								<th style="width:240px"><?php esc_html_e( 'Hashtag riêng', 'hdgm-importer' ); ?></th>
								<th style="width:48px"></th>
							</tr>
						</thead>
						<tbody id="hdgm-mapping-rows">
						<?php if ( empty( $mappings ) ) : ?>
							<tr id="hdgm-no-mappings"><td colspan="5"><em><?php esc_html_e( 'Chưa có dòng nào. Bấm "Thêm danh mục" để tạo dòng đầu tiên.', 'hdgm-importer' ); ?></em></td></tr>
						<?php endif; ?>
						<?php foreach ( $mappings as $i => $row ) : ?>
							<?php
							$label = $source_by_code[ $row['source_code'] ]['path'] ?? ( $row['name'] ?? $row['source_code'] );
							echo $this->mapping_row_html( $i, $row, $label, $wp_cats ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
							?>
						<?php endforeach; ?>
						</tbody>
					</table>
					<template id="hdgm-mapping-template">
						<?php echo $this->mapping_row_html( '__INDEX__', array( 'source_code' => '', 'name' => '', 'wp_cat' => 'auto', 'tags' => '' ), '', $wp_cats ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?>
					</template>
					<p><button type="button" class="button" id="hdgm-add-row">+ <?php esc_html_e( 'Thêm danh mục', 'hdgm-importer' ); ?></button></p>
				<?php endif; ?>

				<?php submit_button( __( 'Lưu cài đặt', 'hdgm-importer' ) ); ?>
				</div>
			</form>

			<div class="hdgm-tab-panel" data-panel="ai">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:1em 0;">
				<input type="hidden" name="action" value="hdgm_importer_test_ai">
				<?php wp_nonce_field( 'hdgm_importer_test_ai' ); ?>
				<?php submit_button( __( 'Kiểm tra key Gemini', 'hdgm-importer' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:1em 0;">
				<input type="hidden" name="action" value="hdgm_importer_check_update">
				<?php wp_nonce_field( 'hdgm_importer_check_update' ); ?>
				<?php submit_button( __( 'Kiểm tra cập nhật ngay', 'hdgm-importer' ), 'secondary', 'submit', false ); ?>
			</form>

			</div>
			<div class="hdgm-tab-panel" data-panel="link">
			<h2><?php esc_html_e( 'Lấy bài theo link nguồn', 'hdgm-importer' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Dán link bài viết hdgmvietnam.com (mỗi link một dòng, tối đa 20 link). Bài đã lấy sẽ bỏ qua, trừ khi tick cập nhật bài cũ.', 'hdgm-importer' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="hdgm_importer_import_links">
				<?php wp_nonce_field( 'hdgm_importer_import_links' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hdgm-links"><?php esc_html_e( 'Link bài viết', 'hdgm-importer' ); ?></label></th>
						<td><textarea id="hdgm-links" name="hdgm_links" rows="4" class="large-text" placeholder="https://hdgmvietnam.com/chi-tiet/ten-bai-viet"></textarea></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Category WordPress đích (chọn được nhiều)', 'hdgm-importer' ); ?></th>
						<td>
							<?php $this->render_multi_cat_picker( 'hdgm_link_wp_cats', true, false ); ?>
							<span class="description"><?php esc_html_e( 'Mặc định theo danh mục đã map. Gõ tìm và chọn nhiều category thì bài vào tất cả các category đó.', 'hdgm-importer' ); ?></span>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hdgm-link-tags"><?php esc_html_e( 'Hashtag bổ sung', 'hdgm-importer' ); ?></label></th>
						<td><input type="text" id="hdgm-link-tags" class="regular-text" name="hdgm_link_tags" placeholder="<?php esc_attr_e( 'vd: Tin Giáo Hội, HDGM', 'hdgm-importer' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="hdgm-link-status"><?php esc_html_e( 'Trạng thái bài', 'hdgm-importer' ); ?></label></th>
						<td>
							<select id="hdgm-link-status" name="hdgm_link_status">
								<option value=""><?php esc_html_e( 'Theo cài đặt chung', 'hdgm-importer' ); ?></option>
								<option value="draft"><?php esc_html_e( 'Nháp (chờ duyệt)', 'hdgm-importer' ); ?></option>
								<option value="publish"><?php esc_html_e( 'Đăng thẳng (public)', 'hdgm-importer' ); ?></option>
							</select>
							<br><label><input type="checkbox" name="hdgm_link_update" value="1"> <?php esc_html_e( 'Bài đã lấy rồi thì cập nhật nội dung bài cũ thay vì bỏ qua', 'hdgm-importer' ); ?></label>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Lấy bài theo link', 'hdgm-importer' ), 'primary', 'submit', false ); ?>
			</form>

			</div>
			<div class="hdgm-tab-panel" data-panel="log">
			<h2><?php esc_html_e( 'Chạy tay & nhật ký', 'hdgm-importer' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<input type="hidden" name="action" value="hdgm_importer_run">
				<?php wp_nonce_field( 'hdgm_importer_run' ); ?>
				<?php submit_button( __( 'Chạy lấy bài ngay', 'hdgm-importer' ), 'primary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<input type="hidden" name="action" value="hdgm_importer_refresh_cats">
				<?php wp_nonce_field( 'hdgm_importer_refresh_cats' ); ?>
				<?php submit_button( __( 'Làm mới danh mục', 'hdgm-importer' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block" onsubmit="return confirm('<?php echo esc_js( __( 'Gỡ dòng mời đăng ký newsletter khỏi mọi bài Vatican News đã đăng? Bản cũ khôi phục được trong Revisions.', 'hdgm-importer' ) ); ?>')">
				<input type="hidden" name="action" value="hdgm_importer_clean_newsletter">
				<?php wp_nonce_field( 'hdgm_importer_clean_newsletter' ); ?>
				<?php submit_button( __( 'Dọn dòng newsletter Vatican', 'hdgm-importer' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block" onsubmit="return confirm('<?php echo esc_js( __( 'Chuẩn hóa nguồn của mọi bài đã lấy: bài Vatican News ghi nguồn Vatican News, bài HDGM ghi nguồn Hội Đồng Giám Mục Việt Nam, gỡ dòng nguồn trùng trong thân bài?', 'hdgm-importer' ) ); ?>')">
				<input type="hidden" name="action" value="hdgm_importer_fix_sources">
				<?php wp_nonce_field( 'hdgm_importer_fix_sources' ); ?>
				<?php submit_button( __( 'Chuẩn hóa nguồn bài đã lấy', 'hdgm-importer' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block" onsubmit="return confirm('<?php echo esc_js( __( 'Quét các bài Vatican News đã đăng và bổ sung video đầu bài còn thiếu?', 'hdgm-importer' ) ); ?>')">
				<input type="hidden" name="action" value="hdgm_importer_backfill_videos">
				<?php wp_nonce_field( 'hdgm_importer_backfill_videos' ); ?>
				<?php submit_button( __( 'Bổ sung video Vatican còn thiếu', 'hdgm-importer' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php if ( isset( $_GET['hdgm_bf_video'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$bf_video = (int) get_transient( 'hdgm_bf_video_' . get_current_user_id() );
				delete_transient( 'hdgm_bf_video_' . get_current_user_id() );
				?>
				<div class="notice notice-success"><p><?php echo esc_html( sprintf( __( 'Đã bổ sung video cho %d bài Vatican News.', 'hdgm-importer' ), $bf_video ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['hdgm_fixed_src'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$fixed_src = (int) get_transient( 'hdgm_fix_src_' . get_current_user_id() );
				delete_transient( 'hdgm_fix_src_' . get_current_user_id() );
				?>
				<div class="notice notice-success"><p><?php echo esc_html( sprintf( __( 'Đã chuẩn hóa nguồn cho %d bài.', 'hdgm-importer' ), $fixed_src ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['hdgm_cleaned_nl'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$cleaned_nl = (int) get_transient( 'hdgm_clean_nl_' . get_current_user_id() );
				delete_transient( 'hdgm_clean_nl_' . get_current_user_id() );
				?>
				<div class="notice notice-success"><p><?php echo esc_html( sprintf( __( 'Đã gỡ dòng newsletter khỏi %d bài Vatican News.', 'hdgm-importer' ), $cleaned_nl ) ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! empty( $last_run ) ) : ?>
				<p>
					<strong><?php esc_html_e( 'Lượt chạy gần nhất:', 'hdgm-importer' ); ?></strong>
					<?php echo esc_html( $last_run['time'] ?? '' ); ?>
					(<?php echo esc_html( 'link' === ( $last_run['trigger'] ?? '' ) ? __( 'theo link', 'hdgm-importer' ) : ( 'manual' === ( $last_run['trigger'] ?? '' ) ? __( 'chạy tay', 'hdgm-importer' ) : __( 'cron', 'hdgm-importer' ) ) ); ?>) —
					<?php
					printf(
						/* translators: 1: imported count, 2: skipped count */
						esc_html__( 'nhập %1$d bài, bỏ qua %2$d bài đã có.', 'hdgm-importer' ),
						count( $last_run['imported'] ?? array() ),
						(int) ( $last_run['skipped'] ?? 0 )
					);
					?>
				</p>
				<?php if ( ! empty( $last_run['imported'] ) ) : ?>
					<ul>
						<?php foreach ( $last_run['imported'] as $item ) : ?>
							<li><a href="<?php echo esc_url( get_edit_post_link( $item['post_id'] ) ); ?>"><?php echo esc_html( $item['title'] ); ?></a>
								<span class="description">(<?php echo esc_html( sprintf( '#%d, %s, %s', (int) $item['post_id'], $item['status'] ?? get_post_status( $item['post_id'] ), ! empty( $item['categories'] ) ? implode( ', ', (array) $item['categories'] ) : __( 'chưa có danh mục', 'hdgm-importer' ) ) ); ?>)</span>
								<?php if ( ! empty( $item['permalink'] ) ) : ?><a href="<?php echo esc_url( $item['permalink'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Xem bài', 'hdgm-importer' ); ?></a><?php endif; ?>
								<?php if ( ! empty( $item['ai'] ) ) : ?>
									<span class="description"><?php echo esc_html( sprintf( __( 'AI: %d token', 'hdgm-importer' ), (int) $item['ai']['tokens'] ) ); ?></span>
									<?php if ( ! empty( $item['ai']['format_issues'] ) ) : ?>
										<br><span class="description"><?php echo esc_html( __( 'AI báo lỗi định dạng: ', 'hdgm-importer' ) . implode( '; ', $item['ai']['format_issues'] ) ); ?></span>
									<?php endif; ?>
								<?php elseif ( ! empty( $item['ai_error'] ) ) : ?>
									<span class="description"><?php echo esc_html( sprintf( __( 'AI lỗi (bài vẫn nhập): %s', 'hdgm-importer' ), $item['ai_error'] ) ); ?></span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( ! empty( $last_run['errors'] ) ) : ?>
					<div class="notice notice-warning"><ul>
						<?php foreach ( $last_run['errors'] as $error ) : ?>
							<li><?php echo esc_html( $error ); ?></li>
						<?php endforeach; ?>
					</ul></div>
				<?php endif; ?>
				<?php if ( ! empty( $last_run['lines'] ) ) : ?>
					<h3><?php esc_html_e( 'Nhật ký chi tiết lượt gần nhất', 'hdgm-importer' ); ?></h3>
					<pre style="background:#1d2327;color:#f0f0f1;padding:12px;border-radius:6px;overflow:auto;max-height:360px;white-space:pre-wrap"><?php echo esc_html( implode( "\n", (array) $last_run['lines'] ) ); ?></pre>
				<?php endif; ?>
			<?php endif; ?>
			<?php $history = array_reverse( (array) get_option( 'hdgm_importer_log_history', array() ) ); ?>
			<?php if ( count( $history ) > 1 ) : ?>
				<h3><?php esc_html_e( 'Lịch sử các lượt chạy (20 lượt gần nhất)', 'hdgm-importer' ); ?></h3>
				<table class="widefat striped" style="max-width:900px">
					<thead><tr>
						<th><?php esc_html_e( 'Thời gian', 'hdgm-importer' ); ?></th>
						<th><?php esc_html_e( 'Kiểu chạy', 'hdgm-importer' ); ?></th>
						<th><?php esc_html_e( 'Nhập', 'hdgm-importer' ); ?></th>
						<th><?php esc_html_e( 'Bỏ qua', 'hdgm-importer' ); ?></th>
						<th><?php esc_html_e( 'Lỗi', 'hdgm-importer' ); ?></th>
						<th><?php esc_html_e( 'Lỗi đầu tiên', 'hdgm-importer' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $history as $run ) : ?>
						<tr>
							<td><?php echo esc_html( $run['time'] ?? '' ); ?></td>
							<td><?php echo esc_html( $run['trigger'] ?? '' ); ?></td>
							<td><?php echo esc_html( count( $run['imported'] ?? array() ) ); ?></td>
							<td><?php echo esc_html( (int) ( $run['skipped'] ?? 0 ) ); ?></td>
							<td><?php echo esc_html( count( $run['errors'] ?? array() ) ); ?></td>
							<td><?php echo esc_html( $run['errors'][0] ?? '' ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php $this->render_imported_list(); ?>
			</div>
		</div>
		<script>
		(function () {
			var tabs = document.querySelectorAll('.hdgm-tabs .nav-tab');
			var panels = document.querySelectorAll('.hdgm-tab-panel');
			function showTab(name) {
				var found = false;
				tabs.forEach(function (t) {
					var on = t.getAttribute('data-tab') === name;
					t.classList.toggle('nav-tab-active', on);
					if (on) found = true;
				});
				if (!found) name = 'general';
				panels.forEach(function (p) { p.classList.toggle('active', p.getAttribute('data-panel') === name); });
			}
			tabs.forEach(function (t) {
				t.addEventListener('click', function () { showTab(t.getAttribute('data-tab')); });
			});
			var initial = (location.hash || '').replace('#tab-', '');
			if (!initial && /[?&]hdgm_ran=/.test(location.search)) initial = 'log';
			showTab(initial || 'general');

			function optionsByLabel(id) {
				var list = document.getElementById(id), map = {};
				if (list) Array.prototype.forEach.call(list.options, function (opt) { map[opt.value] = opt; });
				return map;
			}
			var sourceByLabel = optionsByLabel('hdgm-source-categories');
			var wpByLabel = optionsByLabel('hdgm-wp-categories');

			function mark(input, ok) {
				input.style.borderColor = ok ? '' : '#d63638';
				if (ok) input.removeAttribute('aria-invalid'); else input.setAttribute('aria-invalid', 'true');
			}
			function bindRow(row) {
				var source = row.querySelector('.hdgm-source-search');
				var code = row.querySelector('.hdgm-source-code');
				var name = row.querySelector('.hdgm-source-name');
				var target = row.querySelector('.hdgm-cat-search');
				var value = row.querySelector('.hdgm-cat-value');
				function syncSource() {
					var opt = sourceByLabel[source.value.trim()];
					if (opt) { code.value = opt.getAttribute('data-code'); name.value = opt.getAttribute('data-name'); mark(source, true); }
					else { code.value = ''; mark(source, source.value.trim() === ''); }
				}
				function syncTarget() {
					var opt = wpByLabel[target.value.trim()];
					if (opt) { value.value = opt.getAttribute('data-value'); mark(target, true); }
					else { value.value = ''; mark(target, false); }
				}
				[source, target].forEach(function (input) {
					input.addEventListener('focus', function () { input.select(); });
				});
				source.addEventListener('input', syncSource);
				source.addEventListener('change', syncSource);
				target.addEventListener('input', syncTarget);
				target.addEventListener('change', syncTarget);
				row.querySelector('.hdgm-remove-row').addEventListener('click', function () { row.remove(); });
			}
			document.querySelectorAll('.hdgm-mapping-row').forEach(bindRow);

			var addBtn = document.getElementById('hdgm-add-row');
			var tbody = document.getElementById('hdgm-mapping-rows');
			var template = document.getElementById('hdgm-mapping-template');
			var counter = 1000;
			if (addBtn && tbody && template) {
				addBtn.addEventListener('click', function () {
					var empty = document.getElementById('hdgm-no-mappings');
					if (empty) empty.remove();
					var html = template.innerHTML.replace(/__INDEX__/g, String(counter++));
					var holder = document.createElement('tbody');
					holder.innerHTML = html;
					var row = holder.querySelector('tr');
					tbody.appendChild(row);
					bindRow(row);
					row.querySelector('.hdgm-source-search').focus();
				});
			}

			var linkByLabel = optionsByLabel('hdgm-wp-categories-link');
			document.querySelectorAll('.hdgm-link-cat-search').forEach(function (input) {
				var hidden = input.parentElement.querySelector('.hdgm-link-cat-value');
				function syncLink() {
					var opt = linkByLabel[input.value.trim()];
					if (opt) { hidden.value = opt.getAttribute('data-value'); mark(input, true); }
					else { hidden.value = ''; mark(input, false); }
				}
				input.addEventListener('input', syncLink);
				input.addEventListener('change', syncLink);
				input.addEventListener('focus', function () { input.select(); });
			});

			var form = document.querySelector('form[action="options.php"]');
			if (form) {
				form.addEventListener('submit', function (event) {
					var bad = null, seen = {}, duplicate = null;
					form.querySelectorAll('.hdgm-mapping-row').forEach(function (row) {
						var source = row.querySelector('.hdgm-source-search');
						var code = row.querySelector('.hdgm-source-code').value;
						if (!code) { bad = bad || source; mark(source, false); }
						else if (seen[code]) { duplicate = duplicate || source; mark(source, false); }
						else seen[code] = true;
					});
					bad = bad || form.querySelector('.hdgm-cat-search[aria-invalid="true"]');
					if (bad || duplicate) {
						event.preventDefault();
						var el = duplicate || bad;
						el.scrollIntoView({ block: 'center' });
						el.focus();
						alert(duplicate
							? <?php echo wp_json_encode( __( 'Một danh mục HDGM chỉ tạo một dòng. Hãy xóa dòng trùng.', 'hdgm-importer' ) ); ?>
							: <?php echo wp_json_encode( __( 'Có dòng chưa chọn đúng từ danh sách gợi ý. Hãy gõ và chọn một mục có sẵn.', 'hdgm-importer' ) ); ?>);
					}
				});
			}
		})();
		</script>
		<?php
	}

	private function render_imported_list() {
		global $wpdb;
		$table = hdgm_importer_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY imported_at DESC LIMIT 20" );
		if ( empty( $rows ) ) {
			return;
		}
		if ( isset( $_GET['hdgm_ai_test'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$ai_notice = get_transient( 'hdgm_ai_test_notice_' . get_current_user_id() );
			if ( $ai_notice ) {
				delete_transient( 'hdgm_ai_test_notice_' . get_current_user_id() );
				echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $ai_notice ) . '</p></div>';
			}
		}
		?>
		<h2><?php esc_html_e( 'Bài đã nhập gần nhất', 'hdgm-importer' ); ?></h2>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Bài', 'hdgm-importer' ); ?></th>
				<th><?php esc_html_e( 'Danh mục nguồn', 'hdgm-importer' ); ?></th>
				<th><?php esc_html_e( 'Thời gian nhập', 'hdgm-importer' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td>
						<?php if ( $row->post_id && get_post( $row->post_id ) ) : ?>
							<a href="<?php echo esc_url( get_edit_post_link( $row->post_id ) ); ?>"><?php echo esc_html( get_the_title( $row->post_id ) ); ?></a>
						<?php else : ?>
							<a href="<?php echo esc_url( $row->source_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row->source_url ); ?></a>
							<em><?php esc_html_e( '(bài local đã xóa)', 'hdgm-importer' ); ?></em>
						<?php endif; ?>
					</td>
					<td><code><?php echo esc_html( $row->category_code ); ?></code></td>
					<td><?php echo esc_html( $row->imported_at ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="hdgm_importer_allow_reimport">
							<input type="hidden" name="imported_id" value="<?php echo esc_attr( $row->id ); ?>">
							<?php wp_nonce_field( 'hdgm_importer_allow_reimport' ); ?>
							<button type="submit" class="button button-small"><?php esc_html_e( 'Cho phép lấy lại', 'hdgm-importer' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
