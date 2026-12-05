<?php
/**
 * The recipient lists and the post switch apply the same rule.
 *
 * @package Scoped_Notify
 */

use Scoped_Notify\Notification_Resolver;
use Scoped_Notify\User_Preferences;

/**
 * For users with every mix of settings, the mails follow what the post switch shows.
 */
class Test_Rule_Parity extends WP_UnitTestCase {

	/**
	 * Other tests replace the triggers, and a later TRUNCATE commits that.
	 */
	public function setUp(): void {
		global $wpdb;
		parent::setUp();
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (trigger_key, channel) VALUES ('post-post', %s), ('comment-post', %s)", SCOPED_NOTIFY_TABLE_TRIGGERS, User_Preferences::CHANNEL, User_Preferences::CHANNEL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Comment mails go to the users whose switch is on; post mails, which have no post level,
	 * to those whose switch is on for a post with the same terms and no post setting.
	 */
	public function test_recipients_match_the_post_switch() {
		global $wpdb;

		$blog_id   = get_current_blog_id();
		$term_a    = self::factory()->category->create();
		$term_b    = self::factory()->category->create();
		$elsewhere = self::factory()->category->create();
		$post_id   = self::factory()->post->create( array( 'post_category' => array( $term_a, $term_b ) ) );
		$twin_id   = self::factory()->post->create( array( 'post_category' => array( $term_a, $term_b ) ) );
		$comment   = get_comment( self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) ) );
		$triggers  = $wpdb->get_results( $wpdb->prepare( "SELECT trigger_id FROM %i WHERE trigger_key IN ('post-post', 'comment-post') AND channel = %s", SCOPED_NOTIFY_TABLE_TRIGGERS, User_Preferences::CHANNEL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertCount( 2, $triggers );

		// Term settings per user: none, one each way, a conflict, and one on a term the posts lack.
		$term_cases = array(
			array(),
			array( $term_a => 1 ),
			array( $term_a => 0 ),
			array(
				$term_a => 1,
				$term_b => 0,
			),
			array( $elsewhere => 0 ),
		);
		$values     = array( null, 0, 1 );

		$user_ids = array();
		foreach ( $values as $post ) {
			foreach ( $term_cases as $terms ) {
				foreach ( $values as $blog ) {
					foreach ( $values as $network ) {
						$user_id    = self::factory()->user->create();
						$user_ids[] = $user_id;
						foreach ( $triggers as $trigger ) {
							$row = array(
								'user_id'    => $user_id,
								'trigger_id' => (int) $trigger->trigger_id,
							);
							$this->insert(
								SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS,
								$post,
								$row + array(
									'blog_id' => $blog_id,
									'post_id' => $post_id,
								)
							);
							foreach ( $terms as $term_id => $mute ) {
								$this->insert(
									SCOPED_NOTIFY_TABLE_SETTINGS_TERMS,
									$mute,
									$row + array(
										'blog_id' => $blog_id,
										'term_id' => $term_id,
									)
								);
							}
							$this->insert( SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS, $blog, $row + array( 'blog_id' => $blog_id ) );
							$this->insert( SCOPED_NOTIFY_TABLE_SETTINGS_USER_PROFILES, $network, $row );
						}
					}
				}
			}
		}

		$switched_on = fn( int $id ) => array_values(
			array_filter( $user_ids, fn( $user_id ) => User_Preferences::get_post_toggle_state( $user_id, $blog_id, get_post( $id ) ) )
		);
		$recipients  = fn( array $ids ) => array_values( array_intersect( $user_ids, $ids ) );
		$resolver    = new Notification_Resolver( $wpdb );

		$on = $switched_on( $post_id );
		$this->assertNotEmpty( $on );
		$this->assertNotCount( count( $user_ids ), $on );
		$this->assertSame( $on, $recipients( $resolver->get_recipients_for_comment( $comment, get_post( $post_id ) ) ) );

		$this->assertNotSame( $on, $switched_on( $twin_id ) );
		$this->assertSame( $switched_on( $twin_id ), $recipients( $resolver->get_recipients_for_post( get_post( $post_id ) ) ) );
	}

	/**
	 * Inserts a setting row unless the level inherits.
	 *
	 * @param string   $table The settings table.
	 * @param int|null $mute  The setting, null to insert nothing.
	 * @param array    $row   The row's other columns.
	 */
	private function insert( string $table, ?int $mute, array $row ): void {
		global $wpdb;
		if ( null !== $mute ) {
			$wpdb->insert( $table, $row + array( 'mute' => $mute ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}
