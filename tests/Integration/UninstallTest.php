<?php
/**
 * Uninstall removes redirects, trashed ones included, only when asked to.
 *
 * @package Shakewell\Redirects
 */

namespace Shakewell\Redirects\Tests;

use Shakewell\Redirects\Store;

final class UninstallTest extends BaseCase {

	private function uninstall(): void {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'shakewell-redirects/shakewell-redirects.php' );
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	private function stored(): int {
		return count( get_posts( array( 'post_type' => Store::CPT, 'post_status' => get_post_stati(), 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
	}

	public function test_redirects_are_kept_unless_asked(): void {
		$this->make();
		$this->uninstall();
		$this->assertSame( 1, $this->stored() );
	}

	public function test_all_redirects_including_trashed_ones_are_deleted_when_asked(): void {
		$this->make( array( 'source' => '/a/' ) );
		$this->make( array( 'source' => '/b/' ), 'draft' );
		wp_trash_post( $this->make( array( 'source' => '/c/' ) ) );
		update_option( 'shakewell_redirects_delete_data', 1 );
		$this->uninstall();
		$this->assertSame( 0, $this->stored() );
	}
}
