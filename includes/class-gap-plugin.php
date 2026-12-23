<?php
defined( 'ABSPATH' ) || exit;

class GAP_Plugin {

	const OPTION = 'gap_settings';

	/** Photorealistic SDXL models; listing several lets more Horde workers take the job. */
	const HORDE_MODELS = 'AlbedoBase XL (SDXL), Juggernaut XL, AlbedoBase XL 3.1, SDXL 1.0';

	public static function init() {
		// Priority 1: before anything on init (cron, admin) asks for translated strings.
		add_action( 'init', array( __CLASS__, 'load_textdomain' ), 1 );
		if ( get_option( 'gap_db_version' ) !== GAP_DB_VERSION ) {
			GAP_DB::install();
		}
		GAP_Scheduler::init();
		GAP_Jobs::init();
		GAP_Updater::init();
		if ( is_admin() ) {
			GAP_Admin::init();
		}
	}

	/** Loads languages/ai-auto-poster-{locale}.mo; WordPress picks the locale (site or user profile). */
	public static function load_textdomain() {
		load_plugin_textdomain( 'ai-auto-poster', false, dirname( plugin_basename( GAP_FILE ) ) . '/languages' );
	}

	public static function activate() {
		GAP_DB::install();
		GAP_Scheduler::register_schedules_now();
		foreach ( GAP_DB::get_tasks() as $task ) {
			GAP_Scheduler::schedule_task( $task );
		}
	}

	public static function deactivate() {
		wp_unschedule_hook( GAP_Scheduler::HOOK );
		wp_unschedule_hook( GAP_Scheduler::HOOK_NOW );
		wp_unschedule_hook( GAP_Scheduler::HOOK_TRANSLATE );
		wp_unschedule_hook( GAP_Scheduler::HOOK_IMAGE );
	}

	public static function default_master_prompt() {
		// Placeholders in braces are replaced by the generator and must stay untranslated.
		return __(
			"You are a professional copywriter. Write a useful expert article for the blog of the site \"{site_name}\" on a topic related to the keywords: {keywords}.\n\nRequirements:\n- use the keywords naturally in the text and subheadings, without keyword stuffing;\n- structure: introduction, 3–6 sections with subheadings, lists where appropriate, conclusion;\n- style: clear, confident, no filler;\n- do not invent statistics, quotes, prices, addresses or contacts.",
			'ai-auto-poster'
		);
	}

	/** Default prompt of Facebook tasks that rewrite a post into an article. */
	public static function default_rewrite_prompt() {
		// Placeholders in braces are replaced by the generator and must stay untranslated.
		return __(
			"Rewrite the post below, published on a Facebook page, into a complete article for the site \"{site_name}\".\n\nRequirements:\n- keep every fact, name, date, number and link of the post, and add no facts of your own;\n- give the article an informative title;\n- structure: a short introduction, sections with subheadings where the text allows, a conclusion;\n- style: clear, neutral, no filler.\n\nPost:\n{source}",
			'ai-auto-poster'
		);
	}

	/**
	 * Supported OpenAI-compatible providers. Groq has no image generation API.
	 */
	public static function providers() {
		return array(
			'groq' => array(
				'label'       => 'Groq',
				'title'       => __( 'Groq (console.groq.com, key gsk_…)', 'ai-auto-poster' ),
				'base'        => 'https://api.groq.com/openai/v1/',
				'key_prefix'  => 'gsk_',
				'text_model'  => 'openai/gpt-oss-120b',
				'image_model' => '',
			),
			'xai'  => array(
				'label'       => 'xAI Grok',
				'title'       => __( 'xAI Grok (console.x.ai, key xai-…)', 'ai-auto-poster' ),
				'base'        => 'https://api.x.ai/v1/',
				'key_prefix'  => 'xai-',
				'text_model'  => 'grok-4',
				'image_model' => 'grok-2-image',
			),
		);
	}

	/** Provider whose key format matches, or '' when the key matches none. */
	public static function provider_for_key( $key ) {
		foreach ( self::providers() as $id => $p ) {
			if ( 0 === strpos( (string) $key, $p['key_prefix'] ) ) {
				return $id;
			}
		}
		return '';
	}

	public static function defaults() {
		$p = self::providers()['groq'];
		return array(
			'provider'      => 'groq',
			'api_key'       => '',
			'text_model'    => $p['text_model'],
			'image_model'   => $p['image_model'],
			'temperature'    => 0.8,
			'timeout'        => 240,
			'master_prompt'  => self::default_master_prompt(),
			'image_provider' => '', // '' = xai when the text provider is xAI, otherwise none.
			'openai_key'     => '',
			'openai_model'   => 'gpt-image-1-mini',
			'openai_quality' => 'low',
			'cf_account'     => '',
			'cf_token'       => '',
			'cf_model'       => '@cf/black-forest-labs/flux-1-schnell',
			'horde_key'      => '', // Empty = anonymous key.
			'horde_model'    => self::HORDE_MODELS,
			'horde_wait'     => 20, // Minutes; a request nobody takes is dropped by the Horde after about 20.
			'post_types'     => array( 'post' ),
		);
	}

	/**
	 * Post types the list column, editor box, image and translation actions apply to.
	 * Reads the option directly: it runs on plugins_loaded, before translations may be loaded.
	 *
	 * @return string[]
	 */
	public static function enabled_post_types() {
		$s     = (array) get_option( self::OPTION, array() );
		$types = isset( $s['post_types'] ) && is_array( $s['post_types'] ) ? $s['post_types'] : array( 'post' );
		return array_values( array_filter( array_map( 'sanitize_key', $types ) ) );
	}

	public static function supports_type( $post_type ) {
		return in_array( (string) $post_type, self::enabled_post_types(), true );
	}

	/** @return array slug => label of standard and custom post types that have admin screens. */
	public static function post_type_options() {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $slug => $type ) {
			// Media and WordPress' own internal types (blocks, templates, navigation, fonts...).
			if ( 'attachment' === $slug || 0 === strpos( $slug, 'wp_' ) ) {
				continue;
			}
			$out[ $slug ] = $type->labels->name;
		}
		return $out;
	}

	public static function image_providers() {
		return array(
			'none'       => __( 'Do not generate', 'ai-auto-poster' ),
			'horde'      => __( 'AI Horde — free, no sign-up needed (volunteer GPUs: slower, from 30 s to several minutes)', 'ai-auto-poster' ),
			'cloudflare' => __( 'Cloudflare Workers AI — free daily allowance (FLUX.1 schnell)', 'ai-auto-poster' ),
			'openai'     => __( 'OpenAI — paid, about $0.005–0.05 per image', 'ai-auto-poster' ),
			'xai'        => __( 'xAI Grok — paid, only when the text provider is also xAI', 'ai-auto-poster' ),
		);
	}

	public static function settings() {
		$s = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		// A key in wp-config.php keeps it out of the database and DB dumps.
		if ( defined( 'GAP_API_KEY' ) && GAP_API_KEY ) {
			$s['api_key'] = GAP_API_KEY;
		}
		$providers = self::providers();
		if ( ! isset( $providers[ $s['provider'] ] ) ) {
			$s['provider'] = 'groq';
		}
		// The key format is authoritative: a gsk_ key sent to api.x.ai (or vice versa) always fails with 401/400.
		$by_key = self::provider_for_key( $s['api_key'] );
		if ( $by_key ) {
			$s['provider'] = $by_key;
		}
		// A model left over from the other provider's defaults would be rejected by this one.
		$current = $providers[ $s['provider'] ];
		foreach ( $providers as $id => $p ) {
			if ( $id === $s['provider'] ) {
				continue;
			}
			if ( '' === trim( $s['text_model'] ) || $s['text_model'] === $p['text_model'] ) {
				$s['text_model'] = $current['text_model'];
			}
			if ( $s['image_model'] === $p['image_model'] ) {
				$s['image_model'] = $current['image_model'];
			}
		}

		if ( defined( 'GAP_OPENAI_API_KEY' ) && GAP_OPENAI_API_KEY ) {
			$s['openai_key'] = GAP_OPENAI_API_KEY;
		}
		if ( defined( 'GAP_CF_API_TOKEN' ) && GAP_CF_API_TOKEN ) {
			$s['cf_token'] = GAP_CF_API_TOKEN;
		}
		// The single model of 1.0.0 had too few workers; upgrade an untouched default.
		if ( 'AlbedoBase XL (SDXL)' === $s['horde_model'] ) {
			$s['horde_model'] = self::HORDE_MODELS;
		}
		if ( defined( 'GAP_HORDE_API_KEY' ) && GAP_HORDE_API_KEY ) {
			$s['horde_key'] = GAP_HORDE_API_KEY;
		}
		if ( ! isset( self::image_providers()[ $s['image_provider'] ] ) ) {
			$s['image_provider'] = 'xai' === $s['provider'] ? 'xai' : 'none';
		}
		return $s;
	}

	public static function provider() {
		return self::providers()[ self::settings()['provider'] ];
	}

	/** @return string Empty when images can be generated, otherwise the reason they cannot. */
	public static function images_problem() {
		$s = self::settings();
		switch ( $s['image_provider'] ) {
			case 'horde':
				return ''; // Works without a key.
			case 'cloudflare':
				return ( '' === trim( $s['cf_account'] ) || '' === trim( $s['cf_token'] ) ) ? __( 'The Cloudflare Account ID or API token is not set.', 'ai-auto-poster' ) : '';
			case 'openai':
				return '' === trim( $s['openai_key'] ) ? __( 'The OpenAI API key is not set.', 'ai-auto-poster' ) : '';
			case 'xai':
				if ( 'xai' !== $s['provider'] ) {
					return __( 'xAI images are available only with an xAI key as the text provider.', 'ai-auto-poster' );
				}
				return '' === trim( $s['image_model'] ) ? __( 'The xAI image model is not set.', 'ai-auto-poster' ) : '';
		}
		return __( 'Image generation is disabled in the settings.', 'ai-auto-poster' );
	}

	public static function images_supported() {
		return '' === self::images_problem();
	}

	public static function client( $api_key = null, $timeout = null ) {
		$s = self::settings();
		$p = self::providers()[ $s['provider'] ];
		if ( null !== $api_key && '' !== $api_key ) {
			$by_key = self::provider_for_key( $api_key );
			$p      = self::providers()[ $by_key ? $by_key : $s['provider'] ];
		} else {
			$api_key = $s['api_key'];
		}
		return new GAP_AI_Client( $api_key, null === $timeout ? (int) $s['timeout'] : (int) $timeout, $p['base'], $p['label'] );
	}
}
