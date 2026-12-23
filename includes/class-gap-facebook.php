<?php
defined( 'ABSPATH' ) || exit;

/**
 * Facebook tasks: each run reads the page's latest posts and copies the ones not seen yet as WordPress
 * posts (as they are, or rewritten by the AI), with translations and the post's picture.
 *
 * Two sources: the Graph API, which serves a page only to its admins (Page ID + page access token with
 * pages_read_engagement), and an RSS feed of the page made by a service such as rss.app or RSS-Bridge,
 * which works for any public page. facebook.com itself is not fetched: it serves bots a login wall.
 */
class GAP_Facebook {

	const GRAPH      = 'https://graph.facebook.com/';
	const FETCH      = 25;  // Posts read per check; the newest come first.
	const SEEN_LIMIT = 300; // Must stay well above FETCH, or old posts would come back as new.
	const MAX_FAILS  = 3;   // A post that fails this many runs in a row is given up, so it cannot block the rest.
	const MAX_PER_RUN = 10;

	/** @return array Settings of a Facebook task, with defaults. */
	public static function config( $task ) {
		$cfg = json_decode( (string) ( $task->source ?? '' ), true );
		$cfg = is_array( $cfg ) ? $cfg : array();
		// Tasks saved before "initial" had skip_old: 0 meant "copy everything that is there".
		if ( ! isset( $cfg['initial'] ) && isset( $cfg['skip_old'] ) && ! $cfg['skip_old'] ) {
			$cfg['initial'] = self::FETCH;
		}
		unset( $cfg['skip_old'] );
		return array_merge( self::defaults(), $cfg );
	}

	public static function defaults() {
		return array(
			'via'      => 'graph', // graph | rss
			'page'     => '',
			'token'    => '',
			'feed'     => '',
			'text'     => 'copy', // copy | rewrite
			'per_run'  => 3,
			'initial'  => 0,
			'link'     => 1,
		);
	}

	/** How many of the posts already on the page the first check copies (0 = none, only newer posts). */
	public static function initial_count( array $cfg ) {
		return min( self::FETCH, max( 0, (int) ( $cfg['initial'] ?? 0 ) ) );
	}

	/** Posts sorted newest first. */
	private static function newest_first( array $items ) {
		usort(
			$items,
			static function ( $a, $b ) {
				return $b['time'] <=> $a['time'];
			}
		);
		return $items;
	}

	/**
	 * Page ID or username from what the user pasted: an ID, a username or a page URL.
	 */
	public static function normalize_page( $page ) {
		$page = trim( (string) $page );
		if ( preg_match( '#facebook\.com/profile\.php\?(?:.*&)?id=(\d+)#i', $page, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '#facebook\.com/(?:pg/)?([^/?\#]+)#i', $page, $m ) ) {
			return $m[1];
		}
		return preg_replace( '/[^A-Za-z0-9._-]/', '', $page );
	}

	/** Short description of the source for the task list. */
	public static function source_label( array $cfg ) {
		if ( 'rss' === $cfg['via'] ) {
			$host = wp_parse_url( $cfg['feed'], PHP_URL_HOST );
			/* translators: %s: host name of the feed, e.g. rss.app. */
			return sprintf( __( 'RSS feed (%s)', 'ai-auto-poster' ), $host ? $host : '—' );
		}
		/* translators: %s: Facebook page ID or username. */
		return sprintf( __( 'Graph API, page %s', 'ai-auto-poster' ), '' !== $cfg['page'] ? $cfg['page'] : '—' );
	}

	/* =========================================================
	 * Reading the page
	 * ======================================================= */

	/**
	 * @return array|WP_Error Posts, newest first: { id, title, text, url, time, image }.
	 */
	public static function fetch( array $cfg ) {
		return 'rss' === $cfg['via'] ? self::fetch_rss( $cfg ) : self::fetch_graph( $cfg );
	}

	private static function fetch_graph( array $cfg ) {
		if ( '' === $cfg['page'] || '' === $cfg['token'] ) {
			return new WP_Error( 'gap_fb_config', __( 'The task has no Facebook page ID or access token.', 'ai-auto-poster' ) );
		}
		$url = self::GRAPH . rawurlencode( $cfg['page'] ) . '/posts?' . http_build_query(
			array(
				'fields'       => 'id,message,created_time,permalink_url,full_picture',
				'limit'        => self::FETCH,
				'access_token' => $cfg['token'],
			)
		);
		$res = wp_remote_get( $url, array( 'timeout' => 30 ) );
		if ( is_wp_error( $res ) ) {
			// The message of a transport error never contains the URL, so the token stays out of the log.
			return $res;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( isset( $data['error'] ) ) {
			$msg = (string) ( $data['error']['message'] ?? __( 'Unknown error', 'ai-auto-poster' ) );
			if ( 190 === (int) ( $data['error']['code'] ?? 0 ) ) {
				$msg .= ' ' . __( 'The access token is invalid or has expired: create a new page access token and save it in the task.', 'ai-auto-poster' );
			}
			/* translators: %s: error message from Facebook. */
			return new WP_Error( 'gap_fb_api', sprintf( __( 'Facebook: %s', 'ai-auto-poster' ), $msg ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code < 200 || $code >= 300 || ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'gap_fb_api', sprintf( __( 'Facebook returned an unexpected reply (HTTP %d).', 'ai-auto-poster' ), $code ) );
		}
		return self::parse_graph( $data['data'] );
	}

	public static function parse_graph( array $rows ) {
		$items = array();
		foreach ( $rows as $row ) {
			if ( empty( $row['id'] ) ) {
				continue;
			}
			$items[] = array(
				'id'    => 'fb:' . $row['id'],
				'title' => '',
				'text'  => self::clean_text( (string) ( $row['message'] ?? '' ) ),
				'url'   => (string) ( $row['permalink_url'] ?? '' ),
				'time'  => isset( $row['created_time'] ) ? (int) strtotime( $row['created_time'] ) : 0,
				'image' => (string) ( $row['full_picture'] ?? '' ),
			);
		}
		return $items;
	}

	private static function fetch_rss( array $cfg ) {
		if ( ! preg_match( '#^https?://#i', $cfg['feed'] ) ) {
			return new WP_Error( 'gap_fb_config', __( 'The task has no RSS feed address.', 'ai-auto-poster' ) );
		}
		$res = wp_remote_get( $cfg['feed'], array( 'timeout' => 30 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'gap_fb_feed', sprintf( __( 'The RSS feed returned HTTP %d.', 'ai-auto-poster' ), $code ) );
		}
		return self::parse_feed( (string) wp_remote_retrieve_body( $res ) );
	}

	/**
	 * Parses RSS 2.0 or Atom.
	 *
	 * @return array|WP_Error
	 */
	public static function parse_feed( $body ) {
		$prev = libxml_use_internal_errors( true );
		// No LIBXML_NOENT: entities stay unexpanded, and LIBXML_NONET keeps libxml off the network.
		$xml = simplexml_load_string( trim( (string) $body ), 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( false === $xml ) {
			return new WP_Error( 'gap_fb_feed', __( 'The address does not return an RSS or Atom feed.', 'ai-auto-poster' ) );
		}

		$entries = array();
		$atom    = 'feed' === $xml->getName();
		if ( $atom ) {
			foreach ( $xml->entry as $e ) {
				$entries[] = $e;
			}
		} elseif ( isset( $xml->channel->item ) ) {
			foreach ( $xml->channel->item as $e ) {
				$entries[] = $e;
			}
		} elseif ( isset( $xml->item ) ) { // RSS 1.0
			foreach ( $xml->item as $e ) {
				$entries[] = $e;
			}
		}

		$items = array();
		foreach ( $entries as $e ) {
			$item = $atom ? self::atom_item( $e ) : self::rss_item( $e );
			if ( '' !== $item['id'] ) {
				$items[] = $item;
			}
		}
		return $items;
	}

	private static function rss_item( SimpleXMLElement $e ) {
		$content = $e->children( 'http://purl.org/rss/1.0/modules/content/' );
		$html    = isset( $content->encoded ) && '' !== trim( (string) $content->encoded ) ? (string) $content->encoded : (string) $e->description;
		$link    = trim( (string) $e->link );
		$guid    = trim( (string) $e->guid );

		$image = '';
		if ( isset( $e->enclosure ) && 0 === strpos( (string) $e->enclosure['type'], 'image/' ) ) {
			$image = (string) $e->enclosure['url'];
		}
		return self::item( '' !== $guid ? $guid : $link, (string) $e->title, $html, $link, (string) $e->pubDate, $image, $e );
	}

	private static function atom_item( SimpleXMLElement $e ) {
		$link = '';
		foreach ( $e->link as $l ) {
			if ( '' === (string) $l['rel'] || 'alternate' === (string) $l['rel'] ) {
				$link = (string) $l['href'];
				break;
			}
		}
		$html = '' !== trim( (string) $e->content ) ? (string) $e->content : (string) $e->summary;
		$date = '' !== (string) $e->published ? (string) $e->published : (string) $e->updated;
		$id   = trim( (string) $e->id );
		return self::item( '' !== $id ? $id : $link, (string) $e->title, $html, $link, $date, '', $e );
	}

	private static function item( $id, $title, $html, $link, $date, $image, SimpleXMLElement $e ) {
		if ( '' === $image ) {
			$image = self::media_image( $e );
		}
		if ( '' === $image && preg_match( '#<img\b[^>]*\bsrc=["\']([^"\']+)#i', $html, $m ) ) {
			$image = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
		}
		return array(
			'id'    => trim( (string) $id ),
			'title' => self::clean_text( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ) ),
			'text'  => self::html_to_text( $html ),
			'url'   => trim( $link ),
			'time'  => $date ? (int) strtotime( $date ) : 0,
			'image' => preg_match( '#^https?://#i', $image ) ? $image : '',
		);
	}

	/** Media RSS: media:content (image) or media:thumbnail, directly or inside media:group. */
	private static function media_image( SimpleXMLElement $e ) {
		$media = $e->children( 'http://search.yahoo.com/mrss/' );
		$nodes = array( $media );
		if ( isset( $media->group ) ) {
			$nodes[] = $media->group;
		}
		foreach ( $nodes as $n ) {
			foreach ( $n->content as $c ) {
				$type   = (string) $c->attributes()->type;
				$medium = (string) $c->attributes()->medium;
				if ( 'image' === $medium || 0 === strpos( $type, 'image/' ) || ( '' === $type && '' === $medium ) ) {
					return (string) $c->attributes()->url;
				}
			}
			if ( isset( $n->thumbnail ) ) {
				return (string) $n->thumbnail->attributes()->url;
			}
		}
		return '';
	}

	/** Plain text of the feed's HTML, keeping paragraphs and line breaks. */
	public static function html_to_text( $html ) {
		$html = preg_replace( '#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', "\n", (string) $html );
		$html = preg_replace( '#<(p|div|li|h[1-6])\b[^>]*>#i', "\n", $html );
		return self::clean_text( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	/** Trims every line and leaves at most one empty line between paragraphs. */
	public static function clean_text( $text ) {
		$text  = str_replace( array( "\r\n", "\r", "\xC2\xA0" ), array( "\n", "\n", ' ' ), (string) $text );
		$lines = array_map( 'trim', explode( "\n", $text ) );
		return trim( preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
	}

	/* =========================================================
	 * Turning a post into an article
	 * ======================================================= */

	/** A title from the post's text: its first line, cut at a sentence or word end to fit 70 characters. */
	public static function make_title( $text, $fallback = '' ) {
		$line = trim( (string) strtok( (string) $text, "\n" ) );
		$line = trim( preg_replace( '#https?://\S+#u', '', $line ) );
		if ( '' === $line ) {
			$line = trim( (string) $fallback );
		}
		if ( mb_strlen( $line ) <= 70 ) {
			return rtrim( $line, ' :—-' );
		}
		$cut = mb_substr( $line, 0, 70 );
		if ( preg_match( '/^(.{30,}[.!?])\s/u', $cut, $m ) ) {
			return $m[1];
		}
		$space = mb_strrpos( mb_substr( $cut, 0, 68 ), ' ' );
		return rtrim( mb_substr( $cut, 0, $space ? $space : 68 ), ' ,.:;—-' ) . '…';
	}

	/** The post's text as HTML: paragraphs, line breaks and clickable links. */
	public static function text_to_html( $text ) {
		$out = array();
		foreach ( preg_split( "/\n\s*\n/", self::clean_text( $text ) ) as $para ) {
			if ( '' === $para ) {
				continue;
			}
			$para  = nl2br( esc_html( $para ), false );
			$out[] = '<p>' . ( function_exists( 'make_clickable' ) ? make_clickable( $para ) : $para ) . '</p>';
		}
		return implode( "\n", $out );
	}

	/** The post as it is: no AI call. */
	public static function copy_article( array $item ) {
		$text = '' !== $item['text'] ? $item['text'] : $item['title'];
		return array(
			'title'            => self::make_title( $text, $item['title'] ),
			'content'          => self::text_to_html( $text ),
			'excerpt'          => '',
			'meta_description' => mb_substr( trim( preg_replace( '/\s+/u', ' ', $text ) ), 0, 155 ),
			'focus_keyword'    => '',
			'tags'             => array(),
			'image_prompt'     => '',
		);
	}

	/** Link to the original; added before translating, so the word "Source" is translated too. */
	public static function source_link( $url ) {
		return sprintf(
			'<p>%s <a href="%s" target="_blank" rel="nofollow noopener">Facebook</a></p>',
			esc_html__( 'Source:', 'ai-auto-poster' ),
			esc_url( $url )
		);
	}

	/* =========================================================
	 * Task run
	 * ======================================================= */

	/** @return array { init: bool, seen: string[], fails: id => int } */
	public static function state( $task ) {
		$s = json_decode( (string) ( $task->source_state ?? '' ), true );
		$s = is_array( $s ) ? $s : array();
		return array(
			'init'  => ! empty( $s['init'] ),
			'seen'  => array_values( array_map( 'strval', (array) ( $s['seen'] ?? array() ) ) ),
			'fails' => (array) ( $s['fails'] ?? array() ),
		);
	}

	private static function save_state( $task_id, array $state ) {
		$state['seen'] = array_slice( array_values( array_unique( $state['seen'] ) ), -self::SEEN_LIMIT );
		GAP_DB::update_task( $task_id, array( 'source_state' => wp_json_encode( $state ) ) );
	}

	/** Posts of the page not copied yet, oldest first. */
	public static function unseen( array $items, array $state ) {
		$new = array();
		foreach ( $items as $item ) {
			if ( ! in_array( (string) $item['id'], $state['seen'], true ) ) {
				$new[] = $item;
			}
		}
		usort(
			$new,
			static function ( $a, $b ) {
				return $a['time'] <=> $b['time'];
			}
		);
		return $new;
	}

	/** Whether a post was already made from this Facebook post (guards against a lost source_state). */
	private static function already_imported( $source_id ) {
		$args = array(
			'post_type'        => 'any',
			'post_status'      => 'any',
			'numberposts'      => 1,
			'fields'           => 'ids',
			'meta_key'         => '_gap_source_id',
			'meta_value'       => (string) $source_id,
			'suppress_filters' => false,
		);
		return (bool) get_posts( GAP_Lang::all_languages_query( $args ) );
	}

	public static function run_task( $task ) {
		$cfg = self::config( $task );
		do_action( 'gap_progress', __( 'Reading the Facebook page', 'ai-auto-poster' ) );
		$items = self::fetch( $cfg );
		if ( is_wp_error( $items ) ) {
			GAP_DB::log( $task->id, 'error', $items->get_error_message() );
			self::finish( $task, 'error', $items->get_error_message() );
			return $items;
		}

		$state = self::state( $task );
		if ( ! $state['init'] ) {
			$state['init'] = true;
			$initial       = self::initial_count( $cfg );
			$older         = array_slice( self::newest_first( $items ), $initial );
			foreach ( $older as $item ) {
				$state['seen'][] = (string) $item['id'];
			}
			self::save_state( $task->id, $state );
			$copy = count( $items ) - count( $older );
			if ( ! $copy ) {
				$msg = sprintf(
					/* translators: %d: number of posts. */
					__( 'First check: %d posts already on the page were skipped. Posts published from now on will be copied.', 'ai-auto-poster' ),
					count( $items )
				);
				GAP_DB::log( $task->id, 'info', $msg );
				self::finish( $task, 'success', $msg );
				return array();
			}
			GAP_DB::log(
				$task->id,
				'info',
				sprintf(
					/* translators: 1: number of posts to copy, 2: number of skipped posts. */
					__( 'First check: the %1$d latest posts already on the page will be copied, %2$d older ones were skipped.', 'ai-auto-poster' ),
					$copy,
					count( $older )
				)
			);
		}

		$new = array_slice( self::unseen( $items, $state ), 0, max( 1, min( self::MAX_PER_RUN, (int) $cfg['per_run'] ) ) );
		if ( ! $new ) {
			// Not logged: a check every 15 minutes would bury the log.
			self::save_state( $task->id, $state );
			self::finish( $task, 'success', __( 'No new posts.', 'ai-auto-poster' ) );
			return array();
		}

		$done   = array();
		$errors = 0;
		$last   = '';
		foreach ( $new as $item ) {
			$id = (string) $item['id'];
			if ( self::already_imported( $id ) ) {
				$state['seen'][] = $id;
				self::save_state( $task->id, $state );
				continue;
			}
			if ( '' === $item['text'] && '' === $item['title'] ) {
				$state['seen'][] = $id;
				self::save_state( $task->id, $state );
				/* translators: %s: link to the Facebook post. */
				GAP_DB::log( $task->id, 'info', sprintf( __( 'Skipped a post without text: %s', 'ai-auto-poster' ), $item['url'] ? $item['url'] : $id ) );
				continue;
			}

			try {
				$res = self::import( $item, $task, $cfg );
			} catch ( Throwable $e ) {
				$res = new WP_Error( 'gap_exception', $e->getMessage() );
			}

			if ( is_wp_error( $res ) ) {
				++$errors;
				$fails                 = (int) ( $state['fails'][ $id ] ?? 0 ) + 1;
				$state['fails'][ $id ] = $fails;
				$note                  = __( 'Will try again at the next check.', 'ai-auto-poster' );
				if ( $fails >= self::MAX_FAILS ) {
					unset( $state['fails'][ $id ] );
					$state['seen'][] = $id;
					/* translators: %d: number of attempts. */
					$note = sprintf( __( 'Skipped after %d failed attempts.', 'ai-auto-poster' ), $fails );
				}
				self::save_state( $task->id, $state );
				/* translators: 1: link to the Facebook post, 2: error message, 3: what happens next. */
				$last = sprintf( __( 'Post %1$s: %2$s %3$s', 'ai-auto-poster' ), $item['url'] ? $item['url'] : $id, $res->get_error_message(), $note );
				GAP_DB::log( $task->id, 'error', $last );
				continue;
			}

			unset( $state['fails'][ $id ] );
			$state['seen'][] = $id;
			self::save_state( $task->id, $state );
			GAP_DB::log( $task->id, $res['level'], $res['message'], $res['post_id'] );
			$done[] = $res['post_id'];
			$last   = $res['message'];
		}

		self::finish( $task, $errors ? 'error' : 'success', $last ? $last : __( 'No new posts.', 'ai-auto-poster' ) );
		return $done;
	}

	/**
	 * Copies one Facebook post: the article (as is or rewritten), its translations, the picture.
	 *
	 * @return array|WP_Error { post_id, level, message }
	 */
	private static function import( array $item, $task, array $cfg ) {
		$langs    = GAP_Generator::resolve_languages( $task->languages );
		$text     = '' !== $item['text'] ? $item['text'] : $item['title'];
		$ai_image = $task->generate_image && '' === $item['image'];

		if ( 'rewrite' === $cfg['text'] ) {
			/* translators: %s: start of the post's text. */
			do_action( 'gap_progress', sprintf( __( 'Rewriting the post: %s', 'ai-auto-poster' ), mb_substr( $text, 0, 60 ) ) );
			$article = GAP_Generator::generate_article(
				array(
					'prompt'   => $task->prompt,
					'keywords' => '',
					'source'   => $text,
					'chars'    => (int) $task->char_count,
					'language' => $langs[0],
					'image'    => $ai_image && GAP_Plugin::images_supported(),
				)
			);
			if ( is_wp_error( $article ) ) {
				return $article;
			}
		} else {
			$article = self::copy_article( $item );
		}
		if ( $cfg['link'] && $item['url'] ) {
			$article['content'] .= "\n" . self::source_link( $item['url'] );
		}

		list( $articles, $warnings, $failed ) = GAP_Generator::translate_set( $article, $langs );

		do_action( 'gap_progress', __( 'Saving the posts', 'ai-auto-poster' ) );
		$image  = $item['image'] ? array( 'url' => $item['image'] ) : null;
		$result = GAP_Generator::publish_set(
			$articles,
			array(
				'status'   => $task->post_status,
				'author'   => (int) $task->author_id,
				'category' => (int) $task->category_id,
				'task_id'  => (int) $task->id,
				'keywords' => '',
			),
			$image
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$post_id = (int) reset( $result['posts'] );
		update_post_meta( $post_id, '_gap_source_id', (string) $item['id'] );
		if ( $item['url'] ) {
			update_post_meta( $post_id, '_gap_source_url', esc_url_raw( $item['url'] ) );
		}
		$warnings = array_merge( $warnings, $result['warnings'] );
		$retry    = GAP_Scheduler::retry_translations( $post_id, $failed );
		if ( '' !== $retry ) {
			$warnings[] = $retry;
		}

		// A post without a picture (or whose picture failed to download) gets a generated one in the
		// background: the posts are already out, and the image service may take many minutes.
		$note = '';
		if ( $task->generate_image && ! $result['attachment_id'] ) {
			$problem = GAP_Plugin::images_problem();
			if ( '' !== $problem ) {
				$warnings[] = $problem;
			} elseif ( GAP_Scheduler::queue_image( $post_id ) ) {
				$note = ' ' . __( 'The image is being generated in the background.', 'ai-auto-poster' );
			}
		}

		$langs_done = implode( ', ', array_filter( array_keys( $result['posts'] ) ) );
		$message    = sprintf(
			/* translators: 1: post title, 2: "published" or "saved as a draft", 3: language codes in parentheses, or empty. */
			__( '"%1$s" — %2$s%3$s', 'ai-auto-poster' ),
			$article['title'],
			'publish' === $task->post_status ? __( 'published', 'ai-auto-poster' ) : __( 'saved as a draft', 'ai-auto-poster' ),
			$langs_done ? " ({$langs_done})" : ''
		) . $note;
		if ( $warnings ) {
			/* translators: %s: list of warnings. */
			$message .= ' ' . sprintf( __( 'Warnings: %s', 'ai-auto-poster' ), implode( '; ', $warnings ) );
		}
		return array(
			'post_id' => $post_id,
			'level'   => $warnings ? 'warning' : 'success',
			'message' => $message,
		);
	}

	private static function finish( $task, $status, $message ) {
		GAP_DB::update_task(
			$task->id,
			array(
				'runs'         => (int) $task->runs + 1,
				'last_run'     => current_time( 'mysql', true ),
				'last_status'  => $status,
				'last_message' => $message,
			)
		);
	}

	/**
	 * "Check source" in the task list: reads the page without copying anything.
	 *
	 * @return string|WP_Error Summary for the admin notice.
	 */
	public static function check( $task ) {
		$items = self::fetch( self::config( $task ) );
		// Before the first run, only the posts the first check will copy count as pending.
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		if ( ! $items ) {
			return __( 'The source works, but it has no posts yet.', 'ai-auto-poster' );
		}
		$cfg     = self::config( $task );
		$state   = self::state( $task );
		$pending = $state['init'] ? count( self::unseen( $items, $state ) ) : min( count( $items ), self::initial_count( $cfg ) );
		$latest  = $items[0];
		foreach ( $items as $item ) {
			if ( $item['time'] > $latest['time'] ) {
				$latest = $item;
			}
		}
		return sprintf(
			/* translators: 1: number of posts, 2: number of posts not copied yet, 3: title of the newest post, 4: its date. */
			__( 'The source works: %1$d posts read, %2$d not copied yet. Newest: "%3$s" (%4$s).', 'ai-auto-poster' ),
			count( $items ),
			$pending,
			self::make_title( '' !== $latest['text'] ? $latest['text'] : $latest['title'] ),
			$latest['time'] ? wp_date( 'd.m.Y H:i', $latest['time'] ) : '—'
		);
	}
}
