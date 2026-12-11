<?php
/**
 * Admin saving: nonce, capability and validation.
 *
 * @package Shakewell\Redirects
 */

namespace Shakewell\Redirects\Tests;

use Shakewell\Redirects\Admin;
use Shakewell\Redirects\Store;

final class AdminTest extends BaseCase {

	private function submit( int $id, array $fields, bool $nonce = true ): void {
		$_POST = array(
			'shakewell_redirects_source'  => $fields['source'] ?? '/old/',
			'shakewell_redirects_target'  => $fields['target'] ?? '/new/',
			'shakewell_redirects_code'    => $fields['code'] ?? '301',
			'shakewell_redirects_match'   => $fields['match'] ?? 'exact',
			'shakewell_redirects_enabled' => '1',
		);
		if ( $nonce ) {
			$_POST['shakewell_redirects_nonce'] = wp_create_nonce( 'shakewell_redirects_save' );
		}
		Admin::save( $id );
	}

	private function editor_screen_post(): int {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		return $this->make( array( 'source' => '/orig/' ) );
	}

	public function test_valid_submission_with_nonce_is_saved(): void {
		$id = $this->editor_screen_post();
		$this->submit( $id, array( 'source' => '/changed/', 'code' => '302' ) );
		$this->assertSame( '/changed/', get_post_meta( $id, Store::key( 'source' ), true ) );
		$this->assertSame( 302, Store::row( $id )['code'] );
	}

	public function test_missing_nonce_is_refused(): void {
		$id = $this->editor_screen_post();
		$this->submit( $id, array( 'source' => '/changed/' ), false );
		$this->assertSame( '/orig/', get_post_meta( $id, Store::key( 'source' ), true ) );
	}

	public function test_user_without_capability_is_refused(): void {
		$id = $this->make( array( 'source' => '/orig/' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->submit( $id, array( 'source' => '/changed/' ) );
		$this->assertSame( '/orig/', get_post_meta( $id, Store::key( 'source' ), true ) );
	}

	public function test_contributor_cannot_manage_redirects(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertFalse( current_user_can( 'edit_post', $this->make() ) );
	}

	public function test_invalid_submission_is_not_stored_becomes_draft_and_shows_the_error(): void {
		$id = $this->editor_screen_post();
		$this->submit( $id, array( 'target' => 'javascript:alert(1)' ) );
		$this->assertSame( '/orig/', get_post_meta( $id, Store::key( 'source' ), true ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
		ob_start();
		Admin::notices();
		$this->assertStringContainsString( 'notice-error', ob_get_clean() );
	}

	/**
	 * Saves through the real update path, as the edit form does, so core's status change and our hooks both run.
	 */
	private function submit_form( int $id, array $fields, string $status ): void {
		Admin::boot();
		$_POST = array(
			'shakewell_redirects_source'  => $fields['source'] ?? '/orig/',
			'shakewell_redirects_target'  => $fields['target'] ?? '/new/',
			'shakewell_redirects_code'    => '301',
			'shakewell_redirects_match'   => 'exact',
			'shakewell_redirects_enabled' => '1',
			'shakewell_redirects_nonce'   => wp_create_nonce( 'shakewell_redirects_save' ),
		);
		wp_update_post( array( 'ID' => $id, 'post_status' => $status ) );
		$_POST = array();
	}

	private function notice_html(): string {
		ob_start();
		Admin::notices();
		return (string) ob_get_clean();
	}

	public function test_refused_edit_of_a_live_redirect_keeps_it_live_with_its_old_values(): void {
		$id = $this->editor_screen_post();
		$this->assertCount( 1, Store::live() );
		$this->submit_form( $id, array( 'target' => 'javascript:alert(1)' ), 'publish' );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( '/new/', get_post_meta( $id, Store::key( 'target' ), true ) );
		$this->assertSame( array( '/orig/' ), wp_list_pluck( Store::live(), 'source' ) );
		$this->assertStringContainsString( 'still points at /new/', $this->notice_html() );
	}

	public function test_quick_edit_of_a_scheduled_redirect_cannot_publish_a_double_hop(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$b = $this->make( array( 'source' => '/b/', 'target' => '/c/' ), 'future' );
		wp_update_post( array( 'ID' => $b, 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		$this->make( array( 'source' => '/a/', 'target' => '/b/' ) );
		$this->assertSame( 'future', get_post_status( $b ) );
		Admin::boot();
		// Quick Edit with the date set to now and the status Published.
		wp_update_post( array( 'ID' => $b, 'post_status' => 'publish', 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ), 'edit_date' => true ) );
		$this->assertSame( 'draft', get_post_status( $b ) );
		$this->assertSame( array( '/a/' ), wp_list_pluck( Store::live(), 'source' ) );
		$this->assertStringContainsString( 'Not published: /b/', $this->notice_html() );
	}

	public function test_refused_first_publish_stays_a_draft(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$id = $this->make( array( 'source' => '/orig/' ), 'draft' );
		$this->submit_form( $id, array( 'target' => 'javascript:alert(1)' ), 'publish' );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( array(), Store::live() );
	}

	public function test_refused_save_announces_the_change_once(): void {
		$id    = $this->editor_screen_post();
		$calls = 0;
		add_action( 'shakewell_redirects_changed', static function () use ( &$calls ) { ++$calls; } );
		$this->submit_form( $id, array( 'target' => 'javascript:alert(1)' ), 'publish' );
		$this->assertSame( 1, $calls );
	}

	public function test_quick_edit_cannot_publish_a_double_hop(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->make( array( 'source' => '/b/', 'target' => '/c/' ) );
		$id = $this->make( array( 'source' => '/a/', 'target' => '/b/' ), 'draft' );
		Admin::boot();
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( array( '/b/' ), wp_list_pluck( Store::live(), 'source' ) );
		$this->assertStringContainsString( 'Not published: /a/', $this->notice_html() );
	}

	public function test_quick_edit_publishes_a_valid_redirect(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$id = $this->make( array( 'source' => '/a/', 'target' => '/b/' ), 'draft' );
		Admin::boot();
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_bulk_edit_cannot_publish_a_loop(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$ok  = $this->make( array( 'source' => '/ok/', 'target' => '/fine/' ), 'draft' );
		$bad = $this->make( array( 'source' => '/x/', 'target' => '/x/sub/', 'match' => 'prefix' ), 'draft' );
		Admin::boot();
		$_REQUEST = array( 'post_type' => Store::CPT );
		bulk_edit_posts( array( 'post' => array( $ok, $bad ), '_status' => 'publish' ) );
		$this->assertSame( 'publish', get_post_status( $ok ) );
		$this->assertSame( 'draft', get_post_status( $bad ) );
		$_REQUEST = array();
	}

	private function search( string $term ): array {
		Admin::boot();
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new \WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		return wp_list_pluck(
			$GLOBALS['wp_query']->query( array( 'post_type' => Store::CPT, 'post_status' => 'any', 's' => $term ) ),
			'ID'
		);
	}

	public function test_list_search_finds_a_redirect_without_a_title_by_source_or_target(): void {
		$id = $this->make( array( 'source' => '/shop/Sale/', 'target' => 'https://example.org/offers/' ) );
		$this->make( array( 'source' => '/other/', 'target' => '/else/' ) );
		$this->assertSame( array( $id ), $this->search( 'shop/sale' ) );
		$this->assertSame( array( $id ), $this->search( 'example.org/offers' ) );
		$this->assertSame( array(), $this->search( 'nothing-like-this' ) );
	}

	public function test_list_search_treats_percent_and_underscore_literally(): void {
		$this->make( array( 'source' => '/a/' ) );
		$this->assertSame( array(), $this->search( '%' ) );
		$this->assertSame( array(), $this->search( '_' ) );
	}

	public function test_save_messages_say_redirect_not_post(): void {
		$messages = Admin::messages( array() );
		$this->assertSame( 'Redirect published.', $messages[ Store::CPT ][6] );
		$this->assertArrayHasKey( 8, $messages[ Store::CPT ] );
		$this->assertArrayHasKey( 9, $messages[ Store::CPT ] );
	}

	public function test_search_label_says_redirects(): void {
		$this->assertSame( 'Search redirects', get_post_type_object( Store::CPT )->labels->search_items );
	}

	public function test_search_with_a_backslash_is_not_unslashed_twice(): void {
		$id = $this->make( array( 'source' => '/a/', 'target' => '/b/' ) );
		update_post_meta( $id, Store::key( 'target' ), wp_slash( 'https://example.org/x\\y' ) );
		$this->assertSame( array( $id ), $this->search( wp_slash( 'x\\y' ) ) ); // Request values arrive slashed.
	}

	public function test_warning_is_shown_but_the_redirect_is_saved(): void {
		$this->set_permalink_structure( '/%postname%/' );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'live-page' ) );
		$id = $this->editor_screen_post();
		$this->submit( $id, array( 'source' => '/live-page/' ) );
		$this->assertSame( '/live-page/', get_post_meta( $id, Store::key( 'source' ), true ) );
		ob_start();
		Admin::notices();
		$this->assertStringContainsString( 'notice-warning', ob_get_clean() );
	}

	public function test_manage_capability_is_filterable(): void {
		add_filter( 'shakewell_redirects_manage_capability', static fn() => 'manage_options' );
		unregister_post_type( Store::CPT );
		Store::register();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( current_user_can( 'edit_post', $this->make() ) );
	}

	public function test_import_requires_manage_options_by_default(): void {
		$this->assertSame( 'manage_options', Admin::import_cap() );
	}

	public function test_import_form_refuses_a_missing_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->expectException( \WPDieException::class );
		Admin::handle_import();
	}

	public function test_import_form_refuses_an_editor_with_a_valid_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'shakewell_redirects_import' );
		$this->expectException( \WPDieException::class );
		$this->expectExceptionMessage( 'not allowed' );
		Admin::handle_import();
	}

	public function test_export_refuses_a_missing_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->expectException( \WPDieException::class );
		Admin::handle_export();
	}
}
