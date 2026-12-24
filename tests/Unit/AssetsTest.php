<?php
/**
 * Tests for asset versions.
 *
 * @package wpRigel\Pollify\Tests\Unit
 */
declare(strict_types=1);

namespace wpRigel\Pollify\Tests\Unit;

use Brain\Monkey\Functions;
use wpRigel\Pollify\Assets;
use wpRigel\Pollify\Tests\Unit\AbstractTestCase;

class AssetsTest extends AbstractTestCase {

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_registered_styles_use_their_own_file_versions(): void {
		$root = tempnam( sys_get_temp_dir(), 'pollify-assets-' );
		unlink( $root );
		mkdir( $root, 0700 );
		mkdir( $root . '/build' );
		mkdir( $root . '/libs' );
		$admin = $root . '/build/admin.css';
		$flags = $root . '/libs/flag-icon.css';
		touch( $admin, 1700000000 );
		touch( $flags, 1700000010 );

		define( 'POLLIFY_ASSET_PATH', $root );
		define( 'POLLIFY_ASSET_BUILD_PATH', $root . '/build' );
		define( 'POLLIFY_ASSET_URL', 'https://example.test/assets' );

		$registered = [];
		Functions\when( 'wp_register_style' )->alias(
			function ( $handle, $src, $deps, $ver, $media ) use ( &$registered ) {
				$registered[ $handle ] = [ $src, $deps, $ver, $media ];
				return true;
			}
		);

		try {
			$assets = new Assets();
			$assets->register_style( 'pollify-admin', 'build/admin.css' );
			$assets->register_style( 'pollify-flag-icons', 'libs/flag-icon.css' );

			$this->assertIsInt( filemtime( $admin ) );
			$this->assertIsInt( filemtime( $flags ) );
			$this->assertNotSame( filemtime( $admin ), filemtime( $flags ) );
			$this->assertSame(
				[
					'pollify-admin'      => [ 'https://example.test/assets/build/admin.css', [], filemtime( $admin ), 'all' ],
					'pollify-flag-icons' => [ 'https://example.test/assets/libs/flag-icon.css', [], filemtime( $flags ), 'all' ],
				],
				$registered
			);
			$this->assertSame( 'custom-version', $assets->get_file_version( 'build/admin.css', 'custom-version' ) );
			$this->assertFalse( $assets->get_file_version( 'missing.css' ) );
		} finally {
			unlink( $admin );
			unlink( $flags );
			rmdir( $root . '/build' );
			rmdir( $root . '/libs' );
			rmdir( $root );
		}
	}
}
