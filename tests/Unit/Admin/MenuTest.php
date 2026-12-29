<?php
/**
 * Tests for Menu: removing a poll block from post content.
 *
 * @package wpRigel\Pollify\Tests\Unit\Admin
 */

declare(strict_types=1);

namespace wpRigel\Pollify\Tests\Unit\Admin;

use Brain\Monkey\Functions;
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

	private function stub_screen( ?string $parent_base ): void {
		Functions\when( 'get_current_screen' )->justReturn( null === $parent_base ? null : (object) [ 'parent_base' => $parent_base ] );
		Functions\when( 'esc_url' )->returnArg();
	}

	public function test_footer_texts_are_shown_on_pollify_pages(): void {
		$this->stub_screen( 'pollify' );
		$menu = new Menu();

		$this->assertStringContainsString( 'https://wordpress.org/support/plugin/poll-creator/reviews/', $menu->footer_rating_text( 'WP' ) );
		$this->assertStringContainsString( 'https://wprigel.com/', $menu->footer_thanks_text( 'Version' ) );
	}

	public function test_footer_texts_stay_the_same_on_other_pages(): void {
		foreach ( [ 'edit', 'index', null ] as $parent_base ) {
			$this->stub_screen( $parent_base );
			$menu = new Menu();

			$this->assertSame( 'WP', $menu->footer_rating_text( 'WP' ) );
			$this->assertSame( 'Version', $menu->footer_thanks_text( 'Version' ) );
		}
	}

	public function test_save_screen_option_accepts_valid_polls_per_page(): void {
		$menu = new Menu();

		$this->assertSame( 25, $menu->save_screen_option( false, 'polls_per_page', '25' ) );
		$this->assertSame( 1, $menu->save_screen_option( false, 'polls_per_page', 1 ) );
		$this->assertSame( 999, $menu->save_screen_option( false, 'polls_per_page', 999 ) );
	}

	public function test_save_screen_option_rejects_invalid_values_and_ignores_other_options(): void {
		$menu = new Menu();

		$this->assertFalse( $menu->save_screen_option( false, 'polls_per_page', 0 ) );
		$this->assertFalse( $menu->save_screen_option( false, 'polls_per_page', -5 ) );
		$this->assertFalse( $menu->save_screen_option( false, 'polls_per_page', 1000 ) );
		$this->assertSame( 'keep', $menu->save_screen_option( 'keep', 'other_option', 25 ) );
	}
}
