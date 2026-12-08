<?php
/**
 * Functions associated with managing custom size records in dynamodb.
 *
 * @package BU MediaS3
 */

namespace BU\Plugins\MediaS3;

use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Exception\DynamoDbException;
use Aws\Exception\AwsException;

/**
 * Option holding the hash of the sizes record last written for the site.
 *
 * @since 1.3.0
 */
const SIZES_HASH_OPTION = 'bu_media_s3_sizes_hash';

/**
 * Transient set for 10 minutes after a failed write, so a failing site does not retry on every admin screen.
 *
 * @since 1.3.0
 */
const SIZES_RETRY_TRANSIENT = 'bu_media_s3_sizes_retry';

/**
 * Get the DynamoDB client.
 *
 * Relies on credentials being defined elsewhere.
 *
 * @since 0.0.1
 *
 * @param array $args Options merged over the defaults.
 * @return DynamoDbClient The DynamoDB client.
 */
function new_dynamodb_client( $args = array() ) {
	$client = new DynamoDbClient(
		array_replace_recursive(
			array(
				'region'      => 'us-east-1',
				'version'     => 'latest',
				'credentials' => array(
					'key'    => S3_UPLOADS_KEY, // Defined outside of the repo.
					'secret' => S3_UPLOADS_SECRET,
				),
			),
			$args
		)
	);
	return $client;
}

/**
 * Get the key of the current site's sizes record, such as SIZES#www.bu.edu/online.
 *
 * The Object Lambda builds the same key from an image URL.
 *
 * @since 1.3.0
 *
 * @return string
 */
function get_sizes_record_key() {
	return 'SIZES#' . str_replace( array( 'http://', 'https://' ), '', get_site_url() );
}

/**
 * Get the image sizes registered in the current request as JSON.
 *
 * @since 1.3.0
 *
 * @return string
 */
function get_sizes_record_json() {
	return wp_json_encode( wp_get_registered_image_subsizes() );
}

/**
 * Hash the table, key and sizes of the current site's record.
 *
 * Including the table means a change to ACCESS_RULES_TABLE writes the record to the new table.
 *
 * @since 1.3.0
 *
 * @return string
 */
function get_sizes_record_hash() {
	return md5( wp_json_encode( array( ACCESS_RULES_TABLE, get_sizes_record_key(), get_sizes_record_json() ) ) );
}

/**
 * Update the DynamoDB table with the custom crop factors for a site.
 *
 * Takes the output of wp_get_registered_image_subsizes(), encodes it to JSON, and writes it to the DynamoDB table.
 * The DynamoDB table name is set as a global and is also used by bu-access-control.
 *
 * The sizes come from the theme loaded in this request. After switch_to_blog() that is still the original
 * site's theme, so the other site's record gets the wrong sizes.
 *
 * @since 0.0.1
 *
 * @param array $client_args Options passed to new_dynamodb_client().
 * @return \Aws\Result|\Exception The putItem result, or the exception it threw.
 */
function update_dynamodb_sizes( $client_args = array() ) {

	$client = new_dynamodb_client( $client_args );

	try {
		$result = $client->putItem(
			array(
				'TableName' => ACCESS_RULES_TABLE, // Defined in the config file.
				'Item'      => array(
					'PK'    => array( 'S' => get_sizes_record_key() ),
					'sizes' => array( 'S' => get_sizes_record_json() ),
				),
			)
		);
		return $result;
	} catch ( DynamoDbException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $e->getMessage() );
		return $e;
	} catch ( AwsException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $e->getMessage() );
		return $e;
	}
}

/**
 * Write the current site's sizes record, then save its hash.
 *
 * The hash is saved only when the write succeeds, so a failed write is tried again.
 *
 * @since 1.3.0
 *
 * @param array $client_args Options passed to new_dynamodb_client().
 * @return bool Whether the record was written.
 */
function refresh_dynamodb_sizes( $client_args = array() ) {
	if ( ! defined( 'ACCESS_RULES_TABLE' ) || ! defined( 'S3_UPLOADS_KEY' ) || ! defined( 'S3_UPLOADS_SECRET' ) ) {
		return false;
	}

	$hash = get_sizes_record_hash();

	// update_dynamodb_sizes() returns AWS errors. Anything else, such as a bad client option, is thrown.
	try {
		$result = update_dynamodb_sizes( $client_args );
	} catch ( \Throwable $e ) {
		$result = $e;
	}

	if ( $result instanceof \Throwable ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( 'bu-media-s3: could not write ' . get_sizes_record_key() . ': ' . $result->getMessage() );
		return false;
	}

	update_option( SIZES_HASH_OPTION, $hash, true );
	return true;
}

/**
 * On admin_init, write the site's sizes record if its hash has changed.
 *
 * A new site, a theme switch, a size change and a URL change all change the hash. Short timeouts and no
 * retries keep an unreachable DynamoDB from holding up the screen for more than about 3 seconds, and a
 * failed write waits 10 minutes before the next try.
 *
 * @since 1.3.0
 *
 * @return void
 */
function maybe_refresh_dynamodb_sizes() {
	if ( ! defined( 'ACCESS_RULES_TABLE' ) ) {
		return;
	}

	// Keep the write to page views of the site's own admin screens. is_blog_admin() is false in admin-ajax.php,
	// admin-post.php, Network Admin and User Admin. async-upload.php sets DOING_AJAX only for media modal uploads.
	// A Customizer theme preview registers the previewed theme's sizes, not the active theme's.
	if ( ! is_blog_admin() || wp_doing_ajax() || is_customize_preview() || ! current_user_can( 'edit_posts' ) ) {
		return;
	}

	/**
	 * Filters whether admin screens write the site's sizes record.
	 *
	 * @param bool $enabled Default true.
	 */
	if ( ! apply_filters( 'bu_media_s3_refresh_sizes_record', true ) ) {
		return;
	}

	if ( get_option( SIZES_HASH_OPTION ) === get_sizes_record_hash() || get_transient( SIZES_RETRY_TRANSIENT ) ) {
		return;
	}

	$written = refresh_dynamodb_sizes(
		array(
			'retries' => 0,
			'http'    => array(
				'connect_timeout' => 2,
				'timeout'         => 3,
			),
		)
	);

	if ( ! $written ) {
		set_transient( SIZES_RETRY_TRANSIENT, 1, 10 * MINUTE_IN_SECONDS );
	}
}

/**
 * Delete the custom crop factors for a site from the DynamoDB table.
 *
 * @param string $siteurl The siteurl as reported by get_site_url().
 * @return array|bool The result of the DynamoDB deleteItem operation.
 */
function delete_dynamodb_sizes( $siteurl ) {
	$client = new_dynamodb_client();

	// Calculate the site slug for the primary key.
	$site_key = str_replace( array( 'http://', 'https://' ), '', $siteurl );

	// Delete the sizes record from the DynamoDB table.
	try {
		$result = $client->deleteItem(
			array(
				'TableName' => ACCESS_RULES_TABLE, // Defined in the config file.
				'Key'       => array(
					'PK' => array( 'S' => "SIZES#{$site_key}" ),
				),
			)
		);
		return $result;
	} catch ( DynamoDbException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $e->getMessage() );
		return $e;
	} catch ( AwsException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $e->getMessage() );
		return $e;
	}

	// Final return in case of error.
	return false;
}
