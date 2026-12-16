<?php
defined( 'ABSPATH' ) || exit;

/**
 * Client for OpenAI-compatible chat APIs: xAI (Grok) and Groq. Providers are listed in GAP_Plugin::providers().
 */
class GAP_AI_Client {

	/** Retries on 429/503; the free Groq tier hits its per-minute token limit during multi-language runs. */
	const MAX_ATTEMPTS = 3;
	const MAX_WAIT     = 60;

	private $api_key;
	private $timeout;
	private $base;
	private $label;

	public function __construct( $api_key, $timeout, $base, $label ) {
		$this->api_key = trim( (string) $api_key );
		$this->timeout = max( 30, (int) $timeout );
		$this->base    = trailingslashit( $base );
		$this->label   = $label;
	}

	/**
	 * @return array|WP_Error { content, finish_reason, usage, model }
	 */
	public function chat( array $messages, $model, array $extra = array() ) {
		$body = array_merge(
			array(
				'model'    => $model,
				'messages' => $messages,
			),
			$extra
		);
		$res  = $this->request( 'POST', 'chat/completions', $body );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['choices'][0]['message'] ) ) {
			return new WP_Error( 'gap_empty', /* translators: %s: provider name. */ sprintf( __( '%s returned an empty response.', 'ai-auto-poster' ), $this->label ) );
		}
		return array(
			'content'       => (string) ( $res['choices'][0]['message']['content'] ?? '' ),
			'finish_reason' => (string) ( $res['choices'][0]['finish_reason'] ?? '' ),
			'usage'         => $res['usage'] ?? array(),
			'model'         => $res['model'] ?? $model,
		);
	}

	/**
	 * @return array|WP_Error { b64?: string, url?: string, revised_prompt?: string }
	 */
	public function image( $prompt, $model ) {
		$res = $this->request(
			'POST',
			'images/generations',
			array(
				'model'           => $model,
				'prompt'          => $prompt,
				'n'               => 1,
				'response_format' => 'b64_json',
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$item = $res['data'][0] ?? array();
		if ( empty( $item['b64_json'] ) && empty( $item['url'] ) ) {
			return new WP_Error( 'gap_empty_image', /* translators: %s: provider name. */ sprintf( __( '%s did not return an image.', 'ai-auto-poster' ), $this->label ) );
		}
		return array(
			'b64'            => $item['b64_json'] ?? '',
			'url'            => $item['url'] ?? '',
			'revised_prompt' => $item['revised_prompt'] ?? '',
		);
	}

	/**
	 * @return string[]|WP_Error
	 */
	public function models() {
		$res = $this->request( 'GET', 'models' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$ids = array();
		foreach ( (array) ( $res['data'] ?? array() ) as $m ) {
			if ( ! empty( $m['id'] ) ) {
				$ids[] = $m['id'];
			}
		}
		sort( $ids );
		return $ids;
	}

	private function request( $method, $path, $body = null ) {
		if ( '' === $this->api_key ) {
			return new WP_Error( 'gap_no_key', __( 'No API key is set (Settings).', 'ai-auto-poster' ) );
		}
		$args = array(
			'method'  => $method,
			'timeout' => $this->timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		for ( $attempt = 1; ; $attempt++ ) {
			$response = wp_remote_request( $this->base . $path, $args );
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'gap_http', /* translators: 1: provider name, 2: error message. */ sprintf( __( 'Connection error with %1$s: %2$s', 'ai-auto-poster' ), $this->label, $response->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( ( 429 === $code || 503 === $code ) && $attempt < self::MAX_ATTEMPTS ) {
				$wait = (float) wp_remote_retrieve_header( $response, 'retry-after' );
				sleep( (int) min( self::MAX_WAIT, max( 5, ceil( $wait ) ) ) );
				continue;
			}
			break;
		}

		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = '';
			if ( is_array( $data ) ) {
				$msg = is_array( $data['error'] ?? null ) ? ( $data['error']['message'] ?? '' ) : ( $data['error'] ?? ( $data['message'] ?? '' ) );
			}
			if ( '' === $msg ) {
				$msg = mb_substr( wp_strip_all_tags( $raw ), 0, 300 );
			}
			return new WP_Error( 'gap_api', sprintf( '%s HTTP %d: %s', $this->label, $code, $msg ) );
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'gap_json', /* translators: %s: provider name. */ sprintf( __( 'Invalid JSON response from %s.', 'ai-auto-poster' ), $this->label ) );
		}
		return $data;
	}
}
