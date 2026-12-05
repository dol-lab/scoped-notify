<?php
/**
 * Test Mute_Rule::notifies()
 *
 * @package Scoped_Notify
 */

use Scoped_Notify\Mute_Rule;

/**
 * The most specific level with a setting wins; of a post's terms, any unmute wins.
 */
class Test_Mute_Rule extends \PHPUnit\Framework\TestCase {

	/**
	 * Each level with either setting decides alone: every less specific level says the opposite.
	 *
	 * @return array
	 */
	public static function levels(): array {
		return array(
			'nothing set: the default'          => array( null, array(), null, null, SCOPED_NOTIFY_DEFAULT_NOTIFICATION_STATE ),
			'network unmuted'                   => array( null, array(), null, 0, true ),
			'network muted'                     => array( null, array(), null, 1, false ),
			'blog unmuted over network'         => array( null, array(), 0, 1, true ),
			'blog muted over network'           => array( null, array(), 1, 0, false ),
			'term unmuted over blog'            => array( null, array( 0 ), 1, 1, true ),
			'term muted over blog'              => array( null, array( 1 ), 0, 0, false ),
			'post unmuted over terms'           => array( 0, array( 1 ), 1, 1, true ),
			'post muted over terms'             => array( 1, array( 0 ), 0, 0, false ),
			'terms disagree: unmute wins'       => array( null, array( 1, 0, 1 ), 1, 1, true ),
			'all terms muted'                   => array( null, array( 1, 1 ), 0, 0, false ),
			'post muted over disagreeing terms' => array( 1, array( 0, 1 ), 0, 0, false ),
		);
	}

	/**
	 * @dataProvider levels
	 *
	 * @param int|null $post     Setting on the post.
	 * @param int[]    $terms    Settings on the post's terms.
	 * @param int|null $blog     Setting on the blog.
	 * @param int|null $network  Setting on the network.
	 * @param bool     $expected Whether the user is notified.
	 */
	public function test_most_specific_level_wins( ?int $post, array $terms, ?int $blog, ?int $network, bool $expected ) {
		$this->assertSame( $expected, Mute_Rule::notifies( $post, $terms, $blog, $network ) );
	}
}
