<?php
/**
 * Integration tests for the hardening of local copies: forced extensions, the download gate and
 * the cache-directory cleanup.
 *
 * @package GDPRess
 * @author  Daan van den Bergh
 */

namespace GDPRess\Tests\Integration;

use GDPRess\Admin\Migrate;
use GDPRess\Admin\Settings;
use GDPRess\Download;
use GDPRess\Helper;
use GDPRess\OutputProcessor;
use GDPRess\Tests\TestCase;

class SecurityTest extends TestCase {
	const TOKEN = 'correct-token';

	public function setUp(): void {
		parent::setUp();

		$this->rrmdir( GDPRESS_CACHE_ABSPATH );
		delete_option( OutputProcessor::get_scan_token_option( self::TOKEN ) );
		unset( $_GET[ OutputProcessor::SCAN_TOKEN_ARG ] );
	}

	public function tearDown(): void {
		$this->rrmdir( GDPRESS_CACHE_ABSPATH );
		delete_option( OutputProcessor::get_scan_token_option( self::TOKEN ) );
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		delete_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS );
		wp_clear_scheduled_hook( Migrate::CLEANUP_HOOK );
		wp_clear_scheduled_hook( Migrate::DELETE_OLD_FILES_HOOK, [ (int) filectime( GDPRESS_PLUGIN_FILE ) ] );
		unset( $_GET[ OutputProcessor::SCAN_TOKEN_ARG ] );

		parent::tearDown();
	}

	/**
	 * A local copy always gets the extension of its type, whatever the external URL ends in, and no
	 * executable extension is left anywhere in its name.
	 *
	 * @covers \GDPRess\Helper::get_local_path
	 * @covers \GDPRess\Helper::get_local_url
	 */
	public function test_local_copy_extension_is_forced_by_type() {
		// {h} stands for the hash of the original name, which keeps different files apart.
		$cases = [
			[ 'https://cdn.example.net/a/evil.php', 'js', '/js/cdn.example.net/a/evil-php~{h}.js' ],
			[ 'https://cdn.example.net/a/evil.PHP', 'js', '/js/cdn.example.net/a/evil-PHP~{h}.js' ],
			[ 'https://cdn.example.net/a/evil.php.png', 'js', '/js/cdn.example.net/a/evil-php.png~{h}.js' ],
			[ 'https://cdn.example.net/a/evil.php.js', 'js', '/js/cdn.example.net/a/evil-php~{h}.js' ],
			[ 'https://cdn.example.net/a/evil.phtml.x.css', 'css', '/css/cdn.example.net/a/evil-phtml.x~{h}.css' ],
			[ 'https://cdn.example.net/sdk/js', 'js', '/js/cdn.example.net/sdk/js~{h}.js' ],
			[ 'https://cdn.example.net/a/.js', 'js', '/js/cdn.example.net/a/unnamed~{h}.js' ],
			[ 'https://cdn.example.net/a/app.mjs', 'js', '/js/cdn.example.net/a/app.mjs~{h}.js' ],
			[ 'https://cdn.example.net/a/app.min', 'js', '/js/cdn.example.net/a/app.min~{h}.js' ],
			[ 'https://cdn.example.net/a/theme.php', 'css', '/css/cdn.example.net/a/theme-php~{h}.css' ],
			// A name that already ends in the right extension keeps the path it always had.
			[ 'https://cdn.example.net/a/app.JS', 'js', '/js/cdn.example.net/a/app.JS' ],
			[ 'https://cdn.example.net/a/jquery.min.js', 'js', '/js/cdn.example.net/a/jquery.min.js' ],
			[ 'https://cdn.example.net/a/style.min.css?ver=1', 'css', '/css/cdn.example.net/a/style.min.css' ],
		];
		
		foreach ( $cases as [ $url, $type, $suffix ] ) {
			$path    = Helper::get_local_path( $url, $type );
			$pattern = '#' . str_replace( '\{h\}', '[0-9a-f]{8}', preg_quote( $suffix, '#' ) ) . '$#';
			
			$this->assertMatchesRegularExpression( $pattern, $path, $url );
			$this->assertMatchesRegularExpression( $pattern, Helper::get_local_url( $url, $type, true ), $url );
			$this->assertTrue( Helper::is_allowed_extension( basename( $path ) ), $url );
		}
		
		// A renamed copy's name fits in 255 bytes; names that are shortened differently stay apart.
		$long  = Helper::get_local_path( 'https://cdn.example.net/a/' . str_repeat( 'a', 244 ) . '.mjs', 'js' );
		$other = Helper::get_local_path( 'https://cdn.example.net/a/' . str_repeat( 'a', 244 ) . '.cjs', 'js' );
		
		$this->assertSame( 255, strlen( basename( $long ) ) );
		$this->assertStringEndsWith( '.js', $long );
		$this->assertNotSame( $long, $other );
		
		// Different files keep different copies.
		$hash  = substr( md5( 'app' ), 0, 8 );
		$pairs = [ [ 'app', 'app.js' ], [ 'app.min', 'app.min.js' ], [ 'app.mjs', 'app.js' ], [ 'app.mjs', 'app.mjs.js' ], [ 'evil.php', 'evil-php.js' ], [ 'app', "app-$hash.js" ], [ 'app', "app~$hash.js" ] ];
		
		foreach ( $pairs as [ $one, $other ] ) {
			$this->assertNotSame( Helper::get_local_path( "https://cdn.example.net/a/$one", 'js' ), Helper::get_local_path( "https://cdn.example.net/a/$other", 'js' ), "$one vs. $other" );
		}
	}
	
	/**
	 * Files with related names are downloaded to different copies, each with its own contents.
	 *
	 * @covers \GDPRess\Download::download_file
	 * @covers \GDPRess\Helper::get_local_path
	 */
	public function test_related_names_keep_their_own_contents() {
		$hash  = substr( md5( 'app' ), 0, 8 );
		$names = [ 'app', 'app.js', 'app.mjs', 'app.mjs.js', 'app.min', 'app.min.js', "app-$hash.js", str_repeat( 'a', 244 ) . '.mjs' ];
		$fake  = function ( $pre, $args, $url ) {
			file_put_contents( $args['filename'], 'contents of ' . basename( wp_parse_url( $url, PHP_URL_PATH ) ) );
			
			return [ 'headers' => [], 'body' => '', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => $args['filename'] ];
		};
		
		add_filter( 'pre_http_request', $fake, 10, 3 );
		
		foreach ( $names as $name ) {
			( new \GDPRess\Download() )->download_file( $name, 'js', "https://cdn.example.net/a/$name" );
		}
		
		remove_filter( 'pre_http_request', $fake );
		
		foreach ( $names as $name ) {
			$this->assertSame( "contents of $name", file_get_contents( Helper::get_local_path( "https://cdn.example.net/a/$name", 'js' ) ), $name );
		}
	}

	/**
	 * A URL read from the HTML is downloaded the way the browser requests it, with its character references decoded.
	 *
	 * @covers \GDPRess\Download::download_file
	 */
	public function test_download_decodes_character_references() {
		$url      = 'https://cdn.example.net/load.js?a=1&amp;b=2&#038;c=3';
		$requests = [];
		$fake     = static function ( $pre, $args, $request ) use ( &$requests ) {
			$requests[] = $request;

			file_put_contents( $args['filename'], 'loader' );

			return [ 'headers' => [], 'body' => '', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => $args['filename'] ];
		};

		add_filter( 'pre_http_request', $fake, 10, 3 );
		try {
			$local_url = ( new Download() )->download_file( 'load.js', 'js', $url );
		} finally {
			remove_filter( 'pre_http_request', $fake );
		}

		$this->assertSame( [ 'https://cdn.example.net/load.js?a=1&b=2&c=3' ], $requests );
		$this->assertSame( Helper::get_local_url( $url, 'js', true ), $local_url );
		$this->assertStringEqualsFile( Helper::get_local_path( $url, 'js' ), 'loader' );
	}

	/**
	 * @covers \GDPRess\Download::download_file
	 */
	public function test_stylesheet_keeps_its_font_directory_and_skips_unsupported_sources() {
		$stylesheet = 'https://cdn.example.net/styles/theme.css';
		$absolute   = 'https://fonts.example.net/web/regular.woff2';
		$relative   = 'fonts/bold.woff?v=2';
		$skipped    = 'https://fonts.example.org/readme.txt';
		$css        = "@font-face { font-family: Example; src: url('$absolute'), url('$relative'), url('$skipped'); }";
		$responses  = [
			$stylesheet                                       => $css,
			$absolute                                         => 'regular font fixture',
			'https://cdn.example.net/styles/fonts/bold.woff?v=2' => 'bold font fixture',
		];
		$requests   = [];
		$fake       = static function ( $pre, $args, $url ) use ( $responses, &$requests ) {
			$requests[] = $url;

			if ( ! isset( $responses[ $url ] ) ) {
				return new \WP_Error( 'unexpected_request', 'No HTTP fixture for this URL.' );
			}

			file_put_contents( $args['filename'], $responses[ $url ] );

			return [ 'headers' => [], 'body' => '', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => $args['filename'] ];
		};

		add_filter( 'pre_http_request', $fake, 10, 3 );
		try {
			$local_url = ( new Download() )->download_file( 'theme.css', 'css', $stylesheet );
		} finally {
			remove_filter( 'pre_http_request', $fake );
		}

		$cache_root  = GDPRESS_CACHE_ABSPATH . '/css';
		$local_font  = content_url( GDPRESS_CACHE_DIR . '/css/fonts.example.net/web/regular.woff2' );
		$local_sheet = "$cache_root/cdn.example.net/styles/theme.css";

		$this->assertSame( array_keys( $responses ), $requests );
		$this->assertSame( content_url( GDPRESS_CACHE_DIR . '/css/cdn.example.net/styles/theme.css' ), $local_url );
		$this->assertStringEqualsFile( $local_sheet, str_replace( $absolute, $local_font, $css ) );
		$this->assertStringEqualsFile( "$cache_root/fonts.example.net/web/regular.woff2", $responses[ $absolute ] );
		$this->assertStringEqualsFile( "$cache_root/cdn.example.net/styles/fonts/bold.woff", 'bold font fixture' );
		$this->assertFileDoesNotExist( "$cache_root/fonts.example.org/readme.txt" );
	}
	
	/**
	 * An install older than 1.3.2 stored copies without their host. Updating from there copies them to their new
	 * path, also when that path has a forced extension, before the cleanup removes the old copy.
	 *
	 * @covers \GDPRess\Admin\Migrate::copy_local_files
	 */
	public function test_copies_from_before_1_3_2_are_kept() {
		$sdk    = 'https://cdn.example.net/sdk/js';
		$script = 'https://cdn.example.net/a/script.php';
		
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/sdk' );
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/a' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/sdk/js', 'sdk' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/a/script.php', 'script' );
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => $sdk, 'name' => 'js' ], [ 'href' => $script, 'name' => 'script.php' ] ] ] );
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		
		( new Migrate() )->maybe_migrate();
		
		$this->assertSame( 'sdk', file_get_contents( Helper::get_local_path( $sdk, 'js' ) ) );
		$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . '/js/sdk/js' );
		$this->assertFileDoesNotExist( Helper::get_local_path( $script, 'js' ) );
		$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . '/js/a/script.php' );

	}
	
	/**
	 * A copy from before 1.3.2 in a directory that couldn't be read during the update is copied to its new path by the
	 * retry, before the cleanup removes the old copy.
	 *
	 * @covers \GDPRess\Admin\Migrate::retry_clean_up
	 */
	public function test_retry_keeps_copies_from_before_1_3_2_it_couldnt_reach_before() {
		$sdk    = 'https://cdn.example.net/sdk/js';
		$locked = GDPRESS_CACHE_ABSPATH . '/js/sdk';
		
		wp_mkdir_p( $locked );
		file_put_contents( "$locked/js", 'sdk' );
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => $sdk, 'name' => 'js' ] ] ] );
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		chmod( $locked, 0 );
		
		try {
			if ( is_readable( $locked ) ) {
				$this->markTestSkipped( 'Running as a user that can read any directory.' );
			}
			
			$migrate = new Migrate();
			$migrate->maybe_migrate();
			
			$this->assertNotFalse( wp_next_scheduled( Migrate::CLEANUP_HOOK ) );
		} finally {
			chmod( $locked, 0755 );
		}
		
		$migrate->retry_clean_up();
		
		$this->assertSame( 'sdk', file_get_contents( Helper::get_local_path( $sdk, 'js' ) ) );
		$this->assertFileDoesNotExist( "$locked/js" );

	}
	
	/**
	 * When the retry finds both a copy from before 1.3.2 and a newer copy stored by host, the newer one is kept.
	 *
	 * @covers \GDPRess\Admin\Migrate::retry_clean_up
	 */
	public function test_retry_prefers_copies_stored_by_host() {
		$sdk = 'https://cdn.example.net/sdk/js';
		
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/sdk' );
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/sdk' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/sdk/js', 'from before 1.3.2' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/sdk/js', 'stored by host' );
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => $sdk, 'name' => 'js' ] ] ] );
		
		$flushed = did_action( 'gdpress_flush_page_caches' );
		( new Migrate() )->retry_clean_up();
		
		$this->assertSame( 'stored by host', file_get_contents( Helper::get_local_path( $sdk, 'js' ) ) );
		$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . '/js/sdk/js' );
		$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/sdk/js' );
		$this->assertSame( 1, did_action( 'gdpress_flush_page_caches' ) - $flushed );
	}
	
	/**
	 * A path without the host that belongs to another request's copy isn't treated as an old copy, so a proxy URL never
	 * gets another resource's contents. A genuine old copy is still kept.
	 *
	 * @covers \GDPRess\Admin\Migrate::copy_local_files
	 */
	public function test_another_requests_copy_isnt_taken_for_an_old_copy() {
		$proxy  = 'https://proxy.example.net/cdn.example.net/lib.js';
		$cdn    = 'https://cdn.example.net/lib.js';
		$legacy = 'https://cdn.example.org/app.js';
		
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/lib.js', 'cdn' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/app.js', 'legacy' );
		update_option(
			Settings::GDPRESS_MANAGE_SETTING_REQUESTS,
			[ 'js' => [ [ 'href' => $proxy, 'name' => 'lib.js' ], [ 'href' => $cdn, 'name' => 'lib.js' ], [ 'href' => $legacy, 'name' => 'app.js' ] ] ]
		);
		
		( new Migrate() )->retry_clean_up();
		
		$this->assertFileDoesNotExist( Helper::get_local_path( $proxy, 'js' ), 'The proxy URL must not get the other resource\'s contents.' );
		$this->assertSame( 'cdn', file_get_contents( Helper::get_local_path( $cdn, 'js' ) ) );
		$this->assertSame( 'legacy', file_get_contents( Helper::get_local_path( $legacy, 'js' ) ) );
	}
	
	/**
	 * An old copy that more than one request maps to isn't copied to any of them, also when one of those requests is
	 * skipped because the path belongs to another request's copy.
	 *
	 * @covers \GDPRess\Admin\Migrate::copy_local_files
	 */
	public function test_shared_old_copy_isnt_copied_to_an_unrelated_host() {
		// Both are stored at js/a.example.net/x-.js, so each one's destination belongs to the other: both are skipped.
		$at   = 'https://a.example.net/x@.js';
		$dash = 'https://a.example.net/x-.js';
		// Not skipped, but its old path js/x-.js is shared with the two above, so it's unknown whose copy that is.
		$other = 'https://b.example.net/x-.js';
		
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/x-.js', 'shared' );
		update_option(
			Settings::GDPRESS_MANAGE_SETTING_REQUESTS,
			[ 'js' => [ [ 'href' => $at, 'name' => 'x@.js' ], [ 'href' => $dash, 'name' => 'x-.js' ], [ 'href' => $other, 'name' => 'x-.js' ] ] ]
		);
		
		( new Migrate() )->retry_clean_up();
		
		$this->assertFileDoesNotExist( Helper::get_local_path( $other, 'js' ), 'A shared old copy must not be copied to one of its hosts.' );
		$this->assertFileDoesNotExist( Helper::get_local_path( $dash, 'js' ) );
	}
	
	/**
	 * Copying a stylesheet from before 1.3.2 doesn't replace a font that's already at its new path, because that one
	 * is newer (e.g. downloaded since).
	 *
	 * @covers \GDPRess\Admin\Migrate::copy_stylesheet
	 */
	public function test_old_fonts_dont_replace_newer_ones() {
		$files = [
			'/css/gdpress-one/css/style.css'                    => "@font-face{src:url( '../fonts/font.woff2?v=1' )}",
			'/css/gdpress-one/fonts/font.woff2'                 => 'old font',
			'/css/cdn.example.net/gdpress-one/fonts/font.woff2' => 'new font',
		];
		
		foreach ( $files as $rel => $contents ) {
			wp_mkdir_p( dirname( GDPRESS_CACHE_ABSPATH . $rel ) );
			file_put_contents( GDPRESS_CACHE_ABSPATH . $rel, $contents );
		}
		
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'css' => [ [ 'href' => 'https://cdn.example.net/gdpress-one/css/style.css?ver=1', 'name' => 'style.css' ] ] ] );
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		
		( new Migrate() )->maybe_migrate();
		
		$this->assertFileExists( GDPRESS_CACHE_ABSPATH . '/css/cdn.example.net/gdpress-one/css/style.css' );
		$this->assertSame( 'new font', file_get_contents( GDPRESS_CACHE_ABSPATH . '/css/cdn.example.net/gdpress-one/fonts/font.woff2' ) );
	}
	
	/**
	 * When copying an old copy to its new path fails, the cleanup keeps the old copy and the retry copies it later.
	 *
	 * @covers \GDPRess\Admin\Migrate::clean_up_cache_dir
	 * @covers \GDPRess\Admin\Migrate::retry_clean_up
	 */
	public function test_old_copy_is_kept_when_its_transfer_fails() {
		$sdk  = 'https://cdn.example.net/sdk/js';
		$host = GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net';
		
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/sdk' );
		wp_mkdir_p( $host );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/sdk/js', 'sdk' );
		file_put_contents( "$host/other.js", 'other' ); // So the cleanup doesn't remove the (otherwise empty) directory.
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => $sdk, 'name' => 'js' ] ] ] );
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		chmod( $host, 0555 );
		
		try {
			if ( is_writable( $host ) ) {
				$this->markTestSkipped( 'Running as a user that can write any directory.' );
			}
			
			$migrate = new Migrate();
			$migrate->maybe_migrate();
			
			$this->assertFileExists( GDPRESS_CACHE_ABSPATH . '/js/sdk/js', 'The old copy must stay while its new copy is missing.' );
			$this->assertNotFalse( wp_next_scheduled( Migrate::CLEANUP_HOOK ) );
		} finally {
			chmod( $host, 0755 );
		}
		
		$migrate->retry_clean_up();
		
		$this->assertSame( 'sdk', file_get_contents( Helper::get_local_path( $sdk, 'js' ) ) );
		$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . '/js/sdk/js' );
	}
	
	/**
	 * A failed transfer is retried also when its old copy has an allowlisted name, which the cleanup leaves alone.
	 *
	 * @covers \GDPRess\Admin\Migrate::clean_up_cache_dir
	 */
	public function test_failed_transfer_with_an_allowlisted_name_is_retried() {
		$app  = 'https://cdn.example.net/app.js';
		$host = GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net';
		
		wp_mkdir_p( $host );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/app.js', 'app' );
		file_put_contents( "$host/other.js", 'other' ); // So the cleanup doesn't remove the (otherwise empty) directory.
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => $app, 'name' => 'app.js' ] ] ] );
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		chmod( $host, 0555 );
		
		try {
			if ( is_writable( $host ) ) {
				$this->markTestSkipped( 'Running as a user that can write any directory.' );
			}
			
			$migrate = new Migrate();
			$migrate->maybe_migrate();
			
			$this->assertNotFalse( wp_next_scheduled( Migrate::CLEANUP_HOOK ), 'A failed transfer must be retried.' );
		} finally {
			chmod( $host, 0755 );
		}
		
		$migrate->retry_clean_up();
		
		$this->assertSame( 'app', file_get_contents( Helper::get_local_path( $app, 'js' ) ) );
	}
	
	/**
	 * An old stylesheet that can't be read isn't copied as an empty one, and is retried.
	 *
	 * @covers \GDPRess\Admin\Migrate::copy_stylesheet
	 */
	public function test_unreadable_old_stylesheet_isnt_copied_as_an_empty_one() {
		$style = 'https://cdn.example.net/theme/style.css';
		$old   = GDPRESS_CACHE_ABSPATH . '/css/theme/style.css';
		
		wp_mkdir_p( dirname( $old ) );
		file_put_contents( $old, 'body{color:red}' );
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'css' => [ [ 'href' => $style, 'name' => 'style.css' ] ] ] );
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		chmod( $old, 0 );
		
		try {
			if ( is_readable( $old ) ) {
				$this->markTestSkipped( 'Running as a user that can read any file.' );
			}
			
			$migrate = new Migrate();
			$migrate->maybe_migrate();
			
			$this->assertFileDoesNotExist( Helper::get_local_path( $style, 'css' ) );
			$this->assertNotFalse( wp_next_scheduled( Migrate::CLEANUP_HOOK ) );
		} finally {
			chmod( $old, 0644 );
		}
		
		$migrate->retry_clean_up();
		
		$this->assertSame( 'body{color:red}', file_get_contents( Helper::get_local_path( $style, 'css' ) ) );
	}
	
	/**
	 * The update moves an old copy to its new path, also when another file has a name that looks like that path.
	 *
	 * @covers \GDPRess\Admin\Migrate::move_local_copies
	 */
	public function test_moved_copy_doesnt_collide_with_another_file() {
		$hash  = substr( md5( 'app' ), 0, 8 );
		$app   = 'https://cdn.example.net/a/app';
		$other = "https://cdn.example.net/a/app-$hash.js";
		
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/a' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/a/app', 'app' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . "/js/cdn.example.net/a/app-$hash.js", 'other' );
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => $app, 'name' => 'app' ], [ 'href' => $other, 'name' => "app-$hash.js" ] ] ] );
		update_option( Settings::GDPRESS_OPTION_DB_VERSION, '1.3.3' );
		
		( new Migrate() )->maybe_migrate();
		
		$this->assertSame( 'app', file_get_contents( Helper::get_local_path( $app, 'js' ) ) );
		$this->assertSame( 'other', file_get_contents( Helper::get_local_path( $other, 'js' ) ) );
	}
	
	/**
	 * @covers \GDPRess\Helper::is_allowed_extension
	 */
	public function test_only_assets_and_fonts_are_allowed() {
		foreach ( [ 'app.js', 'jquery.min.js', 'app.phpunit.js', 'style.css', 'font.woff2', 'font.WOFF', 'f.ttf', 'f.otf', 'f.eot' ] as $name ) {
			$this->assertTrue( Helper::is_allowed_extension( $name ), $name );
		}

		$not_allowed = [ 'shell.php', 'shell.phtml', 'shell.phar', 'x.php5', 'noext', '.htaccess', 'a.html', 'font.php.woff2', 'x.php.js', 'x.PHTML.css' ];

		foreach ( $not_allowed as $name ) {
			$this->assertFalse( Helper::is_allowed_extension( $name ), $name );
		}

		// The executable check also applies when the allowlist is filtered.
		$allow_php = fn( $extensions ) => array_merge( $extensions, [ 'php' ] );

		add_filter( 'gdpress_allowed_extensions', $allow_php );
		$this->assertFalse( Helper::is_allowed_extension( 'shell.php' ) );
		remove_filter( 'gdpress_allowed_extensions', $allow_php );
	}

	/**
	 * Comments and the contents of raw text elements (e.g. an inline script) aren't markup, so nothing
	 * in there is detected as an external resource. Real tags still are.
	 *
	 * @covers \GDPRess\OutputProcessor::get_external_requests
	 */
	public function test_only_real_tags_are_detected() {
		$html = '<!DOCTYPE html><html><head><title><link rel="stylesheet" href="https://cdn.example.org/title.css"></title>'
		        . '<script type="application/ld+json">{"a":"<script src=\'https://cdn.example.org/json.js\'></script>"}</script>'
		        . '<script>var b = "<link rel=\'stylesheet\' href=\'https://cdn.example.org/inline.css\'>";</script>'
		        . '<!-- <script src="https://cdn.example.org/comment.js"></script> -->'
		        . '<script src="https://cdn.example.net/real/widget.js?ver=1"></script>'
		        . '<link rel="stylesheet" href="https://cdn.example.net/real/style.css">'
		        . '<link title="a>b" rel="stylesheet" href="https://cdn.example.net/real/quoted-gt.css">'
		        . '<link rel="preload" as="style" href="https://cdn.example.net/real/async.css" onload="this.rel=\'stylesheet\'">'
		        . '<link rel="preload" as="font" href="https://cdn.example.org/preloaded-font.woff2">'
		        . '<script data-x="src=\'https://cdn.example.org/in-value.js\'" data-src="https://cdn.example.net/real/delayed.js"></script>'
		        . '</head><body>'
		        . '<div data-label="<script>"></div><link rel="stylesheet" href="https://cdn.example.net/real/after-attribute.css">'
		        . '<style-wrapper><link rel="stylesheet" href="https://cdn.example.net/real/custom-element.css"></style-wrapper>'
		        . '<svg><title/><style/></svg><script src="https://cdn.example.net/real/after-svg.js"></script>'
		        . '<textarea><script src="https://cdn.example.org/textarea.js"></script></textarea>'
		        . '<title/><script src="https://cdn.example.org/after-html-title.js"></script></title></body></html>';
		
		$method = new \ReflectionMethod( OutputProcessor::class, 'get_external_requests' );
		$method->setAccessible( true );
		
		$requests = $method->invoke( new OutputProcessor(), $html );
		
		$this->assertSame(
			[
				'https://cdn.example.net/real/widget.js?ver=1',
				'https://cdn.example.net/real/delayed.js',
				'https://cdn.example.net/real/after-svg.js',
			],
			array_column( $requests['js'] ?? [], 'href' )
		);
		$this->assertSame(
			[
				'https://cdn.example.net/real/style.css',
				'https://cdn.example.net/real/quoted-gt.css',
				'https://cdn.example.net/real/async.css',
				'https://cdn.example.net/real/after-attribute.css',
				'https://cdn.example.net/real/custom-element.css',
			],
			array_column( $requests['css'] ?? [], 'href' )
		);
	}
	
	/**
	 * @covers \GDPRess\Helper::is_google_fonts_request
	 */
	public function test_google_fonts_are_detected_by_host() {
		foreach ( [ 'https://fonts.googleapis.com/css2?family=Roboto', '//fonts.googleapis.com/css?family=Inter&#038;display=swap', 'https://fonts.googleapis.com/icon?family=Material+Icons', 'https://fonts.gstatic.com/s/roboto/v1/a.woff2' ] as $url ) {
			$this->assertTrue( Helper::is_google_fonts_request( $url ), $url );
		}

		foreach ( [ 'https://cdn.example.net/x.js?src=fonts.gstatic.com', 'https://cdn.example.net/fonts.googleapis.com/css', 'https://fonts.googleapis.com/other' ] as $url ) {
			$this->assertFalse( Helper::is_google_fonts_request( $url ), $url );
		}
	}

	/**
	 * On update, any file in the cache directory with a non-allowlisted extension is removed, and the
	 * directory gets its index.php. A .htaccess the site owner wrote is left as is.
	 *
	 * @covers \GDPRess\Admin\Migrate::maybe_migrate
	 * @covers \GDPRess\Helper::protect_cache_dir
	 */
	public function test_cleanup_removes_non_allowlisted_files() {
		$keep   = [ '/js/host/app.js', '/css/host/style.css', '/css/host/font.woff2' ];
		$remove = [ '/js/host/leftover.php', '/css/host/leftover.phtml', '/js/host/leftover', '/js/host/leftover.php.js', '/css/host/font.php.woff2' ];
		
		foreach ( array_merge( $keep, $remove ) as $rel ) {
			wp_mkdir_p( dirname( GDPRESS_CACHE_ABSPATH . $rel ) );
			file_put_contents( GDPRESS_CACHE_ABSPATH . $rel, 'x' );
		}
		
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/.htaccess', "# Site owner's rules\n" );
		
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		( new Migrate() )->maybe_migrate();
		
		foreach ( $keep as $rel ) {
			$this->assertFileExists( GDPRESS_CACHE_ABSPATH . $rel, $rel );
		}
		
		foreach ( $remove as $rel ) {
			$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . $rel, $rel );
		}
		
		$this->assertSame( "# Site owner's rules\n", file_get_contents( GDPRESS_CACHE_ABSPATH . '/.htaccess' ) );
		$this->assertFileExists( GDPRESS_CACHE_ABSPATH . '/index.php' );
		$this->assertFalse( wp_next_scheduled( Migrate::CLEANUP_HOOK ) );
	}
	
	/**
	 * A copy in a directory that couldn't be read during the update is moved by the retry, not removed.
	 *
	 * @covers \GDPRess\Admin\Migrate::retry_clean_up
	 */
	public function test_retry_moves_copies_it_couldnt_reach_before() {
		$sdk    = 'https://cdn.example.net/sdk/js';
		$locked = GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/sdk';
		
		wp_mkdir_p( $locked );
		file_put_contents( "$locked/js", 'sdk' );
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => $sdk, 'name' => 'js' ] ] ] );
		update_option( Settings::GDPRESS_OPTION_DB_VERSION, '1.3.3' );
		chmod( $locked, 0 );
		
		try {
			if ( is_readable( $locked ) ) {
				$this->markTestSkipped( 'Running as a user that can read any directory.' );
			}
			
			$migrate = new Migrate();
			$migrate->maybe_migrate();
			
			$this->assertNotFalse( wp_next_scheduled( Migrate::CLEANUP_HOOK ) );
		} finally {
			chmod( $locked, 0755 );
		}
		
		$flushed = did_action( 'gdpress_flush_page_caches' );
		$migrate->retry_clean_up();
		
		$this->assertSame( 'sdk', file_get_contents( Helper::get_local_path( $sdk, 'js' ) ) );
		$this->assertFileDoesNotExist( "$locked/js" );
		$this->assertSame( 1, did_action( 'gdpress_flush_page_caches' ) - $flushed );
	}
	
	/**
	 * Page caches aren't flushed when the update didn't move or remove any copy.
	 *
	 * @covers \GDPRess\Admin\Migrate::maybe_migrate
	 */
	public function test_page_caches_are_only_flushed_when_copies_changed() {
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/app.js', 'app' );
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => 'https://cdn.example.net/app.js', 'name' => 'app.js' ] ] ] );
		update_option( Settings::GDPRESS_OPTION_DB_VERSION, '1.3.3' );
		
		$flushed = did_action( 'gdpress_flush_page_caches' );
		( new Migrate() )->maybe_migrate();
		
		$this->assertSame( 0, did_action( 'gdpress_flush_page_caches' ) - $flushed );
		$this->assertFileExists( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/app.js' );
	}
	
	/**
	 * Existing copies are moved to their new path before the cleanup, so they're still used after the update. A copy
	 * with an executable extension in its name isn't moved, but removed. Page caches are flushed afterwards.
	 *
	 * @covers \GDPRess\Admin\Migrate::move_local_copies
	 */
	public function test_existing_copies_are_moved_to_their_new_path() {
		$sdk    = 'https://cdn.example.net/sdk/js?intent=capture';
		$script = 'https://cdn.example.net/a/script.php';
		
		foreach ( [ '/js/cdn.example.net/sdk/js' => 'sdk', '/js/cdn.example.net/a/script.php' => 'script' ] as $rel => $contents ) {
			wp_mkdir_p( dirname( GDPRESS_CACHE_ABSPATH . $rel ) );
			file_put_contents( GDPRESS_CACHE_ABSPATH . $rel, $contents );
		}
		
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, [ 'js' => [ [ 'href' => $sdk, 'name' => 'js' ], [ 'href' => $script, 'name' => 'script.php' ] ] ] );
		update_option( Settings::GDPRESS_OPTION_DB_VERSION, '1.3.3' );
		
		$flushed = did_action( 'gdpress_flush_page_caches' );
		( new Migrate() )->maybe_migrate();
		$this->assertSame( 1, did_action( 'gdpress_flush_page_caches' ) - $flushed, 'Cached pages could refer to a moved copy.' );
		
		$this->assertSame( 'sdk', file_get_contents( Helper::get_local_path( $sdk, 'js' ) ) );
		$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/sdk/js' );
		$this->assertFileDoesNotExist( Helper::get_local_path( $script, 'js' ) );
		$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . '/js/cdn.example.net/a/script.php' );
	}
	
	/**
	 * An unreadable directory doesn't stop the cleanup of the rest, and the cleanup is retried later. Symlinks aren't
	 * followed by the cleanup, nor by the cache flush, which reports what it couldn't delete.
	 *
	 * @covers \GDPRess\Admin\Migrate::clean_up_cache_dir
	 * @covers \GDPRess\Admin\Ajax::do_flush
	 */
	public function test_unreadable_directories_and_symlinks() {
		$locked  = GDPRESS_CACHE_ABSPATH . '/js/locked';
		$outside = get_temp_dir() . 'gdpress-outside-' . wp_generate_password( 8, false );
		
		wp_mkdir_p( $locked );
		wp_mkdir_p( GDPRESS_CACHE_ABSPATH . '/js/host' );
		wp_mkdir_p( $outside );
		file_put_contents( "$locked/leftover.php", 'x' );
		file_put_contents( GDPRESS_CACHE_ABSPATH . '/js/host/leftover.php', 'x' );
		file_put_contents( "$outside/keep.php", 'x' );
		symlink( $outside, GDPRESS_CACHE_ABSPATH . '/js/link' );
		chmod( $locked, 0 );
		
		try {
			if ( is_readable( $locked ) ) {
				$this->markTestSkipped( 'Running as a user that can read any directory.' );
			}
			
			( new Migrate() )->clean_up_cache_dir();
			
			$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . '/js/host/leftover.php' );
			$this->assertNotFalse( wp_next_scheduled( Migrate::CLEANUP_HOOK ), 'An incomplete cleanup must be retried.' );
			$this->assertFileExists( "$outside/keep.php" );
			
			$flush = new \ReflectionMethod( \GDPRess\Admin\Ajax::class, 'do_flush' );
			$flush->setAccessible( true );
			
			try {
				$flush->invoke( new \GDPRess\Admin\Ajax() );
				$this->fail( 'The flush must report what it could not delete.' );
			} catch ( \Exception $e ) {
				$this->assertStringContainsString( '/js/locked', $e->getMessage() );
			}
			
			$this->assertFileExists( "$outside/keep.php", 'The flush must not follow a symlink.' );
			$this->assertFalse( is_link( GDPRESS_CACHE_ABSPATH . '/js/link' ) );
			$this->assertFileExists( GDPRESS_CACHE_ABSPATH . '/.htaccess' );
		} finally {
			chmod( $locked, 0755 );
			@unlink( "$outside/keep.php" );
			@rmdir( $outside );
		}
	}
	
	/**
	 * GDPRess writes its own .htaccess when there is none, and refreshes it when the rules change. Filtering the
	 * rules out removes its own file, but never one the site owner wrote.
	 *
	 * @covers \GDPRess\Helper::protect_cache_dir
	 */
	public function test_htaccess_is_written_unless_filtered_out() {
		$htaccess = GDPRESS_CACHE_ABSPATH . '/.htaccess';

		Helper::protect_cache_dir();
		$this->assertStringStartsWith( '# GDPRess', file_get_contents( $htaccess ) );
		$this->assertStringNotContainsString( 'Options', file_get_contents( $htaccess ) );

		file_put_contents( $htaccess, "# GDPRess: outdated rules\n" );
		Helper::protect_cache_dir();
		$this->assertStringContainsString( 'FilesMatch', file_get_contents( $htaccess ) );

		add_filter( 'gdpress_cache_dir_htaccess', '__return_empty_string' );
		Helper::protect_cache_dir();
		$this->assertFileDoesNotExist( $htaccess, 'Opting out removes the rules GDPRess wrote.' );
		
		file_put_contents( $htaccess, "# Site owner's rules\n" );
		Helper::protect_cache_dir();
		remove_filter( 'gdpress_cache_dir_htaccess', '__return_empty_string' );
		$this->assertSame( "# Site owner's rules\n", file_get_contents( $htaccess ) );
	}

	/**
	 * The scan token authorizes exactly one download pass and is consumed, so a leaked loopback URL
	 * can't keep triggering downloads. A wrong or missing token is rejected.
	 *
	 * @covers \GDPRess\OutputProcessor::has_valid_scan_token
	 */
	public function test_scan_token_is_single_use() {
		add_option( OutputProcessor::get_scan_token_option( self::TOKEN ), time() + 300, '', false );

		$check = function () {
			$method = new \ReflectionMethod( OutputProcessor::class, 'has_valid_scan_token' );
			$method->setAccessible( true );

			return $method->invoke( new OutputProcessor() );
		};

		$this->assertFalse( $check(), 'A missing token must be rejected.' );

		$_GET[ OutputProcessor::SCAN_TOKEN_ARG ] = 'wrong-token';
		$this->assertFalse( $check(), 'A wrong token must be rejected.' );

		$_GET[ OutputProcessor::SCAN_TOKEN_ARG ] = self::TOKEN;
		$this->assertTrue( $check(), 'The correct token must be accepted once.' );
		$this->assertFalse( $check(), 'The token must be consumed after its first use.' );
	}

	/**
	 * Recursively delete a directory.
	 *
	 * @param string $dir
	 *
	 * @return void
	 */
	private function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
		}

		@rmdir( $dir );
	}
}
