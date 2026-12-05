<?php
/**
 * Mentions in posts and comments.
 *
 * @package Scoped_Notify
 */

use Scoped_Notify\Notification_Preference;
use Scoped_Notify\Notification_Resolver;
use Scoped_Notify\Scope;
use Scoped_Notify\User_Preferences;

/**
 * Which names a mention finds, and whom it notifies.
 */
class Test_Mentions extends WP_UnitTestCase {

	/**
	 * Other tests replace the triggers, and a later TRUNCATE commits that.
	 */
	public function setUp(): void {
		global $wpdb;
		parent::setUp();
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (trigger_key, channel) VALUES ('post-post', %s), ('comment-post', %s)", SCOPED_NOTIFY_TABLE_TRIGGERS, User_Preferences::CHANNEL, User_Preferences::CHANNEL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Logins with dots and nicenames are found, also at the end of a sentence; the part of an
	 * email address after the `@` and unknown names are not.
	 */
	public function test_names_a_mention_finds() {
		global $wpdb;
		$dotted   = self::factory()->user->create( array( 'user_login' => 'kaan.neumann' ) );
		$nicename = self::factory()->user->create(
			array(
				'user_login'    => 'lea',
				'user_nicename' => 'lea-example',
			)
		);
		self::factory()->user->create( array( 'user_login' => 'kaan' ) );
		self::factory()->user->create( array( 'user_login' => 'example' ) );

		$found = ( new Notification_Resolver( $wpdb ) )->get_mentioned_user_ids( 'Hi @kaan.neumann and @lea-example. Mail info@example.org or @nobody.' );

		$this->assertEqualsCanonicalizing( array( $dotted, $nicename ), $found );
	}

	/**
	 * A mention notifies a member who muted everything, but not an author who names themselves.
	 */
	public function test_mentions_notify_others_not_the_author() {
		global $wpdb;
		$author = self::factory()->user->create( array( 'user_login' => 'writer' ) );
		$muted  = self::factory()->user->create( array( 'user_login' => 'reader' ) );
		User_Preferences::set( Scope::Network, array( 'user_id' => $muted ), Notification_Preference::No_Notifications );
		$post = get_post(
			self::factory()->post->create(
				array(
					'post_author'  => $author,
					'post_content' => 'Ping @reader and @writer.',
				)
			)
		);

		$recipients = ( new Notification_Resolver( $wpdb ) )->get_recipients( $post );

		$this->assertContains( $muted, $recipients );
		$this->assertNotContains( $author, $recipients );
	}
}
