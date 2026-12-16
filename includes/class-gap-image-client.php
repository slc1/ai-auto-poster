<?php
defined( 'ABSPATH' ) || exit;

/**
 * Image generation, independent of the text provider. Providers are listed in GAP_Plugin::image_providers().
 */
class GAP_Image_Client {

	/**
	 * @return array|WP_Error { b64: string, url: string }
	 */
	public static function generate( $prompt ) {
		$s = GAP_Plugin::settings();
		switch ( $s['image_provider'] ) {
			case 'openai':
				return self::openai( $prompt, $s );
			case 'cloudflare':
				return self::cloudflare( $prompt, $s );
			case 'horde':
				return self::horde( $prompt, $s );
			case 'xai':
				return GAP_Plugin::client()->image( $prompt, $s['image_model'] );
		}
		return new WP_Error( 'gap_no_images', __( 'Image generation is disabled in the settings.', 'ai-auto-poster' ) );
	}

	private static function openai( $prompt, array $s ) {
		$model = $s['openai_model'];
		$body  = array(
			'model'  => $model,
			'prompt' => $prompt,
			'n'      => 1,
		);
		if ( 0 === strpos( $model, 'dall-e' ) ) {
			$body['size']            = 'dall-e-3' === $model ? '1792x1024' : '1024x1024';
			$body['response_format'] = 'b64_json';
		} else {
			// gpt-image-* always return base64 and reject response_format.
			$body['size']    = '1536x1024';
			$body['quality'] = $s['openai_quality'];
		}

		$res = self::post(
			'https://api.openai.com/v1/images/generations',
			$s['openai_key'],
			$body,
			'OpenAI',
			(int) $s['timeout']
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( $res['body'], true );
		$item = $data['data'][0] ?? array();
		if ( empty( $item['b64_json'] ) && empty( $item['url'] ) ) {
			return new WP_Error( 'gap_empty_image', /* translators: %s: provider name. */ sprintf( __( '%s did not return an image.', 'ai-auto-poster' ), 'OpenAI' ) );
		}
		return array(
			'b64' => $item['b64_json'] ?? '',
			'url' => $item['url'] ?? '',
		);
	}

	private static function cloudflare( $prompt, array $s ) {
		$url  = sprintf(
			'https://api.cloudflare.com/client/v4/accounts/%s/ai/run/%s',
			rawurlencode( $s['cf_account'] ),
			ltrim( $s['cf_model'], '/' )
		);
		$body = array( 'prompt' => mb_substr( $prompt, 0, 2048 ) );
		if ( false !== strpos( $s['cf_model'], 'flux-1-schnell' ) ) {
			$body['steps'] = 8; // Maximum for schnell; the default of 4 gives visibly rougher images.
		}

		$res = self::post( $url, $s['cf_token'], $body, 'Cloudflare', (int) $s['timeout'] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// FLUX models answer JSON with a base64 image; SDXL-family models answer raw image bytes.
		if ( 0 === strpos( $res['type'], 'image/' ) ) {
			return array(
				'b64' => base64_encode( $res['body'] ), // phpcs:ignore
				'url' => '',
			);
		}
		$data = json_decode( $res['body'], true );
		$b64  = $data['result']['image'] ?? '';
		if ( '' === $b64 ) {
			return new WP_Error( 'gap_empty_image', /* translators: %s: provider name. */ sprintf( __( '%s did not return an image.', 'ai-auto-poster' ), 'Cloudflare' ) );
		}
		return array(
			'b64' => $b64,
			'url' => '',
		);
	}

	const HORDE_API       = 'https://aihorde.net/api/v2/';
	const HORDE_ANON_KEY  = '0000000000';
	const HORDE_WAIT_AJAX = 540; // Below the 600 s limit of the test page.

	/** Error codes of a busy Horde: the job is worth repeating later rather than giving up. */
	const RETRYABLE = array( 'gap_horde_timeout', 'gap_horde_expired', 'gap_horde_no_workers' );

	public static function is_retryable( $error ) {
		return is_wp_error( $error ) && in_array( $error->get_error_code(), self::RETRYABLE, true );
	}
	const HORDE_SIZES     = array( array( 1024, 576 ), array( 704, 384 ) ); // 16:9-ish, multiples of 64; the smaller one fits the free budget under load.

	/**
	 * AI Horde: a queue of volunteer GPUs. Submit a job, poll /check (cached 1 s, no strict limit),
	 * then read /status once (limited to 10 requests a minute).
	 */
	private static function horde( $prompt, array $s ) {
		$key    = '' !== trim( $s['horde_key'] ) ? trim( $s['horde_key'] ) : self::HORDE_ANON_KEY;
		$models = array_values( array_filter( array_map( 'trim', explode( ',', (string) $s['horde_model'] ) ) ) );
		$body   = array(
			'prompt'        => mb_substr( $prompt, 0, 1000 ),
			'params'        => array(
				'steps'        => 25,
				'cfg_scale'    => 7,
				'sampler_name' => 'k_euler_a',
				'n'            => 1,
			),
			'nsfw'          => false,
			'censor_nsfw'   => true,
			'r2'            => true,
			'slow_workers'  => true, // Disallowing slow workers costs upfront kudos.
		);
		if ( $models ) {
			$body['models'] = $models;
		}

		// Large images need kudos up front when the Horde is busy; anonymous users have none, so step down.
		foreach ( self::HORDE_SIZES as $i => $size ) {
			list( $body['params']['width'], $body['params']['height'] ) = $size;
			$job = self::horde_request( 'POST', 'generate/async', $key, $body );
			if ( ! is_wp_error( $job ) || 'KudosUpfront' !== $job->get_error_data() || $i === count( self::HORDE_SIZES ) - 1 ) {
				break;
			}
		}
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( empty( $job['id'] ) ) {
			return new WP_Error( 'gap_empty_image', /* translators: %s: provider name. */ sprintf( __( '%s did not return an image.', 'ai-auto-poster' ), 'AI Horde' ) );
		}
		$id       = rawurlencode( $job['id'] );
		$interval = max( 0, (int) apply_filters( 'gap_horde_poll_interval', 5 ) );
		$max_wait = max( 5, min( 60, (int) $s['horde_wait'] ) ) * MINUTE_IN_SECONDS;
		if ( wp_doing_ajax() ) {
			$max_wait = min( $max_wait, self::HORDE_WAIT_AJAX );
		}
		$deadline = time() + $max_wait;

		do {
			sleep( $interval );
			$check = self::horde_request( 'GET', 'generate/check/' . $id, $key );
			if ( is_wp_error( $check ) && in_array( $check->get_error_data(), array( 'RequestNotFound', 'RequestExpired' ), true ) ) {
				return new WP_Error( 'gap_horde_expired', __( 'AI Horde dropped the request before any worker took it (the queue is too long).', 'ai-auto-poster' ) );
			}
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			if ( ! empty( $check['faulted'] ) ) {
				return new WP_Error( 'gap_horde', __( 'AI Horde could not generate the image (the job failed). Try again later.', 'ai-auto-poster' ) );
			}
			if ( isset( $check['is_possible'] ) && ! $check['is_possible'] ) {
				self::horde_request( 'DELETE', 'generate/status/' . $id, $key );
				return new WP_Error(
					'gap_horde_no_workers',
					/* translators: %s: model name(s). */
					sprintf( __( 'AI Horde has no workers for the model "%s" right now. Clear the model field to allow any model.', 'ai-auto-poster' ), implode( ', ', $models ) )
				);
			}
			if ( ! empty( $check['done'] ) ) {
				break;
			}
			do_action( 'gap_progress', self::horde_stage( $check ) );
		} while ( time() < $deadline );

		if ( empty( $check['done'] ) ) {
			self::horde_request( 'DELETE', 'generate/status/' . $id, $key );
			return new WP_Error(
				'gap_horde_timeout',
				/* translators: %d: minutes. */
				sprintf( __( 'AI Horde did not finish the image within %d minutes (the queue is long).', 'ai-auto-poster' ), (int) round( $max_wait / 60 ) )
			);
		}

		$status = self::horde_request( 'GET', 'generate/status/' . $id, $key );
		if ( is_wp_error( $status ) ) {
			return $status;
		}
		$gen = $status['generations'][0] ?? array();
		if ( ! empty( $gen['censored'] ) ) {
			return new WP_Error( 'gap_horde', __( 'AI Horde blocked the image with its content filter. A different article or image description may help.', 'ai-auto-poster' ) );
		}
		$img = (string) ( $gen['img'] ?? '' );
		if ( '' === $img ) {
			return new WP_Error( 'gap_empty_image', /* translators: %s: provider name. */ sprintf( __( '%s did not return an image.', 'ai-auto-poster' ), 'AI Horde' ) );
		}
		// With r2 the image is a download link; older workers may still send base64 WebP.
		$is_url = (bool) preg_match( '#^https?://#i', $img );
		return array(
			'b64' => $is_url ? '' : $img,
			'url' => $is_url ? $img : '',
		);
	}

	/** Human-readable state of a Horde job for the "In progress" block of the log. */
	public static function horde_stage( array $check ) {
		if ( ! empty( $check['processing'] ) ) {
			return __( 'AI Horde: the image is being generated', 'ai-auto-poster' );
		}
		$wait = (int) ( $check['wait_time'] ?? 0 );
		return sprintf(
			/* translators: 1: position in the queue, 2: estimated wait in seconds. */
			__( 'AI Horde: position %1$d in the queue, about %2$d s left', 'ai-auto-poster' ),
			(int) ( $check['queue_position'] ?? 0 ),
			$wait
		);
	}

	/**
	 * @return array|WP_Error Decoded JSON. On an API error the WP_Error data is the Horde return code ("rc").
	 */
	private static function horde_request( $method, $path, $key, $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 60,
			'headers' => array(
				'apikey'       => $key,
				'Client-Agent' => 'ai-auto-poster:' . ( defined( 'GAP_VERSION' ) ? GAP_VERSION : '0' ) . ':https://github.com/slc1/ai-auto-poster',
				'Accept'       => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( self::HORDE_API . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'gap_http', /* translators: 1: provider name, 2: error message. */ sprintf( __( 'Connection error with %1$s: %2$s', 'ai-auto-poster' ), 'AI Horde', $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : mb_substr( wp_strip_all_tags( $raw ), 0, 300 );
			return new WP_Error( 'gap_api', sprintf( 'AI Horde HTTP %d: %s', $code, $msg ), is_array( $data ) ? ( $data['rc'] ?? '' ) : '' );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * @return array|WP_Error { body: string, type: string }
	 */
	private static function post( $url, $token, array $body, $label, $timeout ) {
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => max( 60, $timeout ),
				'headers' => array(
					'Authorization' => 'Bearer ' . trim( (string) $token ),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'gap_http', /* translators: 1: provider name, 2: error message. */ sprintf( __( 'Connection error with %1$s: %2$s', 'ai-auto-poster' ), $label, $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			$data = json_decode( $raw, true );
			$msg  = '';
			if ( is_array( $data ) ) {
				$msg = $data['error']['message'] ?? ( $data['errors'][0]['message'] ?? '' );
			}
			if ( '' === $msg ) {
				$msg = mb_substr( wp_strip_all_tags( $raw ), 0, 300 );
			}
			return new WP_Error( 'gap_api', sprintf( '%s HTTP %d: %s', $label, $code, $msg ) );
		}
		return array(
			'body' => $raw,
			'type' => strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) ),
		);
	}
}
