<?php
/**
 * Tests for Voter model: is_local_ip(), get_user_id(), get_user_ip().
 *
 * @package wpRigel\Pollify\Tests\Unit\Model
 */

namespace wpRigel\Pollify\Tests\Unit\Model;

use Brain\Monkey\Functions;
use wpRigel\Pollify\Model\Voter;
use wpRigel\Pollify\Tests\Unit\AbstractTestCase;

class VoterTest extends AbstractTestCase {

	private function make_voter( bool $logged_in = false, int $user_id = 0, string $remote_addr = '127.0.0.1' ): Voter {
		$_SERVER['REMOTE_ADDR']     = $remote_addr;
		$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
		unset( $_SERVER['HTTP_CLIENT_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'] );

		Functions\when( 'is_user_logged_in' )->justReturn( $logged_in );
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'sanitize_text_field' )->returnArg();

		return new Voter();
	}

	// -----------------------------------------------------------------------
	// is_local_ip()
	// -----------------------------------------------------------------------

	public function test_is_local_ip_returns_true_for_ipv4_localhost(): void {
		$voter = $this->make_voter();
		$this->assertTrue( $voter->is_local_ip( '127.0.0.1' ) );
	}

	public function test_is_local_ip_returns_true_for_ipv6_localhost(): void {
		$voter = $this->make_voter();
		$this->assertTrue( $voter->is_local_ip( '::1' ) );
	}

	public function test_is_local_ip_returns_true_for_class_a_private(): void {
		$voter = $this->make_voter();
		$this->assertTrue( $voter->is_local_ip( '10.0.0.1' ) );
		$this->assertTrue( $voter->is_local_ip( '10.255.255.255' ) );
	}

	public function test_is_local_ip_returns_true_for_class_c_private(): void {
		$voter = $this->make_voter();
		$this->assertTrue( $voter->is_local_ip( '192.168.1.100' ) );
	}

	public function test_is_local_ip_returns_false_for_public_ip(): void {
		$voter = $this->make_voter();
		$this->assertFalse( $voter->is_local_ip( '8.8.8.8' ) );
		$this->assertFalse( $voter->is_local_ip( '203.0.113.1' ) );
	}

	// -----------------------------------------------------------------------
	// get_user_id()
	// -----------------------------------------------------------------------

	public function test_get_user_id_returns_zero_when_not_logged_in(): void {
		$voter = $this->make_voter( logged_in: false, user_id: 0 );
		$this->assertSame( 0, $voter->get_user_id() );
	}

	public function test_get_user_id_returns_id_when_logged_in(): void {
		$voter = $this->make_voter( logged_in: true, user_id: 42 );
		$this->assertSame( 42, $voter->get_user_id() );
	}

	// -----------------------------------------------------------------------
	// get_user_ip()
	// -----------------------------------------------------------------------

	public function test_get_user_ip_returns_remote_addr(): void {
		$voter = $this->make_voter( remote_addr: '203.0.113.5' );
		$this->assertSame( '203.0.113.5', $voter->get_user_ip() );
	}

	public function test_get_user_ip_falls_back_to_localhost_for_invalid_ip(): void {
		$voter = $this->make_voter( remote_addr: 'not-an-ip' );
		$this->assertSame( '127.0.0.1', $voter->get_user_ip() );
	}

	public function test_get_user_ip_ignores_http_client_ip_by_default(): void {
		$_SERVER['HTTP_CLIENT_IP']  = '203.0.113.10';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.5';
		$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'sanitize_text_field' )->returnArg();

		$voter = new Voter();
		$this->assertSame( '203.0.113.5', $voter->get_user_ip() );

		unset( $_SERVER['HTTP_CLIENT_IP'] );
	}

	public function test_get_user_ip_uses_http_client_ip_when_proxy_trusted(): void {
		$_SERVER['HTTP_CLIENT_IP']  = '203.0.113.10';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.5';
		$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'apply_filters' )->justReturn( true );

		$voter = new Voter();
		$this->assertSame( '203.0.113.10', $voter->get_user_ip() );

		unset( $_SERVER['HTTP_CLIENT_IP'] );
	}

	// -----------------------------------------------------------------------
	// Cloudflare header
	// -----------------------------------------------------------------------

	/**
	 * @dataProvider provide_cloudflare_requests
	 */
	public function test_cloudflare_header_is_only_used_for_cloudflare_connections( string $remote_addr, ?string $forwarded_for, string $expected ): void {
		$voter                            = $this->make_voter( remote_addr: $remote_addr );
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '8.8.4.4';

		if ( null !== $forwarded_for ) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded_for;
		}

		$ip = $voter->get_user_ip();
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'] );

		$this->assertSame( $expected, $ip );
	}

	public static function provide_cloudflare_requests(): array {
		return [
			'fake header, direct visitor'            => [ '9.9.9.9', null, '9.9.9.9' ],
			'fake header and fake forwarded address' => [ '9.9.9.9', '172.70.1.1', '9.9.9.9' ],
			'Cloudflare IPv4'                        => [ '172.70.1.1', null, '8.8.4.4' ],
			'first address of a network'             => [ '104.16.0.0', null, '8.8.4.4' ],
			'last address of a network'              => [ '104.27.255.255', null, '8.8.4.4' ],
			'just outside a network'                 => [ '104.28.0.0', null, '104.28.0.0' ],
			'Cloudflare IPv6'                        => [ '2606:4700::1111', null, '8.8.4.4' ],
			'Cloudflare IPv6, /29 network'           => [ '2a06:98c7::1', null, '8.8.4.4' ],
			'outside the /29 network'                => [ '2a06:98c8::1', null, '2a06:98c8::1' ],
			'Cloudflare, then local proxy'           => [ '10.0.0.5', '1.1.1.1, 172.70.1.1', '8.8.4.4' ],
			'local proxy without Cloudflare'         => [ '10.0.0.5', '172.70.1.1, 9.9.9.9', '10.0.0.5' ],
			'local proxy without forwarded address'  => [ '10.0.0.5', null, '10.0.0.5' ],
		];
	}

	public function test_cloudflare_header_is_used_when_proxy_headers_are_trusted(): void {
		$voter                            = $this->make_voter( remote_addr: '9.9.9.9' );
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '8.8.4.4';
		Functions\when( 'apply_filters' )->justReturn( true );

		$ip = $voter->get_user_ip();
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );

		$this->assertSame( '8.8.4.4', $ip );
	}
}
