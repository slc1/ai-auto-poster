<?php
defined( 'ABSPATH' ) || exit;

/**
 * One WP-Cron event per task: HOOK with args [task_id]. "Run now" uses a separate hook,
 * because wp_schedule_single_event() refuses a duplicate of an event due within 10 minutes.
 */
class GAP_Scheduler {

	const HOOK     = 'gap_run_task';
	const HOOK_NOW       = 'gap_run_task_now';
	const HOOK_TRANSLATE = 'gap_translate_post';
	const HOOK_IMAGE     = 'gap_image_post';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::HOOK_NOW, array( __CLASS__, 'run_now' ) );
		add_action( self::HOOK_TRANSLATE, array( __CLASS__, 'run_translation' ) );
		add_action( self::HOOK_IMAGE, array( __CLASS__, 'run_image' ) );
	}

	public static function image_queued( $post_id ) {
		return (bool) wp_next_scheduled( self::HOOK_IMAGE, array( (int) $post_id ) );
	}

	const IMAGE_ATTEMPTS    = 3;
	const IMAGE_RETRY_DELAY = 900; // 15 minutes: long enough for a busy Horde queue to move.

	/**
	 * @param bool $replace Regenerate: replace the current featured image. Kept on the post until the
	 *                      job is over, so automatic retries keep regenerating too.
	 * @return bool False when this post is already queued.
	 */
	public static function queue_image( $post_id, $delay = 0, $replace = false ) {
		if ( self::image_queued( $post_id ) ) {
			return false;
		}
		if ( true !== wp_schedule_single_event( time() + (int) $delay, self::HOOK_IMAGE, array( (int) $post_id ), true ) ) {
			return false;
		}
		if ( $replace ) {
			update_post_meta( $post_id, '_gap_image_replace', 1 );
		}
		// Covers the moment between WP-Cron taking the event and the job starting, when neither shows.
		update_post_meta( $post_id, '_gap_image_pending', time() );
		return true;
	}

	/**
	 * Re-queues an image the service was too busy to make.
	 *
	 * @return int Unix time of the next attempt, or 0 when the attempts are used up.
	 */
	public static function retry_image( $post_id ) {
		$attempt = (int) get_post_meta( $post_id, '_gap_image_attempts', true ) + 1;
		if ( $attempt >= self::IMAGE_ATTEMPTS ) {
			delete_post_meta( $post_id, '_gap_image_attempts' );
			return 0;
		}
		update_post_meta( $post_id, '_gap_image_attempts', $attempt );
		return self::queue_image( $post_id, self::IMAGE_RETRY_DELAY ) ? time() + self::IMAGE_RETRY_DELAY : 0;
	}

	/** Shared log suffix: when the next attempt runs, or that there are no attempts left. */
	public static function retry_note( $post_id, $next ) {
		if ( ! $next ) {
			/* translators: %d: number of attempts. */
			return sprintf( __( 'No more automatic attempts (%d made).', 'ai-auto-poster' ), self::IMAGE_ATTEMPTS );
		}
		return sprintf(
			/* translators: 1: time, e.g. "14:05", 2: attempt number, 3: number of attempts. */
			__( 'Will try again at %1$s (attempt %2$d of %3$d).', 'ai-auto-poster' ),
			wp_date( 'H:i', $next ),
			(int) get_post_meta( $post_id, '_gap_image_attempts', true ) + 1,
			self::IMAGE_ATTEMPTS
		);
	}

	public static function run_image( $post_id ) {
		$post_id = (int) $post_id;
		// A parallel run would generate (and pay for) a second image.
		if ( ! GAP_Jobs::start( 'image', $post_id ) ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		ignore_user_abort( true );

		$task_id = (int) get_post_meta( $post_id, '_gap_task_id', true );
		$title   = get_the_title( $post_id );
		try {
			$res = GAP_Generator::add_image_to_post( $post_id, (bool) get_post_meta( $post_id, '_gap_image_replace', true ) );
			if ( GAP_Image_Client::is_retryable( $res ) ) {
				$next = self::retry_image( $post_id );
				/* translators: 1: post title, 2: error message. */
				$msg = sprintf( __( 'Image for "%1$s": %2$s', 'ai-auto-poster' ), $title, $res->get_error_message() ) . ' ' . self::retry_note( $post_id, $next );
				self::image_log( $task_id, $next ? 'warning' : 'error', $msg, $post_id );
			} elseif ( is_wp_error( $res ) ) {
				delete_post_meta( $post_id, '_gap_image_attempts' );
				self::image_log( $task_id, 'error', /* translators: 1: post title, 2: error message. */ sprintf( __( 'Image for "%1$s": %2$s', 'ai-auto-poster' ), $title, $res->get_error_message() ), $post_id );
			} elseif ( ! $res['attachment'] ) {
				self::image_log( $task_id, 'info', /* translators: %s: post title. */ sprintf( __( 'Image for "%s": the post already has a featured image.', 'ai-auto-poster' ), $title ), $post_id );
			} else {
				delete_post_meta( $post_id, '_gap_image_attempts' );
				$ids = implode( ', ', array_map( static function ( $id ) { return '#' . $id; }, $res['posts'] ) );
				/* translators: 1: post title, 2: post IDs, e.g. "#12, #13". */
				$msg = sprintf( __( 'Image for "%1$s": set as the featured image of %2$s', 'ai-auto-poster' ), $title, $ids );
				if ( $res['warnings'] ) {
					/* translators: %s: list of warnings. */
					$msg .= '. ' . sprintf( __( 'Warnings: %s', 'ai-auto-poster' ), implode( '; ', $res['warnings'] ) );
				}
				self::image_log( $task_id, $res['warnings'] ? 'warning' : 'success', $msg, $post_id );
			}
		} catch ( Throwable $e ) {
			self::image_log( $task_id, 'error', /* translators: 1: post title, 2: error message. */ sprintf( __( 'Image for "%1$s": exception: %2$s', 'ai-auto-poster' ), $title, $e->getMessage() ), $post_id );
		} finally {
			GAP_Jobs::finish( 'image', $post_id );
			if ( ! self::image_queued( $post_id ) ) {
				delete_post_meta( $post_id, '_gap_image_pending' );
				delete_post_meta( $post_id, '_gap_image_replace' );
			}
		}
	}

	/** Logs an image result and keeps it on the post for the editor's AI Auto Poster box. */
	private static function image_log( $task_id, $level, $message, $post_id ) {
		GAP_DB::log( $task_id, $level, $message, $post_id );
		update_post_meta(
			$post_id,
			'_gap_image_last',
			array(
				'level'   => $level,
				'message' => $message,
				'time'    => time(),
			)
		);
	}

	public static function translation_queued( $post_id ) {
		return (bool) wp_next_scheduled( self::HOOK_TRANSLATE, array( (int) $post_id ) );
	}

	const TRANSLATE_ATTEMPTS    = 3;
	const TRANSLATE_RETRY_DELAY = 900;

	/**
	 * @param string[] $langs Only these languages (automatic retries); empty: every missing language.
	 * @return bool False when this post is already queued.
	 */
	public static function queue_translation( $post_id, $delay = 0, array $langs = array() ) {
		if ( self::translation_queued( $post_id ) ) {
			return false;
		}
		if ( true !== wp_schedule_single_event( time() + (int) $delay, self::HOOK_TRANSLATE, array( (int) $post_id ), true ) ) {
			return false;
		}
		if ( $langs ) {
			update_post_meta( $post_id, '_gap_translate_langs', array_values( $langs ) );
		} else {
			// A queue by hand starts over: all missing languages, a fresh set of attempts.
			delete_post_meta( $post_id, '_gap_translate_langs' );
			delete_post_meta( $post_id, '_gap_translate_attempts' );
		}
		return true;
	}

	/**
	 * Queues another go at the translations that failed, TRANSLATE_RETRY_DELAY later.
	 *
	 * @param string[] $langs Failed language codes.
	 * @return string Log note: when the next attempt runs, or that there are none left; '' for no languages.
	 */
	public static function retry_translations( $post_id, array $langs ) {
		if ( ! $post_id || ! $langs ) {
			return '';
		}
		$attempt = (int) get_post_meta( $post_id, '_gap_translate_attempts', true ) + 1;
		if ( $attempt < self::TRANSLATE_ATTEMPTS && self::translation_queued( $post_id ) ) {
			return ''; // A translation of this post is already on its way.
		}
		if ( $attempt >= self::TRANSLATE_ATTEMPTS || ! self::queue_translation( $post_id, self::TRANSLATE_RETRY_DELAY, $langs ) ) {
			delete_post_meta( $post_id, '_gap_translate_attempts' );
			delete_post_meta( $post_id, '_gap_translate_langs' );
			return sprintf(
				/* translators: %d: number of attempts. */
				__( 'No more automatic translation attempts (%d made); use "Translate into missing languages" in the post list.', 'ai-auto-poster' ),
				$attempt
			);
		}
		update_post_meta( $post_id, '_gap_translate_attempts', $attempt );
		return sprintf(
			/* translators: 1: language codes, 2: time, e.g. "14:05", 3: attempt number, 4: number of attempts. */
			__( 'Translation into %1$s will be tried again at %2$s (attempt %3$d of %4$d).', 'ai-auto-poster' ),
			implode( ', ', $langs ),
			wp_date( 'H:i', time() + self::TRANSLATE_RETRY_DELAY ),
			$attempt + 1,
			self::TRANSLATE_ATTEMPTS
		);
	}

	public static function run_translation( $post_id ) {
		$post_id = (int) $post_id;
		// A second run in parallel would create duplicate translations.
		if ( ! GAP_Jobs::start( 'translate', $post_id ) ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		ignore_user_abort( true );

		$task_id = (int) get_post_meta( $post_id, '_gap_task_id', true );
		$title   = get_the_title( $post_id );
		$only = array_filter( (array) get_post_meta( $post_id, '_gap_translate_langs', true ) );
		delete_post_meta( $post_id, '_gap_translate_langs' );
		try {
			$res = GAP_Generator::translate_missing( $post_id, $only );
			if ( ! is_wp_error( $res ) && ! $res['failed'] ) {
				delete_post_meta( $post_id, '_gap_translate_attempts' );
			}
			if ( is_wp_error( $res ) ) {
				GAP_DB::log( $task_id, 'error', /* translators: 1: post title, 2: error message. */ sprintf( __( 'Translation of "%1$s": %2$s', 'ai-auto-poster' ), $title, $res->get_error_message() ), $post_id );
			} elseif ( ! $res['posts'] && ! $res['warnings'] ) {
				GAP_DB::log( $task_id, 'info', /* translators: %s: post title. */ sprintf( __( 'Translation of "%s": all languages already exist.', 'ai-auto-poster' ), $title ), $post_id );
			} else {
				/* translators: 1: post title, 2: added language codes, or "nothing". */
				$msg = sprintf( __( 'Translation of "%1$s": added %2$s', 'ai-auto-poster' ), $title, $res['posts'] ? implode( ', ', array_keys( $res['posts'] ) ) : __( 'nothing', 'ai-auto-poster' ) );
				if ( $res['warnings'] ) {
					/* translators: %s: list of warnings. */
					$msg .= '. ' . sprintf( __( 'Warnings: %s', 'ai-auto-poster' ), implode( '; ', $res['warnings'] ) );
				}
				$retry = self::retry_translations( $post_id, $res['failed'] );
				GAP_DB::log( $task_id, $res['warnings'] ? 'warning' : 'success', $msg . ( '' !== $retry ? ' ' . $retry : '' ), $post_id );
			}
		} catch ( Throwable $e ) {
			GAP_DB::log( $task_id, 'error', /* translators: 1: post title, 2: error message. */ sprintf( __( 'Translation of "%1$s": exception: %2$s', 'ai-auto-poster' ), $title, $e->getMessage() ), $post_id );
		} finally {
			GAP_Jobs::finish( 'translate', $post_id );
		}
	}

	/** On activation init() has not run yet, so the custom intervals must be registered explicitly. */
	public static function register_schedules_now() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
	}

	public static function schedules( $schedules ) {
		$schedules['gap_15min']   = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes', 'ai-auto-poster' ),
		);
		$schedules['gap_30min']   = array(
			'interval' => 30 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 30 minutes', 'ai-auto-poster' ),
		);
		$schedules['gap_3hours']  = array(
			'interval' => 3 * HOUR_IN_SECONDS,
			'display'  => __( 'Every 3 hours', 'ai-auto-poster' ),
		);
		$schedules['gap_6hours']  = array(
			'interval' => 6 * HOUR_IN_SECONDS,
			'display'  => __( 'Every 6 hours', 'ai-auto-poster' ),
		);
		$schedules['gap_2days']   = array(
			'interval' => 2 * DAY_IN_SECONDS,
			'display'  => __( 'Every 2 days', 'ai-auto-poster' ),
		);
		$schedules['gap_3days']   = array(
			'interval' => 3 * DAY_IN_SECONDS,
			'display'  => __( 'Every 3 days', 'ai-auto-poster' ),
		);
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once weekly', 'ai-auto-poster' ),
			);
		}
		return $schedules;
	}

	/** @return array key => label, in the order shown in the task form. */
	public static function recurrence_options() {
		return array(
			'once'       => __( 'Once', 'ai-auto-poster' ),
			'gap_15min'  => __( 'Every 15 minutes', 'ai-auto-poster' ),
			'gap_30min'  => __( 'Every 30 minutes', 'ai-auto-poster' ),
			'hourly'     => __( 'Hourly', 'ai-auto-poster' ),
			'gap_3hours' => __( 'Every 3 hours', 'ai-auto-poster' ),
			'gap_6hours' => __( 'Every 6 hours', 'ai-auto-poster' ),
			'twicedaily' => __( 'Twice daily', 'ai-auto-poster' ),
			'daily'      => __( 'Daily', 'ai-auto-poster' ),
			'gap_2days'  => __( 'Every 2 days', 'ai-auto-poster' ),
			'gap_3days'  => __( 'Every 3 days', 'ai-auto-poster' ),
			'weekly'     => __( 'Weekly', 'ai-auto-poster' ),
		);
	}

	public static function schedule_task( $task ) {
		self::unschedule( $task->id );
		if ( ! $task->active ) {
			return;
		}
		$now   = time();
		$first = $task->start_at ? strtotime( $task->start_at . ' UTC' ) : 0;
		if ( ! $first ) {
			$first = $now + MINUTE_IN_SECONDS;
		}
		$args = array( (int) $task->id );

		if ( 'once' === $task->recurrence ) {
			wp_schedule_single_event( max( $first, $now + 30 ), self::HOOK, $args );
			return;
		}

		$schedules = wp_get_schedules();
		$rec       = isset( $schedules[ $task->recurrence ] ) ? $task->recurrence : 'daily';
		$interval  = (int) $schedules[ $rec ]['interval'];
		if ( $first <= $now ) {
			// Keep the time of day of start_at: move to its next occurrence instead of "now".
			$first += (int) ceil( ( $now - $first + 1 ) / $interval ) * $interval;
		}
		wp_schedule_event( $first, $rec, self::HOOK, $args );
	}

	public static function unschedule( $task_id ) {
		wp_clear_scheduled_hook( self::HOOK, array( (int) $task_id ) );
	}

	/** @return int|false Unix timestamp. */
	public static function next_run( $task_id ) {
		return wp_next_scheduled( self::HOOK, array( (int) $task_id ) );
	}

	/** Re-creates events lost to a cron reset or a deactivate/activate cycle. */
	public static function heal() {
		foreach ( GAP_DB::get_tasks() as $task ) {
			if ( $task->active && ! self::next_run( $task->id ) && ( 'once' !== $task->recurrence || ! $task->last_run ) ) {
				self::schedule_task( $task );
			}
		}
	}

	public static function queue_now( $task_id ) {
		wp_schedule_single_event( time(), self::HOOK_NOW, array( (int) $task_id ) );
		spawn_cron();
	}

	public static function run( $task_id ) {
		self::execute( (int) $task_id, false );
	}

	public static function run_now( $task_id ) {
		self::execute( (int) $task_id, true );
	}

	private static function execute( $task_id, $manual ) {
		$task = GAP_DB::get_task( $task_id );
		if ( ! $task || ( ! $manual && ! $task->active ) ) {
			return;
		}

		// A run makes several long API calls; overlapping runs would publish the same keyword twice.
		if ( ! GAP_Jobs::start( 'task', $task_id ) ) {
			GAP_DB::log( $task_id, 'warning', __( 'Skipped: the previous run is still in progress.', 'ai-auto-poster' ) );
			return;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		ignore_user_abort( true );

		try {
			if ( 'facebook' === ( $task->task_type ?? 'generate' ) ) {
				GAP_Facebook::run_task( $task );
			} else {
				GAP_Generator::run_task( $task );
			}
		} catch ( Throwable $e ) {
			GAP_DB::log( $task_id, 'error', /* translators: %s: error message. */ sprintf( __( 'Exception: %s', 'ai-auto-poster' ), $e->getMessage() ) );
			GAP_DB::update_task(
				$task_id,
				array(
					'last_run'     => current_time( 'mysql', true ),
					'last_status'  => 'error',
					'last_message' => $e->getMessage(),
				)
			);
		} finally {
			GAP_Jobs::finish( 'task', $task_id );
			if ( ! $manual && 'once' === $task->recurrence ) {
				GAP_DB::update_task( $task_id, array( 'active' => 0 ) );
			}
		}
	}
}
