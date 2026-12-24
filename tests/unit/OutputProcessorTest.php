<?php
/**
 * Unit tests for asset tag parsing.
 *
 * @package GDPRess
 */

namespace GDPRess\Tests\Unit;

use GDPRess\OutputProcessor;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class OutputProcessorTest extends TestCase {
	/**
	 * @covers \GDPRess\OutputProcessor::is_stylesheet
	 * @dataProvider stylesheet_provider
	 */
	public function test_stylesheet_detection( $tag, $expected ) {
		$this->assertSame( $expected, $this->call_parser( 'is_stylesheet', $tag ) );
	}

	public static function stylesheet_provider() {
		return [
			'case and whitespace in rel tokens' => [ "<LINK REL='alternate\tStyleSheet' href='/print.css'>", true ],
			'unquoted async stylesheet'         => [ '<link AS=STYLE HREF=/app.css REL=PRELOAD>', true ],
			'font preload'                      => [ '<link rel=preload as=font href=/app.woff2>', false ],
			'untyped preload'                   => [ '<link rel=preload href=/app.css>', false ],
			'rel token must match exactly'      => [ '<link rel=example-stylesheet href=/app.css>', false ],
			'first rel wins'                    => [ '<link rel=icon REL=stylesheet href=/app.css>', false ],
		];
	}

	/**
	 * @covers \GDPRess\OutputProcessor::get_url_attribute
	 * @dataProvider script_source_provider
	 */
	public function test_script_source_selection( $tag, $expected ) {
		$this->assertSame( $expected, $this->call_parser( 'get_url_attribute', $tag, 'src' ) );
	}

	public static function script_source_provider() {
		return [
			'real source beats earlier delayed source' => [ '<script data-src=/old.js SRC=/app.js>', '/app.js' ],
			'first duplicate wins'                    => [ '<script src=/first.js SRC=/second.js>', '/first.js' ],
			'first empty source wins'                 => [ "<script src='' src=/later.js data-src=/delayed.js>", '' ],
			'plugin delay attribute'                  => [ '<script data-rocket-src=/app.js>', '/app.js' ],
			'source set is not a source'              => [ '<script data-srcset=/app.js>', '' ],
			'query retains original encoding'         => [ '<script src="/app.js?v=1&amp;lang=en">', '/app.js?v=1&amp;lang=en' ],
			'unquoted source keeps its query'         => [ '<script src=https://cdn.example.net/load?f=app.js&v=2 async>', 'https://cdn.example.net/load?f=app.js&v=2' ],
			'unquoted source ends at the tag'         => [ '<script src=/app.js?v=1>', '/app.js?v=1' ],
			'unquoted source keeps a final slash'     => [ '<script src=/load.js?path=one/>', '/load.js?path=one/' ],
			'self-closing slash after quoted source'  => [ '<script src="/app.js"/>', '/app.js' ],
			'self-closing slash after whitespace'     => [ '<script src=/app.js />', '/app.js' ],
		];
	}

	/**
	 * @covers \GDPRess\OutputProcessor::get_tags
	 * @dataProvider unclosed_markup_provider
	 */
	public function test_unclosed_markup_consumes_the_rest_of_the_document( $html, $opening_tags ) {
		$this->assertSame( $opening_tags, $this->call_parser( 'get_tags', $html ) );
	}

	public static function unclosed_markup_provider() {
		return [
			'comment' => [ '<head><!-- <link rel="stylesheet" href="/app.css">', [ [ 'head', '<head>' ] ] ],
			'title'   => [ '<title>Example <link rel="stylesheet" href="/app.css">', [ [ 'title', '<title>' ] ] ],
		];
	}

	private function call_parser( $name, ...$args ) {
		$class  = new ReflectionClass( OutputProcessor::class );
		$method = $class->getMethod( $name );

		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		return $method->invoke( $class->newInstanceWithoutConstructor(), ...$args );
	}
}
