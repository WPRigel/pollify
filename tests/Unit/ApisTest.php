<?php
/**
 * Tests for Apis: guests with an expired REST nonce.
 *
 * @package wpRigel\Pollify\Tests\Unit
 */

declare(strict_types=1);

namespace wpRigel\Pollify\Tests\Unit;

use Brain\Monkey\Functions;
use WP_Error;
use wpRigel\Pollify\Apis;

class ApisTest extends AbstractTestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wp'] );
		parent::tearDown();
	}

	private function check( mixed $result, string $route, bool $logged_in = false ): mixed {
		Functions\when( 'is_user_logged_in' )->justReturn( $logged_in );
		$GLOBALS['wp'] = (object) [ 'query_vars' => [ 'rest_route' => $route ] ];

		return ( new Apis() )->allow_guests_with_expired_nonce( $result );
	}

	public function test_guest_with_expired_nonce_can_reach_the_vote_routes(): void {
		$error = new WP_Error( 'rest_cookie_invalid_nonce' );

		$this->assertTrue( $this->check( $error, '/pollify/v1/vote/aaaabbbb-cccc-dddd-eeee-ffffaaaabbbb' ) );
		$this->assertTrue( $this->check( $error, '/pollify/v1/nonce' ) );
	}

	public function test_expired_nonce_error_stays_in_all_other_cases(): void {
		$error = new WP_Error( 'rest_cookie_invalid_nonce' );

		$this->assertSame( $error, $this->check( $error, '/pollify/v1/vote/abc', true ), 'Logged-in user' );
		$this->assertSame( $error, $this->check( $error, '/pollify/v1/polls' ), 'Other Pollify route' );
		$this->assertSame( $error, $this->check( $error, '/wp/v2/posts' ), 'Core route' );
		$this->assertSame( $error, $this->check( $error, '/x/pollify/v1/nonce' ), 'Route that only contains the path' );

		$other = new WP_Error( 'something_else' );
		$this->assertSame( $other, $this->check( $other, '/pollify/v1/nonce' ), 'Other error' );
		$this->assertNull( $this->check( null, '/pollify/v1/nonce' ), 'No error' );
	}
}
