<?php
/**
 * Voter model class.
 *
 * @package wpRigel\Pollify
 */

declare(strict_types=1);

namespace wpRigel\Pollify\Model;

use wpRigel\Pollify\Votes;

/**
 * Class Voter.
 *
 * Handle a single Voter object with all its data.
 */
class Voter {

	/**
	 * Networks used by Cloudflare to reach origin servers.
	 *
	 * @see https://www.cloudflare.com/ips/
	 *
	 * @var string[]
	 */
	private const CLOUDFLARE_RANGES = [
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	];

	/**
	 * Voter data.
	 *
	 * @var array
	 */
	private array $data = [
		'user_id'    => 0,
		'user_ip'    => '',
		'user_agent' => '',
	];

	/**
	 * Voter constructor.
	 */
	public function __construct() {
		// Check if user is logged in or not.
		$this->data['user_id'] = $this->get_user_id();

		// Get user IP.
		$this->data['user_ip'] = $this->get_user_ip();

		// Get user agent.
		$this->data['user_agent'] = $this->get_user_agent();
	}

	/**
	 * Get user ID.
	 *
	 * @return int
	 */
	public function get_user_id(): int {
		return is_user_logged_in() ? get_current_user_id() : 0;
	}

	/**
	 * Function to check if an IP address is from localhost or a local network.
	 *
	 * @param string $ip The IP address to check.
	 *
	 * @return bool True if the IP is from localhost or a local network, false otherwise.
	 */
	public function is_local_ip( $ip ) {
		// Localhost.
		if ( '127.0.0.1' === $ip || '::1' === $ip ) {
			return true;
		}

		// Local network IP ranges.
		$local_ip_ranges = [
			'10.0.0.0|10.255.255.255',        // Class A private network.
			'172.16.0.0|172.31.255.255',      // Class B private network.
			'192.168.0.0|192.168.255.255',    // Class C private network.
			'169.254.0.0|169.254.255.255',    // Link-local address (APIPA).
		];

		$long_ip = ip2long( $ip );

		if ( false !== $long_ip ) {
			foreach ( $local_ip_ranges as $range ) {
				list( $start, $end ) = explode( '|', $range );

				if ( $long_ip >= ip2long( $start ) && $long_ip <= ip2long( $end ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Check if an IP address is inside a network.
	 *
	 * @param string $ip    IPv4 or IPv6 address.
	 * @param string $range Network in CIDR format, for example 10.0.0.0/8.
	 *
	 * @return bool
	 */
	private function is_ip_in_range( string $ip, string $range ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) || 1 !== substr_count( $range, '/' ) ) {
			return false;
		}

		list( $network, $bits ) = explode( '/', $range );

		if ( ! filter_var( $network, FILTER_VALIDATE_IP ) || ! ctype_digit( $bits ) ) {
			return false;
		}

		$ip      = inet_pton( $ip );
		$network = inet_pton( $network );
		$bits    = (int) $bits;

		// Different lengths mean IPv4 against IPv6.
		if ( strlen( $ip ) !== strlen( $network ) || $bits > strlen( $ip ) * 8 ) {
			return false;
		}

		$bytes = intdiv( $bits, 8 );
		$rest  = $bits % 8;

		if ( substr( $ip, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
			return false;
		}

		if ( 0 === $rest ) {
			return true;
		}

		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;

		return ( ord( $ip[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
	}

	/**
	 * Check if the request reached this server through Cloudflare.
	 *
	 * Any client can send a CF-Connecting-IP header, so the header alone proves
	 * nothing. The connection itself has to come from a Cloudflare network.
	 *
	 * @return bool
	 */
	private function is_cloudflare_request(): bool {
		$peer = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		// A proxy on the private network (load balancer, Varnish) can sit between
		// Cloudflare and PHP. It adds the address it saw to the end of this header.
		if ( $this->is_local_ip( $peer ) && isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$hops = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
			$peer = trim( end( $hops ) );
		}

		/**
		 * Filter the networks that are trusted to send the CF-Connecting-IP header.
		 *
		 * @param string[] $ranges Networks in CIDR format.
		 */
		$ranges = (array) apply_filters( 'pollify_cloudflare_ip_ranges', self::CLOUDFLARE_RANGES );

		foreach ( $ranges as $range ) {
			if ( $this->is_ip_in_range( $peer, (string) $range ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get user IP.
	 *
	 * @return string
	 */
	public function get_user_ip(): string {
		$ip            = '';
		$trust_headers = (bool) apply_filters( 'pollify_trust_proxy_headers', false );

		if (
			isset( $_SERVER['HTTP_CF_CONNECTING_IP'] )
			&& filter_var( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ), FILTER_VALIDATE_IP )
			&& ( $trust_headers || $this->is_cloudflare_request() )
		) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
		} elseif ( $trust_headers ) {
			// Other trusted reverse proxies (opt-in via filter).
			if ( isset( $_SERVER['HTTP_CLIENT_IP'] ) && filter_var( wp_unslash( $_SERVER['HTTP_CLIENT_IP'] ), FILTER_VALIDATE_IP ) ) {
				$ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CLIENT_IP'] ) );
			} elseif ( isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$forwarded_ips = explode( ',', wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) );

				foreach ( $forwarded_ips as $forwarded_ip ) {
					$forwarded_ip = trim( $forwarded_ip );

					if ( filter_var( $forwarded_ip, FILTER_VALIDATE_IP ) ) {
						$ip = sanitize_text_field( $forwarded_ip );
						break;
					}
				}
			}
		}

		if ( empty( $ip ) && isset( $_SERVER['REMOTE_ADDR'] ) && filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}

		// If the IP is from localhost/private range, return as is.
		if ( $this->is_local_ip( $ip ) ) {
			return $ip;
		}

		// Validate IP to ensure it's not from a reserved range.
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return $ip;
		}

		return '127.0.0.1'; // Default to localhost IP if no valid IP found.
	}

	/**
	 * Get user country depending on IP.
	 *
	 * @return string
	 */
	public function get_user_country(): string {
		/**
		 * Allow disabling the remote geo lookup entirely.
		 *
		 * The lookup sends the visitor IP to a third-party service (ipinfo.io)
		 * and adds a blocking HTTP request to every vote, so sites can opt out.
		 *
		 * @param bool $enabled Whether the geo lookup is enabled. Default true.
		 */
		if ( ! apply_filters( 'pollify_enable_geo_lookup', true ) ) {
			return '';
		}

		$ip = $this->get_user_ip();

		// If someone is using localhost or local network then don't need to pass the IP.
		// Geoplugin will get automatically IP location from the server.
		if ( $this->is_local_ip( $ip ) ) {
			$ip = '';
		}

		// Persistent cache avoids one external HTTP request per vote and keeps
		// repeat voters from burning through the unauthenticated API quota.
		$transient_key = 'pollify_geo_' . md5( $ip );
		$cached        = get_transient( $transient_key );

		if ( false !== $cached ) {
			return (string) $cached;
		}

		$url      = 'https://ipinfo.io/' . $ip . '/json';
		$data     = wp_remote_get( $url, [ 'timeout' => 3 ] );
		$response = [];

		if ( ! is_wp_error( $data ) ) {
			// Get the body of the response.
			$body     = wp_remote_retrieve_body( $data );
			$response = json_decode( $body, true ) ?? [];
		}

		$country = $response['country'] ?? '';

		// Cache failures briefly so an unreachable API does not block every vote.
		set_transient( $transient_key, $country, '' !== $country ? WEEK_IN_SECONDS : 5 * MINUTE_IN_SECONDS );

		return $country;
	}

	/**
	 * Get user agent.
	 *
	 * @return string
	 */
	public function get_user_agent(): string {
		return sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );
	}

	/**
	 * Get user votes.
	 *
	 * @param string $client_id Poll client id.
	 *
	 * @return array
	 */
	public function get_votes( string $client_id ): array {
		return Votes::get_instance()->get_votes( [ 'client_id' => $client_id ] );
	}

	/**
	 * Is user already voted or not.
	 *
	 * @param string $client_id Poll client ID.
	 *
	 * @return boolean
	 */
	public function is_already_voted( string $client_id ): bool {

		$vote_args = [
			'per_page'  => 1,
			'client_id' => $client_id,
		];

		// Check if user is logged in or not. If logged then check the user ID. If not then check the user IP.
		if ( $this->get_user_id() > 0 ) {
			$vote_args['user_id'] = $this->get_user_id();
		} else {
			$vote_args['ip'] = $this->get_user_ip();
		}

		$votes = Votes::get_instance()->get_votes( $vote_args );

		if ( ! empty( $votes ) ) {
			return true;
		}

		// For logged-in users, also check by IP to catch votes cast before login.
		if ( $this->get_user_id() > 0 ) {
			$votes = Votes::get_instance()->get_votes(
				[
					'per_page'  => 1,
					'client_id' => $client_id,
					'ip'        => $this->get_user_ip(),
				]
			);

			if ( ! empty( $votes ) ) {
				return true;
			}
		}

		return false;
	}
}
