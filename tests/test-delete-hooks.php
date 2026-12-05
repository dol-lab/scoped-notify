<?php
/**
 * Test the Notification_Hooks cleanup on deleting users, blogs, terms and posts.
 *
 * @package Scoped_Notify
 */

use Scoped_Notify\User_Preferences;

/**
 * Each deletion removes the rows of what was deleted and only those.
 */
class Test_Delete_Hooks extends WP_UnitTestCase {

	/** @var int[] Two users with rows. */
	private array $user_ids;

	/** @var int[] The current blog and a second one. */
	private array $blog_ids;

	/** @var int[] Two categories of the current blog; the second blog has rows with the same ids. */
	private array $term_ids;

	/** @var int[] Two posts of the current blog; the second blog has rows with the same ids. */
	private array $post_ids;

	/**
	 * Fills every table with rows for each user, blog, term and post.
	 */
	public function setUp(): void {
		global $wpdb;
		parent::setUp();
		require_once ABSPATH . 'wp-admin/includes/ms.php';

		// Other tests replace the triggers, and a later TRUNCATE commits that.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (trigger_key, channel) VALUES ('post-post', %s)", SCOPED_NOTIFY_TABLE_TRIGGERS, User_Preferences::CHANNEL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$trigger_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT trigger_id FROM %i WHERE trigger_key = 'post-post' AND channel = %s", SCOPED_NOTIFY_TABLE_TRIGGERS, User_Preferences::CHANNEL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->term_ids = self::factory()->category->create_many( 2 );
		$this->post_ids = self::factory()->post->create_many( 2 );
		$this->blog_ids = array( get_current_blog_id(), self::factory()->blog->create() );
		$this->user_ids = self::factory()->user->create_many( 2 );

		foreach ( $this->user_ids as $user_id ) {
			$user = array(
				'user_id'    => $user_id,
				'trigger_id' => $trigger_id,
				'mute'       => 1,
			);
			$this->insert( SCOPED_NOTIFY_TABLE_SETTINGS_USER_PROFILES, $user );
			foreach ( $this->blog_ids as $blog_id ) {
				$blog = $user + array( 'blog_id' => $blog_id );
				$this->insert( SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS, $blog );
				$this->insert(
					SCOPED_NOTIFY_TABLE_USER_BLOG_SCHEDULES,
					array(
						'user_id'       => $user_id,
						'blog_id'       => $blog_id,
						'schedule_type' => 'daily',
					)
				);
				foreach ( $this->term_ids as $term_id ) {
					$this->insert( SCOPED_NOTIFY_TABLE_SETTINGS_TERMS, $blog + array( 'term_id' => $term_id ) );
				}
				foreach ( $this->post_ids as $post_id ) {
					$this->insert( SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS, $blog + array( 'post_id' => $post_id ) );
					$this->insert(
						SCOPED_NOTIFY_TABLE_QUEUE,
						array(
							'user_id'       => $user_id,
							'blog_id'       => $blog_id,
							'object_id'     => $post_id,
							'object_type'   => 'post',
							'trigger_id'    => $trigger_id,
							'reason'        => 'test',
							'schedule_type' => 'immediate',
						)
					);
				}
			}
		}
	}

	/**
	 * Deleting a user removes their rows from every table.
	 */
	public function test_delete_user() {
		$where = $this->where( array( 'user_id' => $this->user_ids[0] ) );
		$this->assert_deletes(
			fn() => wpmu_delete_user( $this->user_ids[0] ),
			array(
				SCOPED_NOTIFY_TABLE_USER_BLOG_SCHEDULES    => $where,
				SCOPED_NOTIFY_TABLE_QUEUE                  => $where,
				SCOPED_NOTIFY_TABLE_SETTINGS_USER_PROFILES => $where,
				SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS         => $where,
				SCOPED_NOTIFY_TABLE_SETTINGS_TERMS         => $where,
				SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS => $where,
			)
		);
	}

	/**
	 * Deleting a blog removes its rows; the users' network settings stay.
	 */
	public function test_delete_blog() {
		$where = $this->where( array( 'blog_id' => $this->blog_ids[1] ) );
		$this->assert_deletes(
			fn() => wp_delete_site( $this->blog_ids[1] ),
			array(
				SCOPED_NOTIFY_TABLE_USER_BLOG_SCHEDULES    => $where,
				SCOPED_NOTIFY_TABLE_QUEUE                  => $where,
				SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS         => $where,
				SCOPED_NOTIFY_TABLE_SETTINGS_TERMS         => $where,
				SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS => $where,
			)
		);
	}

	/**
	 * Deleting a term removes the settings on it in its blog.
	 */
	public function test_delete_term() {
		$this->assert_deletes(
			fn() => wp_delete_term( $this->term_ids[0], 'category' ),
			array(
				SCOPED_NOTIFY_TABLE_SETTINGS_TERMS => $this->where(
					array(
						'blog_id' => $this->blog_ids[0],
						'term_id' => $this->term_ids[0],
					)
				),
			)
		);
	}

	/**
	 * Deleting a post removes the settings on it and its queued notifications in its blog.
	 */
	public function test_delete_post() {
		$post = array(
			'blog_id' => $this->blog_ids[0],
			'post_id' => $this->post_ids[0],
		);
		$this->assert_deletes(
			fn() => wp_delete_post( $this->post_ids[0], true ),
			array(
				SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS => $this->where( $post ),
				SCOPED_NOTIFY_TABLE_QUEUE                  => $this->queued( $post ),
			)
		);
	}

	/**
	 * Trashing a post removes its queued notifications but keeps the settings on it for a restore.
	 */
	public function test_trash_post() {
		$this->assert_deletes(
			fn() => wp_trash_post( $this->post_ids[0] ),
			array(
				SCOPED_NOTIFY_TABLE_QUEUE => $this->queued(
					array(
						'blog_id' => $this->blog_ids[0],
						'post_id' => $this->post_ids[0],
					)
				),
			)
		);
	}

	/**
	 * Leaving a blog removes the member's queued notifications there; their settings stay.
	 */
	public function test_remove_user_from_blog() {
		$member = array(
			'user_id' => $this->user_ids[0],
			'blog_id' => $this->blog_ids[0],
		);
		$this->assert_deletes(
			fn() => remove_user_from_blog( $member['user_id'], $member['blog_id'] ),
			array( SCOPED_NOTIFY_TABLE_QUEUE => $this->where( $member ) )
		);
	}

	/**
	 * Runs $delete and checks that it removes the rows matching each table's condition and
	 * nothing else, in that table or any other.
	 *
	 * @param callable $delete  The deletion.
	 * @param array    $deleted Table => SQL condition of the rows it should lose.
	 */
	private function assert_deletes( callable $delete, array $deleted ): void {
		$tables = array(
			SCOPED_NOTIFY_TABLE_USER_BLOG_SCHEDULES,
			SCOPED_NOTIFY_TABLE_QUEUE,
			SCOPED_NOTIFY_TABLE_SETTINGS_USER_PROFILES,
			SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS,
			SCOPED_NOTIFY_TABLE_SETTINGS_TERMS,
			SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS,
		);

		$before = array();
		foreach ( $tables as $table ) {
			$condition        = $deleted[ $table ] ?? '0';
			$before[ $table ] = array( $this->count_rows( $table, $condition ), $this->count_rows( $table, "NOT ( $condition )" ) );
			if ( isset( $deleted[ $table ] ) ) {
				$this->assertGreaterThan( 0, $before[ $table ][0], "No rows to delete in $table." );
			}
		}

		$delete();

		foreach ( $tables as $table ) {
			$condition = $deleted[ $table ] ?? '0';
			$expected  = array( isset( $deleted[ $table ] ) ? 0 : $before[ $table ][0], $before[ $table ][1] );
			$this->assertSame( $expected, array( $this->count_rows( $table, $condition ), $this->count_rows( $table, "NOT ( $condition )" ) ), $table );
		}
	}

	/**
	 * An SQL condition matching all the given column values.
	 *
	 * @param array $columns Column => integer value.
	 * @return string
	 */
	private function where( array $columns ): string {
		return implode( ' AND ', array_map( fn( $column, $value ) => sprintf( '%s = %d', $column, $value ), array_keys( $columns ), $columns ) );
	}

	/**
	 * An SQL condition matching a post's queued notifications.
	 *
	 * @param array $post The post's blog_id and post_id.
	 * @return string
	 */
	private function queued( array $post ): string {
		return $this->where(
			array(
				'blog_id'   => $post['blog_id'],
				'object_id' => $post['post_id'],
			)
		) . " AND object_type = 'post'";
	}

	/**
	 * @param string $table     The table.
	 * @param string $condition An SQL condition.
	 * @return int The number of rows matching it.
	 */
	private function count_rows( string $table, string $condition ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $condition", $table ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * @param string $table The table.
	 * @param array  $row   The row.
	 */
	private function insert( string $table, array $row ): void {
		global $wpdb;
		$this->assertSame( 1, $wpdb->insert( $table, $row ), $wpdb->last_error ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
