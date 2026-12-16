<?php
defined( 'ABSPATH' ) || exit;

class GAP_Generator {

	/** Trimming starts only above this share of the target length; the model naturally drifts ±10–20%. */
	const TRIM_THRESHOLD = 1.25;
	const TRIM_TARGET    = 1.1;

	/* =========================================================
	 * Languages (Polylang)
	 * ======================================================= */

	public static function polylang_active() {
		return function_exists( 'pll_languages_list' ) && function_exists( 'pll_default_language' );
	}

	/**
	 * @return array slug => [ 'name' => string, 'locale' => string ]; empty without Polylang.
	 */
	public static function languages() {
		if ( ! self::polylang_active() ) {
			return array();
		}
		$slugs   = (array) pll_languages_list( array( 'fields' => 'slug' ) );
		$names   = (array) pll_languages_list( array( 'fields' => 'name' ) );
		$locales = (array) pll_languages_list( array( 'fields' => 'locale' ) );
		$out     = array();
		foreach ( $slugs as $i => $slug ) {
			$out[ $slug ] = array(
				'name'   => $names[ $i ] ?? $slug,
				'locale' => $locales[ $i ] ?? $slug,
			);
		}
		return $out;
	}

	/**
	 * Languages a task publishes in, primary first. Returns [''] when Polylang is off.
	 *
	 * @param string $csv Comma-separated slugs; empty = all languages.
	 * @return string[]
	 */
	public static function resolve_languages( $csv ) {
		$all = array_keys( self::languages() );
		if ( ! $all ) {
			return array( '' );
		}
		$wanted = array_values( array_intersect( $all, array_filter( array_map( 'trim', explode( ',', (string) $csv ) ) ) ) );
		if ( ! $wanted ) {
			$wanted = $all;
		}
		$default = pll_default_language();
		if ( in_array( $default, $wanted, true ) ) {
			$wanted = array_merge( array( $default ), array_values( array_diff( $wanted, array( $default ) ) ) );
		}
		return $wanted;
	}

	/** Human/model-readable language name: the Polylang name followed by the locale, e.g. "Ukrainian (uk)". */
	public static function language_label( $slug ) {
		$langs = self::languages();
		if ( $slug && isset( $langs[ $slug ] ) ) {
			return $langs[ $slug ]['name'] . ' (' . $langs[ $slug ]['locale'] . ')';
		}
		return get_locale();
	}

	/* =========================================================
	 * Keywords
	 * ======================================================= */

	public static function keyword_lines( $keywords ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $keywords ) ) ) );
	}

	public static function pick_keywords( $task ) {
		$lines = self::keyword_lines( $task->keywords );
		if ( ! $lines ) {
			return '';
		}
		switch ( $task->keyword_mode ) {
			case 'all':
				return implode( ', ', $lines );
			case 'random':
				return $lines[ array_rand( $lines ) ];
			default: // rotate
				return $lines[ (int) $task->keyword_index % count( $lines ) ];
		}
	}

	/** Titles of the task's recent posts in the primary language, so the model does not repeat topics. */
	public static function recent_titles( $task_id, $limit = 15 ) {
		$args = array(
			'post_type'        => 'post',
			'post_status'      => 'any',
			'numberposts'      => $limit,
			'meta_key'         => '_gap_primary',
			'meta_value'       => (string) (int) $task_id,
			'suppress_filters' => false,
		);
		if ( self::polylang_active() ) {
			$args['lang'] = '';
		}
		return wp_list_pluck( get_posts( $args ), 'post_title' );
	}

	/* =========================================================
	 * Text generation
	 * ======================================================= */

	/**
	 * @param array $p {
	 *   prompt: string, keywords: string, chars: int, language: string (slug or ''),
	 *   image: bool, avoid_titles: string[]
	 * }
	 * @return array|WP_Error Normalized article.
	 */
	public static function generate_article( array $p ) {
		$s        = GAP_Plugin::settings();
		$chars    = max( 300, (int) $p['chars'] );
		$language = self::language_label( $p['language'] ?? '' );
		$prompt   = trim( (string) ( $p['prompt'] ?? '' ) );
		if ( '' === $prompt ) {
			$prompt = $s['master_prompt'];
		}

		$user = strtr(
			$prompt,
			array(
				'{keywords}'  => $p['keywords'],
				'{chars}'     => (string) $chars,
				'{site_name}' => get_bloginfo( 'name' ),
				'{language}'  => $language,
			)
		);
		if ( false === strpos( $prompt, '{keywords}' ) ) {
			$user .= "\n\nKeywords: " . $p['keywords'];
		}
		if ( ! empty( $p['avoid_titles'] ) ) {
			$user .= "\n\nDo not repeat the topics of these already published articles:\n- " . implode( "\n- ", $p['avoid_titles'] );
		}

		$system = self::article_system_prompt( $chars, $language, ! empty( $p['image'] ) );

		$res = self::request_sections(
			array(
				array( 'role' => 'system', 'content' => $system ),
				array( 'role' => 'user', 'content' => $user ),
			),
			(float) $s['temperature']
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$article            = self::normalize_article( $res['data'] );
		$article['content'] = self::fit_length( $article['content'], $chars );
		$article['usage']   = $res['usage'];
		return $article;
	}

	private static function article_system_prompt( $chars, $language, $with_image ) {
		$min = (int) round( $chars * 0.9 );
		$max = (int) round( $chars * 1.1 );

		$format = "===TITLE===\narticle title, up to 70 characters\n"
			. "===CONTENT===\narticle body in clean HTML. Allowed tags: <h2>, <h3>, <p>, <ul>, <ol>, <li>, <strong>, <em>, <blockquote>. No <h1>, no nested lists, no links, no images, no attributes or inline styles, do not repeat the title\n"
			. "===EXCERPT===\n1–2 sentences, up to 300 characters\n"
			. "===META_DESCRIPTION===\nup to 160 characters\n"
			. "===FOCUS_KEYWORD===\nthe main search phrase of the article\n"
			. "===TAGS===\n3–6 short tags, comma-separated\n";
		if ( $with_image ) {
			$format .= "===IMAGE_PROMPT===\nan English description of a realistic illustration for this article; the image must contain no text, letters, logos or watermarks\n";
		}
		$format .= '===END===';

		return "You write articles for a WordPress blog.\n\n"
			. "Reply in exactly this format: every section starts with its marker on a line of its own, the markers stay in English, and the reply ends with ===END===. No JSON, no markdown, no code fences, nothing before the first marker.\n\n"
			. "{$format}\n\n"
			. "Length: the visible text of CONTENT (without HTML tags) must be about {$chars} characters including spaces — between {$min} and {$max}. Plan the number of sections to fit this length.\n"
			. "The article must be logically complete: it ends with a concluding paragraph, and no sentence, list or section is cut off.\n"
			. "Write all sections except IMAGE_PROMPT in {$language}.";
	}

	/**
	 * @param bool $raw Skip wp_kses_post() on the translated content (see normalize_article()).
	 * @return array|WP_Error Translated article (image_prompt is carried over untouched).
	 */
	public static function translate_article( array $article, $lang_slug, $raw = false ) {
		$language = self::language_label( $lang_slug );
		$source   = self::format_sections(
			array(
				'title'            => $article['title'],
				'content'          => $article['content'],
				'excerpt'          => $article['excerpt'],
				'meta_description' => $article['meta_description'],
				'focus_keyword'    => $article['focus_keyword'],
				'tags'             => implode( ', ', $article['tags'] ),
			)
		);

		$system = "You are a professional translator and SEO editor. Translate the article the user sends into {$language}.\n"
			. "The article is split into sections by markers such as ===TITLE=== and ===CONTENT===. Reply in the same format: the same markers, untranslated, in the same order, each on a line of its own, ending with ===END===. No JSON, no markdown, no code fences, nothing before the first marker.\n"
			. "Keep the HTML markup exactly as it is and translate only the human-readable text between tags. Leave unchanged: tag names and attribute values, URLs, "
			. "HTML comments such as <!-- wp:paragraph --> together with the JSON inside them, and shortcodes in square brackets such as [contact-form-7 id=\"1\"]. Translate naturally, not word for word. "
			. 'Adapt TITLE, FOCUS_KEYWORD and TAGS to how people search in that language, keeping the meaning. TAGS stay comma-separated. META_DESCRIPTION stays within 160 characters.';

		$res = self::request_sections(
			array(
				array( 'role' => 'system', 'content' => $system ),
				array( 'role' => 'user', 'content' => $source ),
			),
			0.3
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$translated                 = self::normalize_article( $res['data'], $raw );
		$translated['image_prompt'] = $article['image_prompt'];
		$translated['usage']        = $res['usage'];
		return $translated;
	}

	/**
	 * Sends a chat request whose reply uses ===SECTION=== markers, retrying once on an unusable reply.
	 *
	 * Markers instead of JSON mode: Groq validates JSON-mode output server-side and rejects long
	 * HTML bodies with "Failed to generate JSON" whenever the model misses one escape; plain
	 * sections need no escaping.
	 *
	 * @return array|WP_Error { data: array, usage: array }
	 */
	private static function request_sections( array $messages, $temperature ) {
		$s    = GAP_Plugin::settings();
		$last = null;
		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$res = GAP_Plugin::client()->chat( $messages, $s['text_model'], array( 'temperature' => $temperature ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( 'length' === $res['finish_reason'] ) {
				return new WP_Error( 'gap_truncated', __( 'The model reply was cut off by the token limit. Reduce the number of characters.', 'ai-auto-poster' ) );
			}
			$data = self::parse_sections( $res['content'] );
			if ( ! is_wp_error( $data ) && '' !== trim( (string) ( $data['title'] ?? '' ) ) && '' !== trim( (string) ( $data['content'] ?? '' ) ) ) {
				return array(
					'data'  => $data,
					'usage' => $res['usage'],
				);
			}
			$last = is_wp_error( $data ) ? $data : new WP_Error( 'gap_incomplete', __( 'The model reply has no title or article text.', 'ai-auto-poster' ) );
		}
		return $last;
	}

	/** @param array $fields key => string, e.g. 'meta_description' becomes ===META_DESCRIPTION===. */
	public static function format_sections( array $fields ) {
		$out = '';
		foreach ( $fields as $key => $value ) {
			$out .= '===' . strtoupper( $key ) . "===\n" . trim( (string) $value ) . "\n";
		}
		return $out . '===END===';
	}

	/**
	 * @return array|WP_Error Lower-case section name => text.
	 */
	public static function parse_sections( $text ) {
		$text  = trim( (string) preg_replace( '/^```[a-z]*\s*|\s*```$/i', '', trim( (string) $text ) ) );
		$parts = preg_split( '/^[ \t*#]*={3,}[ \t]*([A-Za-z_]+)[ \t]*={3,}[ \t*]*$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( count( $parts ) < 3 ) {
			// A model that ignored the format and answered JSON is still usable.
			$json = self::parse_json( $text );
			return is_wp_error( $json ) ? new WP_Error( 'gap_parse', __( 'The model reply is not in the expected format.', 'ai-auto-poster' ) ) : $json;
		}
		$data  = array();
		$count = count( $parts );
		for ( $i = 1; $i < $count; $i += 2 ) {
			$key = strtolower( $parts[ $i ] );
			if ( 'end' === $key ) {
				break;
			}
			$data[ $key ] = trim( $parts[ $i + 1 ] ?? '' );
		}
		return $data;
	}

	/**
	 * @return array|WP_Error
	 */
	public static function parse_json( $text ) {
		$text = trim( (string) $text );
		$text = preg_replace( '/^```(?:json)?\s*|\s*```$/i', '', $text );
		$a    = strpos( $text, '{' );
		$b    = strrpos( $text, '}' );
		if ( false === $a || false === $b || $b <= $a ) {
			return new WP_Error( 'gap_parse', __( 'The model reply contains no JSON.', 'ai-auto-poster' ) );
		}
		$data = json_decode( substr( $text, $a, $b - $a + 1 ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'gap_parse', /* translators: %s: JSON error. */ sprintf( __( 'Could not parse JSON from the model reply: %s', 'ai-auto-poster' ), json_last_error_msg() ) );
		}
		return $data;
	}

	/**
	 * @param bool $raw Keep the content as is: for translations of existing posts whose author may
	 *                  post unfiltered HTML (iframes, embeds), which wp_kses_post() would strip.
	 */
	public static function normalize_article( array $d, $raw = false ) {
		$content = (string) ( $d['content'] ?? '' );
		if ( ! $raw ) {
			$content = preg_replace( '#<(/?)h1(\s[^>]*)?>#i', '<$1h2>', $content );
			$content = wp_kses_post( $content );
		}

		$tags = $d['tags'] ?? array();
		if ( is_string( $tags ) ) {
			$tags = explode( ',', $tags );
		}
		$tags = array_slice( array_values( array_filter( array_map( 'sanitize_text_field', (array) $tags ) ) ), 0, 8 );

		return array(
			'title'            => trim( sanitize_text_field( (string) ( $d['title'] ?? '' ) ), " \t\"'«»" ),
			'content'          => trim( $content ),
			'excerpt'          => sanitize_textarea_field( (string) ( $d['excerpt'] ?? '' ) ),
			'meta_description' => sanitize_text_field( (string) ( $d['meta_description'] ?? '' ) ),
			'focus_keyword'    => sanitize_text_field( (string) ( $d['focus_keyword'] ?? '' ) ),
			'tags'             => $tags,
			'image_prompt'     => sanitize_textarea_field( (string) ( $d['image_prompt'] ?? '' ) ),
		);
	}

	public static function text_length( $html ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );
		return mb_strlen( trim( preg_replace( '/\s+/u', ' ', $text ) ) );
	}

	/**
	 * Cuts an over-long article on block boundaries while keeping its conclusion, so the
	 * result never ends mid-sentence. Text within the tolerance is returned unchanged.
	 */
	public static function fit_length( $html, $target ) {
		$target = (int) $target;
		if ( $target <= 0 || self::text_length( $html ) <= $target * self::TRIM_THRESHOLD ) {
			return $html;
		}
		if ( ! preg_match_all( '#<(h[2-6]|p|ul|ol|blockquote)\b[^>]*>.*?</\1>#isu', $html, $m ) || count( $m[0] ) < 3 ) {
			return $html;
		}
		$blocks = $m[0];
		$max    = (int) round( $target * self::TRIM_TARGET );

		// The conclusion: last paragraph plus the heading right before it, if any.
		$tail = array( array_pop( $blocks ) );
		if ( $blocks && preg_match( '#^<h[2-6]#i', end( $blocks ) ) ) {
			array_unshift( $tail, array_pop( $blocks ) );
		}
		$tail_html = implode( "\n", $tail );
		$budget    = $max - self::text_length( $tail_html );

		$body = array();
		foreach ( $blocks as $block ) {
			$candidate = implode( "\n", array_merge( $body, array( $block ) ) );
			if ( $body && self::text_length( $candidate ) > $budget ) {
				break;
			}
			$body[] = $block;
		}
		// A section heading must not be left without its text.
		while ( $body && preg_match( '#^<h[2-6]#i', end( $body ) ) ) {
			array_pop( $body );
		}
		return implode( "\n", array_merge( $body, $tail ) );
	}

	/* =========================================================
	 * Images
	 * ======================================================= */

	/**
	 * @return array|WP_Error { b64, url, revised_prompt }
	 */
	public static function generate_image( $prompt ) {
		$prompt = trim( (string) $prompt );
		if ( '' === $prompt ) {
			return new WP_Error( 'gap_no_image_prompt', __( 'There is no description for the image.', 'ai-auto-poster' ) );
		}
		$problem = GAP_Plugin::images_problem();
		if ( '' !== $problem ) {
			return new WP_Error( 'gap_no_images', $problem . ' ' . __( 'The post was created without an image.', 'ai-auto-poster' ) );
		}
		return GAP_Image_Client::generate( $prompt );
	}

	/**
	 * @return int|WP_Error Attachment id.
	 */
	public static function save_image( array $img, $title, $post_id ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		if ( ! empty( $img['b64'] ) ) {
			$tmp = wp_tempnam( 'gap-image' );
			if ( ! $tmp || false === file_put_contents( $tmp, base64_decode( $img['b64'] ) ) ) { // phpcs:ignore
				return new WP_Error( 'gap_tmp', __( 'Could not save the temporary image file.', 'ai-auto-poster' ) );
			}
		} else {
			$tmp = download_url( $img['url'], 120 );
			if ( is_wp_error( $tmp ) ) {
				return $tmp;
			}
		}

		$info = @getimagesize( $tmp ); // phpcs:ignore
		$ext  = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		)[ $info['mime'] ?? '' ] ?? '';
		if ( '' === $ext ) {
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'gap_image_type', __( 'The API returned an image in an unknown format.', 'ai-auto-poster' ) );
		}

		$slug = sanitize_title( $title );
		if ( '' === $slug || false !== strpos( $slug, '%' ) ) {
			$slug = 'grok-' . (int) $post_id;
		}
		$file = array(
			'name'     => mb_substr( $slug, 0, 80 ) . '.' . $ext,
			'tmp_name' => $tmp,
		);

		$att_id = media_handle_sideload( $file, (int) $post_id, $title );
		if ( is_wp_error( $att_id ) ) {
			@unlink( $tmp ); // phpcs:ignore
			return $att_id;
		}
		update_post_meta( $att_id, '_wp_attachment_image_alt', $title );
		// Lets a later regeneration replace this image on translations without touching hand-picked ones.
		update_post_meta( $att_id, '_gap_generated', 1 );
		return (int) $att_id;
	}

	/* =========================================================
	 * Posts
	 * ======================================================= */

	/**
	 * Creates one post as a draft (publishing happens later in publish_set()).
	 *
	 * @param array $o { author: int, category: int, lang: string, task_id: int, keywords: string, primary: bool }
	 * @return int|WP_Error
	 */
	public static function create_post( array $article, array $o ) {
		return self::with_slug_locale(
			(string) ( $o['lang'] ?? '' ),
			function () use ( $article, $o ) {
				return self::insert_post( $article, $o );
			}
		);
	}

	/**
	 * Runs $fn while Cyr2Lat transliterates slugs with the table of the post's language.
	 * Without this, Cyr2Lat falls back to the site/user locale in cron and AJAX requests
	 * (it only detects the Polylang language from post editor requests), so e.g. the Ukrainian
	 * letter "ye" (U+0454) in a title stays percent-encoded when the site locale's table lacks it.
	 */
	public static function with_slug_locale( $lang, callable $fn ) {
		$locale = self::slug_locale( $lang );
		if ( '' === $locale ) {
			return $fn();
		}
		$filter = static function () use ( $locale ) {
			return $locale;
		};
		add_filter( 'ctl_locale', $filter, 99 );
		try {
			return $fn();
		} finally {
			remove_filter( 'ctl_locale', $filter, 99 );
		}
	}

	/** Cyr2Lat table key for a Polylang language: WordPress locales, where Ukrainian is "uk", not "uk_UA". */
	private static function slug_locale( $lang ) {
		$langs = self::languages();
		if ( ! $lang || ! isset( $langs[ $lang ] ) ) {
			return '';
		}
		$locale = (string) $langs[ $lang ]['locale'];
		return 0 === strpos( $locale, 'uk' ) ? 'uk' : $locale;
	}

	private static function insert_post( array $article, array $o ) {
		$lang     = (string) ( $o['lang'] ?? '' );
		$category = (int) ( $o['category'] ?? 0 );
		if ( $category && $lang && function_exists( 'pll_get_term' ) ) {
			$category = (int) pll_get_term( $category, $lang );
		}

		$source  = $o['source'] ?? null; // Original of a translation: type, parent, order and other terms carry over.
		$postarr = array(
			'post_type'    => $source ? $source->post_type : 'post',
			'post_title'   => $article['title'],
			'post_content' => $article['content'],
			'post_excerpt' => $article['excerpt'],
			'post_status'  => 'draft',
			'post_author'  => (int) ( $o['author'] ?? 0 ) ?: self::default_author(),
			// Set explicitly: WordPress leaves a draft's slug empty and builds it at publish time.
			'post_name'    => sanitize_title( $article['title'] ),
		);
		if ( $category ) {
			$postarr['post_category'] = array( $category );
		}
		if ( $source ) {
			$postarr['menu_order'] = (int) ( $source->menu_order ?? 0 );
			if ( ! empty( $source->post_parent ) ) {
				// The parent in the new language, if it has been translated already.
				$parent = $lang && function_exists( 'pll_get_post' ) ? (int) pll_get_post( $source->post_parent, $lang ) : 0;
				if ( $parent ) {
					$postarr['post_parent'] = $parent;
				}
			}
		}

		if ( $lang && function_exists( 'pll_insert_post' ) ) {
			$post_id = pll_insert_post( $postarr, $lang );
		} else {
			$post_id = wp_insert_post( wp_slash( $postarr ), true );
			if ( ! is_wp_error( $post_id ) && $lang && function_exists( 'pll_set_post_language' ) ) {
				pll_set_post_language( $post_id, $lang );
			}
		}
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		if ( ! $post_id ) {
			return new WP_Error( 'gap_insert', __( 'Could not create the post.', 'ai-auto-poster' ) );
		}

		if ( $article['tags'] ) {
			self::assign_tags( $post_id, $article['tags'], $lang );
		}
		if ( $source ) {
			self::copy_terms( $source, (int) $post_id, $lang );
			$template = get_post_meta( $source->ID, '_wp_page_template', true );
			if ( $template ) {
				update_post_meta( $post_id, '_wp_page_template', $template );
			}
		}

		update_post_meta( $post_id, '_gap_task_id', (int) ( $o['task_id'] ?? 0 ) );
		update_post_meta( $post_id, '_gap_keywords', (string) ( $o['keywords'] ?? '' ) );
		if ( ! empty( $o['primary'] ) ) {
			update_post_meta( $post_id, '_gap_primary', (string) (int) ( $o['task_id'] ?? 0 ) );
		}
		// Kept so a failed image can be regenerated later from the same description.
		if ( '' !== (string) ( $article['image_prompt'] ?? '' ) ) {
			update_post_meta( $post_id, '_gap_image_prompt', (string) $article['image_prompt'] );
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			if ( $article['meta_description'] ) {
				update_post_meta( $post_id, '_yoast_wpseo_metadesc', $article['meta_description'] );
			}
			if ( $article['focus_keyword'] ) {
				update_post_meta( $post_id, '_yoast_wpseo_focuskw', $article['focus_keyword'] );
			}
		}
		return (int) $post_id;
	}

	/** Tags must belong to the post's language, otherwise Polylang shows them in the wrong language. */
	/**
	 * Terms of the source's other taxonomies (categories and tags are handled separately): translated
	 * taxonomies get the term's translation, when one exists; untranslated taxonomies the same term.
	 */
	private static function copy_terms( $source, $post_id, $lang ) {
		$skip = array( 'category', 'post_tag', 'post_format', 'language', 'post_translations' );
		foreach ( get_object_taxonomies( $source->post_type ) as $tax ) {
			if ( in_array( $tax, $skip, true ) ) {
				continue;
			}
			$terms = wp_get_object_terms( $source->ID, $tax, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}
			$translated = $lang && function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $tax );
			$ids        = array();
			foreach ( $terms as $term_id ) {
				$id = $translated ? (int) pll_get_term( $term_id, $lang ) : (int) $term_id;
				if ( $id ) {
					$ids[] = $id;
				}
			}
			if ( $ids ) {
				wp_set_object_terms( $post_id, $ids, $tax );
			}
		}
		$format = get_post_format( $source->ID );
		if ( $format ) {
			set_post_format( $post_id, $format );
		}
	}

	private static function assign_tags( $post_id, array $tags, $lang ) {
		$ids = array();
		foreach ( $tags as $name ) {
			if ( $lang && self::polylang_active() ) {
				$found = get_terms(
					array(
						'taxonomy'   => 'post_tag',
						'name'       => $name,
						'hide_empty' => false,
						'lang'       => $lang,
						'fields'     => 'ids',
						'number'     => 1,
					)
				);
				if ( ! is_wp_error( $found ) && $found ) {
					$ids[] = (int) $found[0];
					continue;
				}
				$term = function_exists( 'pll_insert_term' ) ? pll_insert_term( $name, 'post_tag', $lang ) : wp_insert_term( $name, 'post_tag' );
				if ( ! is_wp_error( $term ) ) {
					if ( ! function_exists( 'pll_insert_term' ) && function_exists( 'pll_set_term_language' ) ) {
						pll_set_term_language( (int) $term['term_id'], $lang );
					}
					$ids[] = (int) $term['term_id'];
				}
			} else {
				$term = term_exists( $name, 'post_tag' );
				if ( ! $term ) {
					$term = wp_insert_term( $name, 'post_tag' );
				}
				if ( ! is_wp_error( $term ) && $term ) {
					$ids[] = (int) $term['term_id'];
				}
			}
		}
		if ( $ids ) {
			wp_set_post_terms( $post_id, $ids, 'post_tag' );
		}
	}

	private static function default_author() {
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		return $admins ? (int) $admins[0] : 1;
	}

	/**
	 * Creates the posts of every language, links them as translations, attaches the image,
	 * and only then publishes, so a published post never appears without its image.
	 *
	 * @param array      $articles lang slug ('' without Polylang) => article; primary first.
	 * @param array      $o        { status, author, category, task_id, keywords }
	 * @param array|null $image    Result of generate_image(), or null.
	 * @return array|WP_Error { posts: lang => post_id, warnings: string[], attachment_id: int }
	 */
	public static function publish_set( array $articles, array $o, $image = null ) {
		$posts    = array();
		$warnings = array();
		$primary  = true;

		foreach ( $articles as $lang => $article ) {
			$post_id = self::create_post( $article, array_merge( $o, array( 'lang' => $lang, 'primary' => $primary ) ) );
			if ( is_wp_error( $post_id ) ) {
				if ( $primary ) {
					return $post_id;
				}
				$warnings[] = sprintf( '[%s] %s', $lang, $post_id->get_error_message() );
				continue;
			}
			$posts[ $lang ] = $post_id;
			$primary        = false;
		}

		if ( count( $posts ) > 1 && function_exists( 'pll_save_post_translations' ) ) {
			pll_save_post_translations( $posts );
		}

		$attachment_id = 0;
		if ( $image ) {
			$first_lang    = array_key_first( $posts );
			$attachment_id = self::with_slug_locale(
				$first_lang,
				function () use ( $image, $articles, $posts, $first_lang ) {
					return self::save_image( $image, $articles[ $first_lang ]['title'], $posts[ $first_lang ] );
				}
			);
			if ( is_wp_error( $attachment_id ) ) {
				$warnings[]    = /* translators: %s: error message. */ sprintf( __( 'Image: %s', 'ai-auto-poster' ), $attachment_id->get_error_message() );
				$attachment_id = 0;
			} else {
				foreach ( $posts as $post_id ) {
					set_post_thumbnail( $post_id, $attachment_id );
				}
			}
		}

		if ( 'publish' === ( $o['status'] ?? 'draft' ) ) {
			foreach ( $posts as $lang => $post_id ) {
				$r = self::with_slug_locale(
					$lang,
					function () use ( $post_id ) {
						return wp_update_post(
							array(
								'ID'          => $post_id,
								'post_status' => 'publish',
							),
							true
						);
					}
				);
				if ( is_wp_error( $r ) ) {
					$warnings[] = /* translators: 1: language code, 2: error message. */ sprintf( __( '[%1$s] publishing: %2$s', 'ai-auto-poster' ), $lang, $r->get_error_message() );
				}
			}
		}

		return array(
			'posts'         => $posts,
			'warnings'      => $warnings,
			'attachment_id' => $attachment_id,
		);
	}

	/* =========================================================
	 * Translating an existing post into missing languages
	 * ======================================================= */

	/** Runs $fn with the kses save filters off when $enabled, restoring them only if they were on. */
	private static function without_kses( $enabled, callable $fn ) {
		$had = $enabled && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $had ) {
			kses_remove_filters();
		}
		try {
			return $fn();
		} finally {
			if ( $had ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Image description for an existing post: the one saved at generation time, otherwise one written
	 * by the text model from the title and text, otherwise the title itself.
	 *
	 * @return array { prompt: string, warning: string }
	 */
	public static function image_prompt_for_post( $post ) {
		$saved = trim( (string) get_post_meta( $post->ID, '_gap_image_prompt', true ) );
		if ( '' !== $saved ) {
			return array(
				'prompt'  => $saved,
				'warning' => '',
			);
		}

		$title = wp_strip_all_tags( (string) $post->post_title );
		$raw   = (string) ( $post->post_excerpt ?: $post->post_content );
		$raw   = function_exists( 'strip_shortcodes' ) ? strip_shortcodes( $raw ) : $raw;
		$text  = mb_substr( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $raw ) ) ), 0, 1500 );
		$res   = GAP_Plugin::client()->chat(
			array(
				array(
					'role'    => 'system',
					'content' => 'You write prompts for an image generator. Reply with the prompt only: one paragraph in English, up to 60 words, no quotes, no preamble.',
				),
				array(
					'role'    => 'user',
					'content' => "Describe a realistic illustration for this blog article. The image must contain no text, letters, logos or watermarks.\n\nTitle: {$title}\n\nText: {$text}",
				),
			),
			GAP_Plugin::settings()['text_model'],
			array( 'temperature' => 0.7 )
		);
		$prompt = is_wp_error( $res ) ? '' : trim( wp_strip_all_tags( (string) $res['content'] ), " \t\n\r\"'" );
		if ( '' !== $prompt ) {
			return array(
				'prompt'  => mb_substr( $prompt, 0, 1000 ),
				'warning' => '',
			);
		}
		return array(
			'prompt'  => $title,
			'warning' => is_wp_error( $res )
				/* translators: %s: error message. */
				? sprintf( __( 'Could not write an image description, the title was used instead: %s', 'ai-auto-poster' ), $res->get_error_message() )
				: __( 'Could not write an image description, the title was used instead.', 'ai-auto-poster' ),
		);
	}

	/**
	 * Generates a featured image and sets it on the post and on its Polylang translations.
	 * A translation gets it when it has no image, or (with $replace) when it shows the post's old image
	 * or another image made by this plugin; an image chosen by hand for a translation is kept.
	 *
	 * @param bool $replace Regenerate: replace the post's current featured image.
	 * @return array|WP_Error { attachment: int (0 = skipped, the post already has one), posts: int[], warnings: string[] }
	 */
	public static function add_image_to_post( $post_id, $replace = false ) {
		$post = get_post( $post_id );
		if ( ! $post || ! GAP_Plugin::supports_type( $post->post_type ) ) {
			return new WP_Error( 'gap_no_post', __( 'Post not found.', 'ai-auto-poster' ) );
		}
		$old = (int) get_post_thumbnail_id( $post->ID );
		if ( $old && ! $replace ) {
			return array(
				'attachment' => 0,
				'posts'      => array(),
				'warnings'   => array(),
			);
		}
		$problem = GAP_Plugin::images_problem();
		if ( '' !== $problem ) {
			return new WP_Error( 'gap_no_images', $problem );
		}

		$warnings = array();
		do_action( 'gap_progress', __( 'Writing the image description', 'ai-auto-poster' ) );
		$prompt   = self::image_prompt_for_post( $post );
		if ( '' !== $prompt['warning'] ) {
			$warnings[] = $prompt['warning'];
		}
		do_action( 'gap_progress', __( 'Generating the image', 'ai-auto-poster' ) );
		$img = self::generate_image( $prompt['prompt'] );
		if ( is_wp_error( $img ) ) {
			return $img;
		}

		do_action( 'gap_progress', __( 'Saving the image', 'ai-auto-poster' ) );
		$lang          = self::polylang_active() ? (string) pll_get_post_language( $post->ID ) : '';
		$attachment_id = self::with_slug_locale(
			$lang,
			function () use ( $img, $post ) {
				return self::save_image( $img, $post->post_title, $post->ID );
			}
		);
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		$targets = array( (int) $post->ID );
		if ( $lang && function_exists( 'pll_get_post_translations' ) ) {
			foreach ( (array) pll_get_post_translations( $post->ID ) as $tr_id ) {
				$tr_id = (int) $tr_id;
				if ( ! $tr_id || $tr_id === (int) $post->ID || ! get_post( $tr_id ) ) {
					continue;
				}
				$tr_thumb = (int) get_post_thumbnail_id( $tr_id );
				if ( ! $tr_thumb || ( $replace && ( $tr_thumb === $old || get_post_meta( $tr_thumb, '_gap_generated', true ) ) ) ) {
					$targets[] = $tr_id;
				}
			}
		}
		foreach ( $targets as $id ) {
			set_post_thumbnail( $id, $attachment_id );
		}
		update_post_meta( $post->ID, '_gap_image_prompt', $prompt['prompt'] );

		return array(
			'attachment' => (int) $attachment_id,
			'posts'      => $targets,
			'warnings'   => $warnings,
		);
	}

	/**
	 * @return string[] Polylang slugs the post has no translation in.
	 */
	public static function missing_languages( $post_id ) {
		if ( ! self::polylang_active() || ! function_exists( 'pll_get_post_translations' ) || ! pll_get_post_language( $post_id ) ) {
			return array();
		}
		$existing = array_filter( (array) pll_get_post_translations( $post_id ), 'get_post' );
		return array_values( array_diff( array_keys( self::languages() ), array_keys( $existing ) ) );
	}

	/**
	 * Translates the post into every language it lacks, links the new posts as its translations,
	 * and publishes them when the source is published (drafts otherwise).
	 *
	 * @return array|WP_Error { posts: lang => post_id, warnings: string[] }
	 */
	public static function translate_missing( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! GAP_Plugin::supports_type( $post->post_type ) ) {
			return new WP_Error( 'gap_no_post', __( 'Post not found.', 'ai-auto-poster' ) );
		}
		$source_lang = self::polylang_active() ? (string) pll_get_post_language( $post->ID ) : '';
		if ( '' === $source_lang ) {
			return new WP_Error( 'gap_no_lang', __( 'The post has no Polylang language.', 'ai-auto-poster' ) );
		}
		$missing = self::missing_languages( $post->ID );
		if ( ! $missing ) {
			return array(
				'posts'    => array(),
				'warnings' => array(),
			);
		}

		$tags    = is_object_in_taxonomy( $post->post_type, 'post_tag' ) ? wp_get_post_terms( $post->ID, 'post_tag', array( 'fields' => 'names' ) ) : array();
		$article = array(
			'title'            => $post->post_title,
			'content'          => $post->post_content,
			'excerpt'          => $post->post_excerpt,
			'meta_description' => (string) get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ),
			'focus_keyword'    => (string) get_post_meta( $post->ID, '_yoast_wpseo_focuskw', true ),
			'tags'             => is_wp_error( $tags ) ? array() : $tags,
			'image_prompt'     => '',
		);
		$cats    = is_object_in_taxonomy( $post->post_type, 'category' ) ? wp_get_post_categories( $post->ID ) : array();
		$opts    = array(
			'source'   => $post,
			'author'   => (int) $post->post_author,
			'category' => $cats ? (int) $cats[0] : 0,
			'task_id'  => (int) get_post_meta( $post->ID, '_gap_task_id', true ),
			'keywords' => (string) get_post_meta( $post->ID, '_gap_keywords', true ),
			'primary'  => false,
		);

		// Translations run in cron with no user, where WordPress filters saved HTML through kses and
		// would strip iframes/embeds from the source. Keep them only if the source author could post them.
		$trusted = user_can( (int) $post->post_author, 'unfiltered_html' );

		$translations = (array) pll_get_post_translations( $post->ID );
		$created      = array();
		$warnings     = array();
		foreach ( $missing as $lang ) {
			/* translators: %s: language name. */
			do_action( 'gap_progress', sprintf( __( 'Translating into %s', 'ai-auto-poster' ), self::language_label( $lang ) ) );
			$t = self::translate_article( $article, $lang, $trusted );
			if ( is_wp_error( $t ) ) {
				$warnings[] = /* translators: 1: language code, 2: error message. */ sprintf( __( '[%1$s] translation: %2$s', 'ai-auto-poster' ), $lang, $t->get_error_message() );
				continue;
			}
			$new_id = self::without_kses(
				$trusted,
				function () use ( $t, $opts, $lang ) {
					return self::create_post( $t, array_merge( $opts, array( 'lang' => $lang ) ) );
				}
			);
			if ( is_wp_error( $new_id ) ) {
				$warnings[] = sprintf( '[%s] %s', $lang, $new_id->get_error_message() );
				continue;
			}
			$created[ $lang ]      = $new_id;
			$translations[ $lang ] = $new_id;
			// Link after each language, so a run cut short still leaves the finished ones attached.
			pll_save_post_translations( $translations );

			$thumb = (int) get_post_thumbnail_id( $post->ID );
			if ( $thumb ) {
				set_post_thumbnail( $new_id, $thumb );
			}
			if ( 'publish' === $post->post_status ) {
				$r = self::with_slug_locale(
					$lang,
					function () use ( $new_id ) {
						return wp_update_post(
							array(
								'ID'          => $new_id,
								'post_status' => 'publish',
							),
							true
						);
					}
				);
				if ( is_wp_error( $r ) ) {
					$warnings[] = /* translators: 1: language code, 2: error message. */ sprintf( __( '[%1$s] publishing: %2$s', 'ai-auto-poster' ), $lang, $r->get_error_message() );
				}
			}
		}

		return array(
			'posts'    => $created,
			'warnings' => $warnings,
		);
	}

	/* =========================================================
	 * Task run (cron / "run now")
	 * ======================================================= */

	/**
	 * @return array|WP_Error Result of publish_set().
	 */
	public static function run_task( $task ) {
		$keywords = self::pick_keywords( $task );
		if ( '' === $keywords ) {
			return self::fail( $task, new WP_Error( 'gap_no_keywords', __( 'The task has no keywords.', 'ai-auto-poster' ) ), '' );
		}

		$langs   = self::resolve_languages( $task->languages );
		$primary = $langs[0];

		/* translators: %s: keywords. */
		do_action( 'gap_progress', sprintf( __( 'Writing the article: %s', 'ai-auto-poster' ), $keywords ) );
		$article = self::generate_article(
			array(
				'prompt'       => $task->prompt,
				'keywords'     => $keywords,
				'chars'        => (int) $task->char_count,
				'language'     => $primary,
				'image'        => $task->generate_image && GAP_Plugin::images_supported(),
				'avoid_titles' => self::recent_titles( $task->id ),
			)
		);
		if ( is_wp_error( $article ) ) {
			return self::fail( $task, $article, $keywords );
		}

		$articles = array( $primary => $article );
		$warnings = array();
		foreach ( array_slice( $langs, 1 ) as $lang ) {
			/* translators: %s: language name. */
			do_action( 'gap_progress', sprintf( __( 'Translating into %s', 'ai-auto-poster' ), self::language_label( $lang ) ) );
			$t = self::translate_article( $article, $lang );
			if ( is_wp_error( $t ) ) {
				$warnings[] = /* translators: 1: language code, 2: error message. */ sprintf( __( '[%1$s] translation: %2$s', 'ai-auto-poster' ), $lang, $t->get_error_message() );
				continue;
			}
			$articles[ $lang ] = $t;
		}

		$image = null;
		if ( $task->generate_image ) {
			do_action( 'gap_progress', __( 'Generating the image', 'ai-auto-poster' ) );
			$img = self::generate_image( '' !== $article['image_prompt'] ? $article['image_prompt'] : $article['title'] );
			if ( is_wp_error( $img ) ) {
				$warnings[] = /* translators: %s: error message. */ sprintf( __( 'Image: %s', 'ai-auto-poster' ), $img->get_error_message() );
			} else {
				$image = $img;
			}
		}

		do_action( 'gap_progress', __( 'Saving the posts', 'ai-auto-poster' ) );
		$result = self::publish_set(
			$articles,
			array(
				'status'   => $task->post_status,
				'author'   => (int) $task->author_id,
				'category' => (int) $task->category_id,
				'task_id'  => (int) $task->id,
				'keywords' => $keywords,
			),
			$image
		);
		if ( is_wp_error( $result ) ) {
			return self::fail( $task, $result, $keywords );
		}

		$result['warnings'] = array_merge( $warnings, $result['warnings'] );
		$first_post         = reset( $result['posts'] );
		// The posts are out; a busy image service gets another go in the background.
		if ( isset( $img ) && $first_post && GAP_Image_Client::is_retryable( $img ) ) {
			$result['warnings'][] = GAP_Scheduler::retry_note( $first_post, GAP_Scheduler::retry_image( $first_post ) );
		}
		$langs_done         = implode( ', ', array_filter( array_keys( $result['posts'] ) ) );
		$message            = sprintf(
			/* translators: 1: post title, 2: "published" or "saved as a draft", 3: language codes in parentheses, or empty. */
			__( '"%1$s" — %2$s%3$s', 'ai-auto-poster' ),
			$article['title'],
			'publish' === $task->post_status ? __( 'published', 'ai-auto-poster' ) : __( 'saved as a draft', 'ai-auto-poster' ),
			$langs_done ? " ({$langs_done})" : ''
		);
		if ( $result['warnings'] ) {
			/* translators: %s: list of warnings. */
			$message .= '. ' . sprintf( __( 'Warnings: %s', 'ai-auto-poster' ), implode( '; ', $result['warnings'] ) );
		}
		$level = $result['warnings'] ? 'warning' : 'success';

		GAP_DB::log( $task->id, $level, $message, $first_post, $keywords );
		GAP_DB::update_task(
			$task->id,
			array(
				'keyword_index' => (int) $task->keyword_index + 1,
				'runs'          => (int) $task->runs + 1,
				'last_run'      => current_time( 'mysql', true ),
				'last_status'   => $level,
				'last_message'  => $message,
			)
		);
		return $result;
	}

	private static function fail( $task, WP_Error $error, $keywords ) {
		GAP_DB::log( $task->id, 'error', $error->get_error_message(), 0, $keywords );
		GAP_DB::update_task(
			$task->id,
			array(
				'last_run'     => current_time( 'mysql', true ),
				'last_status'  => 'error',
				'last_message' => $error->get_error_message(),
			)
		);
		return $error;
	}
}
