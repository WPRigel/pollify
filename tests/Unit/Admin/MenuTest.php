<?php
/**
 * Tests for Menu: removing a poll block from post content.
 *
 * @package wpRigel\Pollify\Tests\Unit\Admin
 */

declare(strict_types=1);

namespace wpRigel\Pollify\Tests\Unit\Admin;

use wpRigel\Pollify\Admin\Menu;
use wpRigel\Pollify\Tests\Unit\AbstractTestCase;

class MenuTest extends AbstractTestCase {

	private function block( string $name, array $attrs = [], array $inner = [], array $content = [] ): array {
		return [
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $inner,
			'innerContent' => $content,
		];
	}

	public function test_removing_a_nested_poll_keeps_inner_content_in_sync(): void {
		$poll      = $this->block( 'pollify/poll', [ 'pollClientId' => 'remove' ] );
		$keep      = $this->block( 'pollify/poll', [ 'pollClientId' => 'keep' ] );
		$paragraph = $this->block( 'core/paragraph', [], [], [ '<p>Text</p>' ] );
		$group     = $this->block( 'core/group', [], [ $keep, $poll, $paragraph ], [ '<div>', null, '-', null, '-', null, '</div>' ] );
		$columns   = $this->block( 'core/columns', [], [ $group ], [ '<section>', null, '</section>' ] );
		$changed   = false;

		$result = ( new Menu() )->pollify_filter_blocks_recursive( [ $columns, $poll ], 'remove', $changed );

		$this->assertTrue( $changed );
		$this->assertCount( 1, $result );

		$inner = $result[0]['innerBlocks'][0];
		$this->assertSame( [ $keep, $paragraph ], $inner['innerBlocks'] );
		$this->assertSame( [ '<div>', null, '-', '-', null, '</div>' ], $inner['innerContent'] );
	}

	public function test_blocks_stay_the_same_when_the_poll_is_not_found(): void {
		$group   = $this->block( 'core/group', [], [ $this->block( 'core/paragraph' ) ], [ '<div>', null, '</div>' ] );
		$changed = false;

		$this->assertSame( [ $group ], ( new Menu() )->pollify_filter_blocks_recursive( [ $group ], 'missing', $changed ) );
		$this->assertFalse( $changed );
	}
}
