<?php
/**
 * Plugin Name: Media Accessibility Assistant
 * Description: Paces AI metadata updates for existing and newly uploaded images, with accessibility review and no file or URL changes.
 * Version: 1.0.8
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Author: Jason Cox
 * License: GPL-2.0-or-later
 * Update URI: https://github.com/jcjason12108-alt/Media-Accessibility-Assistant
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MAA_Plugin {
	const VERSION = '1.0.8';
	const REPO = 'jcjason12108-alt/Media-Accessibility-Assistant';
	const OPTION = 'maa_settings';
	const KEY_OPTION = 'maa_openai_key';
	const CURSOR_OPTION = 'maa_scan_cursor';
	const SCAN_DONE_OPTION = 'maa_scan_done';
	const LOCK_OPTION = 'maa_worker_lock';
	const BACKOFF_OPTION = 'maa_backoff_until';
	const CRON_HOOK = 'maa_process_next_image';
	const TAXONOMY = 'maa_media_tag';

	public static function boot() {
		add_action( 'init', array( __CLASS__, 'taxonomy' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_maa_save', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_maa_control', array( __CLASS__, 'control' ) );
		add_action( 'admin_post_maa_review', array( __CLASS__, 'review' ) );
		add_action( 'admin_post_maa_bulk_review', array( __CLASS__, 'bulk_review' ) );
		add_action( 'admin_post_maa_check_updates', array( __CLASS__, 'check_updates' ) );
		add_action( 'admin_notices', array( __CLASS__, 'update_check_notice' ) );
		add_action( 'add_attachment', array( __CLASS__, 'new_attachment' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'work' ) );
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'github_update' ), 10, 4 );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'plugin_action_links' ) );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'maa_jobs';
	}

	private static function defaults() {
		return array(
			'model' => 'gpt-5.4-mini',
			'interval' => 5,
			'auto_apply' => 1,
			'paused' => 1,
			'alt' => 1,
			'caption' => 1,
			'description' => 1,
			'tags' => 1,
		);
	}

	private static function settings() {
		return array_merge( self::defaults(), (array) get_option( self::OPTION, array() ) );
	}

	private static function limit( $value, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $value, 0, $length ) : substr( (string) $value, 0, $length );
	}

	private static function key() {
		if ( defined( 'MAA_OPENAI_API_KEY' ) && MAA_OPENAI_API_KEY ) {
			return (string) MAA_OPENAI_API_KEY;
		}
		return (string) get_option( self::KEY_OPTION, '' );
	}

	private static function constant_key_active() {
		return defined( 'MAA_OPENAI_API_KEY' ) && MAA_OPENAI_API_KEY;
	}

	public static function activate() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE $table (
			attachment_id bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			source varchar(12) NOT NULL DEFAULT 'library',
			suggestions longtext NULL,
			previous_values longtext NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			next_run_at datetime NULL,
			last_error text NULL,
			input_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
			output_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (attachment_id),
			KEY status_next (status,next_run_at),
			KEY source_status (source,status)
		) $charset;";
		dbDelta( $sql );
		if ( ! get_option( self::OPTION ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		}
		if ( false === get_option( self::CURSOR_OPTION, false ) ) {
			add_option( self::CURSOR_OPTION, 0, '', false );
		}
		if ( false === get_option( self::SCAN_DONE_OPTION, false ) ) {
			add_option( self::SCAN_DONE_OPTION, 0, '', false );
		}
		// Deactivation clears the cron event; restore it for an unpaused queue.
		self::schedule( 10 );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		delete_option( self::LOCK_OPTION );
	}

	public static function taxonomy() {
		register_taxonomy( self::TAXONOMY, array( 'attachment' ), array(
			'label' => __( 'Media Tags', 'media-accessibility-assistant' ),
			'public' => false,
			'show_ui' => true,
			'show_admin_column' => true,
			'show_in_rest' => false,
			'rewrite' => false,
			'hierarchical' => false,
		) );
	}

	public static function menu() {
		global $wpdb;
		$review_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . self::table() . " WHERE status='review'" );
		$menu_title = 'Image Review';
		if ( $review_count ) {
			$shown_count = $review_count > 99 ? '99+' : (string) $review_count;
			$spoken_count = sprintf( _n( '%d image needs review', '%d images need review', $review_count, 'media-accessibility-assistant' ), $review_count );
			$menu_title .= ' <span class="awaiting-mod count-' . esc_attr( min( $review_count, 99 ) ) . '"><span class="pending-count" aria-hidden="true">' . esc_html( $shown_count ) . '</span></span><span class="screen-reader-text">' . esc_html( $spoken_count ) . '</span>';
		}
		add_media_page( 'Media Accessibility Assistant', $menu_title, 'manage_options', 'maa-review', array( __CLASS__, 'page' ) );
	}

	private static function redirect( $message ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'maa-review', 'maa_notice' => rawurlencode( $message ) ), admin_url( 'upload.php' ) ) );
		exit;
	}

	private static function require_admin( $nonce_action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this plugin.', 'media-accessibility-assistant' ) );
		}
		check_admin_referer( $nonce_action );
	}

	public static function save_settings() {
		self::require_admin( 'maa_save' );
		$old = self::settings();
		$posted = isset( $_POST['maa'] ) && is_array( $_POST['maa'] ) ? wp_unslash( $_POST['maa'] ) : array();
		$model = isset( $posted['model'] ) ? sanitize_text_field( $posted['model'] ) : $old['model'];
		$allowed = array( 'gpt-5.4-mini', 'gpt-5.4-nano' );
		if ( ! in_array( $model, $allowed, true ) ) {
			$model = $old['model'];
		}
		$settings = $old;
		$settings['model'] = $model;
		$settings['interval'] = min( 60, max( 1, absint( $posted['interval'] ?? 5 ) ) );
		foreach ( array( 'alt', 'caption', 'description', 'tags', 'auto_apply' ) as $field ) {
			$settings[ $field ] = empty( $posted[ $field ] ) ? 0 : 1;
		}
		update_option( self::OPTION, $settings, false );
		if ( ! empty( $posted['delete_key'] ) && ! self::constant_key_active() ) {
			delete_option( self::KEY_OPTION );
		} elseif ( ! empty( $posted['api_key'] ) && ! self::constant_key_active() ) {
			$key = trim( (string) $posted['api_key'] );
			if ( ! preg_match( '/^sk-[A-Za-z0-9_-]{20,}$/', $key ) ) {
				self::redirect( 'Settings saved. The API key format was not accepted.' );
			}
			update_option( self::KEY_OPTION, $key, false );
		}
		self::redirect( 'Settings saved.' );
	}

	public static function control() {
		self::require_admin( 'maa_control' );
		$action = isset( $_POST['maa_action'] ) ? sanitize_key( wp_unslash( $_POST['maa_action'] ) ) : '';
		$settings = self::settings();
		if ( 'start' === $action ) {
			if ( ! self::key() ) {
				self::redirect( 'Add an API key before starting.' );
			}
			$settings['paused'] = 0;
			update_option( self::OPTION, $settings, false );
			global $wpdb;
			$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . self::table() . " WHERE status='pending'" );
			if ( ! $pending ) {
				self::scan_batch();
			}
			self::schedule( 10 );
			self::redirect( 'Processing started. New uploads are included.' );
		}
		if ( 'pause' === $action ) {
			$settings['paused'] = 1;
			update_option( self::OPTION, $settings, false );
			wp_clear_scheduled_hook( self::CRON_HOOK );
			self::redirect( 'Processing paused.' );
		}
		if ( 'retry' === $action ) {
			global $wpdb;
			$wpdb->query( "UPDATE " . self::table() . " SET status='pending', attempts=0, next_run_at=NULL, last_error=NULL WHERE status='error'" );
			self::schedule( 10 );
			self::redirect( 'Failed images queued for retry.' );
		}
		self::redirect( 'No action taken.' );
	}

	public static function new_attachment( $attachment_id ) {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return;
		}
		self::enqueue( $attachment_id, 'upload' );
		if ( ! self::settings()['paused'] && self::key() ) {
			self::schedule( 120 );
		}
	}

	private static function enqueue( $id, $source ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO " . self::table() . " (attachment_id,status,source,created_at,updated_at) VALUES (%d,'pending',%s,%s,%s)",
			$id, $source, $now, $now
		) );
	}

	private static function scan_batch() {
		if ( get_option( self::SCAN_DONE_OPTION ) ) {
			return;
		}
		global $wpdb;
		$cursor = absint( get_option( self::CURSOR_OPTION, 0 ) );
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type='attachment' AND post_status='inherit' AND post_mime_type LIKE 'image/%%' ORDER BY ID ASC LIMIT 100",
			$cursor
		) );
		foreach ( $ids as $id ) {
			self::enqueue( (int) $id, 'library' );
			$cursor = (int) $id;
		}
		update_option( self::CURSOR_OPTION, $cursor, false );
		if ( count( $ids ) < 100 ) {
			update_option( self::SCAN_DONE_OPTION, 1, false );
		}
	}

	private static function schedule( $delay = null ) {
		$settings = self::settings();
		if ( $settings['paused'] || ! self::key() || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		$delay = null === $delay ? (int) $settings['interval'] * MINUTE_IN_SECONDS : (int) $delay;
		wp_schedule_single_event( time() + max( 10, $delay ), self::CRON_HOOK );
	}

	public static function work() {
		$settings = self::settings();
		if ( $settings['paused'] || ! self::key() ) {
			return;
		}
		$backoff = absint( get_option( self::BACKOFF_OPTION, 0 ) );
		if ( $backoff > time() ) {
			self::schedule( $backoff - time() );
			return;
		}
		$locked_at = absint( get_option( self::LOCK_OPTION, 0 ) );
		if ( $locked_at && $locked_at < time() - 300 ) {
			delete_option( self::LOCK_OPTION );
		}
		if ( ! add_option( self::LOCK_OPTION, time(), '', false ) ) {
			self::schedule();
			return;
		}
		try {
			// Leave a future event in place even if this request ends unexpectedly.
			self::schedule();
			global $wpdb;
			$table = self::table();
			$now = current_time( 'mysql', true );
			$stale = gmdate( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS );
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET status='pending', next_run_at=NULL WHERE status='processing' AND updated_at < %s", $stale ) );
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM $table WHERE status='pending' AND (next_run_at IS NULL OR next_run_at <= %s) ORDER BY CASE WHEN source='upload' THEN 0 ELSE 1 END, attachment_id ASC LIMIT 1",
				$now
			) );
			if ( ! $row ) {
				self::scan_batch();
				$row = $wpdb->get_row( $wpdb->prepare(
					"SELECT * FROM $table WHERE status='pending' AND (next_run_at IS NULL OR next_run_at <= %s) ORDER BY CASE WHEN source='upload' THEN 0 ELSE 1 END, attachment_id ASC LIMIT 1",
					$now
				) );
			}
			if ( $row ) {
				$wpdb->update( $table, array( 'status' => 'processing', 'updated_at' => $now ), array( 'attachment_id' => $row->attachment_id ), array( '%s', '%s' ), array( '%d' ) );
				self::process( $row );
			}
			$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE status='pending'" );
			if ( ! $pending && get_option( self::SCAN_DONE_OPTION ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	private static function missing_fields( $id ) {
		$s = self::settings();
		$post = get_post( $id );
		$missing = array();
		if ( $s['alt'] && ! get_post_meta( $id, '_wp_attachment_image_alt', true ) && ! get_post_meta( $id, '_maa_decorative', true ) ) {
			$missing[] = 'alt';
		}
		if ( $s['caption'] && $post && ! trim( $post->post_excerpt ) ) {
			$missing[] = 'caption';
		}
		if ( $s['description'] && $post && ! trim( $post->post_content ) ) {
			$missing[] = 'description';
		}
		if ( $s['tags'] && ! wp_get_object_terms( $id, self::TAXONOMY, array( 'fields' => 'ids' ) ) ) {
			$missing[] = 'tags';
		}
		return $missing;
	}

	private static function update_job( $id, $fields ) {
		global $wpdb;
		$fields['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::table(), $fields, array( 'attachment_id' => $id ) );
	}

	private static function fail_job( $row, $message ) {
		$attempts = (int) $row->attempts + 1;
		$fields = array(
			'attempts' => $attempts,
			'last_error' => self::limit( wp_strip_all_tags( $message ), 500 ),
			'status' => $attempts >= 3 ? 'error' : 'pending',
			'next_run_at' => $attempts >= 3 ? null : gmdate( 'Y-m-d H:i:s', time() + ( 5 * $attempts * MINUTE_IN_SECONDS ) ),
		);
		self::update_job( $row->attachment_id, $fields );
	}

	private static function process( $row ) {
		$id = (int) $row->attachment_id;
		if ( ! get_post( $id ) || ! wp_attachment_is_image( $id ) ) {
			self::update_job( $id, array( 'status' => 'skipped', 'last_error' => 'Attachment no longer exists or is not an image.' ) );
			return;
		}
		$missing = self::missing_fields( $id );
		if ( ! $missing ) {
			self::update_job( $id, array( 'status' => 'skipped' ) );
			return;
		}
		$result = self::generate( $id, $missing );
		if ( is_wp_error( $result ) ) {
			if ( 'maa_auth' === $result->get_error_code() ) {
				$settings = self::settings();
				$settings['paused'] = 1;
				update_option( self::OPTION, $settings, false );
				wp_clear_scheduled_hook( self::CRON_HOOK );
				self::update_job( $id, array( 'status' => 'error', 'last_error' => $result->get_error_message() ) );
				return;
			}
			if ( 'maa_rate' === $result->get_error_code() ) {
				update_option( self::BACKOFF_OPTION, time() + 15 * MINUTE_IN_SECONDS, false );
			}
			self::fail_job( $row, $result->get_error_message() );
			return;
		}
		$suggestions = $result['suggestions'];
		$filename = strtolower( (string) get_attached_file( $id ) );
		$dimensions = wp_get_attachment_metadata( $id );
		if ( preg_match( '/(?:logo|icon|button|badge|chart|graph|diagram|map)/', basename( $filename ) ) || ( is_array( $dimensions ) && isset( $dimensions['width'], $dimensions['height'] ) && min( $dimensions['width'], $dimensions['height'] ) <= 128 ) ) {
			$suggestions['needs_review'] = true;
			$suggestions['notes'] = trim( $suggestions['notes'] . ' Check the image purpose and page context.' );
		}
		self::update_job( $id, array(
			'suggestions' => wp_json_encode( $suggestions ),
			'input_tokens' => $result['input_tokens'],
			'output_tokens' => $result['output_tokens'],
			'status' => 'review',
			'last_error' => null,
		) );
		if ( self::settings()['auto_apply'] && empty( $suggestions['needs_review'] ) && ( ! in_array( 'alt', $missing, true ) || ! empty( $suggestions['alt'] ) ) ) {
			self::apply( $id, $suggestions );
		}
	}

	private static function generate( $id, $missing ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = get_attached_file( $id );
		if ( ! $file || ! is_readable( $file ) ) {
			return new WP_Error( 'maa_file', 'Image file is not readable.' );
		}
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return new WP_Error( 'maa_editor', 'WordPress could not open the image.' );
		}
		$size = $editor->get_size();
		if ( $size['width'] > 1024 || $size['height'] > 1024 ) {
			$resized = $editor->resize( 1024, 1024, false );
			if ( is_wp_error( $resized ) ) {
				return new WP_Error( 'maa_resize', 'WordPress could not resize the image.' );
			}
		}
		$tmp = wp_tempnam( 'maa-' . $id . '.jpg' );
		if ( ! $tmp ) {
			return new WP_Error( 'maa_temp', 'Could not create a temporary image.' );
		}
		$saved = $editor->save( $tmp, 'image/jpeg' );
		$preview = is_array( $saved ) && ! empty( $saved['path'] ) ? $saved['path'] : '';
		if ( is_wp_error( $saved ) || ! $preview || ! is_readable( $preview ) ) {
			@unlink( $tmp );
			if ( $preview && $preview !== $tmp ) {
				@unlink( $preview );
			}
			return new WP_Error( 'maa_save', 'Could not make a temporary image preview.' );
		}
		$bytes = file_get_contents( $preview );
		@unlink( $tmp );
		if ( $preview !== $tmp ) {
			@unlink( $preview );
		}
		if ( false === $bytes || ! strlen( $bytes ) || strlen( $bytes ) > 6 * 1024 * 1024 ) {
			return new WP_Error( 'maa_size', 'Temporary preview was too large.' );
		}
		$post = get_post( $id );
		$parent = $post && $post->post_parent ? get_post( $post->post_parent ) : null;
		$context = $parent && 'publish' === $parent->post_status ? $parent->post_title : '';
		$prompt = 'Describe this image for a WordPress site. Return concise, accurate, plain-language metadata in ' . get_locale() . '. Requested fields: ' . implode( ', ', $missing ) . '. Page title: ' . $context . '. Image title: ' . ( $post ? $post->post_title : '' ) . '. Alt text must convey essential visual information or the function, not begin with "image of", and never stuff keywords. If text in the image matters, transcribe only text you can read reliably. Do not guess names, identities, locations, or facts. Captions should be factual; tags should be 2-6 short subjects. If this may be decorative, is a chart/diagram, contains important unreadable text, is a functional icon, or needs surrounding-page context to be accessible, set needs_review true and explain why. For possibly decorative images, leave alt empty. A human determines whether an image is decorative.';
		$schema = array(
			'type' => 'object',
			'properties' => array(
				'alt' => array( 'type' => 'string' ),
				'caption' => array( 'type' => 'string' ),
				'description' => array( 'type' => 'string' ),
				'tags' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'needs_review' => array( 'type' => 'boolean' ),
				'notes' => array( 'type' => 'string' ),
			),
			'required' => array( 'alt', 'caption', 'description', 'tags', 'needs_review', 'notes' ),
			'additionalProperties' => false,
		);
		$body = array(
			'model' => self::settings()['model'],
			'store' => false,
			'reasoning' => array( 'effort' => 'none' ),
			'max_output_tokens' => 350,
			'input' => array( array( 'role' => 'user', 'content' => array(
				array( 'type' => 'input_text', 'text' => $prompt ),
				array( 'type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,' . base64_encode( $bytes ), 'detail' => 'high' ),
			) ) ),
			'text' => array( 'format' => array( 'type' => 'json_schema', 'name' => 'media_metadata', 'strict' => true, 'schema' => $schema ) ),
		);
		$response = wp_remote_post( 'https://api.openai.com/v1/responses', array(
			'timeout' => 90,
			'headers' => array( 'Authorization' => 'Bearer ' . self::key(), 'Content-Type' => 'application/json' ),
			'body' => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'maa_network', 'API request failed: ' . $response->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			$message = isset( $data['error']['message'] ) ? sanitize_text_field( $data['error']['message'] ) : 'Unexpected API response.';
			$error_code = in_array( $code, array( 401, 402, 403 ), true ) ? 'maa_auth' : ( 429 === $code ? 'maa_rate' : 'maa_api' );
			return new WP_Error( $error_code, 'API HTTP ' . $code . ': ' . $message );
		}
		$text = '';
		foreach ( $data['output'] ?? array() as $item ) {
			foreach ( $item['content'] ?? array() as $content ) {
				if ( 'output_text' === ( $content['type'] ?? '' ) ) {
					$text .= (string) ( $content['text'] ?? '' );
				}
			}
		}
		$values = json_decode( $text, true );
		if ( ! is_array( $values ) || ! isset( $values['alt'], $values['tags'] ) || ! is_array( $values['tags'] ) ) {
			return new WP_Error( 'maa_output', 'The model did not return usable metadata.' );
		}
		$tags = array();
		foreach ( array_slice( $values['tags'], 0, 8 ) as $tag ) {
			$tag = sanitize_text_field( $tag );
			if ( $tag ) {
				$tags[] = self::limit( $tag, 50 );
			}
		}
		return array(
			'suggestions' => array(
				'alt' => self::limit( sanitize_text_field( $values['alt'] ), 300 ),
				'caption' => self::limit( sanitize_text_field( $values['caption'] ?? '' ), 500 ),
				'description' => self::limit( sanitize_textarea_field( $values['description'] ?? '' ), 1000 ),
				'tags' => array_values( array_unique( $tags ) ),
				'needs_review' => ! empty( $values['needs_review'] ),
				'notes' => self::limit( sanitize_text_field( $values['notes'] ?? '' ), 300 ),
			),
			'input_tokens' => absint( $data['usage']['input_tokens'] ?? 0 ),
			'output_tokens' => absint( $data['usage']['output_tokens'] ?? 0 ),
		);
	}

	private static function apply( $id, $values, $decorative = false ) {
		$post = get_post( $id );
		if ( ! $post || ! wp_attachment_is_image( $id ) ) {
			return false;
		}
		$missing = self::missing_fields( $id );
		if ( in_array( 'alt', $missing, true ) && ! $decorative && empty( $values['alt'] ) ) {
			self::update_job( $id, array( 'status' => 'review', 'last_error' => 'Add useful alternative text, or mark this image decorative.' ) );
			return false;
		}
		$before = array(
			'alt' => get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption' => $post->post_excerpt,
			'description' => $post->post_content,
			'tags' => wp_get_object_terms( $id, self::TAXONOMY, array( 'fields' => 'names' ) ),
			'decorative' => get_post_meta( $id, '_maa_decorative', true ),
		);
		$update = array( 'ID' => $id );
		if ( in_array( 'caption', $missing, true ) && ! empty( $values['caption'] ) ) {
			$update['post_excerpt'] = wp_slash( sanitize_text_field( $values['caption'] ) );
		}
		if ( in_array( 'description', $missing, true ) && ! empty( $values['description'] ) ) {
			$update['post_content'] = wp_slash( sanitize_textarea_field( $values['description'] ) );
		}
		if ( count( $update ) > 1 ) {
			$result = wp_update_post( $update, true );
			if ( is_wp_error( $result ) ) {
				self::update_job( $id, array( 'status' => 'review', 'last_error' => $result->get_error_message() ) );
				return false;
			}
		}
		if ( in_array( 'alt', $missing, true ) ) {
			if ( $decorative ) {
				update_post_meta( $id, '_maa_decorative', 1 );
				update_post_meta( $id, '_wp_attachment_image_alt', '' );
			} elseif ( ! empty( $values['alt'] ) ) {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $values['alt'] ) ) );
			}
		}
		if ( in_array( 'tags', $missing, true ) && ! empty( $values['tags'] ) ) {
			wp_set_object_terms( $id, array_map( 'sanitize_text_field', $values['tags'] ), self::TAXONOMY, true );
		}
		$after_post = get_post( $id );
		$after = array(
			'alt' => get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption' => $after_post->post_excerpt,
			'description' => $after_post->post_content,
			'tags' => wp_get_object_terms( $id, self::TAXONOMY, array( 'fields' => 'names' ) ),
			'decorative' => get_post_meta( $id, '_maa_decorative', true ),
		);
		self::update_job( $id, array( 'status' => 'done', 'previous_values' => wp_json_encode( array( 'before' => $before, 'after' => $after ) ), 'last_error' => null ) );
		return true;
	}

	public static function review() {
		self::require_admin( 'maa_review' );
		global $wpdb;
		$id = absint( $_POST['attachment_id'] ?? 0 );
		$action = isset( $_POST['maa_action'] ) ? sanitize_key( wp_unslash( $_POST['maa_action'] ) ) : '';
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE attachment_id=%d', $id ) );
		if ( ! $row ) {
			self::redirect( 'Image not found in the queue.' );
		}
		if ( 'apply' === $action && 'review' === $row->status ) {
			$values = array(
				'alt' => self::limit( sanitize_text_field( wp_unslash( $_POST['alt'] ?? '' ) ), 300 ),
				'caption' => self::limit( sanitize_text_field( wp_unslash( $_POST['caption'] ?? '' ) ), 500 ),
				'description' => self::limit( sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ), 1000 ),
				'tags' => array_values( array_filter( array_map( 'sanitize_text_field', array_slice( explode( ',', wp_unslash( $_POST['tags'] ?? '' ) ), 0, 8 ) ) ) ),
			);
			if ( self::apply( $id, $values, ! empty( $_POST['decorative'] ) ) ) {
				self::redirect( 'Approved metadata saved to empty fields.' );
			}
			self::redirect( 'Metadata was not saved. Check the review note for this image.' );
		}
		if ( 'skip' === $action && 'review' === $row->status ) {
			self::update_job( $id, array( 'status' => 'skipped' ) );
			self::redirect( 'Suggestion skipped.' );
		}
		if ( 'restore' === $action && 'done' === $row->status && $row->previous_values ) {
			$snapshots = json_decode( $row->previous_values, true );
			$before = $snapshots['before'] ?? null;
			$after = $snapshots['after'] ?? null;
			$current_post = get_post( $id );
			$current = $current_post ? array(
				'alt' => get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'caption' => $current_post->post_excerpt,
				'description' => $current_post->post_content,
				'tags' => wp_get_object_terms( $id, self::TAXONOMY, array( 'fields' => 'names' ) ),
				'decorative' => get_post_meta( $id, '_maa_decorative', true ),
			) : null;
			if ( $after && $current != $after ) {
				self::redirect( 'This image was edited after processing. Restore was canceled to protect those changes.' );
			}
			if ( is_array( $before ) && $current_post ) {
				$restored = wp_update_post( array( 'ID' => $id, 'post_excerpt' => wp_slash( $before['caption'] ?? '' ), 'post_content' => wp_slash( $before['description'] ?? '' ) ), true );
				if ( is_wp_error( $restored ) ) {
					self::redirect( 'WordPress could not restore the previous metadata.' );
				}
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $before['alt'] ?? '' ) );
				wp_set_object_terms( $id, $before['tags'] ?? array(), self::TAXONOMY, false );
				if ( empty( $before['decorative'] ) ) {
					delete_post_meta( $id, '_maa_decorative' );
				} else {
					update_post_meta( $id, '_maa_decorative', 1 );
				}
				self::update_job( $id, array( 'status' => 'restored', 'previous_values' => null ) );
				self::redirect( 'Previous metadata restored.' );
			}
		}
		self::redirect( 'No action taken.' );
	}

	public static function bulk_review() {
		self::require_admin( 'maa_bulk_review' );
		$posted = isset( $_POST['attachment_ids'] ) && is_array( $_POST['attachment_ids'] ) ? wp_unslash( $_POST['attachment_ids'] ) : array();
		$ids = array_values( array_unique( array_filter( array_map( 'absint', array_filter( $posted, 'is_scalar' ) ) ) ) );
		if ( ! $ids ) {
			self::redirect( 'Select at least one image to approve.' );
		}
		if ( count( $ids ) > 20 ) {
			self::redirect( 'Select up to 20 images on the current page.' );
		}
		global $wpdb;
		$approved = 0;
		$remaining = 0;
		foreach ( $ids as $id ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, suggestions FROM ' . self::table() . ' WHERE attachment_id=%d', $id ) );
			$values = $row && 'review' === $row->status ? json_decode( $row->suggestions, true ) : null;
			if ( ! is_array( $values ) || ! isset( $values['alt'], $values['tags'] ) || ! is_array( $values['tags'] ) || ! self::apply( $id, $values ) ) {
				++$remaining;
				continue;
			}
			++$approved;
		}
		self::redirect( sprintf( '%d approved and saved; %d still need individual review.', $approved, $remaining ) );
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$s = self::settings();
		$table = self::table();
		$counts = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM $table GROUP BY status", OBJECT_K );
		$count = static function( $name ) use ( $counts ) { return isset( $counts[ $name ] ) ? (int) $counts[ $name ]->total : 0; };
		$cursor = absint( get_option( self::CURSOR_OPTION, 0 ) );
		$image_where = "post_type='attachment' AND post_status='inherit' AND post_mime_type LIKE 'image/%'";
		$total_images = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE $image_where" );
		$scanned_images = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE $image_where AND ID <= %d", $cursor ) );
		$unscanned_images = max( 0, $total_images - $scanned_images );
		$filter = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'review';
		if ( ! in_array( $filter, array( 'review', 'done', 'error', 'pending', 'skipped', 'restored' ), true ) ) {
			$filter = 'review';
		}
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$offset = ( $page - 1 ) * 20;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status=%s ORDER BY updated_at DESC LIMIT 20 OFFSET %d", $filter, $offset ) );
		$notice = isset( $_GET['maa_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['maa_notice'] ) ) : '';
		echo '<div class="wrap"><h1>Media Accessibility Assistant</h1>';
		if ( $notice ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		echo '<p>Processes one image per scheduled run. Existing media values, file names, files, URLs, and post links are never replaced by the worker. Images needing human judgment stay in Review.</p>';
		echo '<p><strong>Library scan:</strong> ' . esc_html( $scanned_images ) . ' of ' . esc_html( $total_images ) . ' current images scanned; ' . esc_html( $unscanned_images ) . ' remain to be added to the queue. More are queued automatically as the current pending set runs out.</p>';
		echo '<p><strong>Current queue:</strong> ' . esc_html( $count( 'pending' ) ) . ' pending · ' . esc_html( $count( 'review' ) ) . ' review · ' . esc_html( $count( 'done' ) ) . ' saved · ' . esc_html( $count( 'error' ) ) . ' failed · ' . esc_html( $count( 'skipped' ) ) . ' skipped. Scan ' . ( get_option( self::SCAN_DONE_OPTION ) ? 'complete' : 'in progress' ) . '.</p>';
		$next = wp_next_scheduled( self::CRON_HOOK );
		$status = $s['paused'] ? 'Paused' : ( $next ? 'Running' : 'Ready for new uploads' );
		echo '<p><strong>Status:</strong> ' . esc_html( $status ) . '. Next scheduled run: ' . ( $next ? esc_html( wp_date( 'Y-m-d H:i T', $next ) ) : 'none' ) . '.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'maa_control' );
		echo '<input type="hidden" name="action" value="maa_control">';
		echo '<button class="button button-primary" name="maa_action" value="start">Start / Resume</button> <button class="button" name="maa_action" value="pause">Pause</button> <button class="button" name="maa_action" value="retry">Retry failed</button></form>';
		echo '<h2>Settings</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'maa_save' );
		echo '<input type="hidden" name="action" value="maa_save"><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="maa-key">OpenAI API key</label></th><td><input id="maa-key" name="maa[api_key]" type="password" class="regular-text" autocomplete="new-password" placeholder="' . ( self::key() ? 'Key saved; leave blank to keep it' : 'Enter API key' ) . '"><p class="description">Stored on this site only. You may define MAA_OPENAI_API_KEY in wp-config.php instead.</p>';
		if ( self::key() && ! self::constant_key_active() ) {
			echo '<label><input type="checkbox" name="maa[delete_key]" value="1"> Remove saved key</label>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="maa-model">Vision model</label></th><td><select id="maa-model" name="maa[model]">';
		foreach ( array( 'gpt-5.4-mini' => 'GPT-5.4 mini (recommended)', 'gpt-5.4-nano' => 'GPT-5.4 nano (lower cost)' ) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $s['model'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description">Model is sent to the OpenAI Responses API. Provider charges apply.</p></td></tr>';
		echo '<tr><th scope="row"><label for="maa-interval">Minutes between images</label></th><td><input id="maa-interval" type="number" min="1" max="60" name="maa[interval]" value="' . esc_attr( $s['interval'] ) . '"><p class="description">WP-Cron runs when the site receives visits; use a server cron for a reliable schedule on quiet sites.</p></td></tr>';
		echo '<tr><th scope="row">Fields to fill when empty</th><td>';
		foreach ( array( 'alt' => 'Alternative text', 'caption' => 'Caption', 'description' => 'Description', 'tags' => 'Media tags' ) as $field => $label ) {
			echo '<label style="display:block"><input type="checkbox" name="maa[' . esc_attr( $field ) . ']" value="1" ' . checked( $s[ $field ], 1, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '<p class="description">Media tags use this plugin’s attachment taxonomy, separate from post tags.</p></td></tr>';
		echo '<tr><th scope="row">Approval</th><td><label><input type="checkbox" name="maa[auto_apply]" value="1" ' . checked( $s['auto_apply'], 1, false ) . '> Automatically save straightforward suggestions into empty fields</label><p class="description">Uncheck to review every suggestion first. Complex, unclear, functional and possibly decorative images always require review.</p></td></tr>';
		echo '</table><p><button class="button button-primary" type="submit">Save settings</button></p></form>';
		echo '<h2>Images</h2><p>';
		foreach ( array( 'review' => 'Review', 'done' => 'Saved', 'error' => 'Failed', 'pending' => 'Pending', 'skipped' => 'Skipped', 'restored' => 'Restored' ) as $value => $label ) {
			echo '<a class="button ' . ( $filter === $value ? 'button-primary' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => 'maa-review', 'status' => $value ), admin_url( 'upload.php' ) ) ) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '</p>';
		if ( 'review' === $filter && $rows ) {
			echo '<form id="maa-bulk-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'maa_bulk_review' );
			echo '<input type="hidden" name="action" value="maa_bulk_review">';
			echo '<p><strong>Bulk approval:</strong> Check each suggestion and review note before selecting it. Selected suggestions are saved as shown, only into empty fields. Images with no suggested alt text need individual review.</p>';
			echo '<p><label><input id="maa-select-page" type="checkbox"> Select all eligible images on this page</label> <button class="button button-primary" type="submit">Approve selected</button></p></form>';
			echo '<script>document.getElementById("maa-select-page").addEventListener("change",function(){document.querySelectorAll("input[name=\'attachment_ids[]\'][form=\'maa-bulk-form\']").forEach(function(box){box.checked=document.getElementById("maa-select-page").checked;});});</script>';
		}
		foreach ( $rows as $row ) {
			$id = (int) $row->attachment_id;
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$v = json_decode( $row->suggestions, true );
			echo '<section style="background:#fff;border:1px solid #c3c4c7;padding:16px;margin:12px 0"><h3><a href="' . esc_url( get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a> <small>#' . esc_html( $id ) . '</small></h3>';
			echo wp_get_attachment_image( $id, 'thumbnail', false, array( 'style' => 'float:left;margin:0 18px 12px 0;max-width:150px;height:auto' ) );
			if ( $row->last_error ) {
				echo '<p><strong>Issue:</strong> ' . esc_html( $row->last_error ) . '</p>';
			}
			if ( is_array( $v ) ) {
				if ( ! empty( $v['notes'] ) ) {
					echo '<p><strong>Review note:</strong> ' . esc_html( $v['notes'] ) . '</p>';
				}
				if ( 'review' === $row->status ) {
					$needs_alt = in_array( 'alt', self::missing_fields( $id ), true );
					if ( ! $needs_alt || ! empty( $v['alt'] ) ) {
						$selection_label = sprintf( 'Select %s for bulk approval', get_the_title( $id ) ?: 'image #' . $id );
						echo '<p><label><input type="checkbox" name="attachment_ids[]" value="' . esc_attr( $id ) . '" form="maa-bulk-form" aria-label="' . esc_attr( $selection_label ) . '"> Select for bulk approval</label></p>';
					} else {
						echo '<p><em>Add alt text or mark this image decorative before approving it.</em></p>';
					}
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					wp_nonce_field( 'maa_review' );
					echo '<input type="hidden" name="action" value="maa_review"><input type="hidden" name="attachment_id" value="' . esc_attr( $id ) . '">';
					foreach ( array( 'alt' => 'Alternative text', 'caption' => 'Caption', 'description' => 'Description', 'tags' => 'Media tags (comma separated)' ) as $field => $label ) {
						$value = 'tags' === $field ? implode( ', ', $v['tags'] ?? array() ) : ( $v[ $field ] ?? '' );
						echo '<p><label for="maa-' . esc_attr( $field . '-' . $id ) . '"><strong>' . esc_html( $label ) . '</strong></label><br><textarea id="maa-' . esc_attr( $field . '-' . $id ) . '" name="' . esc_attr( $field ) . '" rows="2" class="large-text">' . esc_textarea( $value ) . '</textarea></p>';
					}
					echo '<p><label><input type="checkbox" name="decorative" value="1"> Mark as decorative (intentional empty alt text)</label></p>';
					echo '<button class="button button-primary" name="maa_action" value="apply">Approve and save</button> <button class="button" name="maa_action" value="skip">Skip</button></form>';
				} else {
					echo '<p><strong>Generated:</strong> ' . esc_html( $v['alt'] ?? '' ) . '</p>';
				}
			}
			if ( 'done' === $row->status && $row->previous_values ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'maa_review' );
				echo '<input type="hidden" name="action" value="maa_review"><input type="hidden" name="attachment_id" value="' . esc_attr( $id ) . '"><button class="button" name="maa_action" value="restore">Restore previous metadata</button></form>';
			}
			echo '<div style="clear:both"></div></section>';
		}
		$total = $count( $filter );
		if ( $total > 20 ) {
			echo '<p>' . wp_kses_post( paginate_links( array( 'base' => add_query_arg( array( 'page' => 'maa-review', 'status' => $filter, 'paged' => '%#%' ), admin_url( 'upload.php' ) ), 'current' => $page, 'total' => ceil( $total / 20 ) ) ) ) . '</p>';
		}
		echo '</div>';
	}

	private static function release() {
		$release = get_transient( 'maa_github_release' );
		if ( false !== $release ) {
			return $release;
		}
		$response = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest', array( 'timeout' => 8, 'headers' => array( 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'Media-Accessibility-Assistant/' . self::VERSION ) ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			set_transient( 'maa_github_release', array(), HOUR_IN_SECONDS );
			return array();
		}
		$release = json_decode( wp_remote_retrieve_body( $response ), true );
		$release = is_array( $release ) ? $release : array();
		set_transient( 'maa_github_release', $release, 6 * HOUR_IN_SECONDS );
		return $release;
	}

	private static function release_package( $release ) {
		$tag = $release['tag_name'] ?? '';
		if ( ! is_string( $tag ) || ! preg_match( '/^v[0-9]+\.[0-9]+\.[0-9]+$/D', $tag ) ) {
			return '';
		}
		$expected_url = 'https://github.com/' . self::REPO . '/releases/download/' . $tag . '/media-accessibility-assistant.zip';
		foreach ( $release['assets'] ?? array() as $asset ) {
			if ( 'media-accessibility-assistant.zip' === ( $asset['name'] ?? '' ) && $expected_url === ( $asset['browser_download_url'] ?? '' ) ) {
				return esc_url_raw( $expected_url );
			}
		}
		return '';
	}

	public static function plugin_action_links( $links ) {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=maa_check_updates' ), 'maa_check_updates' );
		$links['maa_check_updates'] = '<a href="' . esc_url( $url ) . '">Check for updates</a>';
		return $links;
	}

	public static function check_updates() {
		self::require_admin( 'maa_check_updates' );
		delete_transient( 'maa_github_release' );
		$release = self::release();
		$version = ltrim( $release['tag_name'] ?? '', 'v' );
		$status = 'error';
		if ( $version && self::release_package( $release ) ) {
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
			$updates = get_site_transient( 'update_plugins' );
			if ( version_compare( $version, self::VERSION, '>' ) ) {
				$status = is_object( $updates ) && isset( $updates->response[ plugin_basename( __FILE__ ) ] ) ? 'available' : 'error';
			} else {
				$status = 'latest';
			}
		}
		wp_safe_redirect( add_query_arg( 'maa_update_check', $status, admin_url( 'plugins.php' ) ) );
		exit;
	}

	public static function update_check_notice() {
		global $pagenow;
		if ( 'plugins.php' !== $pagenow || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$status = isset( $_GET['maa_update_check'] ) ? sanitize_key( wp_unslash( $_GET['maa_update_check'] ) ) : '';
		$messages = array(
			'available' => 'A Media Accessibility Assistant update is available. Use the Update now link below.',
			'latest' => 'Media Accessibility Assistant is up to date (version ' . self::VERSION . ').',
			'error' => 'Could not confirm the latest Media Accessibility Assistant release. Please try again later.',
		);
		if ( isset( $messages[ $status ] ) ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $messages[ $status ] ) . '</p></div>';
		}
	}

	public static function github_update( $update, $plugin_data, $plugin_file, $locales ) {
		if ( plugin_basename( __FILE__ ) !== $plugin_file ) {
			return $update;
		}
		// WordPress keeps the installed path when updating. A different ZIP root would orphan it.
		if ( 'media-accessibility-assistant' !== dirname( $plugin_file ) ) {
			return false;
		}
		$release = self::release();
		$version = ltrim( $release['tag_name'] ?? '', 'v' );
		$package = self::release_package( $release );
		if ( ! $package || ! $version || ! version_compare( $version, self::VERSION, '>' ) ) {
			return false;
		}
		return array( 'slug' => 'media-accessibility-assistant', 'version' => $version, 'package' => $package, 'url' => 'https://github.com/' . self::REPO . '/releases/latest', 'requires' => '6.3', 'requires_php' => '7.4' );
	}

	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'media-accessibility-assistant' !== $args->slug ) {
			return $result;
		}
		$release = self::release();
		$version = ltrim( $release['tag_name'] ?? self::VERSION, 'v' );
		return (object) array(
			'name' => 'Media Accessibility Assistant', 'slug' => 'media-accessibility-assistant',
			'version' => $version, 'author' => 'Jason Cox',
			'homepage' => 'https://github.com/' . self::REPO,
			'sections' => array( 'description' => 'Paced accessibility metadata for WordPress images. Never renames or changes media URLs.' ),
			'download_link' => self::release_package( $release ),
		) ;
	}
}

register_activation_hook( __FILE__, array( 'MAA_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'MAA_Plugin', 'deactivate' ) );
MAA_Plugin::boot();
