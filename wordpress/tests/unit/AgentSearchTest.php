<?php
/**
 * Agent search: what it claims, what it sends upstream and the per-site switch.
 *
 * @package NorgEdgeRouter
 */

use Norg\Edge\Agent_Search;
use Norg\Edge\Feed;
use Norg\Edge\Paths;
use PHPUnit\Framework\TestCase;

/**
 * Agent search.
 */
final class AgentSearchTest extends TestCase {

	/**
	 * GET and QUERY of the one path only.
	 */
	public function test_claims_get_and_query_on_the_search_path_only() {
		$this->assertTrue( Paths::is_agent_search( 'GET', '/.well-known/search' ) );
		$this->assertTrue( Paths::is_agent_search( 'QUERY', '/.well-known/search' ) );
		$this->assertFalse( Paths::is_agent_search( 'POST', '/.well-known/search' ) );
		$this->assertFalse( Paths::is_agent_search( 'QUERY', '/search' ) );
	}

	/**
	 * The caller cannot choose which site is searched.
	 */
	public function test_upstream_query_forces_the_public_host() {
		$this->assertSame( 'q=a+b&max_results=3&host=shop.test', Agent_Search::upstream_query( 'q=a+b&host=evil&%48OST=x&max_results=3', 'shop.test' ) );
		$this->assertSame( 'host=shop.test', Agent_Search::upstream_query( '', 'shop.test' ) );
	}

	/**
	 * Only an explicit false switches search off.
	 */
	public function test_feed_switch_defaults_on() {
		$this->assertTrue( Feed::parse( array(), '' )['agent_search_enabled'] );
		$this->assertFalse( Feed::parse( array( 'agent_search' => array( 'enabled' => false ) ), '' )['agent_search_enabled'] );
	}
}
