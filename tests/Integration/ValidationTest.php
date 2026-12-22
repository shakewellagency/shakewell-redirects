<?php
/**
 * Save-time validation rules.
 *
 * @package Shakewell\Redirects
 */

namespace Shakewell\Redirects\Tests;

use Shakewell\Redirects\Rules;
use Shakewell\Redirects\Store;

final class ValidationTest extends BaseCase {

	private function check( array $over, int $exclude = 0 ): array {
		$f = array_merge( array( 'source' => '/x/', 'target' => '/y/', 'code' => 301, 'match' => 'exact', 'enabled' => true ), $over );
		return Rules::validate( $f, Store::all( $exclude ) );
	}

	private function page( string $slug, string $status = 'publish' ): void {
		$this->set_permalink_structure( '/%postname%/' );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => $slug, 'post_status' => $status ) );
	}

	public function test_a_valid_redirect_has_no_errors_or_warnings(): void {
		$this->page( 'y' );
		$this->assertSame( array( 'errors' => array(), 'warnings' => array() ), $this->check( array() ) );
	}

	/**
	 * @dataProvider bad_sources
	 */
	public function test_source_must_be_a_clean_path( string $source ): void {
		$this->assertNotEmpty( $this->check( array( 'source' => $source ) )['errors'] );
	}

	public static function bad_sources(): array {
		return array( 'no slash' => array( 'x' ), 'protocol relative' => array( '//x' ), 'query' => array( '/x?a=1' ), 'space' => array( '/x y' ), 'full url' => array( 'https://a.test/x' ), 'empty' => array( '' ) );
	}

	/**
	 * @dataProvider bad_targets
	 */
	public function test_target_must_be_a_site_path_or_http_url( string $target ): void {
		$this->assertNotEmpty( $this->check( array( 'target' => $target ) )['errors'] );
	}

	public static function bad_targets(): array {
		return array(
			'javascript' => array( 'javascript:alert(1)' ),
			'protocol relative' => array( '//evil.test' ),
			'backslash trick' => array( '/\\evil.test' ),
			'ftp' => array( 'ftp://a.test/' ),
			'no host' => array( 'https://' ),
			'newline' => array( "/ok\r\nSet-Cookie: a=b" ),
			'empty' => array( '' ),
			'bare word' => array( 'new' ),
		);
	}

	public function test_absolute_http_and_https_targets_are_allowed(): void {
		$this->assertSame( array(), $this->check( array( 'target' => 'http://a.test/p?q=1#h' ) )['errors'] );
		$this->assertSame( array(), $this->check( array( 'target' => 'https://example.test' ) )['errors'] );
	}

	public function test_code_and_match_are_restricted(): void {
		$this->assertNotEmpty( $this->check( array( 'code' => 200 ) )['errors'] );
		$this->assertNotEmpty( $this->check( array( 'match' => 'regex' ) )['errors'] );
	}

	public function test_prefix_on_root_is_refused(): void {
		$this->assertNotEmpty( $this->check( array( 'source' => '/', 'match' => 'prefix' ) )['errors'] );
	}

	public function test_redirect_to_itself_is_refused(): void {
		$this->assertNotEmpty( $this->check( array( 'source' => '/x/', 'target' => '/X' ) )['errors'] );
	}

	public function test_prefix_rule_whose_target_is_under_itself_is_refused(): void {
		$this->assertNotEmpty( $this->check( array( 'source' => '/a/', 'target' => '/a/b/', 'match' => 'prefix' ) )['errors'] );
	}

	public function test_absolute_target_on_this_site_is_checked_for_self_redirect(): void {
		$this->assertNotEmpty( $this->check( array( 'source' => '/x/', 'target' => home_url( '/x/' ) ) )['errors'] );
	}

	public function test_loop_with_another_redirect_is_refused(): void {
		$this->make( array( 'source' => '/a/', 'target' => '/b/' ) );
		$this->assertNotEmpty( $this->check( array( 'source' => '/b/', 'target' => '/a/' ) )['errors'] );
	}

	public function test_double_hop_forward_is_refused(): void {
		$this->make( array( 'source' => '/b/', 'target' => '/c/' ) );
		$this->assertNotEmpty( $this->check( array( 'source' => '/a/', 'target' => '/b/' ) )['errors'] );
	}

	public function test_double_hop_backward_is_refused(): void {
		$this->make( array( 'source' => '/a/', 'target' => '/b/' ) );
		$this->assertNotEmpty( $this->check( array( 'source' => '/b/', 'target' => '/c/' ) )['errors'] );
	}

	public function test_disabled_redirects_do_not_count_as_hops(): void {
		$this->make( array( 'source' => '/b/', 'target' => '/c/', 'enabled' => false ) );
		$this->assertSame( array(), $this->check( array( 'source' => '/a/', 'target' => '/b/' ) )['errors'] );
	}

	public function test_duplicate_source_is_refused_whatever_the_case_or_slash(): void {
		$this->make( array( 'source' => '/Dup/' ) );
		$this->assertNotEmpty( $this->check( array( 'source' => '/dup' ) )['errors'] );
	}

	public function test_editing_a_redirect_does_not_clash_with_itself(): void {
		$id = $this->make( array( 'source' => '/dup/' ) );
		$this->assertSame( array(), $this->check( array( 'source' => '/dup/' ), $id )['errors'] );
	}

	public function test_exact_and_prefix_on_the_same_path_may_coexist(): void {
		$this->make( array( 'source' => '/a/', 'match' => 'prefix', 'target' => '/p/' ) );
		$this->assertSame( array(), $this->check( array( 'source' => '/a/', 'target' => '/e/' ) )['errors'] );
	}

	public function test_source_that_is_a_published_page_warns_but_does_not_block(): void {
		$this->page( 'y' );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'about-us', 'post_title' => 'About us' ) );
		$res = $this->check( array( 'source' => '/about-us/' ) );
		$this->assertSame( array(), $res['errors'] );
		$this->assertCount( 1, $res['warnings'] );
	}

	public function test_target_that_is_not_a_published_page_warns_but_does_not_block(): void {
		$this->page( 'live' );
		$this->page( 'soon', 'draft' );
		foreach ( array( '/missing/', '/soon/' ) as $target ) {
			$res = $this->check( array( 'target' => $target ) );
			$this->assertSame( array(), $res['errors'], $target );
			$this->assertCount( 1, $res['warnings'], $target );
		}
		foreach ( array( '/live/', '/live/?a=1', '/', 'https://elsewhere.example/x/', '/gone/' ) as $target ) {
			$over = '/gone/' === $target ? array( 'target' => $target, 'enabled' => false ) : array( 'target' => $target );
			$this->assertSame( array(), $this->check( $over )['warnings'], $target );
		}
	}

	public function test_target_warning_covers_this_site_only_not_a_headless_front_end_host(): void {
		$this->page( 'live' );
		add_filter( 'shakewell_redirects_local_hosts', static fn( $hosts ) => array_merge( $hosts, array( 'www.example.org' ) ) );
		$this->assertSame( array(), $this->check( array( 'target' => 'https://www.example.org/missing/' ) )['warnings'], 'A front-end host is not checked.' );
		$this->assertCount( 1, $this->check( array( 'target' => home_url( '/missing/' ) ) )['warnings'], 'The WordPress host is.' );
	}

	public function test_target_warning_says_what_it_checked_so_an_archive_or_file_can_be_ignored(): void {
		$this->page( 'live' );
		$msg = $this->check( array( 'target' => '/category/news/' ) )['warnings'][0];
		$this->assertStringContainsString( 'could not match', $msg );
		$this->assertStringContainsString( 'archive', $msg );
	}

	public function test_draft_page_does_not_warn(): void {
		$this->page( 'y' );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'soon', 'post_status' => 'draft' ) );
		$this->assertSame( array(), $this->check( array( 'source' => '/soon/' ) )['warnings'] );
	}

	public function test_full_urls_on_extra_local_hosts_are_checked_for_double_hops(): void {
		$this->make( array( 'source' => '/b/', 'target' => '/c/' ) );
		$f = array( 'target' => 'https://www.example.org/b/' );
		$this->assertSame( array(), $this->check( $f )['errors'], 'Not this site without the filter.' );
		add_filter( 'shakewell_redirects_local_hosts', static fn( $hosts ) => array_merge( $hosts, array( 'WWW.example.org' ) ) );
		$this->assertNotEmpty( $this->check( $f )['errors'] );
		$this->assertNotEmpty( $this->check( array( 'target' => home_url( '/b/' ) ) )['errors'], 'The home URL still counts.' );
	}

	public function test_duplicate_message_reads_correctly(): void {
		$id  = $this->make( array( 'source' => '/a/' ) );
		$msg = $this->check( array( 'source' => '/a/' ) )['errors'][0];
		$this->assertStringNotContainsString( 'A exact', $msg );
		$this->assertStringContainsString( '"exact"', $msg );
		$this->assertNotEmpty( $id );
	}

	public function test_a_careless_hosts_filter_does_not_break_validation(): void {
		add_filter( 'shakewell_redirects_local_hosts', static fn( $hosts ) => array_merge( $hosts, array( 5, array( 'x' ) ) ) );
		$this->assertSame( array(), $this->check( array() )['errors'] );
		$this->assertSame( array(), $this->check( array( 'target' => 'https://www.example.org/b/' ) )['errors'] );
	}
}
