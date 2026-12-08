<?php
/**
 * Tests for maybe_refresh_dynamodb_sizes() and refresh_dynamodb_sizes().
 *
 * @package BU MediaS3
 */

use PHPUnit\Framework\TestCase;
use function BU\Plugins\MediaS3\maybe_refresh_dynamodb_sizes;
use function BU\Plugins\MediaS3\refresh_dynamodb_sizes;
use function BU\Plugins\MediaS3\get_sizes_record_hash;
use const BU\Plugins\MediaS3\SIZES_HASH_OPTION;

class SizesRecordRefreshTest extends TestCase {

	private $log_file;

	protected function setUp(): void {
		bms3_reset();
		$this->log_file = tempnam( sys_get_temp_dir(), 'bms3' );
		ini_set( 'error_log', $this->log_file );
	}

	protected function tearDown(): void {
		ini_restore( 'error_log' );
		unlink( $this->log_file );
	}

	private function put_calls() {
		return $GLOBALS['bms3']['put_calls'];
	}

	private function stored_hash() {
		return isset( $GLOBALS['bms3']['options'][ SIZES_HASH_OPTION ] ) ? $GLOBALS['bms3']['options'][ SIZES_HASH_OPTION ] : null;
	}

	public function test_first_admin_visit_writes_the_sites_sizes_under_its_key() {
		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 1, $this->put_calls() );
		$put = $this->put_calls()[0];
		$this->assertSame( 'test-AccessControl', $put['TableName'] );
		$this->assertSame( 'SIZES#example.test/site', $put['Item']['PK']['S'] );
		$this->assertSame( array( 'center', 'top' ), json_decode( $put['Item']['sizes']['S'], true )['responsive_profile']['crop'] );
	}

	public function test_successful_write_stores_the_hash_autoloaded() {
		maybe_refresh_dynamodb_sizes();

		$this->assertSame( get_sizes_record_hash(), $this->stored_hash() );
		$this->assertTrue( $GLOBALS['bms3']['autoload'][ SIZES_HASH_OPTION ] );
	}

	public function test_second_visit_with_unchanged_sizes_does_not_write_and_reads_one_option() {
		maybe_refresh_dynamodb_sizes();
		$GLOBALS['bms3']['option_reads'] = 0;

		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 1, $this->put_calls() );
		$this->assertSame( 1, $GLOBALS['bms3']['option_reads'] );
	}

	public function test_changed_sizes_rewrite_the_record() {
		maybe_refresh_dynamodb_sizes();
		$GLOBALS['bms3']['sizes']['responsive_profile']['crop'] = true;

		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 2, $this->put_calls() );
		$this->assertTrue( json_decode( $this->put_calls()[1]['Item']['sizes']['S'], true )['responsive_profile']['crop'] );
	}

	public function test_changed_site_url_writes_under_the_new_key() {
		maybe_refresh_dynamodb_sizes();
		$GLOBALS['bms3']['site_url'] = 'https://example.test/moved';

		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 2, $this->put_calls() );
		$this->assertSame( 'SIZES#example.test/moved', $this->put_calls()[1]['Item']['PK']['S'] );
	}

	public function test_failed_write_is_logged_and_not_stored() {
		$GLOBALS['bms3']['dynamodb'] = 'dynamodb-error';

		maybe_refresh_dynamodb_sizes();

		$this->assertNull( $this->stored_hash() );
		$this->assertStringContainsString( 'bu-media-s3: could not write SIZES#example.test/site: Connection timed out', file_get_contents( $this->log_file ) );
	}

	public function test_failed_write_waits_for_the_retry_transient_then_writes() {
		$GLOBALS['bms3']['dynamodb'] = 'dynamodb-error';
		maybe_refresh_dynamodb_sizes();
		$GLOBALS['bms3']['dynamodb'] = 'ok';

		maybe_refresh_dynamodb_sizes();
		$this->assertCount( 1, $this->put_calls() );

		$GLOBALS['bms3']['transients'] = array();
		maybe_refresh_dynamodb_sizes();
		$this->assertCount( 2, $this->put_calls() );
		$this->assertSame( get_sizes_record_hash(), $this->stored_hash() );
	}

	public function test_error_from_the_client_constructor_does_not_escape() {
		$GLOBALS['bms3']['dynamodb'] = 'constructor-error';

		$this->assertFalse( refresh_dynamodb_sizes() );
		$this->assertNull( $this->stored_hash() );
		$this->assertStringContainsString( 'not found', file_get_contents( $this->log_file ) );
	}

	public function test_admin_screen_client_has_short_timeouts_and_no_retries() {
		maybe_refresh_dynamodb_sizes();

		$args = $GLOBALS['bms3']['client_args'][0];
		$this->assertSame( 0, $args['retries'] );
		$this->assertSame( 2, $args['http']['connect_timeout'] );
		$this->assertSame( 3, $args['http']['timeout'] );
		$this->assertSame( 'test-key', $args['credentials']['key'] );
		$this->assertSame( 'us-east-1', $args['region'] );
	}

	public function test_skips_outside_a_sites_own_admin_screens() {
		$GLOBALS['bms3']['blog_admin'] = false;
		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 0, $this->put_calls() );
	}

	public function test_skips_ajax_requests() {
		$GLOBALS['bms3']['ajax'] = true;
		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 0, $this->put_calls() );
	}

	public function test_skips_customizer_previews() {
		$GLOBALS['bms3']['customize'] = true;
		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 0, $this->put_calls() );
	}

	public function test_skips_users_who_cannot_edit_posts() {
		$GLOBALS['bms3']['can'] = false;
		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 0, $this->put_calls() );
	}

	public function test_filter_turns_it_off() {
		$GLOBALS['bms3']['filters']['bu_media_s3_refresh_sizes_record'] = false;
		maybe_refresh_dynamodb_sizes();

		$this->assertCount( 0, $this->put_calls() );
		$this->assertSame( 0, $GLOBALS['bms3']['option_reads'] );
	}
}
