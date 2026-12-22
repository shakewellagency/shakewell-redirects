<?php
/**
 * Front-end matching and redirecting.
 *
 * @package Shakewell\Redirects
 */

namespace Shakewell\Redirects\Tests;

final class ServeTest extends BaseCase {

	public function test_exact_match_redirects_with_stored_target_and_code(): void {
		$this->make( array( 'source' => '/newsletter/', 'target' => '/newsletter-signup/' ) );
		$this->assertSame( array( 'location' => '/newsletter-signup/', 'status' => 301 ), $this->visit( '/newsletter/' ) );
	}

	public function test_302_is_sent_as_302(): void {
		$this->make( array( 'code' => 302 ) );
		$this->assertSame( 302, $this->visit( '/old/' )['status'] );
	}

	public function test_match_ignores_case(): void {
		$this->make( array( 'source' => '/Book/OLD/' ) );
		$this->assertNotNull( $this->visit( '/book/old/' ) );
	}

	public function test_match_ignores_trailing_slash_both_ways(): void {
		$this->make( array( 'source' => '/a/b' ) );
		$this->assertNotNull( $this->visit( '/a/b/' ) );
		$this->make( array( 'source' => '/c/d/' ) );
		$this->assertNotNull( $this->visit( '/c/d' ) );
	}

	public function test_query_string_is_ignored_for_matching_and_carried_to_the_target(): void {
		$this->make();
		$this->assertSame( '/new/?utm_source=x', $this->visit( '/old/?utm_source=x' )['location'] );
		$this->assertSame( '/new/', $this->visit( '/old/' )['location'] );
	}

	public function test_carrying_the_query_can_be_switched_off_with_the_filter(): void {
		$this->make();
		add_filter( 'shakewell_redirects_forward_query', '__return_false' );
		$this->assertSame( '/new/', $this->visit( '/old/?utm_source=x' )['location'] );
	}

	public function test_carried_query_merges_with_the_targets_own_and_keeps_the_fragment_last(): void {
		$this->make( array( 'source' => '/a/', 'target' => '/b/?form=1#top' ) );
		$this->assertSame( '/b/?form=1&utm=x#top', $this->visit( '/a/?form=2&utm=x' )['location'] );
		$this->make( array( 'source' => '/c/', 'target' => 'https://example.test/d' ) );
		$this->assertSame( 'https://example.test/d?q=caf%C3%A9', $this->visit( '/c/?q=caf%C3%A9' )['location'] );
		$this->make( array( 'source' => '/p/', 'target' => '/q/', 'match' => 'prefix' ) );
		$this->assertSame( '/q/?x=1', $this->visit( '/p/deep/?x=1' )['location'] );
	}

	public function test_carried_query_cannot_change_the_host_or_inject_a_header(): void {
		$this->make( array( 'source' => '/a/', 'target' => '/b/' ) );
		foreach ( array( '//evil.test', 'x=%0d%0aSet-Cookie:a=b', '@evil.test', 'x=1\\@evil.test' ) as $q ) {
			$loc = $this->visit( '/a/?' . $q )['location'];
			$this->assertStringStartsWith( '/b/?', $loc, $q );
			$this->assertDoesNotMatchRegularExpression( '/[\r\n]/', wp_sanitize_redirect( $loc ), $q );
		}
	}

	public function test_exact_rule_does_not_match_children(): void {
		$this->make();
		$this->assertNull( $this->visit( '/old/child/' ) );
	}

	public function test_prefix_rule_sends_everything_under_it_to_the_target_without_the_remainder(): void {
		$this->make( array( 'source' => '/shop/sale/', 'target' => '/shop/offers/', 'match' => 'prefix' ) );
		$this->assertSame( '/shop/offers/', $this->visit( '/shop/sale/january/' )['location'] );
		$this->assertSame( '/shop/offers/', $this->visit( '/shop/sale/' )['location'] );
	}

	public function test_prefix_rule_does_not_match_a_sibling_with_the_same_start(): void {
		$this->make( array( 'source' => '/shop/sa/', 'match' => 'prefix' ) );
		$this->assertNull( $this->visit( '/shop/sale/' ) );
	}

	public function test_exact_beats_prefix(): void {
		$this->make( array( 'source' => '/a/', 'target' => '/prefix/', 'match' => 'prefix' ) );
		$this->make( array( 'source' => '/a/b/', 'target' => '/exact/' ) );
		$this->assertSame( '/exact/', $this->visit( '/a/b/' )['location'] );
	}

	public function test_longest_prefix_wins(): void {
		$this->make( array( 'source' => '/a/', 'target' => '/short/', 'match' => 'prefix' ) );
		$this->make( array( 'source' => '/a/b/', 'target' => '/long/', 'match' => 'prefix' ) );
		$this->assertSame( '/long/', $this->visit( '/a/b/c/' )['location'] );
		$this->assertSame( '/short/', $this->visit( '/a/x/' )['location'] );
	}

	public function test_external_absolute_target_is_used_as_written(): void {
		$this->make( array( 'source' => '/promo/', 'target' => 'https://example.test' ) );
		$this->assertSame( 'https://example.test', $this->visit( '/promo/' )['location'] );
	}

	public function test_front_end_can_be_switched_off_with_the_filter(): void {
		$this->make();
		add_filter( 'shakewell_redirects_serve', '__return_false' );
		$this->assertNull( $this->visit( '/old/' ) );
	}

	public function test_disabled_draft_and_trashed_redirects_do_not_fire(): void {
		$this->make( array( 'source' => '/off/', 'enabled' => false ) );
		$this->make( array( 'source' => '/draft/' ), 'draft' );
		wp_trash_post( $this->make( array( 'source' => '/trash/' ) ) );
		$this->assertNull( $this->visit( '/off/' ) );
		$this->assertNull( $this->visit( '/draft/' ) );
		$this->assertNull( $this->visit( '/trash/' ) );
	}
}
