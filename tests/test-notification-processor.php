<?php
/**
 * Test Notification_Processor logic, specifically chunking and timeouts.
 *
 * @package Scoped_Notify
 */

/**
 * Testable subclass to mock time functions.
 */
class Testable_Notification_Processor extends \Scoped_Notify\Notification_Processor {
	/**
	 * Mock current time.
	 * @var int
	 */
	public $mock_current_time = 0;

	/**
	 * Mock max execution time.
	 * @var int
	 */
	public $mock_max_execution_time = 300;

	protected function get_current_time(): int {
		return $this->mock_current_time ?: time();
	}

	protected function get_max_execution_time(): int {
		return $this->mock_max_execution_time;
	}
}

class Scoped_Notify_Notification_Processor_Test extends WP_UnitTestCase {

	/**
	 * Processor instance.
	 *
	 * @var Testable_Notification_Processor
	 */
	private $processor;

	public function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->processor = new Testable_Notification_Processor( $wpdb, SCOPED_NOTIFY_TABLE_QUEUE );

		// Ensure tables are clean
		$wpdb->query( 'TRUNCATE TABLE ' . SCOPED_NOTIFY_TABLE_QUEUE );
	}

	public function tearDown(): void {
		parent::tearDown();
		delete_site_option( SCOPED_NOTIFY_MAIL_CHUNK_SIZE );
		remove_all_filters( 'scoped_notify_third_party_send_mail_notification' );
		remove_all_filters( 'scoped_notify_send_recipients' );
	}

	public function test_send_recipients_filter_excludes_users_before_send() {
		global $wpdb;

		$user_ids = $this->factory()->user->create_many( 3 );
		$post_id  = $this->factory()->post->create();

		// Clear queue polluted by the hook on post creation.
		$wpdb->query( 'TRUNCATE TABLE ' . SCOPED_NOTIFY_TABLE_QUEUE );

		$blog_id = get_current_blog_id();
		foreach ( $user_ids as $uid ) {
			$wpdb->insert(
				SCOPED_NOTIFY_TABLE_QUEUE,
				array(
					'blog_id'       => $blog_id,
					'user_id'       => $uid,
					'object_id'     => $post_id,
					'object_type'   => 'post',
					'trigger_id'    => 1,
					'status'        => 'pending',
					'created_at'    => current_time( 'mysql' ),
					'reason'        => 'new_post',
					'schedule_type' => 'immediate',
				)
			);
		}

		// Stand in for an integration (e.g. spaces-core) that drops a flagged account:
		// the middle user must not be mailed.
		$excluded = (int) $user_ids[1];
		add_filter(
			'scoped_notify_send_recipients',
			static fn( $users ) => array_values(
				array_filter( $users, static fn( $u ) => (int) $u->ID !== $excluded )
			)
		);

		$mailed = array();
		add_filter(
			'scoped_notify_third_party_send_mail_notification',
			function ( $sent, $chunk ) use ( &$mailed ) {
				foreach ( $chunk as $u ) {
					$mailed[] = (int) $u->ID;
				}
				return true;
			},
			10,
			2
		);

		$this->processor->mock_current_time = time();
		$processed                          = $this->processor->process_queue( 10 );

		// Only the two active users are mailed and counted as processed.
		$this->assertEqualsCanonicalizing( array( (int) $user_ids[0], (int) $user_ids[2] ), $mailed );
		$this->assertEquals( 2, $processed );

		// The excluded user's row is terminal (orphaned), never left pending for a retry.
		$this->assertEquals( 'orphaned', $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . SCOPED_NOTIFY_TABLE_QUEUE . ' WHERE user_id = %d', $excluded ) ) );
		$this->assertEquals( 0, $wpdb->get_var( 'SELECT COUNT(*) FROM ' . SCOPED_NOTIFY_TABLE_QUEUE . " WHERE status = 'pending'" ) );
	}

	public function test_user_chunking_logic() {
		global $wpdb;

		// 1. Create Users
		$user_ids = $this->factory()->user->create_many( 5 );

		// 2. Create Notification Item
		$post_id = $this->factory()->post->create();

		// Clear queue polluted by the hook on post creation
		$wpdb->query( 'TRUNCATE TABLE ' . SCOPED_NOTIFY_TABLE_QUEUE );

		$blog_id    = get_current_blog_id();
		$trigger_id = 1;

		// Insert users into queue
		foreach ( $user_ids as $uid ) {
			$wpdb->insert(
				SCOPED_NOTIFY_TABLE_QUEUE,
				array(
					'blog_id'       => $blog_id,
					'user_id'       => $uid,
					'object_id'     => $post_id,
					'object_type'   => 'post',
					'trigger_id'    => $trigger_id,
					'status'        => 'pending',
					'created_at'    => current_time( 'mysql' ),
					'reason'        => 'new_post',
					'schedule_type' => 'immediate',
				)
			);
		}

		// 3. Set Chunk Size to 2
		update_site_option( SCOPED_NOTIFY_MAIL_CHUNK_SIZE, 2 );

		// 4. Mock Sending to count chunks
		$chunk_counts = 0;
		add_filter(
			'scoped_notify_third_party_send_mail_notification',
			function ( $sent, $chunk ) use ( &$chunk_counts ) {
				$chunk_counts++;
				return true; // Mark as sent so we don't actually mail
			},
			10,
			2
		);

		// 5. Process
		$this->processor->mock_current_time = time(); // Set a baseline time
		$processed = $this->processor->process_queue( 10 );

		// 6. Assertions
		// 5 users, chunk size 2 => 3 chunks (2, 2, 1)
		$this->assertEquals( 3, $chunk_counts, 'Should have processed 3 chunks.' );
		$this->assertEquals( 5, $processed, 'Should have processed 5 users.' );

		// Verify all users are 'sent'
		$pending_count = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . SCOPED_NOTIFY_TABLE_QUEUE . " WHERE status = 'pending'" );
		$sent_count    = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . SCOPED_NOTIFY_TABLE_QUEUE . " WHERE status = 'sent'" );

		$this->assertEquals( 0, $pending_count );
		$this->assertEquals( 5, $sent_count );
	}

	public function test_timeout_handling() {
		global $wpdb;

		// 1. Create Users
		$user_ids = $this->factory()->user->create_many( 3 );

		// 2. Create Notification Item
		$post_id = $this->factory()->post->create();

		// Clear queue polluted by the hook on post creation
		$wpdb->query( 'TRUNCATE TABLE ' . SCOPED_NOTIFY_TABLE_QUEUE );

		$blog_id    = get_current_blog_id();
		$trigger_id = 1;

		foreach ( $user_ids as $uid ) {
			$wpdb->insert(
				SCOPED_NOTIFY_TABLE_QUEUE,
				array(
					'blog_id'       => $blog_id,
					'user_id'       => $uid,
					'object_id'     => $post_id,
					'object_type'   => 'post',
					'trigger_id'    => $trigger_id,
					'status'        => 'pending',
					'created_at'    => current_time( 'mysql' ),
					'reason'        => 'new_post',
					'schedule_type' => 'immediate',
				)
			);
		}

		// 3. Set Chunk Size to 1
		update_site_option( SCOPED_NOTIFY_MAIL_CHUNK_SIZE, 1 );

		// 4. Setup Mock Time
		$start_time = 1000000;
		$this->processor->mock_current_time = $start_time;
		// Set max execution time to 10 seconds.
		// The processor calculates limit as 80% of max = 8 seconds.
		$this->processor->mock_max_execution_time = 10;

		// Hook to advance time on each send
		add_filter(
			'scoped_notify_third_party_send_mail_notification',
			function ( $sent, $chunk ) {
				// Advance time by 9 seconds.
				// 1st chunk: Time becomes 1000009. Elapsed = 9s.
				// Limit is 8s.
				// Check is done at START of loop (time - start > limit).
				// First chunk processes fine.
				// Loop continues.
				// Next check: (1000009 - 1000000) = 9 > 8. Break.
				$this->processor->mock_current_time += 9;
				return true;
			},
			10,
			2
		);

		// 5. Process
		$processed = $this->processor->process_queue( 10 );

		// 6. Assertions
		// Should have processed only 1 user (the first chunk)
		$this->assertEquals( 1, $processed, 'Should have stopped after first chunk due to timeout.' );

		// Verify statuses
		$sent_count       = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . SCOPED_NOTIFY_TABLE_QUEUE . " WHERE status = 'sent'" );
		$pending_count    = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . SCOPED_NOTIFY_TABLE_QUEUE . " WHERE status = 'pending'" );
		$processing_count = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . SCOPED_NOTIFY_TABLE_QUEUE . " WHERE status = 'processing'" );

		$this->assertEquals( 1, $sent_count, 'First user should be sent.' );
		$this->assertEquals( 2, $pending_count, 'Remaining users should be pending.' );
		$this->assertEquals( 0, $processing_count, 'No users should be left in processing.' );
	}

	/**
	 * Links in a notification carry the channel they came through, before their fragment.
	 */
	public function test_links_carry_their_origin() {
		$this->assertSame( 'https://example.org/a/?via=mail#comment-9', \Scoped_Notify\Notification_Processor::origin_link( 'https://example.org/a/#comment-9', 'mail' ) );

		$post_id = self::factory()->post->create();
		$item    = new \Scoped_Notify\Notification_Item( get_current_blog_id(), $post_id, 'post', 0, 'new_post' );
		$format  = new ReflectionMethod( \Scoped_Notify\Notification_Processor::class, 'format_mail_message' );
		$format->setAccessible( true );
		$link = esc_url( add_query_arg( 'via', 'mail', get_permalink( $post_id ) ) );
		$this->assertStringContainsString( "href=\"$link\"", $format->invoke( $this->processor, get_post( $post_id ), $item ) );
	}

	/**
	 * A statement chosen as deadlock victim runs again; other errors do not.
	 */
	public function test_query_retries_on_deadlock() {
		$errors = array( 'Deadlock found when trying to get lock; try restarting transaction', '' );
		$db     = $this->getMockBuilder( wpdb::class )->disableOriginalConstructor()->onlyMethods( array( 'query' ) )->getMock();
		$db->expects( $this->exactly( 2 ) )->method( 'query' )->willReturnCallback(
			function () use ( $db, &$errors ) {
				$db->last_error = array_shift( $errors );
				return '' === $db->last_error ? 3 : false;
			}
		);
		$retry = new ReflectionMethod( \Scoped_Notify\Notification_Processor::class, 'query_with_retry' );
		$retry->setAccessible( true );
		$this->assertSame( 3, $retry->invoke( new \Scoped_Notify\Notification_Processor( $db, SCOPED_NOTIFY_TABLE_QUEUE ), 'UPDATE x' ) );

		$db = $this->getMockBuilder( wpdb::class )->disableOriginalConstructor()->onlyMethods( array( 'query' ) )->getMock();
		$db->expects( $this->once() )->method( 'query' )->willReturnCallback(
			function () use ( $db ) {
				$db->last_error = 'Unknown column';
				return false;
			}
		);
		$this->assertFalse( $retry->invoke( new \Scoped_Notify\Notification_Processor( $db, SCOPED_NOTIFY_TABLE_QUEUE ), 'UPDATE x' ) );
	}

	/**
	 * Lines for the error log go to `scoped_notify_log` when something listens.
	 */
	public function test_error_log_lines_go_to_the_log_action() {
		$lines = array();
		$keep  = function ( ...$args ) use ( &$lines ) {
			$lines[] = $args;
		};
		add_action( 'scoped_notify_log', $keep, 10, 3 );
		( new \Scoped_Notify\Logger\Error_Log() )->error( 'Boom', array( 'error' => 'x' ) );
		remove_action( 'scoped_notify_log', $keep, 10 );
		$this->assertSame( array( array( 'error', 'Boom {"error":"x"}', 'scoped-notify' ) ), $lines );
	}

	/**
	 * A failed chunk is logged once, with the item and wp_mail()'s reason, without addresses.
	 */
	public function test_failed_chunk_logs_item_and_reason() {
		global $wpdb;

		$user_id = $this->factory()->user->create( array( 'user_email' => 'dead@example.org' ) );
		$post_id = $this->factory()->post->create( array( 'post_author' => $this->factory()->user->create() ) );
		$wpdb->query( 'TRUNCATE TABLE ' . SCOPED_NOTIFY_TABLE_QUEUE ); // phpcs:ignore WordPress.DB
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			SCOPED_NOTIFY_TABLE_QUEUE,
			array(
				'blog_id'       => get_current_blog_id(),
				'user_id'       => $user_id,
				'object_id'     => $post_id,
				'object_type'   => 'post',
				'trigger_id'    => 1,
				'status'        => 'pending',
				'created_at'    => current_time( 'mysql' ),
				'reason'        => 'new_post',
				'schedule_type' => 'immediate',
			)
		);

		// PHPMailer throws on a mail without recipients, which wp_mail() reports through wp_mail_failed.
		$fail   = static fn( $phpmailer ) => $phpmailer->clearAllRecipients();
		$reason = '';
		$note   = function ( $error ) use ( &$reason ) {
			$reason = $error->get_error_message();
		};
		$lines  = array();
		$keep   = function ( $level, $message ) use ( &$lines ) {
			$lines[ $message ] = $level;
		};
		add_action( 'phpmailer_init', $fail );
		add_action( 'wp_mail_failed', $note );
		add_action( 'scoped_notify_log', $keep, 10, 2 );
		$this->processor->process_queue( 10 );
		remove_action( 'scoped_notify_log', $keep );
		remove_action( 'wp_mail_failed', $note );
		remove_action( 'phpmailer_init', $fail );

		$this->assertEquals( 'failed', $wpdb->get_var( 'SELECT status FROM ' . SCOPED_NOTIFY_TABLE_QUEUE ) ); // phpcs:ignore WordPress.DB
		$errors = array_keys( $lines, 'error', true );
		$this->assertNotSame( '', $reason );
		$this->assertSame( array( "Mail 1 of 1 failed for blog_id 1, object_id {$post_id}, object_type post, trigger_id 1, 1 recipients marked failed: {$reason}" ), $errors );
	}
}
