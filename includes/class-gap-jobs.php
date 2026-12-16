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
