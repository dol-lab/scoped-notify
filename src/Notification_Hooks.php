<?php
/**
 * Scoped Notify Plugin
 *
 * @package Scoped_Notify
 */

namespace Scoped_Notify;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Class Notification_Hooks
 *
 * Removes settings, schedules and queued notifications of what WordPress deletes.
 */
class Notification_Hooks {

	/**
	 * @var Notification_Queue   * TODO check if this is needed, seems not to be
	 */
	protected $queue_manager;

	/**
	 * Notification_Hooks constructor.
	 *
	 * @param Notification_Queue $queue_manager The queue manager.
	 */
	public function __construct( Notification_Queue $queue_manager ) {
		$this->queue_manager = $queue_manager;
	}

	/**
	 * Drops a trashed post's queued notifications. Its settings stay, so restoring the post keeps them.
	 *
	 * Hooked to 'wp_trash_post'.
	 *
	 * @param int $post_id The ID of the post being trashed.
	 */
	public function hook_trash_post( $post_id ) {
		$this->delete_rows(
			array( SCOPED_NOTIFY_TABLE_QUEUE ),
			array(
				'object_id'   => (int) $post_id,
				'object_type' => 'post',
				'blog_id'     => get_current_blog_id(),
			)
		);
	}

	/**
	 * Deletes a post's comment settings and queued notifications.
	 *
	 * Hooked to 'delete_post'.
	 *
	 * @param int $post_id The ID of the post being deleted.
	 */
	public function hook_delete_post( $post_id ) {
		$this->delete_rows(
			array( SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS ),
			array(
				'post_id' => (int) $post_id,
				'blog_id' => get_current_blog_id(),
			)
		);
		$this->hook_trash_post( $post_id );
	}

	/**
	 * Drops the queued notifications of a member who leaves a blog. Their settings there stay,
	 * so rejoining restores them, and the recipient query skips non-members anyway.
	 *
	 * Hooked to 'remove_user_from_blog'.
	 *
	 * @param int $user_id The ID of the user being removed.
	 * @param int $blog_id The ID of the blog.
	 */
	public function hook_remove_user_from_blog( $user_id, $blog_id ) {
		$this->delete_rows(
			array( SCOPED_NOTIFY_TABLE_QUEUE ),
			array(
				'user_id' => (int) $user_id,
				'blog_id' => (int) $blog_id,
			)
		);
	}

	/**
	 * Deletes everything stored for a user.
	 *
	 * Hooked to 'wpmu_delete_user'.
	 *
	 * @param int $user_id The ID of the user being deleted.
	 */
	public function hook_delete_user( $user_id ) {
		$this->delete_rows(
			array(
				SCOPED_NOTIFY_TABLE_USER_BLOG_SCHEDULES,
				SCOPED_NOTIFY_TABLE_QUEUE,
				SCOPED_NOTIFY_TABLE_SETTINGS_USER_PROFILES,
				SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS,
				SCOPED_NOTIFY_TABLE_SETTINGS_TERMS,
				SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS,
			),
			array( 'user_id' => (int) $user_id )
		);
	}

	/**
	 * Deletes everything stored for a blog.
	 *
	 * Hooked to 'wp_uninitialize_site'.
	 *
	 * @param \WP_Site|int $blog The site being deleted.
	 */
	public function hook_delete_blog( $blog ) {
		$site = get_site( $blog );
		if ( ! $site ) {
			return;
		}

		$this->delete_rows(
			array(
				SCOPED_NOTIFY_TABLE_USER_BLOG_SCHEDULES,
				SCOPED_NOTIFY_TABLE_QUEUE,
				SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS,
				SCOPED_NOTIFY_TABLE_SETTINGS_TERMS,
				SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS,
			),
			array( 'blog_id' => (int) $site->id )
		);
	}

	/**
	 * Deletes the settings on a term.
	 *
	 * Hooked to 'delete_term'.
	 *
	 * @param int $term_id The ID of the term being deleted.
	 */
	public function hook_delete_term( $term_id ) {
		$this->delete_rows(
			array( SCOPED_NOTIFY_TABLE_SETTINGS_TERMS ),
			array(
				'term_id' => (int) $term_id,
				'blog_id' => get_current_blog_id(),
			)
		);
	}

	/**
	 * Deletes the rows matching $where from each table and logs the outcome.
	 *
	 * @param string[] $tables The tables to delete from.
	 * @param array    $where  Column => value; every table has these columns.
	 */
	private function delete_rows( array $tables, array $where ): void {
		global $wpdb;
		$logger = Logger::create();
		$format = array_map( fn( $value ) => is_int( $value ) ? '%d' : '%s', $where );

		foreach ( $tables as $table ) {
			$result  = $wpdb->delete( $table, $where, $format ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$context = $where + array( 'table_name' => $table );

			if ( false === $result ) {
				$logger->error( 'Failed to delete rows from {table_name}: {db_error}', $context + array( 'db_error' => $wpdb->last_error ) );
			} elseif ( $result > 0 ) {
				$logger->debug( 'Deleted {rows_affected} rows from {table_name}.', $context + array( 'rows_affected' => $result ) );
			}
		}
	}
}
