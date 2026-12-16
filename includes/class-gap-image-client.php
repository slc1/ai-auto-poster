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
