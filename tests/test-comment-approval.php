<?php
/**
 * Comments that notify only once they are approved.
 *
 * @package Scoped_Notify
 */

use Scoped_Notify\User_Preferences;

/**
 * A held comment is queued when it is approved, and only the first time.
 */
class Test_Comment_Approval extends WP_UnitTestCase {

	/**
	 * Other tests replace the triggers, and a later TRUNCATE commits that.
	 */
	public function setUp(): void {
		global $wpdb;
		parent::setUp();
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (trigger_key, channel) VALUES ('post-post', %s), ('comment-post', %s)", SCOPED_NOTIFY_TABLE_TRIGGERS, User_Preferences::CHANNEL, User_Preferences::CHANNEL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Holding queues nothing, approving queues the comment, holding and approving again does not.
	 */
	public function test_held_comment_is_queued_once_when_approved() {
		global $wpdb;
		self::factory()->user->create(); // A member to notify.
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::factory()->post->create(),
				'comment_approved' => 0,
			)
		);
		$queued     = fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE object_type = 'comment' AND object_id = %d", SCOPED_NOTIFY_TABLE_QUEUE, $comment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertSame( 0, $queued() );

		wp_set_comment_status( $comment_id, 'approve' );
		$count = $queued();
		$this->assertGreaterThan( 0, $count );

		wp_set_comment_status( $comment_id, 'hold' );
		wp_set_comment_status( $comment_id, 'approve' );
		$this->assertSame( $count, $queued() );
	}
}
