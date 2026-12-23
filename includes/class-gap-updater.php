<?php
defined( 'ABSPATH' ) || exit;

/**
 * Updates from the GitHub releases of the plugin, through the standard WordPress update screens
 * (including auto-updates).
 *
 * Releasing: bump Version in ai-auto-poster.php and GAP_VERSION, push, then
 *   git archive --format=zip --prefix=ai-auto-poster/ -o ai-auto-poster.zip vX.Y.Z
 *   gh release create vX.Y.Z ai-auto-poster.zip --title X.Y.Z --notes "..."
 * The attached ai-auto-poster.zip is installed; without it, GitHub's source zip is (its folder is renamed).
 */
class GAP_Updater {

	const REPO      = 'slc1/ai-auto-poster';
	const SLUG      = 'ai-auto-poster';
	const ASSET     = 'ai-auto-poster.zip';
	const CACHE     = 'gap_update_release';
	const CACHE_TTL = 43200; // 12 hours.
	const ERROR_TTL = 3600;  // GitHub allows 60 unauthenticated requests an hour per IP.

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 2 );
	}

	public static function basename() {
		return plugin_basename( GAP_FILE );
	}

	/**
	 * The version on disk. Not GAP_VERSION: right after an update WordPress checks for updates again
	 * in the same request, while the old code, with the old constant, is still loaded.
	 */
	public static function installed_version() {
		$data = get_file_data( GAP_FILE, array( 'Version' => 'Version' ), 'plugin' );
		return ! empty( $data['Version'] ) ? $data['Version'] : GAP_VERSION;
	}

	/** A git checkout (a development copy) is never updated: the update would delete .git. */
	public static function is_vcs_checkout() {
		return file_exists( dirname( GAP_FILE ) . '/.git' );
	}

	/**
	 * The latest release, cached.
	 *
	 * @return array|null { version, package, url, notes, date }
	 */
	public static function release( $force = false ) {
		$cached = $force ? false : get_site_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached['version'] ? $cached : null;
		}

		$res  = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'AI-Auto-Poster-Updater',
				),
			)
		);
		$data = is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res )
			? null
			: json_decode( (string) wp_remote_retrieve_body( $res ), true );

		$release = self::parse_release( is_array( $data ) ? $data : array() );
		set_site_transient( self::CACHE, $release ? $release : array( 'version' => '' ), $release ? self::CACHE_TTL : self::ERROR_TTL );
		return $release;
	}

	/** @return array|null See release(). */
	public static function parse_release( array $data ) {
		$version = ltrim( (string) ( $data['tag_name'] ?? '' ), 'vV' );
		if ( ! preg_match( '/^\d+(\.\d+)*$/', $version ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}
		$package = (string) ( $data['zipball_url'] ?? '' );
		foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
			if ( self::ASSET === ( $asset['name'] ?? '' ) && ! empty( $asset['browser_download_url'] ) ) {
				$package = (string) $asset['browser_download_url'];
			}
		}
		if ( '' === $package ) {
			return null;
		}
		return array(
			'version' => $version,
			'package' => $package,
			'url'     => (string) ( $data['html_url'] ?? 'https://github.com/' . self::REPO ),
			'notes'   => (string) ( $data['body'] ?? '' ),
			'date'    => (string) ( $data['published_at'] ?? '' ),
		);
	}

	/** Adds the plugin to the update list (or to the up-to-date list, which enables the auto-update toggle). */
	public static function check( $transient ) {
		if ( ! is_object( $transient ) || self::is_vcs_checkout() ) {
			return $transient;
		}
		// "Check again" on Dashboard → Updates skips the cache.
		$release = self::release( ! empty( $_GET['force-check'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $release ) {
			return $transient;
		}
		$item = (object) array(
			'id'            => 'github.com/' . self::REPO,
			'slug'          => self::SLUG,
			'plugin'        => self::basename(),
			'new_version'   => $release['version'],
			'url'           => 'https://github.com/' . self::REPO,
			'package'       => $release['package'],
			'icons'         => array(),
			'banners'       => array(),
			'requires_php'  => '7.4',
			'compatibility' => new stdClass(),
		);
		if ( version_compare( $release['version'], self::installed_version(), '>' ) ) {
			$transient->response[ self::basename() ] = $item;
		} else {
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	/** The "View details" window. */
	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$release = self::release();
		$version = $release ? $release['version'] : GAP_VERSION;
		$notes   = $release && '' !== trim( $release['notes'] ) ? self::notes_html( $release['notes'] ) : '';
		return (object) array(
			'name'          => 'AI Auto Poster',
			'slug'          => self::SLUG,
			'version'       => $version,
			'author'        => '<a href="https://github.com/slc1">slc1</a>',
			'author_profile' => 'https://github.com/slc1',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'last_updated'  => $release ? $release['date'] : '',
			'download_link' => $release ? $release['package'] : '',
			'sections'      => array(
				'description' => '<p>' . esc_html__( 'Generates posts with AI from a master prompt and keywords, or copies new posts of a Facebook page, on a WP-Cron schedule.', 'ai-auto-poster' ) . '</p>'
					. '<p><a href="https://github.com/' . self::REPO . '">github.com/' . self::REPO . '</a></p>',
				'changelog'   => '' !== $notes ? $notes : '<p>' . esc_html__( 'See the releases on GitHub.', 'ai-auto-poster' ) . '</p>',
			),
		);
	}

	/** Release notes (Markdown) as simple HTML: headings, list items, paragraphs, links. */
	public static function notes_html( $md ) {
		$html = '';
		$list = false;
		foreach ( preg_split( '/\r?\n/', (string) $md ) as $line ) {
			$line = trim( $line );
			$text = make_clickable( esc_html( preg_replace( '/^(#+|[-*])\s*/', '', $line ) ) );
			$text = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text );
			$text = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $text );
			$item = (bool) preg_match( '/^[-*]\s/', $line );
			if ( $list && ! $item ) {
				$html .= '</ul>';
				$list  = false;
			}
			if ( '' === $line ) {
				continue;
			}
			if ( $item ) {
				$html .= ( $list ? '' : '<ul>' ) . '<li>' . $text . '</li>';
				$list  = true;
			} elseif ( '#' === $line[0] ) {
				$html .= '<h4>' . $text . '</h4>';
			} else {
				$html .= '<p>' . $text . '</p>';
			}
		}
		return $html . ( $list ? '</ul>' : '' );
	}

	/**
	 * GitHub's source zip unpacks into "slc1-ai-auto-poster-<sha>/"; WordPress would install that as
	 * a different plugin. Renames it to the plugin's folder.
	 */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( is_wp_error( $source ) || self::basename() !== ( $hook_extra['plugin'] ?? '' ) ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . self::SLUG . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}
		if ( ! $wp_filesystem || ! $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $wanted ), true ) ) {
			return new WP_Error( 'gap_update_folder', __( 'Could not rename the folder of the downloaded update.', 'ai-auto-poster' ) );
		}
		return $wanted;
	}

	public static function flush( $upgrader = null, $extra = array() ) {
		if ( 'plugin' === ( $extra['type'] ?? '' ) ) {
			delete_site_transient( self::CACHE );
		}
	}
}
