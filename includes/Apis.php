<?php
/**
 * Main plugin class.
 *
 * @package wpRigel\Pollify
 * @since 1.0.0
 */

declare(strict_types=1);

namespace wpRigel\Pollify;

use wpRigel\Pollify\Traits\Singleton;

/**
 * Class Api.
 */
class Apis {

	use Singleton;

	/**
	 * Load class hooks
	 *
	 * @return void
	 */
	public function __construct() {

		$this->setup_hooks();
	}

	/**
	 * Load all hooks.
	 *
	 * @return void
	 */
	public function setup_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ], 10 );

		// Core checks the REST nonce at priority 100.
		add_filter( 'rest_authentication_errors', [ $this, 'allow_guests_with_expired_nonce' ], 101 );
	}

	/**
	 * Let guests vote from a page that was cached longer than the REST nonce is valid.
	 *
	 * WordPress adds a REST nonce to every page, also for guests, and refuses requests with an
	 * expired one. Without any nonce the same request is handled as a guest request, so do that
	 * here as well. The vote itself is still protected by its own nonce.
	 *
	 * Logged-in users keep the error, because their browser uses it to get a fresh nonce.
	 *
	 * @param \WP_Error|null|true $result Authentication result so far.
	 *
	 * @return \WP_Error|null|true
	 */
	public function allow_guests_with_expired_nonce( $result ) {
		if ( ! is_wp_error( $result ) || 'rest_cookie_invalid_nonce' !== $result->get_error_code() || is_user_logged_in() ) {
			return $result;
		}

		$route = (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' );

		return preg_match( '#^/pollify/v1/(vote/[^/]+|nonce)/?$#', $route ) ? true : $result;
	}

	/**
	 * Register all classes for load rest routes
	 *
	 * @return array
	 */
	public function map_classes(): array {
		return [
			\wpRigel\Pollify\REST\PollsController::class,
			\wpRigel\Pollify\REST\VotesController::class,
		];
	}

	/**
	 * Register all rest routes.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		foreach ( $this->map_classes() as $class ) {
			if ( class_exists( $class ) ) {
				$class_instance = new $class();

				if ( method_exists( $class_instance, 'register_routes' ) ) {
					$class_instance->register_routes();
				}
			}
		}

		/**
		 * Do other stuffs during rest api int.
		 */
		do_action( 'pollify_rest_api_init' );
	}
}
