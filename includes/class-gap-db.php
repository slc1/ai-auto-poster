<?php
defined( 'ABSPATH' ) || exit;

class GAP_DB {

	const LOG_LIMIT = 1000;

	public static function tasks_table() {
		global $wpdb;
		return $wpdb->prefix . 'gap_tasks';
	}

	public static function logs_table() {
		global $wpdb;
		return $wpdb->prefix . 'gap_logs';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$tasks   = self::tasks_table();
		$logs    = self::logs_table();

		// task_type: 'generate' (articles from keywords) or 'facebook' (copies a page's posts; source = JSON
		// settings incl. the page token, source_state = JSON of the posts already seen).
		// start_at / last_run are stored in GMT. languages: comma-separated language codes (Polylang slugs or WPML codes), empty = all languages.
		dbDelta(
			"CREATE TABLE {$tasks} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(191) NOT NULL DEFAULT '',
  keywords longtext NOT NULL,
  keyword_mode varchar(20) NOT NULL DEFAULT 'rotate',
  keyword_index int(10) unsigned NOT NULL DEFAULT 0,
  prompt longtext NULL,
  char_count int(10) unsigned NOT NULL DEFAULT 3000,
  post_status varchar(20) NOT NULL DEFAULT 'draft',
  generate_image tinyint(1) NOT NULL DEFAULT 0,
  category_id bigint(20) unsigned NOT NULL DEFAULT 0,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  languages varchar(191) NOT NULL DEFAULT '',
  recurrence varchar(32) NOT NULL DEFAULT 'daily',
  start_at datetime NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  task_type varchar(20) NOT NULL DEFAULT 'generate',
  source longtext NULL,
  source_state longtext NULL,
  runs int(10) unsigned NOT NULL DEFAULT 0,
  last_run datetime NULL,
  last_status varchar(20) NOT NULL DEFAULT '',
  last_message text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$logs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NOT NULL DEFAULT 0,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  level varchar(10) NOT NULL DEFAULT 'info',
  message text NULL,
  keywords text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY task_id (task_id)
) {$charset};"
		);

		update_option( 'gap_db_version', GAP_DB_VERSION );
	}

	public static function uninstall() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::tasks_table() ); // phpcs:ignore
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::logs_table() ); // phpcs:ignore
		delete_option( 'gap_db_version' );
	}

	/* ---------- tasks ---------- */

	public static function get_tasks() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::tasks_table() . ' ORDER BY id DESC' ); // phpcs:ignore
	}

	public static function get_task( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::tasks_table() . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	/**
	 * @return int Task id (0 on failure).
	 */
	public static function save_task( array $data, $id = 0 ) {
		global $wpdb;
		if ( $id ) {
			$wpdb->update( self::tasks_table(), $data, array( 'id' => (int) $id ) );
			return (int) $id;
		}
		$data['created_at'] = current_time( 'mysql', true );
		$ok                 = $wpdb->insert( self::tasks_table(), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function update_task( $id, array $data ) {
		global $wpdb;
		$wpdb->update( self::tasks_table(), $data, array( 'id' => (int) $id ) );
	}

	public static function delete_task( $id ) {
		global $wpdb;
		$wpdb->delete( self::tasks_table(), array( 'id' => (int) $id ) );
	}

	/* ---------- logs ---------- */

	public static function log( $task_id, $level, $message, $post_id = 0, $keywords = '' ) {
		global $wpdb;
		$wpdb->insert(
			self::logs_table(),
			array(
				'task_id'    => (int) $task_id,
				'post_id'    => (int) $post_id,
				'level'      => $level,
				'message'    => $message,
				'keywords'   => $keywords,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$table = self::logs_table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", (int) $wpdb->insert_id - self::LOG_LIMIT ) ); // phpcs:ignore
	}

	public static function get_logs( $limit = 200, $task_id = 0 ) {
		global $wpdb;
		$table = self::logs_table();
		if ( $task_id ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE task_id = %d ORDER BY id DESC LIMIT %d", $task_id, $limit ) ); // phpcs:ignore
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) ); // phpcs:ignore
	}

	public static function clear_logs() {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . self::logs_table() ); // phpcs:ignore
	}
}
