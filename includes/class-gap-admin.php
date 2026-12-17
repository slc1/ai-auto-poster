<?php
defined( 'ABSPATH' ) || exit;

class GAP_Admin {

	const CAP       = 'manage_options';
	const TEST_TTL  = HOUR_IN_SECONDS;
	const MIN_CHARS = 300;
	const MAX_CHARS = 30000;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );

		add_action( 'admin_post_gap_save_task', array( __CLASS__, 'handle_save_task' ) );
		add_action( 'admin_post_gap_task_action', array( __CLASS__, 'handle_task_action' ) );
		add_action( 'admin_post_gap_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_gap_clear_logs', array( __CLASS__, 'handle_clear_logs' ) );

		// Hierarchical types (pages) use page_row_actions.
		add_filter( 'post_row_actions', array( __CLASS__, 'row_action_translate' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_action_translate' ), 10, 2 );
		foreach ( GAP_Plugin::enabled_post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'add_image_column' ) );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'render_image_column' ), 10, 2 );
			add_filter( "bulk_actions-edit-{$type}", array( __CLASS__, 'bulk_action_register' ) );
			add_filter( "handle_bulk_actions-edit-{$type}", array( __CLASS__, 'bulk_action_handle' ), 10, 3 );
		}
		add_action( 'admin_head-edit.php', array( __CLASS__, 'image_column_styles' ) );
		add_action( 'admin_post_gap_translate', array( __CLASS__, 'handle_translate' ) );
		add_action( 'admin_notices', array( __CLASS__, 'translate_notice' ) );
		add_action( 'admin_post_gap_image', array( __CLASS__, 'handle_image' ) );
		add_action( 'admin_notices', array( __CLASS__, 'image_notice' ) );
		add_filter(
			'removable_query_args',
			static function ( $args ) {
				return array_merge( $args, array( 'gap_tr_queued', 'gap_tr_skipped', 'gap_img_queued', 'gap_img_skipped' ) );
			}
		);

		add_action( 'wp_ajax_gap_models', array( __CLASS__, 'ajax_models' ) );
		add_action( 'wp_ajax_gap_jobs', array( __CLASS__, 'ajax_jobs' ) );
		add_action( 'wp_ajax_gap_run_now', array( __CLASS__, 'ajax_run_now' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_image_box' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'image_box_assets' ) );
		add_action( 'wp_ajax_gap_post_image', array( __CLASS__, 'ajax_post_image' ) );
		add_action( 'wp_ajax_gap_post_image_status', array( __CLASS__, 'ajax_post_image_status' ) );
		add_action( 'wp_ajax_gap_test_text', array( __CLASS__, 'ajax_test_text' ) );
		add_action( 'wp_ajax_gap_test_translate', array( __CLASS__, 'ajax_test_translate' ) );
		add_action( 'wp_ajax_gap_test_image', array( __CLASS__, 'ajax_test_image' ) );
		add_action( 'wp_ajax_gap_test_save', array( __CLASS__, 'ajax_test_save' ) );
	}

	public static function menu() {
		add_menu_page( 'AI Auto Poster', 'AI Auto Poster', self::CAP, 'gap-tasks', array( __CLASS__, 'page_tasks' ), 'dashicons-edit-large', 26 );
		add_submenu_page( 'gap-tasks', __( 'Tasks', 'ai-auto-poster' ), __( 'Tasks', 'ai-auto-poster' ), self::CAP, 'gap-tasks', array( __CLASS__, 'page_tasks' ) );
		add_submenu_page( 'gap-tasks', __( 'Test generation', 'ai-auto-poster' ), __( 'Test generation', 'ai-auto-poster' ), self::CAP, 'gap-test', array( __CLASS__, 'page_test' ) );
		add_submenu_page( 'gap-tasks', __( 'Log', 'ai-auto-poster' ), __( 'Log', 'ai-auto-poster' ), self::CAP, 'gap-logs', array( __CLASS__, 'page_logs' ) );
		add_submenu_page( 'gap-tasks', __( 'Settings', 'ai-auto-poster' ), __( 'Settings', 'ai-auto-poster' ), self::CAP, 'gap-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'gap-' ) ) {
			return;
		}
		wp_enqueue_style( 'gap-admin', GAP_URL . 'assets/admin.css', array(), GAP_VERSION );
		wp_enqueue_script( 'gap-admin', GAP_URL . 'assets/admin.js', array(), GAP_VERSION, true );

		$tasks = array();
		foreach ( GAP_DB::get_tasks() as $t ) {
			if ( self::is_facebook( $t ) ) {
				continue;
			}
			$tasks[ $t->id ] = array(
				'prompt'    => (string) $t->prompt,
				'keywords'  => GAP_Generator::pick_keywords( $t ),
				'chars'     => (int) $t->char_count,
				'image'     => (bool) $t->generate_image,
				'languages' => GAP_Generator::resolve_languages( $t->languages ),
				'category'  => (int) $t->category_id,
			);
		}
		wp_localize_script(
			'gap-admin',
			'GAP',
			array(
				'ajax'         => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'gap_ajax' ),
				'masterPrompt' => GAP_Plugin::settings()['master_prompt'],
				'tasks'        => $tasks,
				'languages'    => GAP_Generator::languages(),
				'i18n'         => self::js_strings(),
			)
		);
	}

	/** Strings used by admin.js; %s / %d are replaced in JS in order. */
	private static function js_strings() {
		return array(
			'emptyResponse'   => __( 'empty response (possibly a server timeout)', 'ai-auto-poster' ),
			'starting'        => __( 'Starting…', 'ai-auto-poster' ),
			'unknownError'    => __( 'Unknown error', 'ai-auto-poster' ),
			'article'         => __( 'Article', 'ai-auto-poster' ),
			'connectionOk'    => __( 'Connection works. Available models: %s', 'ai-auto-poster' ),
			'charsCount'      => __( '%d characters', 'ai-auto-poster' ),
			'charsTarget'     => __( '(target %1$d, %2$d%%)', 'ai-auto-poster' ),
			'title'           => __( 'Title', 'ai-auto-poster' ),
			'length'          => __( 'Length', 'ai-auto-poster' ),
			'excerpt'         => __( 'Excerpt', 'ai-auto-poster' ),
			'metaDescription' => __( 'Meta description', 'ai-auto-poster' ),
			'focusKeyword'    => __( 'Focus keyphrase', 'ai-auto-poster' ),
			'tags'            => __( 'Tags', 'ai-auto-poster' ),
			'tokens'          => __( 'Tokens', 'ai-auto-poster' ),
			'generating'      => __( 'Generating the article…', 'ai-auto-poster' ),
			'articleDone'     => __( 'Article (%1$s) — %2$s s', 'ai-auto-poster' ),
			'translating'     => __( 'Translation: %s…', 'ai-auto-poster' ),
			'translateDone'   => __( 'Translation: %1$s — %2$s s', 'ai-auto-poster' ),
			'translateFailed' => __( 'Translation %1$s: %2$s', 'ai-auto-poster' ),
			'imageGenerating' => __( 'Generating the image…', 'ai-auto-poster' ),
			'imageDone'       => __( 'Image — %s s', 'ai-auto-poster' ),
			'imageFailed'     => __( 'Image: %s', 'ai-auto-poster' ),
			'imagePrompt'     => __( 'Prompt: %s', 'ai-auto-poster' ),
			'error'           => __( 'Error: %s', 'ai-auto-poster' ),
			'savedDrafts'     => __( 'Saved as drafts:', 'ai-auto-poster' ),
		);
	}

	/* =========================================================
	 * Helpers
	 * ======================================================= */

	private static function guard( $nonce_action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ai-auto-poster' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private static function redirect( $page, $msg = '', $extra = array() ) {
		$args = array_merge( array( 'page' => $page ), $extra );
		if ( $msg ) {
			$args['gap_msg'] = rawurlencode( $msg );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function notice() {
		if ( empty( $_GET['gap_msg'] ) ) { // phpcs:ignore
			return;
		}
		$msg = sanitize_text_field( rawurldecode( wp_unslash( $_GET['gap_msg'] ) ) ); // phpcs:ignore
		$cls = ! empty( $_GET['gap_err'] ) ? 'notice-error' : 'notice-success'; // phpcs:ignore
		printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $cls ), esc_html( $msg ) );
	}

	private static function cron_notice() {
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			printf(
				'<div class="notice notice-info"><p>%s</p></div>',
				wp_kses_post( __( 'WP-Cron is disabled in wp-config.php (DISABLE_WP_CRON): make sure a system cron job calls <code>wp-cron.php</code>, otherwise tasks will not run.', 'ai-auto-poster' ) )
			);
		}
		if ( '' === GAP_Plugin::settings()['api_key'] ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'No API key is set.', 'ai-auto-poster' ),
				esc_url( admin_url( 'admin.php?page=gap-settings' ) ),
				esc_html__( 'Settings', 'ai-auto-poster' )
			);
		}
	}

	private static function images_note() {
		$problem = GAP_Plugin::images_problem();
		if ( '' !== $problem ) {
			printf(
				'<p class="description gap-err">%s %s <a href="%s">%s</a></p>',
				esc_html( $problem ),
				esc_html__( 'Posts will be created without an image. The image service is chosen in the', 'ai-auto-poster' ),
				esc_url( admin_url( 'admin.php?page=gap-settings' ) ),
				esc_html__( 'settings', 'ai-auto-poster' )
			);
		}
	}

	private static function is_facebook( $task ) {
		return 'facebook' === ( $task->task_type ?? 'generate' );
	}

	private static function fmt_gmt( $gmt ) {
		return $gmt ? esc_html( get_date_from_gmt( $gmt, 'd.m.Y H:i' ) ) : '—';
	}

	private static function languages_text( $csv ) {
		if ( ! GAP_Generator::polylang_active() ) {
			return '—';
		}
		return '' === trim( (string) $csv ) ? esc_html__( 'all', 'ai-auto-poster' ) : esc_html( $csv );
	}

	private static function language_checkboxes( $name, array $checked ) {
		$langs = GAP_Generator::languages();
		if ( ! $langs ) {
			echo '<p class="description">' . esc_html__( 'No multilingual plugin (Polylang or WPML) is active: posts are created in one language (set by the prompt).', 'ai-auto-poster' ) . '</p>';
			return;
		}
		$default = GAP_Lang::default_language();
		foreach ( $langs as $slug => $l ) {
			printf(
				'<label class="gap-lang"><input type="checkbox" name="%s[]" value="%s" %s> %s%s</label> ',
				esc_attr( $name ),
				esc_attr( $slug ),
				checked( in_array( $slug, $checked, true ), true, false ),
				esc_html( $l['name'] ),
				$slug === $default ? ' <em>' . esc_html__( '(main)', 'ai-auto-poster' ) . '</em>' : ''
			);
		}
		echo '<p class="description">' . esc_html__( 'The article is written in the main language (the site\'s default language if selected, otherwise the first selected one) and translated into the rest. The posts are linked as translations.', 'ai-auto-poster' ) . '</p>';
	}

	private static function category_dropdown( array $args ) {
		$args = array_merge(
			array(
				'hide_empty'        => 0,
				'hierarchical'      => 1,
				'show_option_none'  => __( '— No category —', 'ai-auto-poster' ),
				'option_none_value' => 0,
			),
			$args
		);
		$args = GAP_Lang::default_language_terms_args( $args );
		GAP_Lang::in_default_language(
			function () use ( $args ) {
				wp_dropdown_categories( $args );
			}
		);
	}

	/* =========================================================
	 * Tasks
	 * ======================================================= */

	public static function page_tasks() {
		$action = sanitize_key( $_GET['action'] ?? '' ); // phpcs:ignore
		if ( in_array( $action, array( 'new', 'edit' ), true ) ) {
			self::page_task_form( 'edit' === $action ? (int) ( $_GET['id'] ?? 0 ) : 0 ); // phpcs:ignore
			return;
		}

		GAP_Scheduler::heal();
		$tasks = GAP_DB::get_tasks();
		$recs  = GAP_Scheduler::recurrence_options();
		$modes = array(
			'rotate' => __( 'in turn', 'ai-auto-poster' ),
			'random' => __( 'random', 'ai-auto-poster' ),
			'all'    => __( 'all together', 'ai-auto-poster' ),
		);
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Generation tasks', 'ai-auto-poster' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=gap-tasks&action=new' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add task', 'ai-auto-poster' ); ?></a>
			<hr class="wp-header-end">
			<?php self::notice(); ?>
			<?php self::cron_notice(); ?>

			<table class="widefat striped gap-table">
				<thead><tr>
					<th><?php esc_html_e( 'Name', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Keywords / source', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Languages', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Schedule', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Next run', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Last run', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Post', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'ai-auto-poster' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $tasks ) : ?>
					<tr><td colspan="8"><?php esc_html_e( 'No tasks yet.', 'ai-auto-poster' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $tasks as $t ) :
					$next  = GAP_Scheduler::next_run( $t->id );
					$lines = GAP_Generator::keyword_lines( $t->keywords );
					$url   = function ( $do ) use ( $t ) {
						return wp_nonce_url( admin_url( 'admin-post.php?action=gap_task_action&do=' . $do . '&id=' . (int) $t->id ), 'gap_task_action_' . (int) $t->id );
					};
					?>
					<tr class="<?php echo $t->active ? '' : 'gap-inactive'; ?>">
						<td>
							<strong><a href="<?php echo esc_url( admin_url( 'admin.php?page=gap-tasks&action=edit&id=' . (int) $t->id ) ); ?>"><?php echo esc_html( $t->name ?: '#' . $t->id ); ?></a></strong>
							<?php if ( ! $t->active ) : ?>
								<br><span class="gap-badge"><?php esc_html_e( 'disabled', 'ai-auto-poster' ); ?></span>
							<?php endif; ?>
						</td>
						<?php if ( self::is_facebook( $t ) ) : ?>
							<?php $fb = GAP_Facebook::config( $t ); ?>
							<td>
								<?php echo esc_html( 'Facebook: ' . GAP_Facebook::source_label( $fb ) ); ?>
								<br><small><?php echo 'rewrite' === $fb['text'] ? esc_html__( 'rewritten by AI', 'ai-auto-poster' ) : esc_html__( 'copied as is', 'ai-auto-poster' ); ?></small>
							</td>
						<?php else : ?>
						<td>
							<?php
							/* translators: 1: number of keyword lines, 2: keyword mode, e.g. "in turn". */
							echo esc_html( sprintf( __( '%1$d lines · %2$s', 'ai-auto-poster' ), count( $lines ), $modes[ $t->keyword_mode ] ?? $t->keyword_mode ) );
							?>
							<?php if ( $lines ) : ?>
								<br><small>
								<?php
								/* translators: %s: keywords of the next run. */
								echo esc_html( sprintf( __( 'next: %s', 'ai-auto-poster' ), GAP_Generator::pick_keywords( $t ) ) );
								?>
								</small>
							<?php endif; ?>
						</td>
						<?php endif; ?>
						<td><?php echo self::languages_text( $t->languages ); // phpcs:ignore ?></td>
						<td><?php echo esc_html( $recs[ $t->recurrence ] ?? $t->recurrence ); ?></td>
						<td><?php echo $next ? esc_html( wp_date( 'd.m.Y H:i', $next ) ) : '—'; ?></td>
						<td>
							<?php echo self::fmt_gmt( $t->last_run ); // phpcs:ignore ?>
							<?php if ( $t->last_status ) : ?>
								<br><span class="gap-status gap-status-<?php echo esc_attr( $t->last_status ); ?>"><?php echo esc_html( $t->last_status ); ?></span>
								<small title="<?php echo esc_attr( $t->last_message ); ?>"><?php echo esc_html( wp_trim_words( (string) $t->last_message, 12 ) ); ?></small>
							<?php endif; ?>
						</td>
						<td>
							<?php echo 'publish' === $t->post_status ? esc_html__( 'Publish', 'ai-auto-poster' ) : esc_html__( 'Draft', 'ai-auto-poster' ); ?>
							<br><small>
							<?php
							if ( self::is_facebook( $t ) ) {
								echo $t->generate_image ? esc_html__( 'post image, otherwise AI', 'ai-auto-poster' ) : esc_html__( 'post image only', 'ai-auto-poster' );
							} else {
								echo esc_html(
									sprintf(
										/* translators: 1: "with image" / "without image", 2: target length in characters. */
										__( '%1$s · %2$d chars', 'ai-auto-poster' ),
										$t->generate_image ? __( 'with image', 'ai-auto-poster' ) : __( 'without image', 'ai-auto-poster' ),
										(int) $t->char_count
									)
								);
							}
							?>
							</small>
						</td>
						<td class="gap-actions">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=gap-tasks&action=edit&id=' . (int) $t->id ) ); ?>"><?php esc_html_e( 'Edit', 'ai-auto-poster' ); ?></a> |
							<?php if ( self::is_facebook( $t ) ) : ?>
								<a href="<?php echo esc_url( $url( 'check' ) ); ?>"><?php esc_html_e( 'Check source', 'ai-auto-poster' ); ?></a> |
							<?php else : ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=gap-test&task=' . (int) $t->id ) ); ?>"><?php esc_html_e( 'Test', 'ai-auto-poster' ); ?></a> |
							<?php endif; ?>
							<a href="<?php echo esc_url( $url( 'run' ) ); ?>"><?php esc_html_e( 'Run now', 'ai-auto-poster' ); ?></a> |
							<a href="<?php echo esc_url( $url( 'toggle' ) ); ?>"><?php echo $t->active ? esc_html__( 'Disable', 'ai-auto-poster' ) : esc_html__( 'Enable', 'ai-auto-poster' ); ?></a> |
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=gap-logs&task=' . (int) $t->id ) ); ?>"><?php esc_html_e( 'Log', 'ai-auto-poster' ); ?></a> |
							<a class="gap-delete" href="<?php echo esc_url( $url( 'delete' ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete the task?', 'ai-auto-poster' ) ); ?>');"><?php esc_html_e( 'Delete', 'ai-auto-poster' ); ?></a>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">
				<?php esc_html_e( 'Tasks run via WP-Cron, which is triggered by site visits. For an exact schedule, set up a system cron job for', 'ai-auto-poster' ); ?>
				<code><?php echo esc_html( site_url( 'wp-cron.php' ) ); ?></code>.
			</p>
		</div>
		<?php
	}

	private static function page_task_form( $id ) {
		$task = $id ? GAP_DB::get_task( $id ) : null;
		if ( $id && ! $task ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Task not found.', 'ai-auto-poster' ) . '</p></div>';
			return;
		}
		$t = $task ?: (object) array(
			'id'             => 0,
			'name'           => '',
			'keywords'       => '',
			'keyword_mode'   => 'rotate',
			'prompt'         => '',
			'char_count'     => 3000,
			'post_status'    => 'draft',
			'generate_image' => 1,
			'category_id'    => (int) get_option( 'default_category' ),
			'author_id'      => get_current_user_id(),
			'languages'      => '',
			'recurrence'     => 'daily',
			'start_at'       => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			'active'         => 1,
			'task_type'      => 'generate',
			'source'         => '',
		);
		$type = self::is_facebook( $t ) ? 'facebook' : 'generate';
		$fb   = GAP_Facebook::config( $t );
		$checked_langs = GAP_Generator::resolve_languages( $t->languages );
		$keyword_modes = array(
			'rotate' => __( 'In turn (line by line)', 'ai-auto-poster' ),
			'random' => __( 'Random line', 'ai-auto-poster' ),
			'all'    => __( 'All lines together', 'ai-auto-poster' ),
		);
		?>
		<div class="wrap">
			<h1><?php echo $t->id ? esc_html__( 'Edit task', 'ai-auto-poster' ) : esc_html__( 'New task', 'ai-auto-poster' ); ?></h1>
			<?php self::notice(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="gap-task-form" data-new="<?php echo $t->id ? 0 : 1; ?>">
				<input type="hidden" name="action" value="gap_save_task">
				<input type="hidden" name="id" value="<?php echo (int) $t->id; ?>">
				<?php wp_nonce_field( 'gap_save_task' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="gap-name"><?php esc_html_e( 'Name', 'ai-auto-poster' ); ?></label></th>
						<td><input type="text" id="gap-name" name="name" class="regular-text" value="<?php echo esc_attr( $t->name ); ?>" required></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Task type', 'ai-auto-poster' ); ?></th>
						<td>
							<label><input type="radio" name="task_type" value="generate" <?php checked( $type, 'generate' ); ?>> <?php esc_html_e( 'Write articles on keywords', 'ai-auto-poster' ); ?></label><br>
							<label><input type="radio" name="task_type" value="facebook" <?php checked( $type, 'facebook' ); ?>> <?php esc_html_e( 'Copy new posts of a Facebook page', 'ai-auto-poster' ); ?></label>
						</td>
					</tr>
					<tr data-gap-show="facebook">
						<th><?php esc_html_e( 'Facebook source', 'ai-auto-poster' ); ?></th>
						<td>
							<label><input type="radio" name="fb_via" value="graph" <?php checked( $fb['via'], 'graph' ); ?>> <?php esc_html_e( 'Graph API: a page I manage', 'ai-auto-poster' ); ?></label><br>
							<label><input type="radio" name="fb_via" value="rss" <?php checked( $fb['via'], 'rss' ); ?>> <?php esc_html_e( 'RSS feed of the page: any public page', 'ai-auto-poster' ); ?></label>
							<p class="description"><?php esc_html_e( 'Facebook gives a page\'s posts through its API only to the page\'s admins. For another page, create its RSS feed in a service such as rss.app, FetchRSS or RSS-Bridge and paste the feed address.', 'ai-auto-poster' ); ?></p>
						</td>
					</tr>
					<tr data-gap-show="graph">
						<th><label for="gap-fb-page"><?php esc_html_e( 'Page ID or address', 'ai-auto-poster' ); ?></label></th>
						<td><input type="text" id="gap-fb-page" name="fb_page" class="regular-text" value="<?php echo esc_attr( $fb['page'] ); ?>" placeholder="https://www.facebook.com/…"></td>
					</tr>
					<tr data-gap-show="graph">
						<th><label for="gap-fb-token"><?php esc_html_e( 'Page access token', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="password" id="gap-fb-token" name="fb_token" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo '' !== $fb['token'] ? esc_attr__( 'Saved. Leave empty to keep it.', 'ai-auto-poster' ) : ''; ?>">
							<p class="description"><?php echo wp_kses_post( __( 'A page token with the <code>pages_read_engagement</code> permission, e.g. from the Graph API Explorer of your Facebook app. A token made from a long-lived user token does not expire.', 'ai-auto-poster' ) ); ?></p>
						</td>
					</tr>
					<tr data-gap-show="rss">
						<th><label for="gap-fb-feed"><?php esc_html_e( 'RSS feed address', 'ai-auto-poster' ); ?></label></th>
						<td><input type="url" id="gap-fb-feed" name="fb_feed" class="large-text" value="<?php echo esc_attr( $fb['feed'] ); ?>" placeholder="https://rss.app/feeds/….xml"></td>
					</tr>
					<tr data-gap-show="facebook">
						<th><?php esc_html_e( 'Post text', 'ai-auto-poster' ); ?></th>
						<td>
							<label><input type="radio" name="fb_text" value="copy" <?php checked( $fb['text'], 'copy' ); ?>> <?php esc_html_e( 'Copy as is (the title is the first line of the post)', 'ai-auto-poster' ); ?></label><br>
							<label><input type="radio" name="fb_text" value="rewrite" <?php checked( $fb['text'], 'rewrite' ); ?>> <?php esc_html_e( 'Rewrite into an article with AI (uses the task prompt and the number of characters)', 'ai-auto-poster' ); ?></label><br>
							<label><input type="checkbox" name="fb_link" value="1" <?php checked( (int) $fb['link'], 1 ); ?>> <?php esc_html_e( 'Add a link to the original post at the end', 'ai-auto-poster' ); ?></label>
						</td>
					</tr>
					<tr data-gap-show="facebook">
						<th><label for="gap-fb-per-run"><?php esc_html_e( 'Posts per check', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="number" id="gap-fb-per-run" name="fb_per_run" min="1" max="<?php echo (int) GAP_Facebook::MAX_PER_RUN; ?>" value="<?php echo (int) $fb['per_run']; ?>">
							<p class="description"><?php esc_html_e( 'At most this many new posts are copied per check, oldest first; the rest wait for the next check.', 'ai-auto-poster' ); ?></p>
						</td>
					</tr>
					<tr data-gap-show="facebook">
						<th><label for="gap-fb-initial"><?php esc_html_e( 'Earlier posts to copy', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="number" id="gap-fb-initial" name="fb_initial" min="0" max="<?php echo (int) GAP_Facebook::FETCH; ?>" value="<?php echo (int) GAP_Facebook::initial_count( $fb ); ?>">
							<p class="description"><?php esc_html_e( 'How many of the latest posts already on the page the first check copies (up to 25). 0: copy only posts published after the task is created. The posts are copied over several checks if there are more than "Posts per check". Changing the page or the feed starts over with a new first check.', 'ai-auto-poster' ); ?></p>
						</td>
					</tr>
					<tr data-gap-show="generate">
						<th><label for="gap-keywords"><?php esc_html_e( 'Keywords', 'ai-auto-poster' ); ?></label></th>
						<td>
							<textarea id="gap-keywords" name="keywords" rows="8" class="large-text code" required><?php echo esc_textarea( $t->keywords ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One line is one topic (several words separated by commas are fine). Each run takes a line according to the chosen mode.', 'ai-auto-poster' ); ?></p>
						</td>
					</tr>
					<tr data-gap-show="generate">
						<th><?php esc_html_e( 'Keyword mode', 'ai-auto-poster' ); ?></th>
						<td>
							<select name="keyword_mode">
								<?php foreach ( $keyword_modes as $k => $label ) : ?>
									<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $t->keyword_mode, $k ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr data-gap-show="ai-text">
						<th><label for="gap-prompt"><?php esc_html_e( 'Task prompt', 'ai-auto-poster' ); ?></label></th>
						<td>
							<textarea id="gap-prompt" name="prompt" rows="8" class="large-text" placeholder="<?php echo esc_attr( 'facebook' === $type ? GAP_Plugin::default_rewrite_prompt() : GAP_Plugin::settings()['master_prompt'] ); ?>" data-placeholder-generate="<?php echo esc_attr( GAP_Plugin::settings()['master_prompt'] ); ?>" data-placeholder-facebook="<?php echo esc_attr( GAP_Plugin::default_rewrite_prompt() ); ?>"><?php echo esc_textarea( (string) $t->prompt ); ?></textarea>
							<p class="description" data-gap-show="generate"><?php echo wp_kses_post( __( 'Leave empty to use the master prompt from the settings. Placeholders: <code>{keywords}</code>, <code>{chars}</code>, <code>{site_name}</code>, <code>{language}</code>.', 'ai-auto-poster' ) ); ?></p>
							<p class="description" data-gap-show="facebook"><?php echo wp_kses_post( __( 'Leave empty to use the default prompt shown in the field. Placeholders: <code>{source}</code> (the text of the post), <code>{chars}</code>, <code>{site_name}</code>, <code>{language}</code>.', 'ai-auto-poster' ) ); ?></p>
						</td>
					</tr>
					<tr data-gap-show="ai-text">
						<th><label for="gap-chars"><?php esc_html_e( 'Number of characters', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="number" id="gap-chars" name="char_count" min="<?php echo (int) self::MIN_CHARS; ?>" max="<?php echo (int) self::MAX_CHARS; ?>" step="100" value="<?php echo (int) $t->char_count; ?>">
							<p class="description"><?php esc_html_e( 'Approximate text length including spaces. The article always ends logically: if the model overshoots a lot, extra sections are removed while the conclusion is kept.', 'ai-auto-poster' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Languages', 'ai-auto-poster' ); ?></th>
						<td><?php self::language_checkboxes( 'languages', $checked_langs ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Post status', 'ai-auto-poster' ); ?></th>
						<td>
							<label><input type="radio" name="post_status" value="publish" <?php checked( $t->post_status, 'publish' ); ?>> <?php esc_html_e( 'Publish automatically', 'ai-auto-poster' ); ?></label><br>
							<label><input type="radio" name="post_status" value="draft" <?php checked( $t->post_status, 'draft' ); ?>> <?php esc_html_e( 'Save as draft', 'ai-auto-poster' ); ?></label>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Image', 'ai-auto-poster' ); ?></th>
						<td>
							<label><input type="checkbox" name="generate_image" value="1" <?php checked( (int) $t->generate_image, 1 ); ?>>
								<span data-gap-show="generate"><?php esc_html_e( 'Generate an image and set it as the featured image', 'ai-auto-poster' ); ?></span>
								<span data-gap-show="facebook"><?php esc_html_e( 'Generate an image when the post has none', 'ai-auto-poster' ); ?></span>
							</label>
							<p class="description" data-gap-show="facebook"><?php esc_html_e( 'The picture of the Facebook post always becomes the featured image. A generated one is made in the background after the post is saved.', 'ai-auto-poster' ); ?></p>
							<?php self::images_note(); ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Category', 'ai-auto-poster' ); ?></th>
						<td>
							<?php
							self::category_dropdown(
								array(
									'name'     => 'category_id',
									'selected' => (int) $t->category_id,
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Other languages use the translation of the category.', 'ai-auto-poster' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Author', 'ai-auto-poster' ); ?></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'name'       => 'author_id',
									'selected'   => (int) $t->author_id,
									'capability' => array( 'edit_posts' ),
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Schedule', 'ai-auto-poster' ); ?></th>
						<td>
							<select name="recurrence">
								<?php foreach ( GAP_Scheduler::recurrence_options() as $k => $label ) : ?>
									<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $t->recurrence, $k ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="gap-start"><?php esc_html_e( 'First run', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="datetime-local" id="gap-start" name="start_at" value="<?php echo $t->start_at ? esc_attr( get_date_from_gmt( $t->start_at, 'Y-m-d\TH:i' ) ) : ''; ?>">
							<p class="description">
							<?php
							/* translators: %s: site time zone. */
							echo esc_html( sprintf( __( 'Site time (%s). For recurring tasks it sets the time of day of the runs.', 'ai-auto-poster' ), wp_timezone_string() ) );
							?>
							</p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Active', 'ai-auto-poster' ); ?></th>
						<td><label><input type="checkbox" name="active" value="1" <?php checked( (int) $t->active, 1 ); ?>> <?php esc_html_e( 'Run on schedule', 'ai-auto-poster' ); ?></label></td>
					</tr>
				</table>
				<?php submit_button( $t->id ? __( 'Save', 'ai-auto-poster' ) : __( 'Create task', 'ai-auto-poster' ) ); ?>
			</form>
		</div>
		<?php
	}

	public static function handle_save_task() {
		self::guard( 'gap_save_task' );
		$p  = wp_unslash( $_POST ); // phpcs:ignore
		$id = (int) ( $p['id'] ?? 0 );

		$all_langs = array_keys( GAP_Generator::languages() );
		$langs     = array_values( array_intersect( $all_langs, array_map( 'sanitize_key', (array) ( $p['languages'] ?? array() ) ) ) );
		// All checked is stored as "all", so languages added to the multilingual plugin later are picked up too.
		$langs_csv = ( ! $langs || count( $langs ) === count( $all_langs ) ) ? '' : implode( ',', $langs );

		$recs     = GAP_Scheduler::recurrence_options();
		$start    = trim( (string) ( $p['start_at'] ?? '' ) );
		$start_at = $start ? get_gmt_from_date( str_replace( 'T', ' ', $start ) . ':00' ) : null;

		$data = array(
			'name'           => sanitize_text_field( $p['name'] ?? '' ),
			'keywords'       => sanitize_textarea_field( $p['keywords'] ?? '' ),
			'keyword_mode'   => in_array( $p['keyword_mode'] ?? '', array( 'rotate', 'random', 'all' ), true ) ? $p['keyword_mode'] : 'rotate',
			'prompt'         => sanitize_textarea_field( $p['prompt'] ?? '' ),
			'char_count'     => min( self::MAX_CHARS, max( self::MIN_CHARS, (int) ( $p['char_count'] ?? 3000 ) ) ),
			'post_status'    => 'publish' === ( $p['post_status'] ?? '' ) ? 'publish' : 'draft',
			'generate_image' => empty( $p['generate_image'] ) ? 0 : 1,
			'category_id'    => max( 0, (int) ( $p['category_id'] ?? 0 ) ),
			'author_id'      => (int) ( $p['author_id'] ?? 0 ),
			'languages'      => $langs_csv,
			'recurrence'     => isset( $recs[ $p['recurrence'] ?? '' ] ) ? $p['recurrence'] : 'daily',
			'start_at'       => $start_at,
			'active'         => empty( $p['active'] ) ? 0 : 1,
			'task_type'      => 'facebook' === ( $p['task_type'] ?? '' ) ? 'facebook' : 'generate',
		);

		$problem = '';
		if ( 'facebook' === $data['task_type'] ) {
			$old = $id ? GAP_DB::get_task( $id ) : null;
			$was = $old ? GAP_Facebook::config( $old ) : GAP_Facebook::defaults();
			$src = self::facebook_source( $p, $was );
			if ( ! $old || ! self::is_facebook( $old ) || $src['via'] !== $was['via'] || $src['page'] !== $was['page'] || $src['feed'] !== $was['feed'] ) {
				// Another page: what was seen on the old one means nothing here.
				$data['source_state'] = '';
			}
			$data['source'] = wp_json_encode( $src );
			if ( 'rss' === $src['via'] ? '' === $src['feed'] : ( '' === $src['page'] || '' === $src['token'] ) ) {
				$problem = 'rss' === $src['via']
					? __( 'Task saved, but it has no RSS feed address: it will not run until you add one.', 'ai-auto-poster' )
					: __( 'Task saved, but it has no page ID or access token: it will not run until you add them.', 'ai-auto-poster' );
			}
		}

		$id = GAP_DB::save_task( $data, $id );
		if ( ! $id ) {
			self::redirect( 'gap-tasks', __( 'Could not save the task.', 'ai-auto-poster' ), array( 'gap_err' => 1 ) );
		}
		GAP_Scheduler::schedule_task( GAP_DB::get_task( $id ) );
		if ( '' !== $problem ) {
			self::redirect( 'gap-tasks', $problem, array( 'gap_err' => 1 ) );
		}
		self::redirect( 'gap-tasks', __( 'Task saved.', 'ai-auto-poster' ) );
	}

	/**
	 * Facebook settings from the task form. An empty token field keeps the saved token.
	 *
	 * @param array $was Current settings.
	 */
	private static function facebook_source( array $p, array $was ) {
		$token = trim( (string) ( $p['fb_token'] ?? '' ) );
		$feed  = esc_url_raw( trim( (string) ( $p['fb_feed'] ?? '' ) ), array( 'http', 'https' ) );
		return array(
			'via'      => 'rss' === ( $p['fb_via'] ?? '' ) ? 'rss' : 'graph',
			'page'     => GAP_Facebook::normalize_page( $p['fb_page'] ?? '' ),
			'token'    => '' !== $token ? preg_replace( '/[^A-Za-z0-9|_.-]/', '', $token ) : (string) $was['token'],
			'feed'     => (string) $feed,
			'text'     => 'rewrite' === ( $p['fb_text'] ?? '' ) ? 'rewrite' : 'copy',
			'per_run'  => min( GAP_Facebook::MAX_PER_RUN, max( 1, (int) ( $p['fb_per_run'] ?? 3 ) ) ),
			'initial'  => min( GAP_Facebook::FETCH, max( 0, (int) ( $p['fb_initial'] ?? 0 ) ) ),
			'link'     => empty( $p['fb_link'] ) ? 0 : 1,
		);
	}

	public static function handle_task_action() {
		$id = (int) ( $_GET['id'] ?? 0 ); // phpcs:ignore
		self::guard( 'gap_task_action_' . $id );
		$task = GAP_DB::get_task( $id );
		if ( ! $task ) {
			self::redirect( 'gap-tasks', __( 'Task not found.', 'ai-auto-poster' ), array( 'gap_err' => 1 ) );
		}

		switch ( sanitize_key( $_GET['do'] ?? '' ) ) { // phpcs:ignore
			case 'delete':
				GAP_Scheduler::unschedule( $id );
				GAP_DB::delete_task( $id );
				self::redirect( 'gap-tasks', __( 'Task deleted.', 'ai-auto-poster' ) );
				break;
			case 'toggle':
				GAP_DB::update_task( $id, array( 'active' => $task->active ? 0 : 1 ) );
				GAP_Scheduler::schedule_task( GAP_DB::get_task( $id ) );
				self::redirect( 'gap-tasks', $task->active ? __( 'Task disabled.', 'ai-auto-poster' ) : __( 'Task enabled.', 'ai-auto-poster' ) );
				break;
			case 'check':
				$res = GAP_Facebook::check( $task );
				if ( is_wp_error( $res ) ) {
					self::redirect( 'gap-tasks', $res->get_error_message(), array( 'gap_err' => 1 ) );
				}
				self::redirect( 'gap-tasks', $res );
				break;
			case 'run':
				GAP_Scheduler::queue_now( $id );
				self::redirect( 'gap-tasks', __( 'The task is queued to run. The result will appear in the log in 1–5 minutes.', 'ai-auto-poster' ) );
				break;
		}
		self::redirect( 'gap-tasks' );
	}

	/* =========================================================
	 * Translate into missing languages (Posts screen)
	 * ======================================================= */

	public static function row_action_translate( $actions, $post ) {
		if ( ! GAP_Plugin::supports_type( $post->post_type ) || ! current_user_can( self::CAP ) ) {
			return $actions;
		}
		if ( GAP_Scheduler::translation_queued( $post->ID ) ) {
			$actions['gap_translate'] = '<span class="gap-queued">' . esc_html__( 'Translation queued…', 'ai-auto-poster' ) . '</span>';
			return $actions;
		}
		$missing = GAP_Generator::missing_languages( $post->ID );
		if ( $missing ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=gap_translate&post=' . (int) $post->ID ), 'gap_translate_' . (int) $post->ID );
			/* translators: %s: comma-separated language codes, e.g. "ru, en". */
			$label                    = sprintf( __( 'Translate into missing languages (%s)', 'ai-auto-poster' ), implode( ', ', $missing ) );
			$actions['gap_translate'] = sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $label ) );
		}
		return $actions;
	}

	public static function bulk_action_register( $actions ) {
		if ( current_user_can( self::CAP ) && GAP_Generator::polylang_active() ) {
			$actions['gap_translate_missing'] = __( 'Translate into missing languages (AI Auto Poster)', 'ai-auto-poster' );
		}
		if ( current_user_can( self::CAP ) && GAP_Plugin::images_supported() ) {
			$actions['gap_generate_image'] = __( 'Generate featured image (AI Auto Poster)', 'ai-auto-poster' );
		}
		return $actions;
	}

	public static function bulk_action_handle( $redirect, $action, $post_ids ) {
		if ( 'gap_generate_image' === $action ) {
			return self::bulk_image( $redirect, $post_ids );
		}
		if ( 'gap_translate_missing' !== $action || ! current_user_can( self::CAP ) ) {
			return $redirect;
		}
		$queued  = 0;
		$skipped = 0;
		foreach ( array_map( 'intval', (array) $post_ids ) as $id ) {
			if ( GAP_Plugin::supports_type( get_post_type( $id ) ) && GAP_Generator::missing_languages( $id ) && GAP_Scheduler::queue_translation( $id ) ) {
				++$queued;
			} else {
				++$skipped;
			}
		}
		if ( $queued ) {
			spawn_cron();
		}
		return add_query_arg(
			array(
				'gap_tr_queued'  => $queued,
				'gap_tr_skipped' => $skipped,
			),
			$redirect
		);
	}

	public static function handle_translate() {
		$id = (int) ( $_GET['post'] ?? 0 ); // phpcs:ignore
		self::guard( 'gap_translate_' . $id );
		$queued = GAP_Plugin::supports_type( get_post_type( $id ) ) && GAP_Generator::missing_languages( $id ) && GAP_Scheduler::queue_translation( $id );
		if ( $queued ) {
			spawn_cron();
		}
		$back = wp_get_referer() ?: admin_url( 'edit.php' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'gap_tr_queued'  => $queued ? 1 : 0,
					'gap_tr_skipped' => $queued ? 0 : 1,
				),
				remove_query_arg( array( 'gap_tr_queued', 'gap_tr_skipped' ), $back )
			)
		);
		exit;
	}

	public static function translate_notice() {
		if ( ! isset( $_GET['gap_tr_queued'] ) ) { // phpcs:ignore
			return;
		}
		$queued  = (int) $_GET['gap_tr_queued']; // phpcs:ignore
		$skipped = (int) ( $_GET['gap_tr_skipped'] ?? 0 ); // phpcs:ignore
		if ( $queued ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
				/* translators: %d: number of posts queued for translation. */
				esc_html( sprintf( _n( '%d post queued for translation. Translations will appear in a few minutes; see the AI Auto Poster log for the result.', '%d posts queued for translation. Translations will appear in a few minutes; see the AI Auto Poster log for the result.', $queued, 'ai-auto-poster' ), $queued ) ),
				esc_url( admin_url( 'admin.php?page=gap-logs' ) ),
				esc_html__( 'Log', 'ai-auto-poster' )
			);
		}
		if ( $skipped ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				/* translators: %d: number of skipped posts. */
				esc_html( sprintf( _n( '%d post skipped: it already has all languages, has no language set, or is already queued.', '%d posts skipped: they already have all languages, have no language set, or are already queued.', $skipped, 'ai-auto-poster' ), $skipped ) )
			);
		}
	}

	/* =========================================================
	 * Generate a featured image (Posts screen)
	 * ======================================================= */

	/**
	 * Only while image generation is configured: "generate" for posts without a featured image,
	 * "regenerate" ($replace) for posts with one.
	 */
	private static function can_add_image( $post_id, $replace = false ) {
		$type = get_post_type( $post_id );
		return GAP_Plugin::supports_type( $type )
			&& post_type_supports( $type, 'thumbnail' )
			&& has_post_thumbnail( $post_id ) === (bool) $replace
			&& GAP_Plugin::images_supported();
	}

	/** A manual request starts a fresh series of attempts. */
	private static function queue_manual_image( $post_id, $replace ) {
		delete_post_meta( $post_id, '_gap_image_last' );
		delete_post_meta( $post_id, '_gap_image_attempts' );
		return GAP_Scheduler::queue_image( $post_id, 0, $replace );
	}

	/** "Image" column of the Posts list; WordPress lists it under Screen Options, where it can be hidden. */
	public static function add_image_column( $columns ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && $screen->post_type && ! post_type_supports( $screen->post_type, 'thumbnail' ) ) {
			return $columns;
		}
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'title' === $key ) {
				$out['gap_image'] = __( 'Image', 'ai-auto-poster' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out['gap_image'] ) ) {
			$out['gap_image'] = __( 'Image', 'ai-auto-poster' );
		}
		return $out;
	}

	public static function render_image_column( $column, $post_id ) {
		if ( 'gap_image' !== $column ) {
			return;
		}
		$thumb = get_the_post_thumbnail( $post_id, 'thumbnail', array( 'alt' => '' ) );
		$edit  = get_edit_post_link( $post_id );
		$img   = $thumb ? $thumb : '<span class="dashicons dashicons-format-image gap-col-empty" aria-hidden="true"></span>';
		echo $edit ? '<a href="' . esc_url( $edit ) . '">' . $img . '</a>' : $img; // phpcs:ignore -- core thumbnail markup.

		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$job = GAP_Jobs::get( 'image', $post_id );
		if ( $job && ! $job['stale'] ) {
			$text = '' !== $job['stage'] ? $job['stage'] : __( 'Starting…', 'ai-auto-poster' );
			echo '<div class="gap-col-state"><span class="spinner is-active"></span>' . esc_html( $text ) . '</div>';
			return;
		}
		if ( GAP_Scheduler::image_queued( $post_id ) ) {
			echo '<div class="gap-col-state">' . esc_html__( 'Image queued…', 'ai-auto-poster' ) . '</div>';
			return;
		}
		if ( ! GAP_Plugin::images_supported() ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=gap_image&post=' . (int) $post_id ), 'gap_image_' . (int) $post_id );
		if ( $thumb ) {
			printf(
				'<div class="gap-col-action"><a href="%s" onclick="return confirm(\'%s\');">%s</a></div>',
				esc_url( add_query_arg( 'replace', 1, $url ) ),
				esc_js( __( 'Generate a new featured image? It replaces the current one on this post and on translations that show the same or a generated image. The old image stays in the Media Library.', 'ai-auto-poster' ) ),
				esc_html__( 'Regenerate', 'ai-auto-poster' )
			);
		} else {
			printf( '<div class="gap-col-action"><a href="%s">%s</a></div>', esc_url( $url ), esc_html__( 'Generate', 'ai-auto-poster' ) );
		}
	}

	public static function image_column_styles() {
		if ( ! GAP_Plugin::supports_type( get_current_screen()->post_type ?? '' ) ) {
			return;
		}
		echo '<style>
			.fixed .column-gap_image{width:84px}
			.column-gap_image img{width:64px;height:64px;object-fit:cover;display:block;border-radius:2px}
			.column-gap_image .gap-col-empty{width:64px;height:64px;font-size:40px;line-height:64px;text-align:center;color:#c3c4c7;background:#f6f7f7;border-radius:2px}
			.column-gap_image .gap-col-action,.column-gap_image .gap-col-state{margin-top:4px;font-size:12px;line-height:1.4}
			.column-gap_image .gap-col-state{color:#646970}
			.column-gap_image .spinner{float:none;width:12px;height:12px;margin:0 4px 0 0;background-size:12px 12px;vertical-align:-1px}
		</style>';
	}

	private static function bulk_image( $redirect, $post_ids ) {
		if ( ! current_user_can( self::CAP ) ) {
			return $redirect;
		}
		$queued  = 0;
		$skipped = 0;
		foreach ( array_map( 'intval', (array) $post_ids ) as $id ) {
			if ( self::can_add_image( $id ) && self::queue_manual_image( $id, false ) ) {
				++$queued;
			} else {
				++$skipped;
			}
		}
		if ( $queued ) {
			spawn_cron();
		}
		return add_query_arg(
			array(
				'gap_img_queued'  => $queued,
				'gap_img_skipped' => $skipped,
			),
			$redirect
		);
	}

	public static function handle_image() {
		$id = (int) ( $_GET['post'] ?? 0 ); // phpcs:ignore
		self::guard( 'gap_image_' . $id );
		$replace = ! empty( $_GET['replace'] ); // phpcs:ignore
		$queued  = self::can_add_image( $id, $replace ) && self::queue_manual_image( $id, $replace );
		if ( $queued ) {
			spawn_cron();
		}
		$back = wp_get_referer() ?: admin_url( 'edit.php' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'gap_img_queued'  => $queued ? 1 : 0,
					'gap_img_skipped' => $queued ? 0 : 1,
				),
				remove_query_arg( array( 'gap_img_queued', 'gap_img_skipped' ), $back )
			)
		);
		exit;
	}

	/* ---------- Post editor box ---------- */

	/** Sidebar box of the post editor (block and classic), shown while image generation is configured. */
	public static function add_image_box( $post_type, $post = null ) {
		if ( ! GAP_Plugin::supports_type( $post_type ) || ! post_type_supports( $post_type, 'thumbnail' ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) || ! GAP_Plugin::images_supported() ) {
			return;
		}
		add_meta_box( 'gap-image-box', 'AI Auto Poster', array( __CLASS__, 'render_image_box' ), $post_type, 'side', 'low' );
	}

	public static function render_image_box( $post ) {
		echo '<style>#gap-post-image .gap-err{color:#d63638}#gap-post-image .spinner{float:none;margin:0 0 0 4px}</style>';
		echo '<div id="gap-post-image" data-post="' . (int) $post->ID . '">';
		echo '<p class="gap-post-image-status"></p>';
		echo '<p><button type="button" class="button gap-post-image-btn" hidden></button> <span class="spinner"></span></p>';
		echo '</div>';
	}

	public static function image_box_assets( $hook ) {
		$type = get_current_screen()->post_type ?? '';
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! GAP_Plugin::supports_type( $type ) || ! post_type_supports( $type, 'thumbnail' ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) || ! GAP_Plugin::images_supported() ) {
			return;
		}
		$post_id = (int) ( $_GET['post'] ?? 0 ); // phpcs:ignore
		wp_enqueue_script( 'gap-post-image', GAP_URL . 'assets/post-image.js', array(), GAP_VERSION, true );
		wp_localize_script(
			'gap-post-image',
			'GAP_POST_IMAGE',
			array(
				'ajax'   => admin_url( 'admin-ajax.php' ),
				'nonce'  => wp_create_nonce( 'gap_ajax' ),
				'status' => $post_id ? self::post_image_status( $post_id ) : array(
					'state' => 'idle',
					'text'  => '',
				),
				'i18n'   => array(
					'generate'   => __( 'Generate image', 'ai-auto-poster' ),
					'regenerate' => __( 'Regenerate image', 'ai-auto-poster' ),
					'confirm'    => __( 'Generate a new featured image? It replaces the current one on this post and on translations that show the same or a generated image. The old image stays in the Media Library.', 'ai-auto-poster' ),
					'noImage'  => __( 'The post has no featured image.', 'ai-auto-poster' ),
					'hasImage' => __( 'The post has a featured image.', 'ai-auto-poster' ),
					'error'    => __( 'Error: %s', 'ai-auto-poster' ),
				),
			)
		);
	}

	/**
	 * @return array { state: idle|queued|running|done|failed, text: string, thumb?: int, html?: string }
	 */
	private static function post_image_status( $post_id ) {
		$job = GAP_Jobs::get( 'image', $post_id );
		if ( $job && ! $job['stale'] ) {
			return array(
				'state' => 'running',
				'text'  => sprintf(
					/* translators: 1: current step, 2: elapsed time, e.g. "2 mins". */
					__( '%1$s · running for %2$s', 'ai-auto-poster' ),
					'' !== $job['stage'] ? $job['stage'] : __( 'Starting', 'ai-auto-poster' ),
					human_time_diff( $job['started'], time() )
				),
			);
		}
		$next = wp_next_scheduled( GAP_Scheduler::HOOK_IMAGE, array( (int) $post_id ) );
		if ( $next ) {
			return array(
				'state' => 'queued',
				'text'  => $next <= time() - 60
					? __( 'Queued. Waiting for WP-Cron, which starts when the site gets a visit.', 'ai-auto-poster' )
					/* translators: %s: time, e.g. "14:05". */
					: sprintf( __( 'Queued, starts at %s.', 'ai-auto-poster' ), wp_date( 'H:i', max( $next, time() ) ) ),
			);
		}
		$pending = (int) get_post_meta( $post_id, '_gap_image_pending', true );
		if ( $pending && time() - $pending < GAP_Jobs::STALE ) {
			return array(
				'state' => 'queued',
				'text'  => __( 'Starting…', 'ai-auto-poster' ),
			);
		}
		$thumb = (int) get_post_thumbnail_id( $post_id );
		if ( $thumb ) {
			return array(
				'state' => 'done',
				'text'  => __( 'The post has a featured image.', 'ai-auto-poster' ),
				'thumb' => $thumb,
				'html'  => function_exists( '_wp_post_thumbnail_html' ) ? _wp_post_thumbnail_html( $thumb, $post_id ) : '',
			);
		}
		$last = get_post_meta( $post_id, '_gap_image_last', true );
		if ( is_array( $last ) && in_array( $last['level'] ?? '', array( 'error', 'warning' ), true ) ) {
			return array(
				'state' => 'failed',
				'text'  => (string) $last['message'],
			);
		}
		return array(
			'state' => 'idle',
			'text'  => '',
		);
	}

	private static function post_image_guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'ai-auto-poster' ) ), 403 );
		}
		check_ajax_referer( 'gap_ajax', 'nonce' );
		$post = get_post( (int) ( $_POST['post'] ?? 0 ) ); // phpcs:ignore
		if ( ! $post || ! GAP_Plugin::supports_type( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			wp_send_json_error( array( 'message' => __( 'Post not found.', 'ai-auto-poster' ) ) );
		}
		return $post;
	}

	public static function ajax_post_image() {
		$post = self::post_image_guard();
		if ( 'auto-draft' === $post->post_status ) {
			wp_send_json_error( array( 'message' => __( 'Save the post first: the image is made from its saved title and text.', 'ai-auto-poster' ) ) );
		}
		$replace = ! empty( $_POST['replace'] ); // phpcs:ignore
		if ( ! $replace && has_post_thumbnail( $post->ID ) ) {
			wp_send_json_error( array( 'message' => __( 'The saved post already has a featured image. Remove it and update the post first.', 'ai-auto-poster' ) ) );
		}
		if ( $replace && ! has_post_thumbnail( $post->ID ) ) {
			wp_send_json_error( array( 'message' => __( 'The saved post has no featured image to replace. Update the post first.', 'ai-auto-poster' ) ) );
		}
		$problem = GAP_Plugin::images_problem();
		if ( '' !== $problem ) {
			wp_send_json_error( array( 'message' => $problem ) );
		}
		if ( self::queue_manual_image( $post->ID, $replace ) ) {
			spawn_cron();
		}
		wp_send_json_success( self::post_image_status( $post->ID ) );
	}

	public static function ajax_post_image_status() {
		$post = self::post_image_guard();
		wp_send_json_success( self::post_image_status( $post->ID ) );
	}

	public static function image_notice() {
		if ( ! isset( $_GET['gap_img_queued'] ) ) { // phpcs:ignore
			return;
		}
		$queued  = (int) $_GET['gap_img_queued']; // phpcs:ignore
		$skipped = (int) ( $_GET['gap_img_skipped'] ?? 0 ); // phpcs:ignore
		if ( $queued ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
				/* translators: %d: number of posts queued for image generation. */
				esc_html( sprintf( _n( '%d post queued for image generation. The image will appear in a few minutes; see the AI Auto Poster log for the result.', '%d posts queued for image generation. Images will appear in a few minutes; see the AI Auto Poster log for the result.', $queued, 'ai-auto-poster' ), $queued ) ),
				esc_url( admin_url( 'admin.php?page=gap-logs' ) ),
				esc_html__( 'Log', 'ai-auto-poster' )
			);
		}
		if ( $skipped ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				/* translators: %d: number of skipped posts. */
				esc_html( sprintf( _n( '%d post skipped: it already has a featured image, image generation is off in the settings, or it is already queued.', '%d posts skipped: they already have a featured image, image generation is off in the settings, or they are already queued.', $skipped, 'ai-auto-poster' ), $skipped ) )
			);
		}
	}

	/* =========================================================
	 * Test generation
	 * ======================================================= */

	public static function page_test() {
		$s       = GAP_Plugin::settings();
		$task_id = (int) ( $_GET['task'] ?? 0 ); // phpcs:ignore
		$tasks   = GAP_DB::get_tasks();
		?>
		<div class="wrap gap-test">
			<h1><?php esc_html_e( 'Test generation', 'ai-auto-poster' ); ?></h1>
			<?php self::cron_notice(); ?>
			<p><?php esc_html_e( 'Generates an article (with translations and an image) without saving it. The result can be saved as drafts.', 'ai-auto-poster' ); ?></p>

			<form id="gap-test-form">
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Use task settings', 'ai-auto-poster' ); ?></th>
						<td>
							<select id="gap-test-task">
								<option value=""><?php esc_html_e( '— None —', 'ai-auto-poster' ); ?></option>
								<?php foreach ( $tasks as $t ) : ?>
									<?php
									if ( self::is_facebook( $t ) ) {
										continue;
									}
									?>
									<option value="<?php echo (int) $t->id; ?>" <?php selected( $task_id, (int) $t->id ); ?>><?php echo esc_html( $t->name ?: '#' . $t->id ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="gap-test-prompt"><?php esc_html_e( 'Prompt', 'ai-auto-poster' ); ?></label></th>
						<td><textarea id="gap-test-prompt" name="prompt" rows="8" class="large-text"><?php echo esc_textarea( $s['master_prompt'] ); ?></textarea></td>
					</tr>
					<tr>
						<th><label for="gap-test-keywords"><?php esc_html_e( 'Keywords', 'ai-auto-poster' ); ?></label></th>
						<td><input type="text" id="gap-test-keywords" name="keywords" class="large-text" required></td>
					</tr>
					<tr>
						<th><label for="gap-test-chars"><?php esc_html_e( 'Number of characters', 'ai-auto-poster' ); ?></label></th>
						<td><input type="number" id="gap-test-chars" name="chars" min="<?php echo (int) self::MIN_CHARS; ?>" max="<?php echo (int) self::MAX_CHARS; ?>" step="100" value="3000"></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Languages', 'ai-auto-poster' ); ?></th>
						<td><?php self::language_checkboxes( 'languages', GAP_Generator::resolve_languages( '' ) ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Image', 'ai-auto-poster' ); ?></th>
						<td><label><input type="checkbox" id="gap-test-image" name="image" value="1" <?php echo GAP_Plugin::images_supported() ? 'checked' : 'disabled'; ?>> <?php esc_html_e( 'Generate an image', 'ai-auto-poster' ); ?></label><?php self::images_note(); ?></td>
					</tr>
				</table>
				<p>
					<button type="submit" class="button button-primary" id="gap-test-run"><?php esc_html_e( 'Generate', 'ai-auto-poster' ); ?></button>
					<span class="spinner" id="gap-test-spinner"></span>
				</p>
			</form>

			<ol id="gap-test-progress" class="gap-progress"></ol>

			<div id="gap-test-result" hidden>
				<div id="gap-test-image-box" class="gap-image-box" hidden></div>
				<h2 class="nav-tab-wrapper" id="gap-test-tabs"></h2>
				<div id="gap-test-articles"></div>

				<h2><?php esc_html_e( 'Save', 'ai-auto-poster' ); ?></h2>
				<p>
					<?php esc_html_e( 'Category:', 'ai-auto-poster' ); ?>
					<?php
					self::category_dropdown(
						array(
							'name'     => 'gap_test_category',
							'id'       => 'gap-test-category',
							'selected' => (int) get_option( 'default_category' ),
						)
					);
					?>
					<button type="button" class="button button-secondary" id="gap-test-save"><?php esc_html_e( 'Save as drafts', 'ai-auto-poster' ); ?></button>
					<span class="spinner" id="gap-test-save-spinner"></span>
				</p>
				<div id="gap-test-saved"></div>
			</div>
		</div>
		<?php
	}

	private static function ajax_guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'ai-auto-poster' ) ), 403 );
		}
		check_ajax_referer( 'gap_ajax', 'nonce' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}
	}

	private static function test_key( $token ) {
		return 'gap_test_' . get_current_user_id() . '_' . preg_replace( '/[^a-z0-9]/', '', (string) $token );
	}

	private static function test_state() {
		$token = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) ); // phpcs:ignore
		$state = $token ? get_transient( self::test_key( $token ) ) : false;
		if ( ! is_array( $state ) ) {
			wp_send_json_error( array( 'message' => __( 'The test result has expired. Generate it again.', 'ai-auto-poster' ) ) );
		}
		return array( $token, $state );
	}

	private static function article_payload( array $a, $lang ) {
		return array(
			'lang'             => $lang,
			'title'            => $a['title'],
			'content'          => $a['content'],
			'excerpt'          => $a['excerpt'],
			'meta_description' => $a['meta_description'],
			'focus_keyword'    => $a['focus_keyword'],
			'tags'             => $a['tags'],
			'image_prompt'     => $a['image_prompt'],
			'length'           => GAP_Generator::text_length( $a['content'] ),
			'usage'            => $a['usage'] ?? array(),
		);
	}

	public static function ajax_test_text() {
		self::ajax_guard();
		$p        = wp_unslash( $_POST ); // phpcs:ignore
		$keywords = sanitize_text_field( $p['keywords'] ?? '' );
		if ( '' === $keywords ) {
			wp_send_json_error( array( 'message' => __( 'Enter keywords.', 'ai-auto-poster' ) ) );
		}
		$chars = min( self::MAX_CHARS, max( self::MIN_CHARS, (int) ( $p['chars'] ?? 3000 ) ) );
		$langs = GAP_Generator::resolve_languages( implode( ',', array_map( 'sanitize_key', (array) ( $p['languages'] ?? array() ) ) ) );
		$image = ! empty( $p['image'] ) && GAP_Plugin::images_supported();
		$start = microtime( true );

		$article = GAP_Generator::generate_article(
			array(
				'prompt'   => sanitize_textarea_field( $p['prompt'] ?? '' ),
				'keywords' => $keywords,
				'chars'    => $chars,
				'language' => $langs[0],
				'image'    => $image,
			)
		);
		if ( is_wp_error( $article ) ) {
			wp_send_json_error( array( 'message' => $article->get_error_message() ) );
		}

		$token = strtolower( wp_generate_password( 20, false ) );
		set_transient(
			self::test_key( $token ),
			array(
				'keywords' => $keywords,
				'langs'    => $langs,
				'articles' => array( $langs[0] => $article ),
				'image'    => null,
			),
			self::TEST_TTL
		);

		wp_send_json_success(
			array(
				'token'   => $token,
				'primary' => $langs[0],
				'pending' => array_slice( $langs, 1 ),
				'image'   => $image,
				'target'  => $chars,
				'seconds' => round( microtime( true ) - $start, 1 ),
				'article' => self::article_payload( $article, $langs[0] ),
			)
		);
	}

	public static function ajax_test_translate() {
		self::ajax_guard();
		list( $token, $state ) = self::test_state();
		$lang = sanitize_key( wp_unslash( $_POST['lang'] ?? '' ) ); // phpcs:ignore
		if ( ! in_array( $lang, $state['langs'], true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown language.', 'ai-auto-poster' ) ) );
		}
		$start = microtime( true );
		$t     = GAP_Generator::translate_article( reset( $state['articles'] ), $lang );
		if ( is_wp_error( $t ) ) {
			wp_send_json_error( array( 'message' => $t->get_error_message() ) );
		}
		// Re-read: translations for different languages may finish in any order.
		$state                      = get_transient( self::test_key( $token ) ) ?: $state;
		$state['articles'][ $lang ] = $t;
		set_transient( self::test_key( $token ), $state, self::TEST_TTL );
		wp_send_json_success(
			array(
				'seconds' => round( microtime( true ) - $start, 1 ),
				'article' => self::article_payload( $t, $lang ),
			)
		);
	}

	public static function ajax_test_image() {
		self::ajax_guard();
		list( $token, $state ) = self::test_state();
		$primary = reset( $state['articles'] );
		$start   = microtime( true );
		$img     = GAP_Generator::generate_image( $primary['image_prompt'] ?: $primary['title'] );
		if ( is_wp_error( $img ) ) {
			wp_send_json_error( array( 'message' => $img->get_error_message() ) );
		}
		$state          = get_transient( self::test_key( $token ) ) ?: $state;
		$state['image'] = $img;
		set_transient( self::test_key( $token ), $state, self::TEST_TTL );
		wp_send_json_success(
			array(
				'seconds' => round( microtime( true ) - $start, 1 ),
				'src'     => $img['b64'] ? 'data:image/jpeg;base64,' . $img['b64'] : $img['url'],
				'prompt'  => $primary['image_prompt'],
			)
		);
	}

	public static function ajax_test_save() {
		self::ajax_guard();
		list( $token, $state ) = self::test_state();

		// Keep the language order: primary first, then the rest as configured.
		$articles = array();
		foreach ( $state['langs'] as $lang ) {
			if ( isset( $state['articles'][ $lang ] ) ) {
				$articles[ $lang ] = $state['articles'][ $lang ];
			}
		}
		$result = GAP_Generator::publish_set(
			$articles,
			array(
				'status'   => 'draft',
				'author'   => get_current_user_id(),
				'category' => (int) ( $_POST['category'] ?? 0 ), // phpcs:ignore
				'task_id'  => 0,
				'keywords' => $state['keywords'],
			),
			$state['image']
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		delete_transient( self::test_key( $token ) );

		$links = array();
		foreach ( $result['posts'] as $lang => $post_id ) {
			$links[] = array(
				'lang'  => $lang,
				'title' => get_the_title( $post_id ),
				'edit'  => get_edit_post_link( $post_id, 'raw' ),
			);
		}
		wp_send_json_success(
			array(
				'links'    => $links,
				'warnings' => $result['warnings'],
			)
		);
	}

	/* =========================================================
	 * Logs
	 * ======================================================= */

	public static function page_logs() {
		$task_id = (int) ( $_GET['task'] ?? 0 ); // phpcs:ignore
		$logs    = GAP_DB::get_logs( 300, $task_id );
		$names   = array();
		foreach ( GAP_DB::get_tasks() as $t ) {
			$names[ $t->id ] = $t->name ?: '#' . $t->id;
		}
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Log', 'ai-auto-poster' ); ?></h1>
			<?php if ( $task_id ) : ?>
				<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=gap-logs' ) ); ?>"><?php esc_html_e( 'All tasks', 'ai-auto-poster' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">
			<?php self::notice(); ?>
			<div id="gap-jobs"><?php echo self::jobs_html(); // phpcs:ignore -- escaped inside. ?></div>
			<table class="widefat striped gap-table">
				<thead><tr>
					<th style="width:130px"><?php esc_html_e( 'Time', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Task', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Level', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Keywords', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Message', 'ai-auto-poster' ); ?></th>
					<th><?php esc_html_e( 'Post', 'ai-auto-poster' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $logs ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No entries.', 'ai-auto-poster' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $logs as $l ) : ?>
					<tr>
						<td><?php echo self::fmt_gmt( $l->created_at ); // phpcs:ignore ?></td>
						<td><?php echo esc_html( $names[ $l->task_id ] ?? ( $l->task_id ? '#' . $l->task_id : __( 'test', 'ai-auto-poster' ) ) ); ?></td>
						<td><span class="gap-status gap-status-<?php echo esc_attr( $l->level ); ?>"><?php echo esc_html( $l->level ); ?></span></td>
						<td><?php echo esc_html( (string) $l->keywords ); ?></td>
						<td><?php echo esc_html( (string) $l->message ); ?></td>
						<td>
							<?php if ( $l->post_id && get_post( $l->post_id ) ) : ?>
								<a href="<?php echo esc_url( get_edit_post_link( $l->post_id ) ); ?>">#<?php echo (int) $l->post_id; ?></a>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
				<input type="hidden" name="action" value="gap_clear_logs">
				<?php wp_nonce_field( 'gap_clear_logs' ); ?>
				<button class="button" onclick="return confirm('<?php echo esc_js( __( 'Clear the log?', 'ai-auto-poster' ) ); ?>');"><?php esc_html_e( 'Clear log', 'ai-auto-poster' ); ?></button>
			</form>
		</div>
		<?php
	}

	/** "In progress" block of the log page: running jobs first, then the ones waiting in WP-Cron. */
	private static function jobs_html() {
		$running = GAP_Jobs::running();
		$queued  = GAP_Jobs::queued();
		$count   = count( $running ) + count( $queued );
		$types   = GAP_Jobs::types();
		$now     = time();

		ob_start();
		printf( '<div class="gap-jobs" data-count="%d">', (int) $count );
		echo '<h2>' . esc_html__( 'In progress', 'ai-auto-poster' ) . '</h2>';
		if ( ! $count ) {
			echo '<p class="description">' . esc_html__( 'Nothing is running or queued right now.', 'ai-auto-poster' ) . '</p></div>';
			return ob_get_clean();
		}
		echo '<table class="widefat striped gap-table"><thead><tr>';
		echo '<th style="width:110px">' . esc_html__( 'Type', 'ai-auto-poster' ) . '</th>';
		echo '<th>' . esc_html__( 'Item', 'ai-auto-poster' ) . '</th>';
		echo '<th style="width:120px">' . esc_html__( 'State', 'ai-auto-poster' ) . '</th>';
		echo '<th>' . esc_html__( 'Details', 'ai-auto-poster' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $running as $j ) {
			if ( $j['stale'] ) {
				/* translators: %s: time since the last update, e.g. "35 mins". */
				$details = sprintf( __( 'No updates for %s: the run has probably stopped (e.g. a PHP timeout). It will be allowed to start again.', 'ai-auto-poster' ), human_time_diff( $j['updated'], $now ) );
				$state   = '<span class="gap-status gap-status-warning">' . esc_html__( 'stalled', 'ai-auto-poster' ) . '</span>';
			} else {
				$details = sprintf(
					/* translators: 1: current step, 2: elapsed time, e.g. "2 mins". */
					__( '%1$s · running for %2$s', 'ai-auto-poster' ),
					'' !== $j['stage'] ? $j['stage'] : __( 'Starting', 'ai-auto-poster' ),
					human_time_diff( $j['started'], $now )
				);
				$state = '<span class="spinner is-active gap-inline-spinner"></span><span class="gap-status gap-status-info">' . esc_html__( 'running', 'ai-auto-poster' ) . '</span>';
			}
			self::job_row( $types[ $j['type'] ] ?? $j['type'], $j['type'], $j['id'], $state, $details );
		}
		$overdue = false;
		foreach ( $queued as $j ) {
			$late    = $j['time'] <= $now - 60;
			$overdue = $overdue || $late;
			$details = $late
				/* translators: %s: time, e.g. "12 mins". */
				? sprintf( __( 'Waiting for WP-Cron for %s.', 'ai-auto-poster' ), human_time_diff( $j['time'], $now ) )
				/* translators: %s: time, e.g. "14:05". */
				: sprintf( __( 'Starts at %s', 'ai-auto-poster' ), wp_date( 'H:i', max( $j['time'], $now ) ) );
			$state = '<span class="gap-status">' . esc_html__( 'queued', 'ai-auto-poster' ) . '</span>';
			if ( $late ) {
				$state .= sprintf(
					'<br><button type="button" class="button button-small gap-run-now" data-type="%s" data-id="%d">%s</button>',
					esc_attr( $j['type'] ),
					(int) $j['id'],
					esc_html__( 'Run now', 'ai-auto-poster' )
				);
			}
			self::job_row( $types[ $j['type'] ] ?? $j['type'], $j['type'], $j['id'], $state, $details );
		}
		echo '</tbody></table>';
		if ( $overdue ) {
			$problems = GAP_Jobs::cron_problems();
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'WP-Cron does not start the queued jobs.', 'ai-auto-poster' ) . '</strong></p>';
			foreach ( $problems ? $problems : array( __( 'No cause was found automatically: the hosting may limit background requests. Set up a server cron job for wp-cron.php or ask the hosting.', 'ai-auto-poster' ) ) as $p ) {
				echo '<p>' . esc_html( $p ) . '</p>';
			}
			echo '<p>' . esc_html__( '"Run now" starts a job in this browser request instead of WP-Cron; keep this page open until it finishes.', 'ai-auto-poster' ) . '</p></div>';
		}
		echo '<p class="description">' . esc_html__( 'Updates automatically every 10 seconds.', 'ai-auto-poster' ) . '</p></div>';
		return ob_get_clean();
	}

	private static function job_row( $type_label, $type, $id, $state_html, $details ) {
		if ( 'task' === $type ) {
			$task  = GAP_DB::get_task( $id );
			$label = $task ? ( $task->name ?: '#' . $id ) : '#' . $id;
			$link  = admin_url( 'admin.php?page=gap-tasks&action=edit&id=' . (int) $id );
		} else {
			$label = get_post( $id ) ? ( get_the_title( $id ) ?: '#' . $id ) : '#' . $id;
			$link  = get_edit_post_link( $id, 'raw' );
		}
		printf(
			'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
			esc_html( $type_label ),
			$link ? sprintf( '<a href="%s">%s</a>', esc_url( $link ), esc_html( $label ) ) : esc_html( $label ),
			wp_kses_post( $state_html ),
			esc_html( $details )
		);
	}

	/** Runs a queued job in this request; the log page keeps polling for its progress meanwhile. */
	public static function ajax_run_now() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'ai-auto-poster' ) ), 403 );
		}
		check_ajax_referer( 'gap_ajax', 'nonce' );
		$type = sanitize_key( $_POST['type'] ?? '' ); // phpcs:ignore
		$id   = (int) ( $_POST['id'] ?? 0 ); // phpcs:ignore
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore -- may be disabled by the host.
		}
		if ( ! GAP_Jobs::run_now( $type, $id ) ) {
			wp_send_json_error( array( 'message' => __( 'The job is no longer queued: it has already started or finished.', 'ai-auto-poster' ) ) );
		}
		wp_send_json_success( array( 'html' => self::jobs_html() ) );
	}

	public static function ajax_jobs() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'ai-auto-poster' ) ), 403 );
		}
		check_ajax_referer( 'gap_ajax', 'nonce' );
		wp_send_json_success( array( 'html' => self::jobs_html() ) );
	}

	public static function handle_clear_logs() {
		self::guard( 'gap_clear_logs' );
		GAP_DB::clear_logs();
		self::redirect( 'gap-logs', __( 'Log cleared.', 'ai-auto-poster' ) );
	}

	/* =========================================================
	 * Settings
	 * ======================================================= */

	public static function page_settings() {
		$s         = GAP_Plugin::settings();
		$providers = GAP_Plugin::providers();
		$key_const = defined( 'GAP_API_KEY' ) && GAP_API_KEY;
		$saved     = __( '•••••••• (saved)', 'ai-auto-poster' );
		$qualities = array(
			'low'    => __( 'Quality: low (cheapest)', 'ai-auto-poster' ),
			'medium' => __( 'Quality: medium', 'ai-auto-poster' ),
			'high'   => __( 'Quality: high', 'ai-auto-poster' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AI Auto Poster settings', 'ai-auto-poster' ); ?></h1>
			<?php self::notice(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gap_save_settings">
				<?php wp_nonce_field( 'gap_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="gap-provider"><?php esc_html_e( 'Provider', 'ai-auto-poster' ); ?></label></th>
						<td>
							<select id="gap-provider" name="provider">
								<?php foreach ( $providers as $id => $p ) : ?>
									<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['provider'], $id ); ?>><?php echo esc_html( $p['title'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php echo wp_kses_post( __( 'Detected automatically from the key: <code>gsk_…</code> is Groq, <code>xai-…</code> is xAI Grok. The image service is configured separately below.', 'ai-auto-poster' ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="gap-key"><?php esc_html_e( 'API key', 'ai-auto-poster' ); ?></label></th>
						<td>
							<?php if ( $key_const ) : ?>
								<p><?php echo wp_kses_post( __( 'The key is set by the <code>GAP_API_KEY</code> constant in wp-config.php.', 'ai-auto-poster' ) ); ?></p>
							<?php else : ?>
								<input type="password" id="gap-key" name="api_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $s['api_key'] ? $saved : __( 'gsk_… or xai-…', 'ai-auto-poster' ) ); ?>">
								<p class="description"><?php echo wp_kses_post( __( 'Leave empty to keep the saved key. It is safer to set it in wp-config.php: <code>define( \'GAP_API_KEY\', \'gsk_...\' );</code>', 'ai-auto-poster' ) ); ?></p>
							<?php endif; ?>
							<p>
								<button type="button" class="button" id="gap-check"><?php esc_html_e( 'Check connection', 'ai-auto-poster' ); ?></button>
								<span class="spinner" id="gap-check-spinner"></span>
							</p>
							<div id="gap-check-result"></div>
						</td>
					</tr>
					<tr>
						<th><label for="gap-text-model"><?php esc_html_e( 'Text model', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="text" id="gap-text-model" name="text_model" class="regular-text" list="gap-models" value="<?php echo esc_attr( $s['text_model'] ); ?>">
							<p class="description">
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: 1: default Groq model, 2: default xAI model. */
									__( 'Defaults: Groq — <code>%1$s</code>, xAI — <code>%2$s</code>. The list of available models appears after checking the connection.', 'ai-auto-poster' ),
									esc_html( $providers['groq']['text_model'] ),
									esc_html( $providers['xai']['text_model'] )
								)
							);
							?>
							</p>
						</td>
					</tr>
					<datalist id="gap-models"></datalist>
					<tr><th colspan="2"><h2 class="gap-section"><?php esc_html_e( 'Post types', 'ai-auto-poster' ); ?></h2></th></tr>
					<tr>
						<th><?php esc_html_e( 'Apply to', 'ai-auto-poster' ); ?></th>
						<td>
							<?php $enabled = GAP_Plugin::enabled_post_types(); ?>
							<?php foreach ( GAP_Plugin::post_type_options() as $slug => $label ) : ?>
								<label class="gap-radio"><input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $enabled, true ) ); ?>> <?php echo esc_html( $label ); ?> <code><?php echo esc_html( $slug ); ?></code></label><br>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Standard and custom post types that get the "Image" column, the AI Auto Poster box in the editor, image generation and "Translate into missing languages". Images need a type with featured images; translations need a type that Polylang or WPML translates. Generation tasks always create posts.', 'ai-auto-poster' ); ?></p>
						</td>
					</tr>
					<tr><th colspan="2"><h2 class="gap-section"><?php esc_html_e( 'Images', 'ai-auto-poster' ); ?></h2></th></tr>
					<tr>
						<th><?php esc_html_e( 'Image service', 'ai-auto-poster' ); ?></th>
						<td>
							<?php foreach ( GAP_Plugin::image_providers() as $id => $label ) : ?>
								<label class="gap-radio"><input type="radio" name="image_provider" value="<?php echo esc_attr( $id ); ?>" <?php checked( $s['image_provider'], $id ); ?>> <?php echo esc_html( $label ); ?></label><br>
							<?php endforeach; ?>
							<?php $problem = GAP_Plugin::images_problem(); ?>
							<?php if ( 'none' !== $s['image_provider'] && '' !== $problem ) : ?>
								<p class="gap-err"><?php echo esc_html( $problem ); ?></p>
							<?php endif; ?>
						</td>
					</tr>

					<tr class="gap-img gap-img-horde">
						<th><label for="gap-horde-key"><?php esc_html_e( 'AI Horde API key', 'ai-auto-poster' ); ?></label></th>
						<td>
							<?php if ( defined( 'GAP_HORDE_API_KEY' ) && GAP_HORDE_API_KEY ) : ?>
								<p><?php echo wp_kses_post( __( 'Set by the <code>GAP_HORDE_API_KEY</code> constant in wp-config.php.', 'ai-auto-poster' ) ); ?></p>
							<?php else : ?>
								<input type="password" id="gap-horde-key" name="horde_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $s['horde_key'] ? $saved : __( 'optional', 'ai-auto-poster' ) ); ?>">
								<p class="description"><?php echo wp_kses_post( __( 'Recommended. Without a key the anonymous key is used: it works, but anonymous jobs are served last, so when the Horde is busy they often wait longer than 20 minutes and are dropped. A free personal key (no email needed) is available at <a href="https://aihorde.net/register" target="_blank" rel="noopener">aihorde.net/register</a>; it is served before anonymous jobs, and kudos (earned e.g. by rating images on the Horde) raise the priority further. Leave empty to keep the saved key.', 'ai-auto-poster' ) ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr class="gap-img gap-img-horde">
						<th><label for="gap-horde-model"><?php esc_html_e( 'AI Horde model', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="text" id="gap-horde-model" name="horde_model" class="regular-text" value="<?php echo esc_attr( $s['horde_model'] ); ?>">
							<p class="description"><?php echo wp_kses_post( sprintf(
								/* translators: %s: default model list. */
								__( 'Default: <code>%s</code>. Separate models with commas: the more models, the more workers can take the job. Empty means any available model (fastest, but quality varies). The models currently online, with their queues, are at <a href="https://aihorde.net/api/v2/status/models?type=image" target="_blank" rel="noopener">aihorde.net</a>. Images are 1024×576 (704×384 when the Horde is busy).', 'ai-auto-poster' ),
								esc_html( GAP_Plugin::HORDE_MODELS )
							) ); ?></p>
						</td>
					</tr>

					<tr class="gap-img gap-img-horde">
						<th><label for="gap-horde-wait"><?php esc_html_e( 'Maximum wait, min', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="number" id="gap-horde-wait" name="horde_wait" min="5" max="60" value="<?php echo (int) $s['horde_wait']; ?>">
							<p class="description"><?php esc_html_e( 'How long a task or a "Generate image" action waits for AI Horde (the test page waits at most 9 minutes). The Horde itself drops a request that no worker has taken for about 20 minutes, so a longer wait only helps when the image is already being generated. When the queue is too long, the image is retried automatically in 15 minutes, up to 3 attempts, also for posts a task has just published without one.', 'ai-auto-poster' ); ?></p>
						</td>
					</tr>

					<tr class="gap-img gap-img-cloudflare">
						<th><label for="gap-cf-account"><?php esc_html_e( 'Cloudflare Account ID', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="text" id="gap-cf-account" name="cf_account" class="regular-text" value="<?php echo esc_attr( $s['cf_account'] ); ?>">
							<p class="description"><?php echo wp_kses_post( __( 'Free account at <a href="https://dash.cloudflare.com/sign-up" target="_blank" rel="noopener">dash.cloudflare.com</a> → <em>AI → Workers AI → Use REST API</em>: the Account ID and the «Create a Workers AI API Token» button are there. The free daily Workers AI allowance easily covers a few images a day; above it, requests are rejected without a paid plan.', 'ai-auto-poster' ) ); ?></p>
						</td>
					</tr>
					<tr class="gap-img gap-img-cloudflare">
						<th><label for="gap-cf-token"><?php esc_html_e( 'Cloudflare API token', 'ai-auto-poster' ); ?></label></th>
						<td>
							<?php if ( defined( 'GAP_CF_API_TOKEN' ) && GAP_CF_API_TOKEN ) : ?>
								<p><?php echo wp_kses_post( __( 'Set by the <code>GAP_CF_API_TOKEN</code> constant in wp-config.php.', 'ai-auto-poster' ) ); ?></p>
							<?php else : ?>
								<input type="password" id="gap-cf-token" name="cf_token" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $s['cf_token'] ? $saved : '' ); ?>">
								<p class="description"><?php esc_html_e( 'Leave empty to keep the saved token.', 'ai-auto-poster' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr class="gap-img gap-img-cloudflare">
						<th><label for="gap-cf-model"><?php esc_html_e( 'Cloudflare model', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="text" id="gap-cf-model" name="cf_model" class="regular-text code" value="<?php echo esc_attr( $s['cf_model'] ); ?>">
							<p class="description"><?php echo wp_kses_post( __( 'Default: <code>@cf/black-forest-labs/flux-1-schnell</code>.', 'ai-auto-poster' ) ); ?></p>
						</td>
					</tr>

					<tr class="gap-img gap-img-openai">
						<th><label for="gap-openai-key"><?php esc_html_e( 'OpenAI API key', 'ai-auto-poster' ); ?></label></th>
						<td>
							<?php if ( defined( 'GAP_OPENAI_API_KEY' ) && GAP_OPENAI_API_KEY ) : ?>
								<p><?php echo wp_kses_post( __( 'Set by the <code>GAP_OPENAI_API_KEY</code> constant in wp-config.php.', 'ai-auto-poster' ) ); ?></p>
							<?php else : ?>
								<input type="password" id="gap-openai-key" name="openai_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $s['openai_key'] ? $saved : 'sk-…' ); ?>">
								<p class="description"><?php esc_html_e( 'platform.openai.com → API keys. A topped-up balance is required; OpenAI may require organization verification for GPT Image models.', 'ai-auto-poster' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr class="gap-img gap-img-openai">
						<th><label for="gap-openai-model"><?php esc_html_e( 'OpenAI model', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="text" id="gap-openai-model" name="openai_model" class="regular-text code" value="<?php echo esc_attr( $s['openai_model'] ); ?>">
							<select name="openai_quality">
								<?php foreach ( $qualities as $q => $label ) : ?>
									<option value="<?php echo esc_attr( $q ); ?>" <?php selected( $s['openai_quality'], $q ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php echo wp_kses_post( __( 'E.g. <code>gpt-image-1-mini</code> (cheapest) or a newer GPT Image model. Quality applies to GPT Image models.', 'ai-auto-poster' ) ); ?></p>
						</td>
					</tr>

					<tr class="gap-img gap-img-xai">
						<th><label for="gap-image-model"><?php esc_html_e( 'xAI model', 'ai-auto-poster' ); ?></label></th>
						<td>
							<input type="text" id="gap-image-model" name="image_model" class="regular-text code" value="<?php echo esc_attr( $s['image_model'] ); ?>">
							<p class="description">
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: default xAI image model. */
									__( 'Works only with an xAI key in the «API key» field above, e.g. <code>%s</code>.', 'ai-auto-poster' ),
									esc_html( $providers['xai']['image_model'] )
								)
							);
							?>
							</p>
						</td>
					</tr>
					<tr><th colspan="2"><h2 class="gap-section"><?php esc_html_e( 'Text generation parameters', 'ai-auto-poster' ); ?></h2></th></tr>
					<tr>
						<th><label for="gap-temp"><?php esc_html_e( 'Temperature', 'ai-auto-poster' ); ?></label></th>
						<td><input type="number" id="gap-temp" name="temperature" min="0" max="2" step="0.1" value="<?php echo esc_attr( $s['temperature'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="gap-timeout"><?php esc_html_e( 'Request timeout, s', 'ai-auto-poster' ); ?></label></th>
						<td><input type="number" id="gap-timeout" name="timeout" min="30" max="900" value="<?php echo (int) $s['timeout']; ?>"></td>
					</tr>
					<tr>
						<th><label for="gap-master"><?php esc_html_e( 'Master prompt', 'ai-auto-poster' ); ?></label></th>
						<td>
							<textarea id="gap-master" name="master_prompt" rows="12" class="large-text"><?php echo esc_textarea( $s['master_prompt'] ); ?></textarea>
							<p class="description"><?php echo wp_kses_post( __( 'Placeholders: <code>{keywords}</code> — the run\'s keywords, <code>{chars}</code> — length, <code>{site_name}</code> — site name, <code>{language}</code> — article language. Without <code>{keywords}</code> the keywords are appended at the end. The plugin sets the reply format, length and language itself, so there is no need to describe them in the prompt.', 'ai-auto-poster' ) ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public static function handle_save_settings() {
		self::guard( 'gap_save_settings' );
		$p         = wp_unslash( $_POST ); // phpcs:ignore
		$old       = (array) get_option( GAP_Plugin::OPTION, array() );
		$def       = GAP_Plugin::defaults();
		$providers = GAP_Plugin::providers();

		$key      = trim( sanitize_text_field( $p['api_key'] ?? '' ) );
		$api_key  = '' !== $key ? $key : ( $old['api_key'] ?? '' );
		$provider = sanitize_key( $p['provider'] ?? '' );
		$by_key   = GAP_Plugin::provider_for_key( defined( 'GAP_API_KEY' ) && GAP_API_KEY ? GAP_API_KEY : $api_key );
		if ( $by_key ) {
			$provider = $by_key;
		}
		if ( ! isset( $providers[ $provider ] ) ) {
			$provider = $def['provider'];
		}

		$new = array(
			'provider'      => $provider,
			'api_key'       => $api_key,
			'text_model'    => sanitize_text_field( $p['text_model'] ?? '' ),
			'image_model'   => sanitize_text_field( $p['image_model'] ?? '' ),
			'temperature'   => min( 2, max( 0, (float) ( $p['temperature'] ?? $def['temperature'] ) ) ),
			'timeout'       => min( 900, max( 30, (int) ( $p['timeout'] ?? $def['timeout'] ) ) ),
			'master_prompt' => sanitize_textarea_field( $p['master_prompt'] ?? '' ) ?: $def['master_prompt'],
		);

		$image_provider        = sanitize_key( $p['image_provider'] ?? '' );
		$new['image_provider'] = isset( GAP_Plugin::image_providers()[ $image_provider ] ) ? $image_provider : 'none';
		$new['cf_account']     = sanitize_text_field( $p['cf_account'] ?? '' );
		$new['cf_model']       = sanitize_text_field( $p['cf_model'] ?? '' ) ?: $def['cf_model'];
		$new['openai_model']   = sanitize_text_field( $p['openai_model'] ?? '' ) ?: $def['openai_model'];
		$new['horde_model']    = sanitize_text_field( $p['horde_model'] ?? '' );
		$new['post_types']     = array_values( array_intersect( array_keys( GAP_Plugin::post_type_options() ), array_map( 'sanitize_key', (array) ( $p['post_types'] ?? array() ) ) ) );
		$new['horde_wait']     = min( 60, max( 5, (int) ( $p['horde_wait'] ?? $def['horde_wait'] ) ) );
		$new['openai_quality'] = in_array( $p['openai_quality'] ?? '', array( 'low', 'medium', 'high' ), true ) ? $p['openai_quality'] : 'low';
		// Secret fields are rendered empty: an empty submit keeps the stored value.
		foreach ( array( 'cf_token', 'openai_key', 'horde_key' ) as $secret ) {
			$val            = trim( sanitize_text_field( $p[ $secret ] ?? '' ) );
			$new[ $secret ] = '' !== $val ? $val : ( $old[ $secret ] ?? '' );
		}
		if ( '' === $new['image_model'] ) {
			$new['image_model'] = $old['image_model'] ?? '';
		}

		update_option( GAP_Plugin::OPTION, $new, false );

		// Store what settings() resolves to, so the form shows the model actually used.
		$resolved           = GAP_Plugin::settings();
		$new['text_model']  = $resolved['text_model'];
		$new['image_model'] = $resolved['image_model'];
		update_option( GAP_Plugin::OPTION, $new, false );

		/* translators: %s: provider name, e.g. "Groq". */
		$msg = sprintf( __( 'Settings saved. Provider: %s.', 'ai-auto-poster' ), $providers[ $provider ]['label'] );
		if ( $by_key && $by_key !== sanitize_key( $p['provider'] ?? '' ) ) {
			$msg .= ' ' . __( 'It was detected from the key format.', 'ai-auto-poster' );
		}
		self::redirect( 'gap-settings', $msg );
	}

	public static function ajax_models() {
		self::ajax_guard();
		$key = trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) ) ); // phpcs:ignore
		$res = GAP_Plugin::client( $key, 60 )->models();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'models' => $res ) );
	}
}
