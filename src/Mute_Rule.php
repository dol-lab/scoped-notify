<?php
/**
 * The one rule that decides whether a user is notified.
 *
 * @package Scoped_Notify
 */

declare(strict_types=1);

namespace Scoped_Notify;

/**
 * The most specific setting wins: post, then the post's terms, then blog, then network,
 * else SCOPED_NOTIFY_DEFAULT_NOTIFICATION_STATE. Of a post's terms, any unmute wins.
 *
 * Every decision goes through notifies(): the recipient lists, the post switch and the
 * conflict lookup. Callers only fetch each level's value (the `mute` column for one trigger).
 */
final class Mute_Rule {

	/**
	 * Whether a user is notified, given their mute setting (1 mute, 0 unmute, null inherit) on each level.
	 *
	 * @param int|null $post    Setting on the post; comment triggers only.
	 * @param int[]    $terms   Settings on the post's terms; terms without one are left out.
	 * @param int|null $blog    Setting on the blog.
	 * @param int|null $network Setting on the network (the user's profile).
	 * @return bool
	 */
	public static function notifies( ?int $post = null, array $terms = array(), ?int $blog = null, ?int $network = null ): bool {
		$mute = $post ?? ( $terms ? min( $terms ) : null ) ?? $blog ?? $network;

		return null === $mute ? SCOPED_NOTIFY_DEFAULT_NOTIFICATION_STATE : 0 === $mute;
	}
}
