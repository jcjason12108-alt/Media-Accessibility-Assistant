<?php
/** Provider-specific model discovery and image metadata requests. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MAA_Providers {
	const KEY_OPTION = 'maa_provider_keys';

	public static function names() {
		return array( 'openai' => 'OpenAI', 'anthropic' => 'Claude (Anthropic)', 'gemini' => 'Gemini (Google)', 'openrouter' => 'OpenRouter', 'custom' => 'Custom OpenAI-compatible' );
	}

	public static function key( $provider ) {
		if ( 'openai' === $provider ) {
			if ( defined( 'MAA_OPENAI_API_KEY' ) && MAA_OPENAI_API_KEY ) {
				return (string) MAA_OPENAI_API_KEY;
			}
			return (string) get_option( 'maa_openai_key', '' );
		}
		$keys = (array) get_option( self::KEY_OPTION, array() );
		return isset( $keys[ $provider ] ) && is_string( $keys[ $provider ] ) ? $keys[ $provider ] : '';
	}

	public static function save_keys( $posted ) {
		$keys = (array) get_option( self::KEY_OPTION, array() );
		foreach ( self::names() as $provider => $label ) {
			if ( 'openai' === $provider && defined( 'MAA_OPENAI_API_KEY' ) && MAA_OPENAI_API_KEY ) {
				continue;
			}
			if ( ! empty( $posted['delete_keys'][ $provider ] ) ) {
				if ( 'openai' === $provider ) {
					delete_option( 'maa_openai_key' );
				} else {
					unset( $keys[ $provider ] );
				}
				continue;
			}
			if ( ! isset( $posted['keys'][ $provider ] ) || ! is_string( $posted['keys'][ $provider ] ) ) {
				continue;
			}
			$key = trim( $posted['keys'][ $provider ] );
			if ( '' === $key ) {
				continue;
			}
			if ( strlen( $key ) > 512 || preg_match( '/[\x00-\x20\x7f]/', $key ) ) {
				return new WP_Error( 'maa_key', 'A provider key contains invalid characters.' );
			}
			if ( 'openai' === $provider ) {
				update_option( 'maa_openai_key', $key, false );
			} else {
				$keys[ $provider ] = $key;
			}
		}
		update_option( self::KEY_OPTION, $keys, false );
		return true;
	}

	public static function custom_base( $value ) {
		$value = trim( (string) $value );
		$parts = wp_parse_url( $value );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}
		$base = untrailingslashit( $value );
		return wp_http_validate_url( $base ) ? $base : '';
	}

	private static function endpoint( $provider, $settings, $catalog = false, $model = '' ) {
		switch ( $provider ) {
			case 'openai': return 'https://api.openai.com/v1/' . ( $catalog ? 'models' : 'responses' );
			case 'anthropic': return 'https://api.anthropic.com/v1/' . ( $catalog ? 'models?limit=1000' : 'messages' );
			case 'gemini': return 'https://generativelanguage.googleapis.com/v1beta/' . ( $catalog ? 'models?pageSize=1000' : 'models/' . rawurlencode( $model ) . ':generateContent' );
			case 'openrouter': return 'https://openrouter.ai/api/v1/' . ( $catalog ? 'models' : 'chat/completions' );
			case 'custom':
				$base = self::custom_base( $settings['custom_base'] ?? '' );
				return $base ? $base . ( $catalog ? '/models' : '/chat/completions' ) : '';
		}
		return '';
	}

	private static function headers( $provider, $key ) {
		$headers = array( 'Content-Type' => 'application/json' );
		if ( 'anthropic' === $provider ) {
			$headers['x-api-key'] = $key;
			$headers['anthropic-version'] = '2023-06-01';
		} elseif ( 'gemini' === $provider ) {
			$headers['x-goog-api-key'] = $key;
		} else {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		return $headers;
	}

	private static function http( $provider, $settings, $key, $body = null, $catalog = false, $model = '' ) {
		$url = self::endpoint( $provider, $settings, $catalog, $model );
		if ( ! $url ) {
			return new WP_Error( 'maa_provider', 'Set a valid HTTPS endpoint for the custom provider.' );
		}
		$args = array( 'timeout' => $catalog ? 20 : 90, 'redirection' => 0, 'reject_unsafe_urls' => true, 'headers' => self::headers( $provider, $key ) );
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = null === $body ? wp_safe_remote_get( $url, $args ) : wp_safe_remote_post( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'maa_network', 'Provider request failed: ' . $response->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			$message = isset( $data['error']['message'] ) ? sanitize_text_field( $data['error']['message'] ) : 'Unexpected provider response.';
			$message = str_replace( $key, '[redacted]', $message );
			$missing_model = ! $catalog && in_array( $code, array( 400, 404 ), true ) && preg_match( '/model.{0,80}(not found|not available|does not exist|invalid|unknown)|no endpoints found/i', $message );
			$error_code = in_array( $code, array( 401, 402, 403 ), true ) ? 'maa_auth' : ( 429 === $code ? 'maa_rate' : ( $missing_model ? 'maa_model' : 'maa_api' ) );
			return new WP_Error( $error_code, 'Provider HTTP ' . $code . ': ' . $message );
		}
		return $data;
	}

	public static function models( $provider, $settings, $refresh = false, $key_override = '' ) {
		$key = $key_override ? $key_override : self::key( $provider );
		if ( ! $key ) {
			return new WP_Error( 'maa_key', 'Save a key for this provider first.' );
		}
		$cache_key = 'maa_models_' . md5( $provider . '|' . $key . '|' . ( $settings['custom_base'] ?? '' ) );
		if ( ! $refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$data = self::http( $provider, $settings, $key, null, true );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$models = array();
		foreach ( (array) ( $data['data'] ?? $data['models'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$id = (string) ( $item['id'] ?? $item['name'] ?? '' );
			if ( 'gemini' === $provider ) {
				$id = preg_replace( '#^models/#', '', $id );
				if ( isset( $item['supportedGenerationMethods'] ) && ! in_array( 'generateContent', (array) $item['supportedGenerationMethods'], true ) ) {
					continue;
				}
			} elseif ( 'openrouter' === $provider ) {
				if ( ! in_array( 'image', (array) ( $item['architecture']['input_modalities'] ?? array() ), true ) ) {
					continue;
				}
				$params = (array) ( $item['supported_parameters'] ?? array() );
				if ( $params && ! array_intersect( $params, array( 'structured_outputs', 'response_format' ) ) ) {
					continue;
				}
			} elseif ( 'anthropic' === $provider && 'retired' === ( $item['lifecycle'] ?? '' ) ) {
				continue;
			} elseif ( 'openai' === $provider && ! preg_match( '/^(gpt-|o[1-9])/', $id ) ) {
				continue;
			} elseif ( 'openai' === $provider && preg_match( '/(realtime|audio|tts|transcribe|embedding|gpt-image)/i', $id ) ) {
				continue;
			}
			if ( $id && strlen( $id ) <= 160 && preg_match( '/^[A-Za-z0-9._:\/-]+$/', $id ) ) {
				$models[ $id ] = (string) ( $item['display_name'] ?? $item['name'] ?? $id );
			}
		}
		if ( ! $models ) {
			return new WP_Error( 'maa_models', 'The provider returned no compatible models. Check the key and provider catalog.' );
		}
		ksort( $models, SORT_NATURAL );
		set_transient( $cache_key, $models, 6 * HOUR_IN_SECONDS );
		return $models;
	}

	public static function recommended( $provider, $model ) {
		$preferred = array(
			'openai' => array( 'gpt-5.6-terra', 'gpt-5.4-mini', 'gpt-5.6-luna' ),
			'anthropic' => array( 'claude-sonnet', 'claude-opus' ),
			'gemini' => array( 'gemini-3.8-flash', 'gemini-3.5-flash', 'gemini-3.1-pro' ),
			'openrouter' => array( 'openai/gpt-5.6-terra', 'google/gemini-3.8-flash', 'anthropic/claude-sonnet' ),
		);
		foreach ( $preferred[ $provider ] ?? array() as $prefix ) {
			if ( 0 === strpos( $model, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	public static function generate( $provider, $settings, $model, $prompt, $bytes, $schema ) {
		$key = self::key( $provider );
		if ( ! $key ) {
			return new WP_Error( 'maa_auth', 'No key is saved for the selected provider.' );
		}
		$image = base64_encode( $bytes );
		if ( 'openai' === $provider ) {
			$body = array( 'model' => $model, 'store' => false, 'max_output_tokens' => in_array( $model, array( 'gpt-5.4-mini', 'gpt-5.4-nano' ), true ) ? 350 : 700,
				'input' => array( array( 'role' => 'user', 'content' => array( array( 'type' => 'input_text', 'text' => $prompt ), array( 'type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,' . $image, 'detail' => 'high' ) ) ) ),
				'text' => array( 'format' => array( 'type' => 'json_schema', 'name' => 'media_metadata', 'strict' => true, 'schema' => $schema ) ) );
			if ( in_array( $model, array( 'gpt-5.4-mini', 'gpt-5.4-nano', 'gpt-5.6-terra', 'gpt-5.6-luna' ), true ) ) {
				$body['reasoning'] = array( 'effort' => 'none' );
			}
		} elseif ( 'anthropic' === $provider ) {
			$body = array( 'model' => $model, 'max_tokens' => 700,
				'messages' => array( array( 'role' => 'user', 'content' => array( array( 'type' => 'text', 'text' => $prompt ), array( 'type' => 'image', 'source' => array( 'type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $image ) ) ) ) ),
				'output_config' => array( 'format' => array( 'type' => 'json_schema', 'schema' => $schema ) ) );
		} elseif ( 'gemini' === $provider ) {
			$body = array( 'contents' => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $prompt ), array( 'inline_data' => array( 'mime_type' => 'image/jpeg', 'data' => $image ) ) ) ) ),
				'generationConfig' => array( 'responseMimeType' => 'application/json', 'responseSchema' => $schema, 'maxOutputTokens' => 700 ) );
		} else {
			$body = array( 'model' => $model, 'max_tokens' => 700,
				'messages' => array( array( 'role' => 'user', 'content' => array( array( 'type' => 'text', 'text' => $prompt ), array( 'type' => 'image_url', 'image_url' => array( 'url' => 'data:image/jpeg;base64,' . $image ) ) ) ) ),
				'response_format' => array( 'type' => 'json_schema', 'json_schema' => array( 'name' => 'media_metadata', 'strict' => true, 'schema' => $schema ) ) );
		}
		$data = self::http( $provider, $settings, $key, $body, false, $model );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$text = '';
		$input_tokens = 0;
		$output_tokens = 0;
		if ( 'openai' === $provider ) {
			foreach ( (array) ( $data['output'] ?? array() ) as $item ) {
				foreach ( (array) ( $item['content'] ?? array() ) as $part ) {
					if ( 'output_text' === ( $part['type'] ?? '' ) ) {
						$text .= (string) ( $part['text'] ?? '' );
					}
				}
			}
			$input_tokens = (int) ( $data['usage']['input_tokens'] ?? 0 );
			$output_tokens = (int) ( $data['usage']['output_tokens'] ?? 0 );
		} elseif ( 'anthropic' === $provider ) {
			foreach ( (array) ( $data['content'] ?? array() ) as $part ) {
				if ( 'text' === ( $part['type'] ?? '' ) ) {
					$text .= (string) ( $part['text'] ?? '' );
				}
			}
			$input_tokens = (int) ( $data['usage']['input_tokens'] ?? 0 );
			$output_tokens = (int) ( $data['usage']['output_tokens'] ?? 0 );
		} elseif ( 'gemini' === $provider ) {
			foreach ( (array) ( $data['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
				$text .= (string) ( $part['text'] ?? '' );
			}
			$input_tokens = (int) ( $data['usageMetadata']['promptTokenCount'] ?? 0 );
			$output_tokens = (int) ( $data['usageMetadata']['candidatesTokenCount'] ?? 0 );
		} else {
			$content = $data['choices'][0]['message']['content'] ?? '';
			if ( is_string( $content ) ) {
				$text = $content;
			} elseif ( is_array( $content ) ) {
				foreach ( $content as $part ) {
					$text .= (string) ( $part['text'] ?? '' );
				}
			}
			$input_tokens = (int) ( $data['usage']['prompt_tokens'] ?? 0 );
			$output_tokens = (int) ( $data['usage']['completion_tokens'] ?? 0 );
		}
		$values = json_decode( $text, true );
		if ( ! is_array( $values ) || ! isset( $values['alt'], $values['tags'] ) || ! is_array( $values['tags'] ) ) {
			return new WP_Error( 'maa_output', 'The selected model did not return usable metadata.' );
		}
		return array( 'values' => $values, 'input_tokens' => max( 0, $input_tokens ), 'output_tokens' => max( 0, $output_tokens ) );
	}
}
