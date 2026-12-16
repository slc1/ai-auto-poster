<?php
defined( 'ABSPATH' ) || exit;

/**
 * Status of background work (task runs, translations, images) for the "In progress" block of the log.
 *
 * A running job is one non-autoloaded option, gap_job_{type}_{id}. add_option() fails when the row
 * exists, so the record is also the lock that stops a second copy of the same job. A record that has
 * not been updated for STALE seconds is treated as left over from a crashed run.
 * Queued jobs are not stored: they are read from the WP-Cron schedule.
 */
class GAP_Jobs {

	const PREFIX = 'gap_job_';
	const STALE  = 1800;

	/** @var string|null Option name of the job running in this request. */
	private static $current = null;

	public static function init() {
		add_action( 'gap_progress', array( __CLASS__, 'progress' ) );
	}

	public static function types() {
		return array(
			'task'      => __( 'Task', 'ai-auto-poster' ),
			'translate' => __( 'Translation', 'ai-auto-poster' ),
			'image'     => __( 'Image', 'ai-auto-poster' ),
		);
	}

	private static function name( $type, $id ) {
		return self::PREFIX . $type . '_' . (int) $id;
	}

	/** @return bool False when the same job is already running. */
	public static function start( $type, $id ) {
		$name = self::name( $type, $id );
		$data = array(
			'type'    => $type,
			'id'      => (int) $id,
			'started' => time(),
			'updated' => time(),
			'stage'   => '',
		);
		if ( ! add_option( $name, $data, '', 'no' ) ) {
			$old = get_option( $name );
			if ( is_array( $old ) && time() - (int) ( $old['updated'] ?? 0 ) < self::STALE ) {
				return false;
			}
			update_option( $name, $data, false );
		}
		self::$current = $name;
		return true;
	}

	/** Hooked to the gap_progress action, which the generator and image client fire between steps. */
	public static function progress( $stage ) {
		if ( ! self::$current ) {
			return;
		}
		$data = get_option( self::$current );
		if ( ! is_array( $data ) ) {
			return;
		}
		$data['stage']   = (string) $stage;
		$data['updated'] = time();
		update_option( self::$current, $data, false );
	}

	public static function finish( $type, $id ) {
		$name = self::name( $type, $id );
		delete_option( $name );
		if ( self::$current === $name ) {
			self::$current = null;
		}
	}

	/** @return array|null The running job, with "stale" added, or null. */
	public static function get( $type, $id ) {
		$data = get_option( self::name( $type, $id ) );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$data['stale'] = time() - (int) $data['updated'] >= self::STALE;
		return $data;
	}

	/**
	 * @return array[] Running jobs: type, id, started, updated, stage, stale.
	 */
	public static function running() {
		global $wpdb;
		$names = $wpdb->get_col(
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' )
		);
		$out = array();
		foreach ( $names as $name ) {
			$data = get_option( $name );
			if ( ! is_array( $data ) || empty( $data['type'] ) ) {
				continue;
			}
			$data['stale'] = time() - (int) $data['updated'] >= self::STALE;
			$out[]         = $data;
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $a['started'] <=> $b['started'];
			}
		);
		return $out;
	}

	/**
	 * @return array[] Queued jobs from the WP-Cron schedule: type, id, time (when it is due).
	 */
	/** Cron hook of a job type. */
	public static function hook_for( $type ) {
		$hooks = array(
			'task'      => GAP_Scheduler::HOOK_NOW,
			'translate' => GAP_Scheduler::HOOK_TRANSLATE,
			'image'     => GAP_Scheduler::HOOK_IMAGE,
		);
		return $hooks[ $type ] ?? '';
	}

	/**
	 * Runs a queued job in the current request instead of waiting for WP-Cron.
	 *
	 * @return bool False when the job is not queued (already started or finished).
	 */
	public static function run_now( $type, $id ) {
		$hook = self::hook_for( $type );
		if ( '' === $hook ) {
			return false;
		}
		foreach ( (array) _get_cron_array() as $time => $events ) {
			foreach ( (array) ( $events[ $hook ] ?? array() ) as $event ) {
				$args = (array) ( $event['args'] ?? array() );
				if ( (int) ( $args[0] ?? 0 ) !== (int) $id ) {
					continue;
				}
				wp_unschedule_event( $time, $hook, $args );
				do_action_ref_array( $hook, $args );
				return true;
			}
		}
		return false;
	}

	/**
	 * Why overdue jobs do not start. Called only when a job is overdue; the request test is cached.
	 *
	 * @return string[] Human-readable problems, empty when none was found.
	 */
	public static function cron_problems() {
		$out = array();
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$out[] = sprintf(
				/* translators: %s: server cron command. */
				__( 'WP-Cron is switched off in wp-config.php (DISABLE_WP_CRON), so only a server cron job can start tasks, and it does not seem to run. Ask the hosting to run this every 5 minutes: %s', 'ai-auto-poster' ),
				'wget -q -O - ' . site_url( 'wp-cron.php?doing_wp_cron' ) . ' >/dev/null 2>&1'
			);
		} else {
			$loopback = get_transient( 'gap_cron_loopback' );
			if ( false === $loopback ) {
				$loopback = self::test_loopback();
				set_transient( 'gap_cron_loopback', $loopback, 5 * MINUTE_IN_SECONDS );
			}
			if ( '' !== $loopback ) {
				$out[] = sprintf(
					/* translators: %s: error, e.g. "HTTP 401" or "cURL error 60: SSL certificate problem". */
					__( 'The site cannot reach its own wp-cron.php (%s), so WP-Cron never starts. Typical causes: password protection (Basic Auth), a firewall or security plugin, or an SSL problem. Tools → Site Health shows the same as a failed loopback request.', 'ai-auto-poster' ),
					$loopback
				);
			}
		}
		$stuck = self::stuck_foreign_event();
		if ( $stuck ) {
			$out[] = sprintf(
				/* translators: 1: cron hook name, 2: time, e.g. "2 hours". */
				__( 'Another plugin\'s WP-Cron event "%1$s" has been overdue for %2$s. WP-Cron runs events in order, so if that one fails with a fatal error, everything after it never runs. Check the PHP error log.', 'ai-auto-poster' ),
				$stuck['hook'],
				human_time_diff( $stuck['time'], time() )
			);
		}
		return $out;
	}

	/** @return string '' when wp-cron.php answers, the error otherwise. */
	private static function test_loopback() {
		$r = wp_remote_get(
			add_query_arg( 'doing_wp_cron', sprintf( '%.22F', microtime( true ) ), site_url( 'wp-cron.php' ) ),
			array(
				'timeout'   => 5,
				// Same as WordPress' own spawn_cron().
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		if ( is_wp_error( $r ) ) {
			// A timeout means wp-cron.php was reached and is busy running events.
			return false !== stripos( $r->get_error_message(), 'timed out' ) ? '' : $r->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		return $code >= 200 && $code < 300 ? '' : 'HTTP ' . $code;
	}

	/** The oldest event of another plugin overdue by more than 10 minutes, or null. */
	private static function stuck_foreign_event() {
		$own = array( GAP_Scheduler::HOOK, GAP_Scheduler::HOOK_NOW, GAP_Scheduler::HOOK_TRANSLATE, GAP_Scheduler::HOOK_IMAGE );
		foreach ( (array) _get_cron_array() as $time => $events ) {
			if ( $time > time() - 10 * MINUTE_IN_SECONDS ) {
				break;
			}
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( ! in_array( $hook, $own, true ) ) {
					return array(
						'hook' => (string) $hook,
						'time' => (int) $time,
					);
				}
			}
		}
		return null;
	}

	public static function queued() {
		$hooks = array(
			GAP_Scheduler::HOOK_NOW       => 'task',
			GAP_Scheduler::HOOK_TRANSLATE => 'translate',
			GAP_Scheduler::HOOK_IMAGE     => 'image',
		);
		$out = array();
		foreach ( (array) _get_cron_array() as $time => $events ) {
			foreach ( $hooks as $hook => $type ) {
				foreach ( (array) ( $events[ $hook ] ?? array() ) as $event ) {
					$out[] = array(
						'type' => $type,
						'id'   => (int) ( $event['args'][0] ?? 0 ),
						'time' => (int) $time,
					);
				}
			}
		}
		return $out;
	}

	public static function uninstall() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) ); // phpcs:ignore
	}
}
