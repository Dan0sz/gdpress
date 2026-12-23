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
		
		$this->do_flush();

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

		set_transient( OutputProcessor::get_scan_token_transient( $token ), 1, 5 * MINUTE_IN_SECONDS );

		$site_url = add_query_arg(
			[
				'gdpress'                     => '',
				OutputProcessor::SCAN_TOKEN_ARG => $token,
			],
			get_home_url()
		);
		$response = wp_remote_get( $site_url, [ 'timeout' => 60 ] );

		// The token is single-use; also drop it if the loopback didn't need it (e.g. nothing new to download).
		delete_transient( OutputProcessor::get_scan_token_transient( $token ) );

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
	 * @return void
	 */
	private function do_flush() {
		$entries = array_filter( (array) glob( GDPRESS_CACHE_ABSPATH . '/*' ) );
		
		foreach ( $entries as $entry ) {
			$this->delete( $entry );
		}
		
		$db_cleanup = [
			Settings::GDPRESS_MANAGE_SETTING_REQUESTS,
			Settings::GDPRESS_MANAGE_SETTING_EXCLUDED,
		];
		
		foreach ( $db_cleanup as $option ) {
			delete_option( $option );
		}

		// Keep the directory's execution/listing protection in place after it's been emptied.
		Helper::protect_cache_dir();
	}
	
	/**
	 * @param $entry
	 */
	private function delete( $entry ) {
		if ( is_dir( $entry ) ) {
			$file = new \FilesystemIterator( $entry );
			
			// If dir is empty, valid() returns false.
			while ( $file->valid() ) {
				$this->delete( $file->getPathName() );
				$file->next();
			}
			
			rmdir( $entry );
		} else {
			unlink( $entry );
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
