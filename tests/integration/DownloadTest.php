<?php
/**
 * Integration tests for GDPRess\Download
 *
 * @package GDPRess
 * @author  Daan van den Bergh
 */

namespace GDPRess\Tests\Integration;

use GDPRess\Download;
use GDPRess\Tests\TestCase;
use ReflectionMethod;

class DownloadTest extends TestCase {
	/** @var Download */
	private $download;
	
	public function setUp(): void {
		parent::setUp();
		
		$this->download = new Download();
	}
	
	public function tearDown(): void {
		$dir = GDPRESS_CACHE_ABSPATH . '/css/cdn.example.net';
		
		if ( is_dir( $dir ) ) {
			$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			
			foreach ( $items as $item ) {
				$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
			
			rmdir( $dir );
		}
		
		parent::tearDown();
	}
	
	/**
	 * @covers \GDPRess\Download::get_abs_url
	 */
	public function test_get_abs_url() {
		$method = new ReflectionMethod( Download::class, 'get_abs_url' );
		$method->setAccessible( true );
		
		foreach ( $this->get_abs_url_provider() as $name => $data ) {
			$this->assertEquals( $data[2], $method->invoke( $this->download, $data[0], $data[1] ), "Failed test: $name" );
		}
	}
	
	public function get_abs_url_provider() {
		return [
			'root-relative'                           => [
				'/fonts/font.woff2',
				'https://example.com/css/style.css',
				'https://example.com/fonts/font.woff2',
			],
			'root-relative with port'                 => [
				'/fonts/font.woff2',
				'http://localhost:8080/css/style.css',
				'http://localhost:8080/fonts/font.woff2',
			],
			'directory-relative'                      => [
				'font.woff2',
				'https://example.com/css/style.css',
				'https://example.com/css/font.woff2',
			],
			'directory-relative with ./'              => [
				'./font.woff2',
				'https://example.com/css/style.css',
				'https://example.com/css/font.woff2',
			],
			'parent-relative (1 level)'               => [
				'../fonts/font.woff2',
				'https://example.com/css/style.css',
				'https://example.com/fonts/font.woff2',
			],
			'parent-relative (2 levels)'              => [
				'../../fonts/font.woff2',
				'https://example.com/wp-content/themes/theme/assets/css/style.css',
				'https://example.com/wp-content/themes/theme/fonts/font.woff2',
			],
			'parent-relative (multiple levels)'       => [
				'../../../fonts/font.woff2',
				'https://example.com/a/b/c/d/style.css',
				'https://example.com/a/fonts/font.woff2',
			],
			'parent-relative beyond root'             => [
				'../../../../../../fonts/font.woff2',
				'https://example.com/a/style.css',
				'https://example.com/fonts/font.woff2',
			],
			'directory-relative from root'            => [
				'font.woff2',
				'https://example.com/style.css',
				'https://example.com/font.woff2',
			],
			'directory-relative from root with slash' => [
				'font.woff2',
				'https://example.com/',
				'https://example.com/font.woff2',
			],
			'protocol-relative source'                => [
				'/fonts/font.woff2',
				'//example.com/css/style.css',
				get_site_url( null, '/fonts/font.woff2' ),
			],
			'source without scheme/host'              => [
				'/fonts/font.woff2',
				'path/to/resource.css',
				get_site_url( null, '/fonts/font.woff2' ),
			],
			'fully qualified source'                  => [
				'/fonts/font.woff2',
				'https://example.com/css/style.css',
				'https://example.com/fonts/font.woff2',
			],
		];
	}
	
	/**
	 * @covers \GDPRess\Download::is_rel_url
	 */
	public function test_is_rel_url() {
		$method = new ReflectionMethod( Download::class, 'is_rel_url' );
		$method->setAccessible( true );
		
		foreach ( $this->is_rel_url_provider() as $name => $data ) {
			$this->assertEquals( $data[1], $method->invoke( $this->download, $data[0] ), "Failed test: $name" );
		}
	}
	
	public function is_rel_url_provider() {
		return [
			'absolute https'          => [ 'https://example.com/font.woff2', false ],
			'absolute http'           => [ 'http://example.com/font.woff2', false ],
			'protocol-relative'       => [ '//example.com/font.woff2', false ],
			'data URI'                => [ 'data:application/font-woff2;base64,AAA', false ],
			'root-relative'           => [ '/fonts/font.woff2', true ],
			'directory-relative'      => [ 'fonts/font.woff2', true ],
			'parent-relative'         => [ '../fonts/font.woff2', true ],
			'current-folder-relative' => [ './font.woff2', true ],
		];
	}
	
	/**
	 * Fonts with an absolute URL are rewritten to their local copy, also when their URL has a query string or a
	 * fragment, which are kept. Relative URLs, data URIs and fonts that couldn't be downloaded are left as is.
	 *
	 * Each case is in its own directory, so rewriting one font can't hide a missed rewrite of another.
	 *
	 * @covers \GDPRess\Download::download_file
	 * @covers \GDPRess\Download::parse_font_faces
	 */
	public function test_font_urls_with_a_query_string_are_rewritten() {
		$css = "@font-face{font-family:A;src:url('https://cdn.example.net/query/a.woff2?v=1.2') format('woff2'),url(//cdn.example.net/query/a.eot?#iefix) format('embedded-opentype')}\n"
		       . "@font-face{font-family:A2;src:url( //cdn.example.net/query/a.woff2?v=1.2 ) format('woff2')}\n"
		       . "@font-face{font-family:B;src:url(../relative/b.woff2?v=3) format('woff2'),url(data:font/woff2;base64,AAAA) format('woff2')}\n"
		       . "@font-face{font-family:C;src:url(\"https://cdn.example.net/fragment/c.woff#c\") format('woff'),url(https://cdn.example.net/missing/d.woff2) format('woff2')}\n";
		
		$requested = [];
		$fake_http = function ( $pre, $args, $url ) use ( $css, &$requested ) {
			$requested[] = $url;
			$found       = ! str_contains( $url, '/missing/' );
			
			if ( ! empty( $args['filename'] ) ) {
				file_put_contents( $args['filename'], str_ends_with( wp_parse_url( $url, PHP_URL_PATH ), '.css' ) ? $css : 'font' );
			}
			
			return [
				'headers'  => [],
				'body'     => '',
				'response' => [ 'code' => $found ? 200 : 404, 'message' => $found ? 'OK' : 'Not Found' ],
				'cookies'  => [],
				'filename' => $args['filename'] ?? null,
			];
		};
		
		add_filter( 'pre_http_request', $fake_http, 10, 3 );
		$local_url = $this->download->download_file( 'style.css', 'css', 'https://cdn.example.net/css/style.css' );
		remove_filter( 'pre_http_request', $fake_http );
		
		$local    = content_url( GDPRESS_CACHE_DIR . '/css/cdn.example.net' );
		$contents = file_get_contents( GDPRESS_CACHE_ABSPATH . '/css/cdn.example.net/css/style.css' );
		
		$this->assertStringEndsWith( '/css/cdn.example.net/css/style.css', $local_url );
		$this->assertStringContainsString( "url('$local/query/a.woff2?v=1.2')", $contents );
		$this->assertStringContainsString( "url($local/query/a.eot?#iefix)", $contents );
		$this->assertStringContainsString( "url( $local/query/a.woff2?v=1.2 )", $contents );
		$this->assertStringContainsString( 'url(../relative/b.woff2?v=3)', $contents );
		$this->assertStringContainsString( 'url(data:font/woff2;base64,AAAA)', $contents );
		$this->assertStringContainsString( "url(\"$local/fragment/c.woff#c\")", $contents );
		$this->assertStringContainsString( 'url(https://cdn.example.net/missing/d.woff2)', $contents );
		
		foreach ( [ 'query/a.woff2', 'query/a.eot', 'relative/b.woff2', 'fragment/c.woff' ] as $font ) {
			$this->assertFileExists( GDPRESS_CACHE_ABSPATH . "/css/cdn.example.net/$font" );
		}
		
		$this->assertEmpty( glob( GDPRESS_CACHE_ABSPATH . '/css/cdn.example.net/*/*.tmp' ) );
		
		// Query strings are sent, fragments aren't, and a font that's already stored isn't downloaded again.
		$this->assertContains( 'https://cdn.example.net/query/a.woff2?v=1.2', $requested );
		$this->assertContains( 'https://cdn.example.net/relative/b.woff2?v=3', $requested );
		$this->assertEmpty( array_filter( $requested, fn( $url ) => str_contains( $url, '#' ) || str_starts_with( $url, 'data:' ) ) );
		$this->assertCount( 1, array_filter( $requested, fn( $url ) => str_contains( $url, '/a.woff2' ) ) );
	}
	
	/**
	 * A rejected font keeps its external URL, also when an accepted font in the same directory is rewritten.
	 *
	 * @covers \GDPRess\Download::parse_font_faces
	 */
	public function test_rejected_font_stays_external_next_to_an_accepted_font() {
		$css       = "@font-face{font-family:A;src:url(https://cdn.example.net/same/font.php.woff2) format('woff2'),url(https://cdn.example.net/same/font.woff2) format('woff2')}";
		$requested = [];
		$fake_http = function ( $pre, $args, $url ) use ( $css, &$requested ) {
			$requested[] = $url;
			
			file_put_contents( $args['filename'], str_ends_with( $url, '.css' ) ? $css : 'font' );
			
			return [ 'headers' => [], 'body' => '', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => $args['filename'] ];
		};
		
		add_filter( 'pre_http_request', $fake_http, 10, 3 );
		$this->download->download_file( 'same.css', 'css', 'https://cdn.example.net/css/same.css' );
		remove_filter( 'pre_http_request', $fake_http );
		
		$local    = content_url( GDPRESS_CACHE_DIR . '/css/cdn.example.net' );
		$contents = file_get_contents( GDPRESS_CACHE_ABSPATH . '/css/cdn.example.net/css/same.css' );
		
		$this->assertStringContainsString( 'url(https://cdn.example.net/same/font.php.woff2)', $contents );
		$this->assertStringContainsString( "url($local/same/font.woff2)", $contents );
		$this->assertNotContains( 'https://cdn.example.net/same/font.php.woff2', $requested );
	}
}
