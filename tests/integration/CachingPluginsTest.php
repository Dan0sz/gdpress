<?php
/**
 * Integration tests for flushing page caches through WordPress hooks.
 *
 * @package GDPRess
 */

namespace GDPRess\Tests\Integration;

use GDPRess\Compatibility\CachingPlugins;
use GDPRess\Tests\TestCase;

class CachingPluginsTest extends TestCase {
	public function test_extension_hook_runs_after_flyingpress_purge() {
		$calls = [];
		$purge = static function () use ( &$calls ) {
			$calls[] = 'flyingpress';
		};
		$extra = static function () use ( &$calls ) {
			$calls[] = 'extension';
		};

		add_action( 'flying_press_purge_all', $purge );
		add_action( 'gdpress_flush_page_caches', $extra );

		try {
			CachingPlugins::flush();

			$this->assertSame( [ 'flyingpress', 'extension' ], $calls );
		} finally {
			remove_action( 'flying_press_purge_all', $purge );
			remove_action( 'gdpress_flush_page_caches', $extra );
		}
	}

	public function test_extension_hook_still_runs_without_flyingpress() {
		$purges   = did_action( 'flying_press_purge_all' );
		$flushes = did_action( 'gdpress_flush_page_caches' );

		CachingPlugins::flush();

		$this->assertSame( $purges, did_action( 'flying_press_purge_all' ) );
		$this->assertSame( $flushes + 1, did_action( 'gdpress_flush_page_caches' ) );
	}
}
