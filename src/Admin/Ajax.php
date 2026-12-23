<?php
/**
 * @package   GDPRess
 * @author    Daan van den Bergh
 *            https://daan.dev
 */

namespace GDPRess\Admin;

use GDPRess\Helper;
use GDPRess\OutputProcessor;

class Ajax {
	
	/**
	 * Set fields.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->init();
	}
	
	/**
	 * Filters & Hooks.
	 *
	 * @return void
	 */
	private function init() {
		add_action( 'wp_ajax_gdpress_fetch', [ $this, 'fetch' ] );
		add_action( 'wp_ajax_gdpress_flush', [ $this, 'flush' ] );
	}
	
	/**
	 * Basic logic for fetching external resources.
	 *
	 * @return void
	 */
	public function fetch() {
		check_ajax_referer( Settings::GDPRESS_ADMIN_PAGE, 'nonce' );
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( __( "Sorry, you're not allowed to do this.", 'gdpr-press' ) );
		}
		
		try {
			$this->do_flush();
		} catch ( \Exception $e ) {
			// Scan anyway: what couldn't be deleted is reported, and the rest of the cache is empty.
			Notice::set_notice( __( 'GDPRess Bot could not empty the cache directory: ', 'gdpr-press' ) . $e->getMessage(), 'error', 'all', 'gdpress-cache-flush-error' );
		}

		/**
		 * Trigger a request to the frontend, so the 'template_redirect' action is initiated.
		 *
		 * The loopback request is anonymous, so we pass a one-time token that authorizes it to
		 * download new copies. Without it, a frontend request only rewrites to existing files.
		 *
		 * @see OutputProcessor::init()
		 * @see OutputProcessor::has_valid_scan_token()
		 */
		$token = wp_generate_password( 32, false );

		add_option( OutputProcessor::get_scan_token_option( $token ), time() + 5 * MINUTE_IN_SECONDS, '', false );

		$site_url = add_query_arg(
			[
				'gdpress'                     => '',
				OutputProcessor::SCAN_TOKEN_ARG => $token,
			],
			get_home_url()
		);
		$response = wp_remote_get( $site_url, [ 'timeout' => 60 ] );

		// The token is single-use; also drop it if the loopback didn't need it (e.g. nothing new to download).
		delete_option( OutputProcessor::get_scan_token_option( $token ) );

		if ( is_wp_error( $response ) ) {
			/**
			 * Dies eventually, so no need to return.
			 *
			 * @var \WP_Error $response
			 */
			wp_send_json_error( $response->get_error_code() . ': ' . $response->get_error_message() );
		}
		
		wp_send_json_success();
	}
	
	/**
	 * Empty the cache directory and remove the stored requests and exclusions. Entries that can't be deleted (e.g.
	 * an unreadable directory) don't stop the rest; they're reported afterwards.
	 *
	 * @return void
	 *
	 * @throws \Exception If some entries couldn't be deleted. The message lists them.
	 */
	private function do_flush() {
		$failed  = [];
		$entries = array_filter( (array) glob( GDPRESS_CACHE_ABSPATH . '/*' ) );
		
		foreach ( $entries as $entry ) {
			$this->delete( $entry, $failed );
		}
		
		$db_cleanup = [
			Settings::GDPRESS_MANAGE_SETTING_REQUESTS,
			Settings::GDPRESS_MANAGE_SETTING_EXCLUDED,
		];
		
		foreach ( $db_cleanup as $option ) {
			delete_option( $option );
		}
		
		// Keep the directory's protection in place after it's been emptied.
		Helper::protect_cache_dir();
		
		if ( $failed ) {
			$failed = array_map( fn( $path ) => esc_html( substr( $path, strlen( GDPRESS_CACHE_ABSPATH ) ) ), $failed );
			
			throw new \Exception( '<code>' . implode( '</code>, <code>', $failed ) . '</code>' );
		}
	}
	
	/**
	 * Delete $entry, and everything in it if it's a directory. A symlink is removed, not followed.
	 *
	 * @param string   $entry
	 * @param string[] $failed Paths that couldn't be deleted are added to this.
	 *
	 * @return void
	 */
	private function delete( $entry, &$failed ) {
		if ( is_link( $entry ) || ! is_dir( $entry ) ) {
			if ( ! @unlink( $entry ) ) {
				$failed[] = $entry;
			}
			
			return;
		}
		
		$children = @scandir( $entry );
		
		if ( $children === false ) {
			$failed[] = $entry;
			
			return;
		}
		
		$count = count( $failed );
		
		foreach ( array_diff( $children, [ '.', '..' ] ) as $child ) {
			$this->delete( "$entry/$child", $failed );
		}
		
		// Not empty if a child couldn't be deleted, and that's reported already.
		if ( count( $failed ) === $count && ! @rmdir( $entry ) ) {
			$failed[] = $entry;
		}
	}
	
	/**
	 * Flush the cache directory and remove DB settings.
	 *
	 * @return void
	 */
	public function flush() {
		check_ajax_referer( Settings::GDPRESS_ADMIN_PAGE, 'nonce' );
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( __( "Sorry, you're not allowed to do this.", 'gdpr-press' ) );
		}
		
		try {
			$this->do_flush();
			
			Notice::set_notice( __( 'GDPRess Bot has successfully cleared its cache.', 'gdpr-press' ) );
		} catch ( \Exception $e ) {
			Notice::set_notice(
				__( 'GDPRess Bot could not empty the cache directory: ', 'gdpr-press' ) . $e->getMessage(),
				'error',
				'all',
				'gdpress-cache-flush-error'
			);
		}
	}
}
