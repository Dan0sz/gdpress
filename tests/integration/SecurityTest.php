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
use GDPRess\Helper;
use GDPRess\OutputProcessor;
use GDPRess\Tests\TestCase;

class SecurityTest extends TestCase {
	public function setUp(): void {
		parent::setUp();

		$this->rrmdir( GDPRESS_CACHE_ABSPATH );
		delete_transient( OutputProcessor::SCAN_TOKEN_TRANSIENT );
		unset( $_GET[ OutputProcessor::SCAN_TOKEN_ARG ] );
	}

	public function tearDown(): void {
		$this->rrmdir( GDPRESS_CACHE_ABSPATH );
		delete_transient( OutputProcessor::SCAN_TOKEN_TRANSIENT );
		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		unset( $_GET[ OutputProcessor::SCAN_TOKEN_ARG ] );

		parent::tearDown();
	}

	/**
	 * A local copy always gets the extension of its type, whatever the external URL ends in, so it
	 * can never be saved as a file with an executable extension.
	 *
	 * @covers \GDPRess\Helper::get_local_path
	 * @covers \GDPRess\Helper::get_local_url
	 */
	public function test_local_copy_extension_is_forced_by_type() {
		$cases = [
			[ 'https://cdn.example.net/a/evil.php', 'js', '/js/cdn.example.net/a/evil.js' ],
			[ 'https://cdn.example.net/a/evil.PHP', 'js', '/js/cdn.example.net/a/evil.js' ],
			[ 'https://cdn.example.net/sdk/js', 'js', '/js/cdn.example.net/sdk/js.js' ],
			[ 'https://cdn.example.net/a/style.min.css', 'css', '/css/cdn.example.net/a/style.min.css' ],
			[ 'https://cdn.example.net/a/theme.php', 'css', '/css/cdn.example.net/a/theme.css' ],
		];

		foreach ( $cases as [ $url, $type, $suffix ] ) {
			$path = Helper::get_local_path( $url, $type );

			$this->assertStringEndsWith( $suffix, $path, $url );
			$this->assertStringEndsWith( $suffix, Helper::get_local_url( $url, $type, true ), $url );

			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$this->assertContains( $ext, [ 'js', 'css' ], "Unexpected extension for $url" );
		}
	}

	/**
	 * @covers \GDPRess\Helper::is_allowed_extension
	 */
	public function test_only_assets_and_fonts_are_allowed() {
		foreach ( [ 'app.js', 'style.css', 'font.woff2', 'font.WOFF', 'f.ttf', 'f.otf', 'f.eot' ] as $name ) {
			$this->assertTrue( Helper::is_allowed_extension( $name ), $name );
		}

		foreach ( [ 'shell.php', 'shell.phtml', 'shell.phar', 'x.php5', 'noext', '.htaccess', 'a.html' ] as $name ) {
			$this->assertFalse( Helper::is_allowed_extension( $name ), $name );
		}
	}

	/**
	 * On update, any file in the cache directory with a non-allowlisted extension is removed, and the
	 * directory is given its .htaccess and index.php.
	 *
	 * @covers \GDPRess\Admin\Migrate::maybe_migrate
	 * @covers \GDPRess\Helper::protect_cache_dir
	 */
	public function test_cleanup_removes_non_allowlisted_files() {
		$keep   = [ '/js/host/app.js', '/css/host/style.css', '/css/host/font.woff2' ];
		$remove = [ '/js/host/leftover.php', '/css/host/leftover.phtml', '/js/host/leftover' ];

		foreach ( array_merge( $keep, $remove ) as $rel ) {
			wp_mkdir_p( dirname( GDPRESS_CACHE_ABSPATH . $rel ) );
			file_put_contents( GDPRESS_CACHE_ABSPATH . $rel, 'x' );
		}

		delete_option( Settings::GDPRESS_OPTION_DB_VERSION );
		( new Migrate() )->maybe_migrate();

		foreach ( $keep as $rel ) {
			$this->assertFileExists( GDPRESS_CACHE_ABSPATH . $rel, $rel );
		}

		foreach ( $remove as $rel ) {
			$this->assertFileDoesNotExist( GDPRESS_CACHE_ABSPATH . $rel, $rel );
		}

		$this->assertFileExists( GDPRESS_CACHE_ABSPATH . '/.htaccess' );
		$this->assertFileExists( GDPRESS_CACHE_ABSPATH . '/index.php' );
	}

	/**
	 * The scan token authorizes exactly one download pass and is consumed, so a leaked loopback URL
	 * can't keep triggering downloads. A wrong or missing token is rejected.
	 *
	 * @covers \GDPRess\OutputProcessor::has_valid_scan_token
	 */
	public function test_scan_token_is_single_use() {
		set_transient( OutputProcessor::SCAN_TOKEN_TRANSIENT, 'correct-token', 300 );

		$check = function () {
			$method = new \ReflectionMethod( OutputProcessor::class, 'has_valid_scan_token' );
			$method->setAccessible( true );

			return $method->invoke( new OutputProcessor() );
		};

		$_GET[ OutputProcessor::SCAN_TOKEN_ARG ] = 'wrong-token';
		$this->assertFalse( $check(), 'Wrong token must be rejected.' );

		$_GET[ OutputProcessor::SCAN_TOKEN_ARG ] = 'correct-token';
		$this->assertTrue( $check(), 'Correct token must be accepted once.' );
		$this->assertFalse( $check(), 'Token must be consumed after first use.' );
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
