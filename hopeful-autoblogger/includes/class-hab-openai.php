<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HAB_OpenAI {
	const BASE = 'https://api.openai.com/v1/';

	private static function call( $path, $body = null, $timeout = 150, $method = 'POST' ) {
		$key = HAB_Settings::get( 'openai_key' );
		if ( ! $key ) {
			return new WP_Error( 'hab_nokey', 'OpenAI API key is not set.' );
		}
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . $key,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::BASE . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 || ! is_array( $data ) ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'hab_api', 'OpenAI: ' . $msg, array( 'status' => $code ) );
		}
		return $data;
	}

	/** Main model, or the optional faster model for research and editing. */
	private static function model_for( $fast ) {
		$fast_model = trim( (string) HAB_Settings::get( 'fast_model' ) );
		return ( $fast && $fast_model ) ? $fast_model : HAB_Settings::get( 'model' );
	}

	/** True when the API refused an optional parameter (reasoning, quality) so the call can be retried without it. */
	private static function rejects_param( $res ) {
		return is_wp_error( $res )
			&& 400 === ( $res->get_error_data()['status'] ?? 0 )
			&& preg_match( '/unsupported|unknown|invalid|not supported|reasoning|quality/i', $res->get_error_message() );
	}

	/** Chat completion returning decoded JSON (array) or WP_Error. */
	public static function chat_json( $system, $user, $max_tokens = 8000, $fast = false ) {
		$body = array(
			'model'                 => self::model_for( $fast ),
			'messages'              => array(
				array( 'role' => 'system', 'content' => $system ),
				array( 'role' => 'user', 'content' => $user ),
			),
			'response_format'       => array( 'type' => 'json_object' ),
			'max_completion_tokens' => $max_tokens,
		);
		$effort = HAB_Settings::get( 'reasoning' );
		if ( $effort ) {
			$body['reasoning_effort'] = $effort;
		}
		$data = self::call( 'chat/completions', $body, 170 );
		if ( $effort && self::rejects_param( $data ) ) {
			unset( $body['reasoning_effort'] );
			$data = self::call( 'chat/completions', $body, 170 );
		}
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$text = isset( $data['choices'][0]['message']['content'] ) ? $data['choices'][0]['message']['content'] : '';
		if ( isset( $data['choices'][0]['finish_reason'] ) && 'length' === $data['choices'][0]['finish_reason'] ) {
			return new WP_Error( 'hab_len', 'Model output was cut off (token limit).' );
		}
		$json = json_decode( $text, true );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'hab_json', 'Model did not return valid JSON.' );
		}
		return $json;
	}

	/**
	 * Web research via the Responses API. Returns array( 'notes' => string, 'sources' => array( array(url,title) ) ).
	 */
	public static function research( $prompt ) {
		$last   = null;
		$effort = HAB_Settings::get( 'reasoning' );
		foreach ( array( 'web_search', 'web_search_preview' ) as $tool ) {
			$body = array(
				'model' => self::model_for( true ),
				'tools' => array( array( 'type' => $tool ) ),
				'input' => $prompt,
			);
			if ( $effort ) {
				$body['reasoning'] = array( 'effort' => $effort );
			}
			$data = self::call( 'responses', $body, 170 );
			if ( $effort && self::rejects_param( $data ) ) {
				unset( $body['reasoning'] );
				$data = self::call( 'responses', $body, 170 );
			}
			if ( ! is_wp_error( $data ) ) {
				break;
			}
			$last = $data;
		}
		if ( is_wp_error( $data ) ) {
			return $last;
		}
		return self::parse_output( $data );
	}

	/** Text and cited sources from a Responses API object. */
	private static function parse_output( array $data ) {
		$notes   = '';
		$sources = array();
		foreach ( (array) ( $data['output'] ?? array() ) as $item ) {
			if ( ( $item['type'] ?? '' ) !== 'message' ) {
				continue;
			}
			foreach ( (array) ( $item['content'] ?? array() ) as $c ) {
				if ( ( $c['type'] ?? '' ) !== 'output_text' ) {
					continue;
				}
				$notes .= $c['text'] . "\n";
				foreach ( (array) ( $c['annotations'] ?? array() ) as $a ) {
					if ( ( $a['type'] ?? '' ) === 'url_citation' && ! empty( $a['url'] ) ) {
						$url             = preg_replace( '/[?&]utm_[^&]+/', '', $a['url'] );
						$sources[ $url ] = array( 'url' => $url, 'title' => $a['title'] ?? '' );
					}
				}
			}
		}
		return array( 'notes' => trim( $notes ), 'sources' => array_values( $sources ) );
	}

	/** Returns binary image data or WP_Error. */
	public static function image( $prompt ) {
		$body = array(
			'model'  => HAB_Settings::get( 'openai_image_model' ),
			'prompt' => $prompt,
			'size'   => '1536x1024',
		);
		$quality = HAB_Settings::get( 'image_quality' );
		if ( $quality ) {
			$body['quality'] = $quality;
		}
		$data = self::call( 'images/generations', $body, 170 );
		if ( $quality && self::rejects_param( $data ) ) {
			unset( $body['quality'] );
			$data = self::call( 'images/generations', $body, 170 );
		}
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! empty( $data['data'][0]['b64_json'] ) ) {
			return base64_decode( $data['data'][0]['b64_json'] );
		}
		if ( ! empty( $data['data'][0]['url'] ) ) {
			$r = wp_remote_get( $data['data'][0]['url'], array( 'timeout' => 60 ) );
			return is_wp_error( $r ) ? $r : wp_remote_retrieve_body( $r );
		}
		return new WP_Error( 'hab_img', 'No image returned.' );
	}

	public static function models() {
		$data = self::call( 'models', null, 30, 'GET' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$ids = wp_list_pluck( (array) $data['data'], 'id' );
		sort( $ids );
		return $ids;
	}
}
