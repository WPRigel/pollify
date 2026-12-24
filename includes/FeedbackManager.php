<?php
/**
 * Main plugin class.
 *
 * @package wpRigel\Pollify
 * @since 1.0.0
 */

declare(strict_types=1);

namespace wpRigel\Pollify;

use WP_Error;
use wpRigel\Pollify\Model\Poll;
use wpRigel\Pollify\Traits\Singleton;

/**
 * Class FeedbackManager.
 *
 * Handle all poll CRUD operation in one class.
 */
class FeedbackManager {
	use Singleton;

	/**
	 * Poll table name.
	 *
	 * @var string
	 */
	private string $poll_table_name = 'pollify_poll';

	/**
	 * Table name.
	 *
	 * @var string
	 */
	private string $poll_option_table_name = 'pollify_poll_options';

	/**
	 * Get all polls.
	 *
	 * @param array $args Poll arguments.
	 *
	 * @return array|WP_Error
	 */
	public function all( $args = [] ) {
		global $wpdb;

		$default = [
			'per_page' => '10',
			'page'     => 1,
			'status'   => 'publish',
			'orderby'  => 'id',
			'order'    => 'DESC',
		];

		$table_name = $wpdb->prefix . $this->poll_table_name;

		// @TODO::Need to handle those args for querying data.
		$args = wp_parse_args( $args, $default );

		// Create some where condition regarding status, type, search etc.
		$where = $wpdb->prepare( 'WHERE 1=%d', 1 );

		// If status is set then add where condition for status.
		if ( ! empty( $args['status'] ) && 'all' !== $args['status'] ) {
			$where .= $wpdb->prepare( ' AND status = %s', $args['status'] );
		} elseif ( 'all' === $args['status'] ) {
			// Exclude trash from 'all' status.
			$where .= $wpdb->prepare( ' AND status != %s', 'trash' );
		}

		// If type is set then add where condition for type.
		if ( ! empty( $args['type'] ) && 'all' !== $args['type'] ) {
			$where .= $wpdb->prepare( ' AND type = %s', $args['type'] );
		} elseif ( empty( $args['type'] ) ) {
			// No type filter: restrict to registered types so count matches displayed rows.
			$registered_types = array_keys( apply_filters( 'pollify_map_feedback_classes', [ 'poll' => true ], null ) );
			$placeholders     = implode( ', ', array_fill( 0, count( $registered_types ), '%s' ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$where .= $wpdb->prepare( " AND type IN ($placeholders)", ...$registered_types );
		}

		// If author is set then only return polls inside posts of that author.
		if ( ! empty( $args['author'] ) ) {
			$where .= $wpdb->prepare( ' AND poll.reference IN ( SELECT ID FROM %i WHERE post_author = %d )', $wpdb->posts, $args['author'] );
		}

		// If search is set then add where condition for search.
		if ( ! empty( $args['search'] ) ) {
			$where .= $wpdb->prepare( ' AND poll.title LIKE %s', '%' . $wpdb->esc_like( $args['search'] ) . '%' );
		}

		// Set the pagination data.
		$per_page = intval( $args['per_page'] );
		$page     = intval( $args['page'] );
		$offset   = ( $page - 1 ) * $per_page;

		// Set pagination in query.
		$limit = $wpdb->prepare( 'LIMIT %d, %d', $offset, $per_page );

		// Join with wp_pollify_vote table and get the total count of votes related to client id.
		$join = $wpdb->prepare( 'LEFT JOIN %i AS vote ON vote.client_id = poll.client_id', $wpdb->prefix . 'pollify_vote' );

		// Apply WHERE/JOIN filters before both count and list queries so they stay consistent.
		$where = apply_filters( 'pollify_all_polls_where_sql', $where, $args );
		$join  = apply_filters( 'pollify_all_polls_join_sql', $join, $args );

		// If we pass count parament true in args then just count the polls and return the count.
		if ( ! empty( $args['count'] ) && $args['count'] ) {
			// Implement cache for poll data.
			$cache_key_count = 'polls_count_' . md5( maybe_serialize( $args ) );
			$count           = wp_cache_get( $cache_key_count, 'pollify_poll_cache' );

			if ( false === $count ) {
				$count = $wpdb->get_var(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						"SELECT COUNT(poll.id) FROM %i as poll {$where}",
						$table_name
					)
				);

				wp_cache_set( $cache_key_count, $count, 'pollify_poll_cache', 15 * MINUTE_IN_SECONDS );
			}

			return intval( $count );
		}

		$select = apply_filters(
			'pollify_all_polls_select_sql',
			'poll.*, COUNT(vote.id) as response',
			$args
		);

		// Implement orderby clause sanitization.
		$order_by = sanitize_sql_orderby( "{$args['orderby']} {$args['order']}" );

		$cache_key = 'polls_' . md5( maybe_serialize( $args ) );

		$polls = wp_cache_get( $cache_key, 'pollify_poll_cache' );

		if ( false === $polls ) {
			// Get all polls from database.
			$polls = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT {$select} FROM %i AS poll {$join} {$where} GROUP BY poll.id ORDER BY {$order_by} {$limit}",
					$table_name
				),
				ARRAY_A
			);

			// Filter each $poll and return only settings as an array by json decoding.
			$polls = array_filter(
				array_map(
					function ( $poll ) {
						$feedback = ( new FeedbackFactory( $poll ) )->get();
						return ! is_wp_error( $feedback ) ? $feedback : null;
					},
					$polls
				)
			);

			wp_cache_set( $cache_key, $polls, 'pollify_poll_cache', 15 * MINUTE_IN_SECONDS );
		}

		return $polls;
	}

	/**
	 * Create or update poll data depeneing on ID.
	 *
	 * @param array $args Poll arguments.
	 *
	 * @return array|WP_Error
	 */
	public function save( $args ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			[
				'id'          => 0,
				'client_id'   => '',
				'title'       => '',
				'description' => '',
				'type'        => 'poll',
				'status'      => 'publish',
				'reference'   => null,
				'options'     => [],
				'created_at'  => current_time( 'mysql' ),
				'updated_at'  => current_time( 'mysql' ),
				'settings'    => null,
			]
		);

		// Checking title, type and status is empty or not. If empty return WP_Error.
		foreach ( $args as $key => $value ) {
			$skip_fields = [ 'id', 'title', 'description', 'client_id', 'reference', 'options', 'settings' ];

			if ( empty( $value ) && ! in_array( $key, $skip_fields, true ) ) {
				return new WP_Error(
					'empty-data',
					wp_sprintf(
						/* translators: %s: Field name */
						__( 'Error: %s cannot be left empty. Please fill the required information', 'poll-creator' ),
						$key
					),
					[ 'status' => 400 ]
				);
			}
		}

		// Handle the poll options.
		// - id.
		// - option_id: random_string.
		// - type: text|image.
		// - option: Text|Image object(id/url).

		// This text is printed as HTML on the frontend and in the admin. Clean it here,
		// so every way to save a poll (blocks, REST API, Pro) is covered.
		$args['title']       = wp_kses_post( is_scalar( $args['title'] ) ? (string) $args['title'] : '' );
		$args['description'] = wp_kses_post( is_scalar( $args['description'] ) ? (string) $args['description'] : '' );

		$args['options'] = array_filter(
			array_map(
				function ( $option ) {
					if ( is_array( $option ) && isset( $option['option'] ) ) {
						$option['option'] = is_scalar( $option['option'] ) ? wp_kses_post( (string) $option['option'] ) : '';
					}

					return $option;
				},
				(array) ( $args['options'] ?? [] )
			),
			function ( $option ) {
				return ! empty( $option['option'] );
			}
		);

		foreach ( $args['options'] ?? [] as $option ) {
			// Checking if options is array of array or not. If yes then.
			if ( is_array( $option ) ) {
				if ( ( ! array_key_exists( 'option', $option ) || ! array_key_exists( 'type', $option ) ) ) {
					return new WP_Error( 'not-formatted-options', __( 'Options must contain type and option value', 'poll-creator' ), [ 'status' => 400 ] );
				}
			} elseif ( ( ! array_key_exists( 'option', $args['options'] ) || ! array_key_exists( 'type', $args['options'] ) ) ) {
					return new WP_Error( 'not-formatted-options', __( 'Options must contain type and option value', 'poll-creator' ), [ 'status' => 400 ] );
			}
		}

		// Now all set. If we have valid poll ID then update the poll data. Otherwise create a new poll.
		if ( ! preg_match( '/^[a-f\d]{8}(-[a-f\d]{4}){4}[a-f\d]{8}$/i', $args['client_id'] ) ) {
			return new WP_Error( 'invalid-client-id', __( 'Client id is not valid', 'poll-creator' ), [ 'status' => 400 ] );
		}

		// Get poll data using client_id.
		$poll = $this->get( $args['client_id'] );

		// A poll that belongs to another post can only be moved by users who have access to it.
		if (
			! is_wp_error( $poll )
			&& is_numeric( $args['reference'] )
			&& pollify_get_poll_post_id( $poll ) !== (int) $args['reference']
			&& ! pollify_can_move_poll_to_post( $poll, (int) $args['reference'] )
		) {
			return new WP_Error( 'poll-not-allowed', __( 'You are not allowed to change this poll.', 'poll-creator' ), [ 'status' => 403 ] );
		}

		// The poll exists, but its type is not registered (for example when Pro is not active).
		if ( is_wp_error( $poll ) && 'not-found' !== $poll->get_error_code() ) {
			return $poll;
		}

		// Check if client_id is avilable and valid uuid using regex or not.
		if ( ! is_wp_error( $poll ) ) {

			$updated = $wpdb->update(
				$wpdb->prefix . $this->poll_table_name,
				[
					'title'       => $args['title'],
					'description' => $args['description'],
					'type'        => $args['type'],
					'status'      => $args['status'],
					'reference'   => $args['reference'],
					'updated_at'  => current_time( 'mysql' ),
					'settings'    => $args['settings'],
				],
				[
					'client_id' => $args['client_id'],
					'id'        => $poll->get_id(),
				],
				[
					'%s',
					'%s',
					'%s',
					'%s',
					'%s',
					'%s',
					'%s',
				],
				[ '%s' ]
			);

			if ( false === $updated ) {
				return new WP_Error( 'update-failed', __( 'Poll not updated successfully', 'poll-creator' ), [ 'status' => 422 ] );
			}

			$option_saved = $this->save_options( intval( $poll->get_id() ), $args['options'] );

			// If option not saved then return WP_Error.
			if ( is_wp_error( $option_saved ) ) {
				return $option_saved;
			}
		} else {
			// If poll ID is empty then create a new poll.
			$inserted = $wpdb->insert(
				$wpdb->prefix . $this->poll_table_name,
				[
					'client_id'   => $args['client_id'],
					'title'       => $args['title'],
					'description' => $args['description'],
					'type'        => $args['type'],
					'status'      => $args['status'],
					'reference'   => $args['reference'],
					'created_at'  => current_time( 'mysql' ),
					'updated_at'  => current_time( 'mysql' ),
					'settings'    => $args['settings'],
				],
				[ '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
			);

			if ( ! $inserted ) {
				return new WP_Error( 'insert-failed', __( 'Poll not created successfully', 'poll-creator' ), [ 'status' => 422 ] );
			}

			$args['id'] = $wpdb->insert_id;

			$option_saved = $this->save_options( intval( $args['id'] ), $args['options'] );

			// If option not saved then return WP_Error.
			if ( is_wp_error( $option_saved ) ) {
				return $option_saved;
			}
		}

		// Delete the cache after updating or inserting the exisitng or new poll.
		if ( wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'pollify_poll_cache' );
		}

		return $this->get( $args['client_id'] );
	}

	/**
	 * Get a Poll.
	 *
	 * @param int $client_id Poll client ID.
	 *
	 * @return Poll|WP_Error
	 */
	public function get( $client_id ) {
		global $wpdb;

		// Get poll data from cache if has any.
		$cache_key = 'poll_' . $client_id;

		$poll = wp_cache_get( $cache_key, 'pollify_poll_cache' );

		if ( false === $poll ) {
			$poll = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE client_id = %s',
					$wpdb->prefix . $this->poll_table_name,
					$client_id,
				),
				ARRAY_A
			);

			if ( ! $poll ) {
				return new WP_Error( 'not-found', __( 'Poll not found', 'poll-creator' ), [ 'status' => 404 ] );
			}

			$poll_options = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT `id`,`option_id`,`type`,`option` FROM %i WHERE poll_id = %d',
					$wpdb->prefix . 'pollify_poll_options',
					intval( $poll['id'] )
				),
				ARRAY_A
			);

			$poll['options'] = $poll_options;

			wp_cache_set( $cache_key, $poll, 'pollify_poll_cache', 15 * MINUTE_IN_SECONDS );
		}

		return ( new FeedbackFactory( $poll ) )->get();
	}

	/**
	 * Move poll to trash.
	 *
	 * @param string $client_id Poll client ID.
	 *
	 * @return bool|WP_Error
	 */
	public function trash( $client_id ) {
		global $wpdb;

		// Get poll to verify it exists.
		$poll = $this->get( $client_id );

		if ( is_wp_error( $poll ) ) {
			return $poll;
		}

		if ( is_user_logged_in() && ! pollify_user_can_manage_poll( $poll ) ) {
			return new WP_Error( 'poll-not-allowed', __( 'You are not allowed to change this poll.', 'poll-creator' ), [ 'status' => 403 ] );
		}

		// Update status to trash.
		$updated = $wpdb->update(
			$wpdb->prefix . $this->poll_table_name,
			[
				'status'     => 'trash',
				'updated_at' => current_time( 'mysql' ),
			],
			[ 'client_id' => $client_id ],
			[ '%s', '%s' ],
			[ '%s' ]
		);

		if ( false === $updated ) {
			return new WP_Error( 'trash-failed', __( 'Poll not moved to trash', 'poll-creator' ), [ 'status' => 422 ] );
		}

		if ( wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'pollify_poll_cache' );
		}

		return true;
	}

	/**
	 * Get poll statistics for delete warning.
	 *
	 * @param string $client_id Poll client ID.
	 *
	 * @return array|WP_Error
	 */
	public function get_poll_stats( $client_id ) {
		// Get poll to verify it exists.
		$poll = $this->get( $client_id );

		if ( is_wp_error( $poll ) ) {
			return $poll;
		}

		// Get vote counts.
		$total_votes = Votes::get_instance()->get_votes(
			[
				'client_id' => $client_id,
				'count'     => true,
			]
		);

		// Check if anonymous voting is enabled.
		$settings     = $poll->get_settings();
		$is_anonymous = ! empty( $settings['anonymousVoting'] );

		// Get unique voters count (distinct IPs or user IDs).
		global $wpdb;

		if ( $is_anonymous ) {
			// For anonymous polls, we can't track unique voters reliably.
			$unique_voters = null;
		} else {
			$unique_voters = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(DISTINCT CASE WHEN user_id > 0 THEN user_id ELSE user_ip END) FROM %i WHERE client_id = %s',
					$wpdb->prefix . 'pollify_vote',
					$client_id
				)
			);
		}

		return [
			'title'         => $poll->get_title(),
			'type'          => $poll->get_type(),
			'total_votes'   => (int) $total_votes,
			'unique_voters' => null !== $unique_voters ? (int) $unique_voters : null,
			'created_at'    => $poll->get_created_at(),
		];
	}

	/**
	 * Delete a Poll permanently.
	 *
	 * @param int $client_id Poll client ID.
	 *
	 * @return bool|WP_Error
	 */
	public function delete( $client_id ) {
		// Delete poll and poll options from their respective tables.
		global $wpdb;

		// Get poll id from poll client ID.
		$poll = $this->get( $client_id );

		if ( is_wp_error( $poll ) ) {
			return $poll;
		}

		$poll_id = $poll->get_id();

		// Delete all votes first.
		$wpdb->delete(
			$wpdb->prefix . 'pollify_vote',
			[ 'client_id' => $client_id ],
			[ '%s' ]
		);

		// Delete poll options.
		$deleted = $wpdb->delete(
			$wpdb->prefix . 'pollify_poll_options',
			[ 'poll_id' => $poll_id ],
			[ '%d' ]
		);

		if ( false === $deleted ) {
			return new WP_Error( 'deletion-failed', __( 'Poll not deleted successfully', 'poll-creator' ), [ 'status' => 422 ] );
		}

		// Delete poll.
		$deleted = $wpdb->delete(
			$wpdb->prefix . $this->poll_table_name,
			[ 'client_id' => $client_id ],
			[ '%s' ]
		);

		if ( false === $deleted ) {
			return new WP_Error( 'deletion-failed', __( 'Poll not deleted successfully', 'poll-creator' ), [ 'status' => 422 ] );
		}

		if ( wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'pollify_poll_cache' );
		}

		return true;
	}

	/**
	 * Save poll options.
	 *
	 * @param int   $poll_id Poll ID.
	 * @param array $options Poll options.
	 *
	 * @return array|WP_Error
	 */
	public function save_options( int $poll_id, array $options ) {
		global $wpdb;

		if ( empty( $poll_id ) ) {
			return new WP_Error( 'empty-poll-id', __( 'Poll ID cannot be empty', 'poll-creator' ), [ 'status' => 400 ] );
		}

		// Get all poll options using $poll_id.
		$poll_options = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT `id`,`option_id`,`type`,`option` FROM %i WHERE poll_id = %d',
				$wpdb->prefix . 'pollify_poll_options',
				$poll_id
			),
			ARRAY_A
		);

		// Find those options which are not in $options array.
		$deleted_options = array_diff( array_column( $poll_options, 'option_id' ), array_column( $options, 'option_id' ) );

		// Delete those options if has any in a single query.
		if ( count( $deleted_options ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $deleted_options ), '%s' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM %i WHERE poll_id = %d AND option_id IN ($placeholders)",
					$wpdb->prefix . 'pollify_poll_options',
					$poll_id,
					...$deleted_options
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		// Filter those array from $options where id key is not set or id is 0 or null.
		$new_options = array_filter(
			$options,
			function ( $option ) use ( $poll_options ) {
				$option_ids = wp_list_pluck( $poll_options, 'option_id' );
				return ! in_array( $option['option_id'], $option_ids, true );
			}
		);

		// If we have new options then insert those option using foreach loop.
		if ( count( $new_options ) ) {
			foreach ( $new_options as $option ) {
				$wpdb->insert(
					$wpdb->prefix . 'pollify_poll_options',
					[
						'poll_id'   => intval( $poll_id ),
						'option_id' => $option['option_id'],
						'type'      => $option['type'],
						'option'    => $option['option'],
					],
					[ '%d', '%s', '%s', '%s' ]
				);
			}
		}

		// Options which we need to updated dpending on changes type and option
		// for $options array compare with $poll_options array where id is same.
		// If type and option is different then update the option.
		$update_options = array_filter(
			$options,
			function ( $option ) use ( $poll_options ) {
				foreach ( $poll_options as $poll_option ) {
					if ( ! empty( $option['option_id'] )
						&& ( $poll_option['option_id'] === $option['option_id'] )
					) {
						return $poll_option['type'] !== $option['type'] || $poll_option['option'] !== $option['option'];
					}
				}
			}
		);

		// If we have updated options then update those options using foreach loop.
		if ( count( $update_options ) ) {
			foreach ( $update_options as $option ) {
				$wpdb->update(
					$wpdb->prefix . 'pollify_poll_options',
					[
						'type'   => $option['type'],
						'option' => $option['option'],
					],
					[
						'poll_id'   => $poll_id,
						'option_id' => $option['option_id'],
					],
					[ '%s', '%s' ],
					[ '%d', '%s' ]
				);
			}
		}

		return $options;
	}
}
