<?php
/**
 * @package Scoped_Notify
 */

declare(strict_types=1);

namespace Scoped_Notify;

enum Notification_Preference: string {
	case Posts_Only         = 'posts-only';
	case Posts_And_Comments = 'posts-and-comments';
	case No_Notifications   = 'no-notifications';

	/**
	 * The preference a level's two mail settings stand for.
	 *
	 * @param int|null $post    Mute of the post trigger (1 mute, 0 unmute, null none).
	 * @param int|null $comment Mute of the comment trigger.
	 * @return self|null Null if a setting is missing or the pair is one no preference writes.
	 */
	public static function from_mutes( ?int $post, ?int $comment ): ?self {
		return match ( array( $post, $comment ) ) {
			array( 0, 0 ) => self::Posts_And_Comments,
			array( 0, 1 ) => self::Posts_Only,
			array( 1, 1 ) => self::No_Notifications,
			default       => null,
		};
	}

	/**
	 * The mutes this preference writes, the inverse of from_mutes().
	 *
	 * @return array{int, int} Mute of the post trigger and of the comment trigger.
	 */
	public function mutes(): array {
		return match ( $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- An enum method has $this.
			self::Posts_And_Comments => array( 0, 0 ),
			self::Posts_Only         => array( 0, 1 ),
			self::No_Notifications   => array( 1, 1 ),
		};
	}

	/**
	 * Get human-readable label for the preference.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return match ( $this ) {
			self::Posts_Only            => esc_html__( 'For Posts', 'scoped-notify' ),
			self::Posts_And_Comments    => esc_html__( 'For Posts and Comments', 'scoped-notify' ),
			self::No_Notifications      => esc_html__( 'No Notifications', 'scoped-notify' ),
		};
	}
}
