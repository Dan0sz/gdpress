<?php
/**
 * Integration tests for GDPRess\Admin\Notice
 *
 * @package GDPRess
 * @author  Daan van den Bergh
 */

namespace GDPRess\Tests\Integration;

use GDPRess\Admin\Notice;
use GDPRess\Tests\TestCase;

class NoticeTest extends TestCase {
	/**
	 * When no notices are queued, get_transient() returns false. Adding the first notice used to write to
	 * that false, which is deprecated since PHP 8.1 and ended up in debug.log after every scan or flush.
	 *
	 * @covers \GDPRess\Admin\Notice::set_notice
	 */
	public function test_first_notice_is_set_without_deprecation() {
		delete_transient( Notice::GDPRESS_ADMIN_NOTICE_TRANSIENT );
		
		set_error_handler(
			function ( $errno, $errstr ) {
				throw new \ErrorException( $errstr, 0, $errno );
			},
			E_DEPRECATED
		);
		
		try {
			Notice::set_notice( 'Cache cleared.' );
		} finally {
			restore_error_handler();
		}
		
		$this->assertSame( [ 'all' => [ 'success' => [ '' => 'Cache cleared.' ] ] ], get_transient( Notice::GDPRESS_ADMIN_NOTICE_TRANSIENT ) );
	}
}
