<?php
/**
 * Polls rest route endpoint.
 *
 * @package wpRigel\Pollify
 */

declare(strict_types=1);

namespace wpRigel\Pollify\REST;

use WP_Error;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Controller;
use wpRigel\Pollify\FeedbackManager;
use wpRigel\Pollify\Model\Poll;

/**
 * PollsController class.
 *
 * @package wpRigel\Pollify\API
 */
class PollsController extends WP_REST_Controller {

	/**
	 * Namespace for the endpoint.
	 *
	 * @var string
	 */
	protected $namespace = 'pollify/v1';

	/**
	 * Base URL for endpoint.
	 *
	 * @var string
	 */
	protected $action = 'polls';

	/**
	 * Register Routes for custom request.
	 *
	 * Get challenge: '/wp-json/pollify/v1/polls'.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->action,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'args'                => $this->get_collection_params(),
					'permission_callback' => [ $this, 'can_list_polls' ],
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_item' ],
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
					'permission_callback' => [ $this, 'can_create_poll' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->action . '/(?P<client_id>[a-zA-Z0-9_-]+)/',
			[
				'args' => [
					'client_id' => [
						'description' => __( 'Client ID (UUID) for the poll.', 'poll-creator' ),
						'type'        => 'string',
					],
				],
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_item' ],
					'permission_callback' => [ $this, 'can_view_poll' ],
				],
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => [ $this, 'update_item' ],
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
					'permission_callback' => [ $this, 'can_update_poll' ],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_item' ],
					'permission_callback' => [ $this, 'can_manage_poll' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->action . '/(?P<client_id>[a-zA-Z0-9_-]+)/stats',
			[
				'args' => [
					'client_id' => [
						'description' => __( 'Client ID for the poll.', 'poll-creator' ),
						'type'        => 'string',
					],
				],
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_poll_stats' ],
					'permission_callback' => [ $this, 'can_view_poll' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->action . '/(?P<client_id>[a-zA-Z0-9_-]+)/permanent-delete',
			[
				'args' => [
					'client_id' => [
						'description' => __( 'Client ID for the poll.', 'poll-creator' ),
						'type'        => 'string',
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'permanent_delete' ],
					'permission_callback' => [ $this, 'can_manage_poll' ],
				],
			]
		);
	}

	/**
	 * Get the poll a request is about.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return object Poll object or WP_Error.
	 */
	private function get_requested_poll( $request ) {
		$client_id = $request->get_param( 'client_id' );

		if ( ! is_string( $client_id ) || '' === $client_id ) {
			return new WP_Error( 'invalid-client-id', __( 'Client id is not valid', 'poll-creator' ), [ 'status' => 400 ] );
		}

		return FeedbackManager::get_instance()->get( $client_id );
	}

	/**
	 * Check if the current user can list all polls.
	 *
	 * @return bool
	 */
	public function can_list_polls(): bool {
		return current_user_can( 'edit_others_posts' );
	}

	/**
	 * Check if the current user can read the requested poll.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return bool|WP_Error
	 */
	public function can_view_poll( $request ): bool|WP_Error {
		$poll = $this->get_requested_poll( $request );

		if ( is_wp_error( $poll ) ) {
			return 'invalid-client-id' === $poll->get_error_code() ? $poll : current_user_can( 'edit_others_posts' );
		}

		return pollify_user_can_view_poll( $poll );
	}

	/**
	 * Check if the current user can change or delete the requested poll.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return bool|WP_Error
	 */
	public function can_manage_poll( $request ): bool|WP_Error {
		$poll = $this->get_requested_poll( $request );

		if ( is_wp_error( $poll ) ) {
			return 'invalid-client-id' === $poll->get_error_code() ? $poll : current_user_can( 'edit_others_posts' );
		}

		return pollify_user_can_manage_poll( $poll );
	}

	/**
	 * Check if the current user can create the requested poll.
	 *
	 * Saving works by client ID, so a create request can also reach an existing poll.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return bool|WP_Error
	 */
	public function can_create_poll( $request ): bool|WP_Error {
		if ( ! $this->can_use_reference( $request ) ) {
			return false;
		}

		$poll = $this->get_requested_poll( $request );

		if ( ! is_wp_error( $poll ) ) {
			return pollify_user_can_manage_poll( $poll );
		}

		if ( 'invalid-client-id' === $poll->get_error_code() ) {
			return $poll;
		}

		// Without a post, only users who can edit the posts of others can manage the poll later.
		return is_numeric( $request->get_param( 'reference' ) ) || current_user_can( 'edit_others_posts' );
	}

	/**
	 * Check if the current user can update the requested poll.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return bool|WP_Error
	 */
	public function can_update_poll( $request ): bool|WP_Error {
		return $this->can_create_poll( $request );
	}

	/**
	 * Check if the current user can edit the post set as source of the poll.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return bool
	 */
	private function can_use_reference( $request ): bool {
		$reference = $request->get_param( 'reference' );

		if ( ! is_numeric( $reference ) ) {
			return current_user_can( 'edit_posts' );
		}

		return current_user_can( 'edit_post', (int) $reference );
	}

	/**
	 * Get data for challenge.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		// Get rest parameters.
		$params = $request->get_params();

		$data  = [];
		$polls = FeedbackManager::get_instance()->all( $params );

		foreach ( $polls as $poll ) {
			$poll_data = $poll->get_data();

			// Options are not loaded for lists. Leave them out instead of showing an empty list.
			unset( $poll_data['options'] );

			$item   = $this->prepare_item_for_response( $poll_data, $request );
			$data[] = $this->prepare_response_for_collection( $item );
		}

		$total    = (int) FeedbackManager::get_instance()->all( array_merge( $params, [ 'count' => true ] ) );
		$response = rest_ensure_response( $data );

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / max( 1, (int) $params['per_page'] ) ) );

		return $response;
	}

	/**
	 * Create a single item from the collection.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$args = $request->get_params();

		$poll = FeedbackManager::get_instance()->save( $args );

		if ( is_wp_error( $poll ) ) {
			return $poll;
		}

		return rest_ensure_response( $this->prepare_item_for_response( $poll->get_data(), $request ) );
	}

	/**
	 * Get a single item from the collection.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$poll = FeedbackManager::get_instance()->get( $request->get_param( 'client_id' ) );

		if ( is_wp_error( $poll ) ) {
			return $poll;
		}

		return rest_ensure_response( $this->prepare_item_for_response( $poll->get_data(), $request ) );
	}

	/**
	 * Update a single item from the collection.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		// Get rest parameters.
		$params = $request->get_params();
		$stored = FeedbackManager::get_instance()->get( $params['client_id'] );

		// Fields that are not sent keep their stored value.
		if ( ! is_wp_error( $stored ) ) {
			$fields = [ 'title', 'description', 'type', 'status', 'reference', 'options', 'settings' ];
			$params = array_merge( array_intersect_key( $stored->get_data(), array_flip( $fields ) ), $params );
		}

		$poll = FeedbackManager::get_instance()->save( $params );

		if ( is_wp_error( $poll ) ) {
			return $poll;
		}

		return rest_ensure_response( $this->prepare_item_for_response( $poll->get_data(), $request ) );
	}

	/**
	 * Delete a single item from the collection.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$poll = FeedbackManager::get_instance()->delete( $request->get_param( 'client_id' ) );

		if ( is_wp_error( $poll ) ) {
			return $poll;
		}

		return rest_ensure_response(
			[
				'success' => true,
				'message' => __( 'Poll deleted successfully', 'poll-creator' ),
			]
		);
	}

	/**
	 * Get poll stats for delete warning.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_poll_stats( $request ) {
		// Get rest parameters.
		$params = $request->get_params();

		$stats = FeedbackManager::get_instance()->get_poll_stats( $params['client_id'] );

		if ( is_wp_error( $stats ) ) {
			return $stats;
		}

		return rest_ensure_response( $stats );
	}

	/**
	 * Permanently delete a poll from trash.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function permanent_delete( $request ) {
		// Get rest parameters.
		$params = $request->get_params();

		// Delete the poll permanently.
		$deleted = FeedbackManager::get_instance()->delete( $params['client_id'] );

		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		return rest_ensure_response(
			[
				'success' => true,
				'message' => __( 'Poll permanently deleted', 'poll-creator' ),
			]
		);
	}

	/**
	 * Prepare data for response
	 *
	 * @param array           $data Object data.
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function prepare_item_for_response( $data, $request ) {
		if ( empty( $data['id'] ) ) {
			return new WP_Error( 'rest_invalid_id', __( 'Invalid resource id.', 'poll-creator' ), [ 'status' => 404 ] );
		}

		$response = rest_ensure_response( $data, $request );
		$response->add_links( $this->prepare_links( $data ) );

		return apply_filters( 'pollify_rest_prepare_poll_object', $response, $data, $request );
	}

	/**
	 * Prepare links for the request.
	 *
	 * @param Poll $data Object data.
	 *
	 * @return array Links for the given post.
	 */
	protected function prepare_links( $data ) {
		$links = [
			'self'       => [
				'href' => rest_url( sprintf( '/%s/%s/%s', $this->namespace, $this->action, $data['client_id'] ) ),
			],
			'collection' => [
				'href' => rest_url( sprintf( '/%s/%s', $this->namespace, $this->action ) ),
			],
		];

		return $links;
	}

	/**
	 * Get the query params for the list of polls.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		$params = parent::get_collection_params();

		unset( $params['context'] );

		$params['orderby'] = [
			'description' => __( 'Sort the list by this field.', 'poll-creator' ),
			'type'        => 'string',
			'enum'        => [ 'id', 'title', 'type', 'status', 'created_at', 'updated_at' ],
			'default'     => 'id',
		];
		$params['order']   = [
			'description' => __( 'Sort direction.', 'poll-creator' ),
			'type'        => 'string',
			'enum'        => [ 'ASC', 'DESC', 'asc', 'desc' ],
			'default'     => 'DESC',
		];
		$params['status']  = [
			'description' => __( 'Only show polls with this status. "all" shows everything except trash.', 'poll-creator' ),
			'type'        => 'string',
			'enum'        => [ 'all', 'publish', 'draft', 'schedule', 'trash' ],
			'default'     => 'publish',
		];
		$params['type']    = [
			'description' => __( 'Only show polls of this type.', 'poll-creator' ),
			'type'        => 'string',
		];

		return $params;
	}

	/**
	 * Item schema
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_item_schema() {
		$schema = [
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'poll',
			'type'       => 'object',
			'properties' => [
				'id'          => [
					'description' => __( 'Unique identifier for the object.', 'poll-creator' ),
					'type'        => 'integer',
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'client_id'   => [
					'required'    => true,
					'description' => __( 'Client ID (UUID) for the poll.', 'poll-creator' ),
					'type'        => 'string',
					'pattern'     => '^[a-fA-F0-9]{8}(-[a-fA-F0-9]{4}){4}[a-fA-F0-9]{8}$',
					'context'     => [ 'view', 'edit' ],
				],
				'title'       => [
					'description' => __( 'Poll title', 'poll-creator' ),
					'type'        => 'string',
					'context'     => [ 'view', 'edit' ],
				],
				'description' => [
					'description' => __( 'Poll description', 'poll-creator' ),
					'type'        => 'string',
					'context'     => [ 'view', 'edit' ],
				],
				'type'        => [
					'description' => __( 'The poll type.', 'poll-creator' ),
					'type'        => 'string',
					'context'     => [ 'view', 'edit' ],
					'default'     => 'poll',
				],
				'status'      => [
					'description' => __( 'Poll status', 'poll-creator' ),
					'type'        => 'string',
					'enum'        => [ 'draft', 'publish', 'schedule', 'trash' ],
					'context'     => [ 'view', 'edit' ],
					'default'     => 'publish',
				],
				'reference'   => [
					'description' => __( 'ID of the post that holds the poll.', 'poll-creator' ),
					'type'        => [ 'string', 'integer' ],
					'context'     => [ 'view', 'edit' ],
				],
				'options'     => [
					'description' => __( 'Poll options', 'poll-creator' ),
					'type'        => 'array',
					'items'       => [
						'type'       => 'object',
						'properties' => [
							'option_id' => [
								'type'     => 'string',
								'required' => true,
							],
							'type'      => [
								'type'     => 'string',
								'required' => true,
							],
							'option'    => [
								'type'     => [ 'string', 'number' ],
								'required' => true,
							],
						],
					],
					'context'     => [ 'view', 'edit' ],
				],
				'settings'    => [
					'description' => __( 'Poll settings', 'poll-creator' ),
					'type'        => [ 'object', 'null' ],
					'context'     => [ 'view', 'edit' ],
				],
				'response'    => [
					'description' => __( 'Number of saved votes. Only set in lists.', 'poll-creator' ),
					'type'        => 'integer',
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'created_at'  => [
					'description' => __( "The date the poll was created, in the site's timezone.", 'poll-creator' ),
					'type'        => 'string',
					'context'     => [ 'view', 'edit' ],
					'readonly'    => true,
				],
				'updated_at'  => [
					'description' => __( "The date the poll was last updated, in the site's timezone.", 'poll-creator' ),
					'type'        => 'string',
					'context'     => [ 'view', 'edit' ],
					'readonly'    => true,
				],
			],
		];

		return $this->add_additional_fields_schema( $schema );
	}
}
