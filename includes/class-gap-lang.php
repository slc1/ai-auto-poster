<?php
/**
 * Multilingual layer: the one place that talks to Polylang or WPML.
 *
 * Languages are identified by the plugin's own codes (Polylang slugs, WPML language codes).
 * Polylang wins when both are present: it ships a WPML compatibility API of its own.
 * Without either, every method answers as a single-language site.
 */

defined( 'ABSPATH' ) || exit;

class GAP_Lang {

	const POLYLANG = 'polylang';
	const WPML     = 'wpml';

	/** @return string self::POLYLANG, self::WPML or '' */
	public static function provider() {
		if ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_default_language' ) ) {
			return self::POLYLANG;
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_active_languages' ) ) {
			return self::WPML;
		}
		return '';
	}

	public static function active() {
		return '' !== self::provider();
	}

	/** Display name of the active plugin, for messages. */
	public static function provider_name() {
		$names = array(
			self::POLYLANG => 'Polylang',
			self::WPML     => 'WPML',
		);
		return $names[ self::provider() ] ?? '';
	}

	/** @return array code => [ 'name' => string, 'locale' => string ] */
	public static function languages() {
		$out = array();
		switch ( self::provider() ) {
			case self::POLYLANG:
				$slugs   = (array) pll_languages_list( array( 'fields' => 'slug' ) );
				$names   = (array) pll_languages_list( array( 'fields' => 'name' ) );
				$locales = (array) pll_languages_list( array( 'fields' => 'locale' ) );
				foreach ( $slugs as $i => $slug ) {
					$out[ $slug ] = array(
						'name'   => $names[ $i ] ?? $slug,
						'locale' => $locales[ $i ] ?? $slug,
					);
				}
				break;
			case self::WPML:
				$default = self::default_language();
				foreach ( (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ) as $code => $l ) {
					$l            = (array) $l;
					$out[ $code ] = array(
						'name'   => (string) ( $l['native_name'] ?? $l['translated_name'] ?? $code ),
						'locale' => (string) ( $l['default_locale'] ?? $code ),
					);
				}
				// Default language first, like Polylang's list.
				if ( isset( $out[ $default ] ) ) {
					$out = array( $default => $out[ $default ] ) + $out;
				}
				break;
		}
		return $out;
	}

	public static function default_language() {
		switch ( self::provider() ) {
			case self::POLYLANG:
				return (string) pll_default_language();
			case self::WPML:
				return (string) apply_filters( 'wpml_default_language', null );
		}
		return '';
	}

	/** Whether posts of this type get languages and translations. */
	public static function is_translated_type( $post_type ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				return function_exists( 'pll_is_translated_post_type' ) ? (bool) pll_is_translated_post_type( $post_type ) : true;
			case self::WPML:
				return (bool) apply_filters( 'wpml_is_translated_post_type', null, $post_type );
		}
		return false;
	}

	public static function is_translated_taxonomy( $taxonomy ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				return function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $taxonomy );
			case self::WPML:
				global $sitepress;
				return is_object( $sitepress ) && method_exists( $sitepress, 'is_translated_taxonomy' ) ? (bool) $sitepress->is_translated_taxonomy( $taxonomy ) : in_array( $taxonomy, array( 'category', 'post_tag' ), true );
		}
		return false;
	}

	public static function post_language( $post_id ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				return (string) pll_get_post_language( $post_id );
			case self::WPML:
				$d = self::wpml_details( $post_id, 'post_' . get_post_type( $post_id ) );
				return $d ? (string) $d->language_code : '';
		}
		return '';
	}

	/** @return array code => post id, the post itself included. */
	public static function post_translations( $post_id ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				return array_map( 'intval', (array) pll_get_post_translations( $post_id ) );
			case self::WPML:
				$type = 'post_' . get_post_type( $post_id );
				$trid = apply_filters( 'wpml_element_trid', null, $post_id, $type );
				if ( ! $trid ) {
					return array();
				}
				$out = array();
				foreach ( (array) apply_filters( 'wpml_get_element_translations', null, $trid, $type ) as $code => $t ) {
					if ( ! empty( $t->element_id ) ) {
						$out[ $code ] = (int) $t->element_id;
					}
				}
				return $out;
		}
		return array();
	}

	/** The post's translation in a language, or 0. */
	public static function post_in( $post_id, $lang ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				return function_exists( 'pll_get_post' ) ? (int) pll_get_post( $post_id, $lang ) : 0;
			case self::WPML:
				return (int) apply_filters( 'wpml_object_id', $post_id, get_post_type( $post_id ), false, $lang );
		}
		return 0;
	}

	/** The term's translation in a language, or 0. */
	public static function term_in( $term_id, $lang, $taxonomy = 'category' ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				return function_exists( 'pll_get_term' ) ? (int) pll_get_term( $term_id, $lang ) : 0;
			case self::WPML:
				return (int) apply_filters( 'wpml_object_id', $term_id, $taxonomy, false, $lang );
		}
		return (int) $term_id;
	}

	/** Inserts a post in a language. @return int|WP_Error */
	public static function insert_post( array $postarr, $lang ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				if ( function_exists( 'pll_insert_post' ) ) {
					return pll_insert_post( $postarr, $lang );
				}
				$id = wp_insert_post( wp_slash( $postarr ), true );
				if ( ! is_wp_error( $id ) && $id && function_exists( 'pll_set_post_language' ) ) {
					pll_set_post_language( $id, $lang );
				}
				return $id;
			case self::WPML:
				// WPML gives a new post the current language on save; switch so terms resolve in $lang too.
				$id = self::in_wpml_language(
					$lang,
					function () use ( $postarr ) {
						return wp_insert_post( wp_slash( $postarr ), true );
					}
				);
				if ( ! is_wp_error( $id ) && $id ) {
					self::wpml_set( $id, 'post_' . $postarr['post_type'], $lang, false, null );
				}
				return $id;
		}
		return wp_insert_post( wp_slash( $postarr ), true );
	}

	/**
	 * Links posts as translations of each other.
	 *
	 * @param array $posts code => post id; the first one is the source.
	 */
	public static function link_posts( array $posts ) {
		if ( count( $posts ) < 2 ) {
			return;
		}
		switch ( self::provider() ) {
			case self::POLYLANG:
				if ( function_exists( 'pll_save_post_translations' ) ) {
					pll_save_post_translations( $posts );
				}
				break;
			case self::WPML:
				$source_lang = array_key_first( $posts );
				$source      = (int) $posts[ $source_lang ];
				$type        = 'post_' . get_post_type( $source );
				$trid        = apply_filters( 'wpml_element_trid', null, $source, $type );
				if ( ! $trid ) {
					self::wpml_set( $source, $type, $source_lang, false, null );
					$trid = apply_filters( 'wpml_element_trid', null, $source, $type );
				}
				foreach ( $posts as $code => $id ) {
					if ( (int) $id !== $source ) {
						self::wpml_set( (int) $id, $type, $code, $trid, $source_lang );
					}
				}
				break;
		}
	}

	/** A term with this exact name in a language, or 0. */
	public static function find_term( $name, $taxonomy, $lang ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				$found = get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'name'       => $name,
						'hide_empty' => false,
						'lang'       => $lang,
						'fields'     => 'ids',
						'number'     => 1,
					)
				);
				return ! is_wp_error( $found ) && $found ? (int) $found[0] : 0;
			case self::WPML:
				$found = get_terms(
					array(
						'taxonomy'         => $taxonomy,
						'name'             => $name,
						'hide_empty'       => false,
						'suppress_filters' => true,
					)
				);
				foreach ( is_wp_error( $found ) ? array() : $found as $term ) {
					$d = self::wpml_details( (int) $term->term_taxonomy_id, 'tax_' . $taxonomy );
					if ( $d && $lang === $d->language_code ) {
						return (int) $term->term_id;
					}
				}
				return 0;
		}
		$term = term_exists( $name, $taxonomy );
		return $term ? (int) ( is_array( $term ) ? $term['term_id'] : $term ) : 0;
	}

	/** Creates a term in a language. @return int Term id, 0 on failure. */
	public static function insert_term( $name, $taxonomy, $lang ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				if ( function_exists( 'pll_insert_term' ) ) {
					$term = pll_insert_term( $name, $taxonomy, $lang );
				} else {
					$term = wp_insert_term( $name, $taxonomy );
					if ( ! is_wp_error( $term ) && function_exists( 'pll_set_term_language' ) ) {
						pll_set_term_language( (int) $term['term_id'], $lang );
					}
				}
				return is_wp_error( $term ) ? 0 : (int) $term['term_id'];
			case self::WPML:
				$term = wp_insert_term( $name, $taxonomy );
				if ( is_wp_error( $term ) ) {
					// The same name already exists in another language: WordPress needs a distinct slug.
					$term = wp_insert_term( $name, $taxonomy, array( 'slug' => sanitize_title( $name ) . '-' . $lang ) );
				}
				if ( is_wp_error( $term ) ) {
					return 0;
				}
				self::wpml_set( (int) $term['term_taxonomy_id'], 'tax_' . $taxonomy, $lang, false, null );
				return (int) $term['term_id'];
		}
		$term = wp_insert_term( $name, $taxonomy );
		return is_wp_error( $term ) ? 0 : (int) $term['term_id'];
	}

	/** Query args that make get_posts() see every language. */
	public static function all_languages_query( array $args ) {
		switch ( self::provider() ) {
			case self::POLYLANG:
				$args['lang'] = '';
				break;
			case self::WPML:
				$args['suppress_filters'] = true;
				break;
		}
		return $args;
	}

	/** Runs $fn with the default language as the current one (for term lists in the admin). */
	public static function in_default_language( callable $fn ) {
		if ( self::WPML === self::provider() ) {
			return self::in_wpml_language( self::default_language(), $fn );
		}
		return $fn();
	}

	/** Extra wp_dropdown_categories() / get_terms() args for the default language. */
	public static function default_language_terms_args( array $args ) {
		if ( self::POLYLANG === self::provider() ) {
			$args['lang'] = self::default_language();
		}
		return $args;
	}

	/* ---------- WPML helpers ---------- */

	private static function wpml_details( $element_id, $element_type ) {
		$d = apply_filters(
			'wpml_element_language_details',
			null,
			array(
				'element_id'   => (int) $element_id,
				'element_type' => $element_type,
			)
		);
		return is_object( $d ) && ! empty( $d->language_code ) ? $d : null;
	}

	private static function wpml_set( $element_id, $element_type, $lang, $trid, $source_lang ) {
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => (int) $element_id,
				'element_type'         => $element_type,
				'trid'                 => $trid,
				'language_code'        => $lang,
				'source_language_code' => $source_lang,
			)
		);
	}

	private static function in_wpml_language( $lang, callable $fn ) {
		$current = apply_filters( 'wpml_current_language', null );
		do_action( 'wpml_switch_language', $lang );
		try {
			return $fn();
		} finally {
			do_action( 'wpml_switch_language', $current );
		}
	}
}
