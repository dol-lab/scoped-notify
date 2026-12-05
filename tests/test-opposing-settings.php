<?php
/**
 * The more specific settings listed after a save, Notification_Resolver::get_opposing_more_specific().
 *
 * @package Scoped_Notify
 */

use Scoped_Notify\Notification_Preference;
use Scoped_Notify\Notification_Resolver;
use Scoped_Notify\Scope;
use Scoped_Notify\User_Preferences;

/**
 * Settings below the one just saved are listed where they decide otherwise.
 */
class Test_Opposing_Settings extends WP_UnitTestCase {

	/** @var int The user whose settings are checked. */
	private int $user_id;

	/**
	 * Other tests replace the triggers, and a later TRUNCATE commits that.
	 */
	public function setUp(): void {
		global $wpdb;
		parent::setUp();
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (trigger_key, channel) VALUES ('post-post', %s), ('comment-post', %s)", SCOPED_NOTIFY_TABLE_TRIGGERS, User_Preferences::CHANNEL, User_Preferences::CHANNEL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->user_id = self::factory()->user->create();
	}

	/**
	 * Below the network: blogs that differ about posts or comments, and post switches of any blog
	 * that differ about comments (what a post's setting says about posts decides nothing).
	 */
	public function test_network_lists_opposing_blogs_and_posts() {
		$home     = get_current_blog_id();
		$comments = self::factory()->blog->create();
		$nothing  = self::factory()->blog->create();
		$same     = self::factory()->blog->create();
		$on       = self::factory()->post->create( array( 'post_title' => 'Switched on' ) );
		$off      = self::factory()->post->create( array( 'post_title' => 'Switched off' ) );

		$this->set( Scope::Network, array(), Notification_Preference::Posts_Only );
		$this->set( Scope::Blog, array( 'blog_id' => $comments ), Notification_Preference::Posts_And_Comments );
		$this->set( Scope::Blog, array( 'blog_id' => $nothing ), Notification_Preference::No_Notifications );
		$this->set( Scope::Blog, array( 'blog_id' => $same ), Notification_Preference::Posts_Only );
		$this->set( Scope::Post, $this->post( $home, $on ), Notification_Preference::Posts_And_Comments );
		$this->set( Scope::Post, $this->post( $home, $off ), Notification_Preference::No_Notifications );

		$this->assertEqualsCanonicalizing(
			array(
				array( 'Blog', get_blog_details( $comments )->blogname, get_home_url( $comments ), Notification_Preference::Posts_And_Comments->get_label() ),
				array( 'Blog', get_blog_details( $nothing )->blogname, get_home_url( $nothing ), Notification_Preference::No_Notifications->get_label() ),
				array( 'Post', 'Switched on', get_permalink( $on ), Notification_Preference::Posts_And_Comments->get_label() ),
			),
			$this->listed( Scope::Network )
		);
	}

	/**
	 * Below a blog: its post switches only, measured against the blog's setting, not the network's.
	 */
	public function test_blog_lists_opposing_posts_in_that_blog() {
		$home  = get_current_blog_id();
		$other = self::factory()->blog->create();
		$on    = self::factory()->post->create( array( 'post_title' => 'Switched on' ) );
		$off   = self::factory()->post->create( array( 'post_title' => 'Switched off' ) );

		$this->set( Scope::Network, array(), Notification_Preference::Posts_And_Comments );
		$this->set( Scope::Blog, array( 'blog_id' => $home ), Notification_Preference::No_Notifications );
		$this->set( Scope::Post, $this->post( $home, $on ), Notification_Preference::Posts_And_Comments );
		$this->set( Scope::Post, $this->post( $home, $off ), Notification_Preference::No_Notifications );
		$this->set( Scope::Post, $this->post( $other, $on ), Notification_Preference::Posts_And_Comments );

		$this->assertSame(
			array( array( 'Post', 'Switched on', get_permalink( $on ), Notification_Preference::Posts_And_Comments->get_label() ) ),
			$this->listed( Scope::Blog, $home )
		);
	}

	/**
	 * The settings listed for a scope, each as a list of type, name, link and setting.
	 *
	 * @param Scope    $scope   The scope just set.
	 * @param int|null $blog_id Its blog, for the blog scope.
	 * @return array
	 */
	private function listed( Scope $scope, ?int $blog_id = null ): array {
		global $wpdb;
		return array_map( 'array_values', ( new Notification_Resolver( $wpdb ) )->get_opposing_more_specific( $scope, $this->user_id, $blog_id ) );
	}

	/**
	 * Saves a preference of the user.
	 *
	 * @param Scope                   $scope  The scope.
	 * @param array                   $fields Its blog_id and post_id, as the scope needs.
	 * @param Notification_Preference $pref   The preference.
	 */
	private function set( Scope $scope, array $fields, Notification_Preference $pref ): void {
		$this->assertTrue( User_Preferences::set( $scope, $fields + array( 'user_id' => $this->user_id ), $pref ) );
	}

	/**
	 * The fields of a post setting.
	 *
	 * @param int $blog_id The blog.
	 * @param int $post_id The post.
	 * @return array
	 */
	private function post( int $blog_id, int $post_id ): array {
		return array(
			'blog_id' => $blog_id,
			'post_id' => $post_id,
		);
	}
}
