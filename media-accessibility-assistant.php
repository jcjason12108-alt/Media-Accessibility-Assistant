<?php
/**
 * Plugin Name: Media Accessibility Assistant
 * Description: Paces AI metadata updates for existing and newly uploaded images, with accessibility review and no file or URL changes.
 * Version: 1.1.0
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Author: Jason Cox
 * License: GPL-2.0-or-later
 * Update URI: https://github.com/jcjason12108-alt/Media-Accessibility-Assistant
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/maa-providers.php';

final class MAA_Plugin {
	const VERSION = '1.1.0';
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
		add_action( 'init', array( __CLASS__, 'migrate_settings' ), 1 );
		add_action( 'init', array( __CLASS__, 'taxonomy' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_maa_save', array( __CLASS__, 'save_settings' ) );
		add_action( 'wp_ajax_maa_models', array( __CLASS__, 'ajax_models' ) );
		add_action( 'admin_post_maa_test_model', array( __CLASS__, 'test_model' ) );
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
			'provider' => 'openai',
			'model' => 'gpt-5.4-mini',
			'interval_seconds' => 60,
			'custom_base' => '',
			'auto_apply' => 1,
			'paused' => 1,
			'alt' => 1,
			'caption' => 1,
			'description' => 1,
			'tags' => 1,
		);
	}

	private static function settings() {
		$saved = (array) get_option( self::OPTION, array() );
		// Keep the cadence chosen in versions that stored whole minutes.
		if ( ! isset( $saved['interval_seconds'] ) && isset( $saved['interval'] ) ) {
			// Five minutes was the old default; adopt the new one-minute default.
			$saved['interval_seconds'] = 5 === (int) $saved['interval'] ? 60 : min( 3600, max( 30, (int) $saved['interval'] * MINUTE_IN_SECONDS ) );
		}
		return array_merge( self::defaults(), $saved );
	}

	public static function migrate_settings() {
		$saved = get_option( self::OPTION, false );
		if ( ! is_array( $saved ) || isset( $saved['interval_seconds'] ) ) {
			return;
		}
		$settings = self::settings();
		unset( $settings['interval'] );
		update_option( self::OPTION, $settings, false );
		wp_clear_scheduled_hook( self::CRON_HOOK );
		self::schedule();
	}

	private static function limit( $value, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $value, 0, $length ) : substr( (string) $value, 0, $length );
	}

	private static function key() {
		return MAA_Providers::key( self::settings()['provider'] );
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
		$provider = isset( $posted['provider'] ) ? sanitize_key( $posted['provider'] ) : $old['provider'];
		if ( ! isset( MAA_Providers::names()[ $provider ] ) ) {
			self::redirect( 'Choose a supported provider.' );
		}
		$model = isset( $posted['model'] ) && is_string( $posted['model'] ) ? sanitize_text_field( $posted['model'] ) : '';
		if ( strlen( $model ) > 160 || ( $model && ! preg_match( '/^[A-Za-z0-9._:\/-]+$/', $model ) ) ) {
			self::redirect( 'Choose a valid model.' );
		}
		$interval = isset( $posted['interval_seconds'] ) && is_scalar( $posted['interval_seconds'] ) ? (int) $posted['interval_seconds'] : 60;
		if ( $interval < 30 || $interval > 3600 || 0 !== $interval % 30 ) {
			self::redirect( 'Choose an interval from 30 seconds to 60 minutes in 30-second steps.' );
		}
		$custom_base = isset( $posted['custom_base'] ) && is_string( $posted['custom_base'] ) ? trim( $posted['custom_base'] ) : $old['custom_base'];
		if ( 'custom' === $provider && ! MAA_Providers::custom_base( $custom_base ) ) {
			self::redirect( 'The custom provider needs a public HTTPS API base URL.' );
		}
		$previous_key = MAA_Providers::key( $provider );
		$keys_result = MAA_Providers::save_keys( $posted );
		if ( is_wp_error( $keys_result ) ) {
			self::redirect( $keys_result->get_error_message() );
		}
		$settings = $old;
		$settings['provider'] = $provider;
		$settings['model'] = $model;
		$settings['interval_seconds'] = $interval;
		$settings['custom_base'] = $custom_base;
		unset( $settings['interval'] );
		foreach ( array( 'alt', 'caption', 'description', 'tags', 'auto_apply' ) as $field ) {
			$settings[ $field ] = empty( $posted[ $field ] ) ? 0 : 1;
		}
		$selection_changed = $model !== $old['model'] || $provider !== $old['provider'] || MAA_Providers::key( $provider ) !== $previous_key || ( 'custom' === $provider && $custom_base !== $old['custom_base'] );
		if ( ! $model || ! MAA_Providers::key( $provider ) || $selection_changed ) {
			$settings['paused'] = 1;
		}
		update_option( self::OPTION, $settings, false );
		if ( $model && ( $model !== $old['model'] || $provider !== $old['provider'] ) ) {
			delete_option( 'maa_model_notice' );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
		self::schedule();
		self::redirect( $settings['paused'] ? 'Settings saved. Test the chosen model, then use Start / Resume to continue.' : 'Settings saved. Next image scheduled at the chosen interval.' );
	}

	public static function ajax_models() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'maa_models', 'nonce', false ) ) {
			wp_send_json_error( 'Not authorized.', 403 );
		}
		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		if ( ! isset( MAA_Providers::names()[ $provider ] ) ) {
			wp_send_json_error( 'Unsupported provider.', 400 );
		}
		$settings = self::settings();
		if ( isset( $_POST['custom_base'] ) && is_string( $_POST['custom_base'] ) ) {
			$settings['custom_base'] = trim( wp_unslash( $_POST['custom_base'] ) );
		}
		$key = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? trim( wp_unslash( $_POST['key'] ) ) : '';
		if ( strlen( $key ) > 512 || preg_match( '/[\x00-\x20\x7f]/', $key ) ) {
			wp_send_json_error( 'Invalid key.', 400 );
		}
		$models = MAA_Providers::models( $provider, $settings, ! empty( $_POST['refresh'] ), $key );
		if ( is_wp_error( $models ) ) {
			wp_send_json_error( $models->get_error_message(), 400 );
		}
		$items = array();
		foreach ( $models as $id => $label ) {
			$items[] = array( 'id' => $id, 'label' => $label, 'recommended' => MAA_Providers::recommended( $provider, $id ) );
		}
		wp_send_json_success( $items );
	}

	public static function test_model() {
		self::require_admin( 'maa_test_model' );
		$s = self::settings();
		if ( ! self::key() || ! $s['model'] ) {
			self::redirect( 'Save a provider key and model before testing.' );
		}
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type IN ('image/jpeg','image/png','image/webp') ORDER BY ID DESC LIMIT 20" );
		foreach ( $ids as $id ) {
			if ( is_readable( get_attached_file( $id ) ) ) {
				$result = self::generate( (int) $id, array( 'alt', 'caption', 'description', 'tags' ) );
				self::redirect( is_wp_error( $result ) ? 'Model test failed: ' . $result->get_error_message() : 'Model test passed. No image metadata was changed.' );
			}
		}
		self::redirect( 'No readable image is available for a model test.' );
	}

	public static function control() {
		self::require_admin( 'maa_control' );
		$action = isset( $_POST['maa_action'] ) ? sanitize_key( wp_unslash( $_POST['maa_action'] ) ) : '';
		$settings = self::settings();
		if ( 'start' === $action ) {
			if ( ! self::key() || ! $settings['model'] ) {
				self::redirect( 'Save a provider key and choose a model before starting.' );
			}
			$models = MAA_Providers::models( $settings['provider'], $settings, true );
			if ( is_wp_error( $models ) || ! isset( $models[ $settings['model'] ] ) ) {
				self::redirect( is_wp_error( $models ) ? $models->get_error_message() : 'The selected model is no longer offered. Choose another model.' );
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
			self::schedule();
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
		$delay = null === $delay ? (int) $settings['interval_seconds'] : (int) $delay;
		wp_schedule_single_event( time() + max( 10, $delay ), self::CRON_HOOK );
	}

	public static function work() {
		$settings = self::settings();
		if ( $settings['paused'] || ! self::key() ) {
			return;
		}
		$models = MAA_Providers::models( $settings['provider'], $settings );
		if ( ! is_wp_error( $models ) && ! isset( $models[ $settings['model'] ] ) ) {
			$settings['paused'] = 1;
			update_option( self::OPTION, $settings, false );
			wp_clear_scheduled_hook( self::CRON_HOOK );
			update_option( 'maa_model_notice', 'The selected model is no longer available. Choose another model and resume processing.', false );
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
			if ( in_array( $result->get_error_code(), array( 'maa_auth', 'maa_model' ), true ) ) {
				$settings = self::settings();
				$settings['paused'] = 1;
				update_option( self::OPTION, $settings, false );
				wp_clear_scheduled_hook( self::CRON_HOOK );
				if ( 'maa_model' === $result->get_error_code() ) {
					update_option( 'maa_model_notice', 'The selected model is no longer available. Choose another model and resume processing.', false );
				}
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
		$s = self::settings();
		$result = MAA_Providers::generate( $s['provider'], $s, $s['model'], $prompt, $bytes, $schema );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$values = $result['values'];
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
			'input_tokens' => $result['input_tokens'],
			'output_tokens' => $result['output_tokens'],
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

	private static function model_picker_script( $settings ) {
		$config = wp_json_encode( array(
			'url' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'maa_models' ),
			'model' => $settings['model'],
		), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$script = <<<'JS'
<script>
(() => {
  const config = __MAA_CONFIG__;
  const provider = document.getElementById('maa-provider');
  const model = document.getElementById('maa-model');
  const filter = document.getElementById('maa-model-filter');
  const status = document.getElementById('maa-model-status');
  const refresh = document.getElementById('maa-refresh-models');
  const custom = document.getElementById('maa-custom-row');
  const customBase = document.getElementById('maa-custom-base');
  let selected = config.model;
  let items = [];
  let requestId = 0;
  function showConnection() {
    document.querySelectorAll('.maa-provider-key').forEach(el => {
      el.hidden = el.dataset.maaProvider !== provider.value;
    });
    custom.hidden = provider.value !== 'custom';
  }
  function render() {
    const recommended = items.filter(item => item.recommended);
    const visible = filter.value === 'recommended' && recommended.length ? recommended : items;
    model.replaceChildren(new Option('Choose a model', ''));
    visible.forEach(item => model.add(new Option(item.label + (item.recommended ? ' ★' : ''), item.id)));
    const exists = items.some(item => item.id === selected);
    if (selected && exists && !visible.some(item => item.id === selected)) {
      model.add(new Option(selected + ' (current selection)', selected));
    }
    if (selected && !exists) {
      const missing = new Option(selected + ' (no longer offered—choose another)', selected);
      missing.disabled = true;
      model.add(missing);
      status.textContent = 'The selected model is no longer offered. Choose another; processing will pause until you save.';
    }
    model.value = selected || '';
  }
  async function load(force = false) {
    const id = ++requestId;
    const key = document.querySelector('[data-maa-key="' + provider.value + '"]');
    status.textContent = 'Loading provider models…';
    const body = new URLSearchParams({
      action: 'maa_models', nonce: config.nonce, provider: provider.value,
      custom_base: customBase.value, key: key ? key.value : '', refresh: force ? '1' : '0'
    });
    try {
      const response = await fetch(config.url, {method: 'POST', body, credentials: 'same-origin'});
      const result = await response.json();
      if (id !== requestId) return;
      if (!result.success) throw new Error(typeof result.data === 'string' ? result.data : 'Model list unavailable.');
      items = result.data;
      status.textContent = items.length + ' models available. Test a saved model before processing.';
      render();
    } catch (error) {
      if (id !== requestId) return;
      status.textContent = 'Could not refresh models: ' + error.message + ' Existing selection was kept.';
    }
  }
  provider.addEventListener('change', () => {
    selected = '';
    items = [];
    model.replaceChildren(new Option('Choose a model', ''));
    showConnection();
    load();
  });
  model.addEventListener('change', () => { selected = model.value; });
  filter.addEventListener('change', render);
  refresh.addEventListener('click', () => load(true));
  document.querySelectorAll('[data-maa-key]').forEach(el => el.addEventListener('change', () => {
    if (el.dataset.maaKey === provider.value) load(true);
  }));
  customBase.addEventListener('change', () => { if (provider.value === 'custom') load(true); });
  showConnection();
  load();
})();
</script>
JS;
		echo str_replace( '__MAA_CONFIG__', $config, $script ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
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
		$model_notice = (string) get_option( 'maa_model_notice', '' );
		if ( $model_notice ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $model_notice ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'maa_control' );
		echo '<input type="hidden" name="action" value="maa_control">';
		echo '<button class="button button-primary" name="maa_action" value="start">Start / Resume</button> <button class="button" name="maa_action" value="pause">Pause</button> <button class="button" name="maa_action" value="retry">Retry failed</button></form>';
		echo '<h2>Settings</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'maa_save' );
		echo '<input type="hidden" name="action" value="maa_save"><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="maa-provider">Provider</label></th><td><select id="maa-provider" name="maa[provider]">';
		foreach ( MAA_Providers::names() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $s['provider'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description">Keys are bound to their named provider; the plugin never guesses a provider from a key.</p></td></tr>';
		echo '<tr><th scope="row">Provider keys</th><td>';
		foreach ( MAA_Providers::names() as $value => $label ) {
			echo '<div class="maa-provider-key" data-maa-provider="' . esc_attr( $value ) . '"><label for="maa-key-' . esc_attr( $value ) . '">' . esc_html( $label ) . ' key</label><br>';
			if ( 'openai' === $value && self::constant_key_active() ) {
				echo '<span>Configured with MAA_OPENAI_API_KEY in wp-config.php.</span>';
			} else {
				echo '<input id="maa-key-' . esc_attr( $value ) . '" data-maa-key="' . esc_attr( $value ) . '" name="maa[keys][' . esc_attr( $value ) . ']" type="password" class="regular-text" autocomplete="new-password" placeholder="' . ( MAA_Providers::key( $value ) ? 'Key saved; leave blank to keep it' : 'Enter key' ) . '">';
				if ( MAA_Providers::key( $value ) ) {
					echo ' <label><input type="checkbox" name="maa[delete_keys][' . esc_attr( $value ) . ']" value="1"> Remove saved key</label>';
				}
			}
			echo '</div>';
		}
		echo '<p class="description">Keys stay on this server and are sent only to the selected provider.</p></td></tr>';
		echo '<tr id="maa-custom-row"><th scope="row"><label for="maa-custom-base">Custom API base URL</label></th><td><input id="maa-custom-base" name="maa[custom_base]" type="url" class="regular-text" value="' . esc_attr( $s['custom_base'] ) . '" placeholder="https://example.com/v1"><p class="description">Public HTTPS OpenAI-compatible Chat Completions endpoint; model catalog at /models.</p></td></tr>';
		echo '<tr><th scope="row"><label for="maa-model">Vision model</label></th><td><select id="maa-model-filter"><option value="recommended">Recommended for image metadata</option><option value="all">All available model candidates</option></select> <button id="maa-refresh-models" type="button" class="button">Refresh models</button><br><select id="maa-model" name="maa[model]"><option value="' . esc_attr( $s['model'] ) . '">' . esc_html( $s['model'] ? $s['model'] . ' (checking availability)' : 'Choose a model' ) . '</option></select><p id="maa-model-status" class="description" role="status">Loading provider models…</p><p class="description">Save settings before testing. A model-list entry does not guarantee image and JSON support.</p></td></tr>';
		echo '<tr><th scope="row"><label for="maa-interval">Time between images</label></th><td><input id="maa-interval" type="number" min="30" max="3600" step="30" name="maa[interval_seconds]" value="' . esc_attr( $s['interval_seconds'] ) . '"> seconds <p class="description">Default 60 seconds; choose 30-second steps up to 60 minutes. WP-Cron runs when the site receives visits, so actual timing may be later. One image is processed per run.</p></td></tr>';
		echo '<tr><th scope="row">Fields to fill when empty</th><td>';
		foreach ( array( 'alt' => 'Alternative text', 'caption' => 'Caption', 'description' => 'Description', 'tags' => 'Media tags' ) as $field => $label ) {
			echo '<label style="display:block"><input type="checkbox" name="maa[' . esc_attr( $field ) . ']" value="1" ' . checked( $s[ $field ], 1, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '<p class="description">Media tags use this plugin’s attachment taxonomy, separate from post tags.</p></td></tr>';
		echo '<tr><th scope="row">Approval</th><td><label><input type="checkbox" name="maa[auto_apply]" value="1" ' . checked( $s['auto_apply'], 1, false ) . '> Automatically save straightforward suggestions into empty fields</label><p class="description">Uncheck to review every suggestion first. Complex, unclear, functional and possibly decorative images always require review.</p></td></tr>';
		echo '</table><p><button class="button button-primary" type="submit">Save settings</button></p></form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'maa_test_model' );
		echo '<input type="hidden" name="action" value="maa_test_model"><button class="button" type="submit">Test saved model on one image</button> <span class="description">Sends a preview to the provider; does not save metadata.</span></form>';
		self::model_picker_script( $s );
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
