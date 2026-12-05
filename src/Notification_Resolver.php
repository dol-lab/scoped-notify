<?php
/**
 * Resolves who should receive notifications based on context.
 *
 * @package Scoped_Notify
 */

declare(strict_types=1);

namespace Scoped_Notify;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

// Use fully qualified names for WP classes
use WP_Post;
use WP_Comment;

/**
 * Determines notification recipients.
 */
class Notification_Resolver {
	use Static_Logger_Trait;

	/**
	 * WordPress database object.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb   WordPress database object.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Get the user IDs who should receive a notification for a triggering object.
	 *
	 * This is the single entry point for recipient resolution: it dispatches to the
	 * object specific resolvers and applies `scoped_notify_resolve_recipients` to their
	 * result. Callers must not resolve recipients by calling the object specific methods
	 * directly, or the filter is bypassed.
	 *
	 * @param object   $trigger_object The triggering object (WP_Post or WP_Comment).
	 * @param string   $channel        The notification channel (default 'mail').
	 * @param int|null $trigger_id     The ID of the trigger definition, passed on to the filter.
	 * @return array List of user IDs. Returns empty array on error.
	 * @throws \Exception If the parent post of a comment cannot be found.
	 */
	public function get_recipients( object $trigger_object, string $channel = 'mail', ?int $trigger_id = null ): array {
		$recipient_ids = array();

		if ( $trigger_object instanceof WP_Post ) {
			$recipient_ids = $this->get_recipients_for_post( $trigger_object, $channel );
		} elseif ( $trigger_object instanceof WP_Comment ) {
			$post = \get_post( (int) $trigger_object->comment_post_ID );
			if ( ! $post ) {
				throw new \Exception( \esc_html( "Could not find parent post for comment ID {$trigger_object->comment_ID}." ) );
			}
			$recipient_ids = $this->get_recipients_for_comment( $trigger_object, $post, $channel );
		}

		$recipient_ids = self::normalize_ids( $recipient_ids );

		/**
		 * Filters the recipients of a notification event.
		 *
		 * This is the final say on who gets notified: it runs after mute settings have been
		 * evaluated and after users named by an @mention have been merged in. It is also the
		 * only way to resolve recipients for object types this plugin does not handle itself.
		 *
		 * @param array    $recipient_ids  The user IDs resolved so far.
		 * @param object   $trigger_object The triggering object (WP_Post or WP_Comment).
		 * @param string   $channel        The notification channel.
		 * @param int|null $trigger_id     The ID of the trigger definition.
		 */
		$recipient_ids = \apply_filters( 'scoped_notify_resolve_recipients', $recipient_ids, $trigger_object, $channel, $trigger_id );

		return self::normalize_ids( $recipient_ids );
	}

	/**
	 * Casts a recipient list to a list of unique integer user IDs with sequential keys.
	 *
	 * @param array $user_ids The user IDs to normalize.
	 * @return array
	 */
	private static function normalize_ids( array $user_ids ): array {
		return array_values( array_unique( array_map( 'intval', $user_ids ) ) );
	}

	/**
	 * Get the user IDs who should receive a notification for a specific post publication.
	 *
	 * Does not apply `scoped_notify_resolve_recipients` - call get_recipients() instead of
	 * this method unless you deliberately want the unfiltered list.
	 *
	 * @param WP_Post $post    The post object.
	 * @param string  $channel The notification channel (default 'mail').
	 * @return array List of user IDs. Returns empty array on error (e.g., invalid post type).
	 */
	public function get_recipients_for_post( WP_Post $post, string $channel = 'mail' ): array {
		return $this->get_recipients_for_object( $post, $post, $channel );
	}

	/**
	 * Get the user IDs who should receive a notification for a specific comment.
	 *
	 * Does not apply `scoped_notify_resolve_recipients` - call get_recipients() instead of
	 * this method unless you deliberately want the unfiltered list.
	 *
	 * @param WP_Comment $comment The comment object.
	 * @param WP_Post    $post    The parent post object of the comment.
	 * @param string     $channel The notification channel (default 'mail').
	 * @return array List of user IDs. Returns empty array on error.
	 */
	public function get_recipients_for_comment( WP_Comment $comment, WP_Post $post, string $channel = 'mail' ): array {
		return $this->get_recipients_for_object( $comment, $post, $channel );
	}

	/**
	 * The blog members whom Mute_Rule notifies about a post or comment, except its author,
	 * plus the users it mentions.
	 *
	 * @param WP_Post|WP_Comment $item    The post published or the comment written.
	 * @param WP_Post            $post    The post, or the comment's post.
	 * @param string             $channel The notification channel.
	 * @return array List of user IDs. Returns empty array on error.
	 */
	private function get_recipients_for_object( WP_Post|WP_Comment $item, WP_Post $post, string $channel ): array {
		$logger     = self::logger();
		$is_comment = $item instanceof WP_Comment;
		$blog_id    = \get_current_blog_id(); // The triggering action runs in the post's blog.
		// A comment's trigger key names the type of its post.
		$trigger_key = ( $is_comment ? 'comment-' : 'post-' ) . $post->post_type;
		$trigger_id  = $this->get_trigger_id( $trigger_key, $channel );

		if ( ! $trigger_id ) {
			$logger->error(
				"Could not resolve trigger ID for '{trigger_key}' (post {post_id}) on blog {blog_id}.",
				array(
					'trigger_key' => $trigger_key,
					'post_id'     => $post->ID,
					'blog_id'     => $blog_id,
				)
			);
			return array();
		}

		$member_ids = $this->get_blog_member_ids( $blog_id );
		if ( empty( $member_ids ) ) {
			$logger->info( 'No user associated with blog {blog_id}.', array( 'blog_id' => $blog_id ) );
			return array();
		}

		// No post or term has ID 0: post notifications look up the post level for post 0, which
		// matches no row, and term 0 keeps the list valid for a post without terms.
		$term_ids = array( 0, ...User_Preferences::get_post_term_ids( $post ) );

		// One row per member with their setting on each level; Mute_Rule weighs them below.
		// Without the index hint MariaDB joins the post level through the user_id index, which
		// made the query ~6 times slower on a blog with 3000 members.
		$sql = '
			SELECT u.ID AS user_id, post.mute AS post_mute, term.mutes AS term_mutes, blog.mute AS blog_mute, network.mute AS network_mute
			FROM %i u
			LEFT JOIN %i post FORCE INDEX (PRIMARY) ON post.user_id = u.ID AND post.blog_id = %d AND post.post_id = %d AND post.trigger_id = %d
			LEFT JOIN (
				SELECT user_id, GROUP_CONCAT( DISTINCT mute ) AS mutes
				FROM %i
				WHERE blog_id = %d AND trigger_id = %d AND term_id IN (' . implode( ',', array_fill( 0, count( $term_ids ), '%d' ) ) . ')
				GROUP BY user_id
			) term ON term.user_id = u.ID
			LEFT JOIN %i blog ON blog.user_id = u.ID AND blog.blog_id = %d AND blog.trigger_id = %d
			LEFT JOIN %i network ON network.user_id = u.ID AND network.trigger_id = %d
			WHERE u.ID IN (' . implode( ',', array_fill( 0, count( $member_ids ), '%d' ) ) . ')';

		$args = array(
			$this->wpdb->users,
			SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS,
			$blog_id,
			$is_comment ? $post->ID : 0,
			$trigger_id,
			SCOPED_NOTIFY_TABLE_SETTINGS_TERMS,
			$blog_id,
			$trigger_id,
			...$term_ids,
			SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS,
			$blog_id,
			$trigger_id,
			SCOPED_NOTIFY_TABLE_SETTINGS_USER_PROFILES,
			$trigger_id,
			...$member_ids,
		);

		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery

		if ( null === $rows || '' !== $this->wpdb->last_error ) {
			$logger->error(
				'Could not read the notification settings for {trigger_key} (post {post_id}) on blog {blog_id}: {error}',
				array(
					'trigger_key' => $trigger_key,
					'post_id'     => $post->ID,
					'blog_id'     => $blog_id,
					'error'       => $this->wpdb->last_error,
				)
			);
			return array();
		}

		$author_id     = (int) ( $is_comment ? $item->user_id : $post->post_author );
		$mute          = static fn( ?string $value ): ?int => null === $value ? null : (int) $value;
		$recipient_ids = array();
		foreach ( $rows as $row ) {
			$notifies = Mute_Rule::notifies(
				post: $mute( $row->post_mute ),
				terms: null === $row->term_mutes ? array() : array_map( 'intval', explode( ',', $row->term_mutes ) ),
				blog: $mute( $row->blog_mute ),
				network: $mute( $row->network_mute ),
			);
			if ( $notifies && (int) $row->user_id !== $author_id ) {
				$recipient_ids[] = (int) $row->user_id;
			}
		}

		$recipient_ids = apply_filters_deprecated(
			'scoped_notify_filter_recipients',
			array( $recipient_ids, $item ),
			'0.4',
			'scoped_notify_resolve_recipients',
			'It runs before mentioned users are merged in, so it cannot keep a user out of the queue.'
		);

		// Mentioned users are notified whatever their settings; authors who name themselves are not.
		$content   = $is_comment ? $item->comment_content : $item->post_content;
		$mentioned = array_diff( $this->get_mentioned_user_ids( $content ), array( $author_id ) );
		return array_unique( array_merge( $recipient_ids, $mentioned ) );
	}

	/**
	 * Finds more specific notification settings that override a more general one being set.
	 *
	 * Lists blog settings (below the network) that differ from the scope just set about posts or
	 * comments, and post switches that differ about comments, the only thing a post's setting
	 * decides. Term settings have no UI and are not listed.
	 *
	 * @param Scope    $scope   The scope that was just set (Network or Blog).
	 * @param int      $user_id The ID of the user whose preferences are being checked.
	 * @param int|null $blog_id The ID of the blog, required if the scope is Blog.
	 * @return array A list of opposing, more specific settings, including their type, name, link, and current value.
	 */
	public function get_opposing_more_specific( Scope $scope, int $user_id, ?int $blog_id = null ): array {
		if ( Scope::Post === $scope ) {
			return array();
		}

		// Whether posts and comments notify at the scope just set, inheriting where it has no
		// setting; settings below it that say otherwise are the conflicts.
		$mutes    = static fn( ?Notification_Preference $pref ): array => null === $pref ? array( null, null ) : $pref->mutes();
		$blog     = $mutes( Scope::Blog === $scope ? User_Preferences::get_blog_preference( $user_id, $blog_id ) : null );
		$network  = $mutes( User_Preferences::get_network_preference( $user_id ) );
		$notifies = array_map( static fn( ?int $b, ?int $n ): bool => Mute_Rule::notifies( blog: $b, network: $n ), $blog, $network );
		$says     = static fn( Notification_Preference $pref ): array => array_map( static fn( int $mute ): bool => Mute_Rule::notifies( blog: $mute ), $pref->mutes() );

		$opposing = array();

		if ( Scope::Network === $scope ) {
			$blogs = array();
			foreach ( $this->get_preferences( SCOPED_NOTIFY_TABLE_SETTINGS_BLOGS, 'blog_id', $user_id ) as $b_id => $prefs ) {
				if ( $says( $prefs[ $b_id ] ) !== $notifies ) {
					$blogs[ $b_id ] = $prefs[ $b_id ];
				}
			}
			if ( $blogs ) {
				// Primes the site cache.
				\get_sites(
					array(
						'site__in' => array_keys( $blogs ),
						'number'   => count( $blogs ),
					)
				);
			}
			foreach ( $blogs as $b_id => $pref ) {
				$details = \get_blog_details( $b_id );
				if ( $details ) {
					$opposing[] = array(
						'type'    => __( 'Blog', 'scoped-notify' ),
						'name'    => $details->blogname,
						'link'    => \get_home_url( $b_id ),
						'setting' => $pref->get_label(),
					);
				}
			}
		}

		$posts = $this->get_preferences( SCOPED_NOTIFY_TABLE_SETTINGS_POST_COMMENTS, 'post_id', $user_id, Scope::Blog === $scope ? $blog_id : null );
		foreach ( $posts as $b_id => $prefs ) {
			$prefs = array_filter( $prefs, static fn( Notification_Preference $pref ): bool => $says( $pref )[1] !== $notifies[1] );
			if ( ! $prefs ) {
				continue;
			}
			\switch_to_blog( $b_id );
			\_prime_post_caches( array_keys( $prefs ), true, false );
			foreach ( $prefs as $p_id => $pref ) {
				$post = \get_post( $p_id );
				if ( $post ) {
					$opposing[] = array(
						'type'    => __( 'Post', 'scoped-notify' ),
						'name'    => $post->post_title,
						'link'    => \get_permalink( $post ),
						'setting' => $pref->get_label(),
					);
				}
			}
			\restore_current_blog();
		}

		return $opposing;
	}

	/**
	 * A user's mail preferences on one level, read in one query.
	 *
	 * @param string   $table     The settings table of the level.
	 * @param string   $id_column The column naming the object: blog_id on the blog level, post_id on the post level.
	 * @param int      $user_id   The user.
	 * @param int|null $blog_id   Only this blog, null for all.
	 * @return array<int, array<int, Notification_Preference>> Preference by blog ID and object ID.
	 */
	private function get_preferences( string $table, string $id_column, int $user_id, ?int $blog_id = null ): array {
		$sql  = 'SELECT s.blog_id, s.%i AS object_id, t.trigger_key, s.mute
			FROM %i s JOIN %i t ON t.trigger_id = s.trigger_id AND t.channel = %s
			WHERE s.user_id = %d AND t.trigger_key IN (%s, %s)';
		$args = array( $id_column, $table, SCOPED_NOTIFY_TABLE_TRIGGERS, User_Preferences::CHANNEL, $user_id, Trigger_Key::Post_Post->value, Trigger_Key::Comment_Post->value );
		if ( null !== $blog_id ) {
			$sql   .= ' AND s.blog_id = %d';
			$args[] = $blog_id;
		}

		$mutes = array();
		foreach ( $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
			$mutes[ (int) $row->blog_id ][ (int) $row->object_id ][ $row->trigger_key ] = (int) $row->mute;
		}

		$prefs = array();
		foreach ( $mutes as $b_id => $objects ) {
			foreach ( $objects as $o_id => $mute ) {
				$pref = Notification_Preference::from_mutes( $mute[ Trigger_Key::Post_Post->value ] ?? null, $mute[ Trigger_Key::Comment_Post->value ] ?? null );
				if ( null !== $pref ) {
					$prefs[ $b_id ][ $o_id ] = $pref;
				}
			}
		}
		return $prefs;
	}

	/**
	 * Extracts mentioned user IDs from content: `@login` or `@nicename`.
	 *
	 * Dots may occur inside a name (logins like `first.last`), not at its end, so a mention can
	 * end a sentence. An `@` right after a name character is part of an email address, not a mention.
	 *
	 * @param string $content The content to scan (post_content or comment_content).
	 * @return array List of user IDs mentioned.
	 */
	public function get_mentioned_user_ids( string $content ): array {
		$mentioned_ids = array();
		if ( \preg_match_all( '/(?<![\w.-])@([\w-]+(?:\.[\w-]+)*)/', $content, $matches ) ) {
			foreach ( array_unique( $matches[1] ) as $name ) {
				$user = \get_user_by( 'login', $name );
				$user = $user ? $user : \get_user_by( 'slug', $name );
				if ( $user ) {
					$mentioned_ids[] = $user->ID;
				}
			}
		}
		return array_map( 'intval', array_unique( $mentioned_ids ) );
	}

	/**
	 * Get the trigger ID for a given key and channel.
	 *
	 * @param string $trigger_key The trigger key (e.g., 'post-post').
	 * @param string $channel     The notification channel.
	 * @return int|null Trigger ID or null if not found.
	 */
	public function get_trigger_id( string $trigger_key, string $channel ): ?int {
		$logger = self::logger();

		$sql = $this->wpdb->prepare(
			'SELECT trigger_id FROM ' . SCOPED_NOTIFY_TABLE_TRIGGERS . ' WHERE trigger_key = %s AND channel = %s',
			$trigger_key,
			$channel
		);

		$trigger_id = $this->wpdb->get_var( $sql );

		if ( null === $trigger_id ) {
			$logger->warning(
				"Could not find trigger ID for key '{trigger_key}' and channel '{channel}' in table '{table_name}'.",
				array(
					'trigger_key' => $trigger_key,
					'channel'     => $channel,
					'table_name'  => SCOPED_NOTIFY_TABLE_TRIGGERS,
				)
			);
			return null;
		}

		return (int) $trigger_id;
	}

	/**
	 * Placeholder: Get user IDs associated with a specific blog.
	 * Needs implementation, likely using get_users() with blog_id filter.
	 *
	 * @param int $blog_id The blog ID.
	 * @return integer[] List of user IDs. Returns empty array if no users found or on error.
	 */
	public function get_blog_member_ids( int $blog_id ): array {
		$logger = self::logger();

		if ( ! \function_exists( 'get_users' ) ) {
			$logger->error( 'get_users() function not available.' );
			return array();
		}

		// Check if the blog exists and is not archived, deleted, or spammed.
		$blog_details = \get_blog_details( $blog_id );
		if ( ! $blog_details || $blog_details->archived || $blog_details->deleted || $blog_details->spam ) {
			$logger->warning(
				'Blog ID {blog_id} is invalid or not accessible.',
				array( 'blog_id' => $blog_id )
			);
			return array();
		}

		$user_ids = \get_users(
			array(
				'blog_id' => $blog_id,
				'fields'  => 'ID', // Only retrieve user IDs
			)
		);

		if ( \is_wp_error( $user_ids ) ) {
			/** @var \WP_Error $error_object */ // PHPDoc hint for linters
			$error_object = $user_ids;
			$logger->error(
				'Error retrieving users for blog {blog_id}: {error_message}',
				array(
					'blog_id'       => $blog_id,
					'error_message' => $error_object->get_error_message(),
				)
			);
			return array();
		}

		// Ensure it's always an array of integers
		return array_map( 'intval', $user_ids );
	}
} // End class Notification_Resolver
