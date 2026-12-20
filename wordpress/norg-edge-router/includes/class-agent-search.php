<?php
/**
 * Agent search: GET and QUERY /.well-known/search, the site's own answer first.
 *
 * NORG's public search answers only on a miss. The API records the one visit, so
 * nothing is reported from here. Same request and reply contract as the
 * Cloudflare router.
 *
 * @package NorgEdgeRouter
 */

namespace Norg\Edge;

defined( 'ABSPATH' ) || exit;

/**
 * Handler for /.well-known/search.
 */
final class Agent_Search {

	/**
	 * Configuration.
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * NORG client.
	 *
	 * @var Norg_Client
	 */
	private $client;

	/**
	 * Build the handler.
	 *
	 * @param Config      $config Configuration.
	 * @param Norg_Client $client NORG client.
	 */
	public function __construct( Config $config, Norg_Client $client ) {
		$this->config = $config;
		$this->client = $client;
	}

	/**
	 * Answer from NORG, or return so WordPress answers (search off, or the site has its own).
	 *
	 * @param Request $request Current request.
	 * @param array   $feed    Feed entry.
	 * @return void
	 */
	public function serve( Request $request, array $feed ) {
		if ( isset( $feed['agent_search_enabled'] ) && false === $feed['agent_search_enabled'] ) {
			return;
		}
		$body    = 'QUERY' === $request->method() ? $request->body( Constants::AGENT_SEARCH_LIMIT + 1 ) : '';
		$inbound = array_filter(
			array(
				'User-Agent'   => (string) $request->header( 'user-agent' ),
				'Content-Type' => 'QUERY' === $request->method() ? (string) $request->header( 'content-type' ) : '',
			)
		);
		if ( $this->origin_answers( $request, $inbound, $body ) ) {
			return;
		}
		$inbound[ Visit_Header::NAME ] = self::visit_header( $request, $feed );
		$this->reply( $this->client->agent_search( $request->method(), self::upstream_query( $request->query_string(), $request->host() ), $inbound, $body ) );
	}

	/**
	 * Who is asking, for the one visit the API records.
	 *
	 * @param Request $request Current request.
	 * @param array   $feed    Feed entry.
	 * @return string Encoded X-Norg-Visit.
	 */
	private static function visit_header( Request $request, array $feed ) {
		$ua    = (string) $request->header( 'user-agent' );
		$extra = array_filter(
			array(
				'ip_country'    => $request->country(),
				'http_protocol' => $request->protocol(),
			)
		);
		return Visit_Header::encode( Visit_Header::build( Classifier::classify_agent( $ua, $feed['patterns'] ), 'norg_search', 'origin', $ua, $extra ) );
	}

	/**
	 * The upstream query string: the caller's, with "host" forced to this site.
	 *
	 * @param string $query Raw query string.
	 * @param string $host  Public host.
	 * @return string Query string.
	 */
	public static function upstream_query( $query, $host ) {
		$pairs   = array_filter(
			explode( '&', $query ),
			static function ( $pair ) {
				return '' !== $pair && 'host' !== strtolower( urldecode( explode( '=', $pair, 2 )[0] ) );
			}
		);
		$pairs[] = 'host=' . rawurlencode( $host );
		return implode( '&', $pairs );
	}

	/**
	 * Does the site itself answer this search with a 200 that is not HTML?
	 *
	 * Asked on every search (the answer depends on the query) with the loop-guard
	 * header, so WordPress replies without this plugin.
	 *
	 * @param Request $request Current request.
	 * @param array   $headers Caller headers to repeat.
	 * @param string  $body    QUERY body, else "".
	 * @return bool True when WordPress should answer.
	 */
	private function origin_answers( Request $request, array $headers, $body ) {
		if ( ! $this->config->get( 'origin_probe' ) ) {
			return false;
		}
		$query    = $request->query_string();
		$response = wp_remote_request(
			$request->url() . ( '' === $query ? '' : '?' . $query ),
			array(
				'method'      => $request->method(),
				'headers'     => array_merge( $headers, array( Constants::LOOP_GUARD_HEADER => '1' ) ),
				'body'        => '' === $body ? null : $body,
				'timeout'     => Constants::SEARCH_TIMEOUT,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's loopback TLS filter.
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		return false === stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'text/html' );
	}

	/**
	 * Send NORG's reply with its own status, or a 503 when it could not be reached.
	 *
	 * @param array|null $response Client response.
	 * @return void
	 */
	private function reply( $response ) {
		$headers = array_merge(
			Responder::no_store_headers(),
			array(
				'X-Norg-Edge'            => 'search',
				'X-Content-Type-Options' => 'nosniff',
				'Content-Type'           => 'text/plain; charset=utf-8',
			)
		);
		if ( null === $response ) {
			Responder::send( 503, $headers, 'Search is unavailable' );
			return;
		}
		foreach ( array( 'Content-Type', 'Retry-After' ) as $name ) {
			if ( ! empty( $response['headers'][ strtolower( $name ) ] ) ) {
				$headers[ $name ] = $response['headers'][ strtolower( $name ) ];
			}
		}
		Responder::send( $response['status'], $headers, $response['body'] );
	}
}
