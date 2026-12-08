<?php
/**
 * WP-CLI commands for working with protected S3 media.
 *
 * The command is called 's3media' instead of 'media-s3' just because I don't want to have to type an extra hyphen right now.
 *
 * @package BU MediaS3
 */

namespace BU\Plugins\MediaS3;

/**
 * Write the site's registered image sizes to its sizes record in DynamoDB.
 *
 * The record shares a table with the BU Access Control rules. The Object
 * Lambda crops each width x height at the position the record gives that
 * size, and center-crops when there is none. Admin screens also write the
 * record when the sizes change.
 *
 * Sizes come from the theme of the site given with --url. To report on
 * every site in a network, run the command once per site:
 *
 *     wp site list --field=url | xargs -I{} wp --url={} s3media update-dynamodb-sizes --dry-run
 *
 * ## OPTIONS
 *
 * [--dry-run]
 * : Show what a write would change, without writing.
 *
 * @param array $args       Positional arguments (unused).
 * @param array $assoc_args Associative arguments.
 * @return void
 */
function update_dynamodb_sizes_cmd( $args, $assoc_args ) {
	if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) {
		report_dynamodb_sizes_change();
		return;
	}

	if ( ! refresh_dynamodb_sizes() ) {
		\WP_CLI::error( 'Could not write ' . get_sizes_record_key() . '. See the PHP error log.' );
	}

	\WP_CLI::success( 'Wrote ' . get_sizes_record_key() . ' to ' . ACCESS_RULES_TABLE . '.' );
}
\WP_CLI::add_command( 's3media update-dynamodb-sizes', __NAMESPACE__ . '\\update_dynamodb_sizes_cmd' );

/**
 * Print whether the site's record is absent, unchanged or different, and which crops a write would change.
 *
 * @since 1.3.0
 *
 * @return void
 */
function report_dynamodb_sizes_change() {
	$key = get_sizes_record_key();

	try {
		$item = new_dynamodb_client()->getItem(
			array(
				'TableName'      => ACCESS_RULES_TABLE,
				'Key'            => array( 'PK' => array( 'S' => $key ) ),
				'ConsistentRead' => true,
			)
		);
	} catch ( \Throwable $e ) {
		\WP_CLI::error( 'Could not read ' . $key . ': ' . $e->getMessage() );
	}

	$stored = isset( $item['Item']['sizes']['S'] ) ? json_decode( $item['Item']['sizes']['S'], true ) : null;
	$sizes  = wp_get_registered_image_subsizes();

	// Round-trip the sizes through JSON so they compare like the stored record, which was decoded the same way.
	if ( null === $stored ) {
		$status = 'absent';
	} elseif ( json_decode( wp_json_encode( $sizes ), true ) === $stored ) {
		$status = 'unchanged';
	} else {
		$status = 'differs';
	}

	$changes = get_lambda_crop_changes( (array) $stored, $sizes );

	\WP_CLI::line( sprintf( '%s %s, %d crop change(s)', $key, $status, count( $changes ) ) );

	if ( $changes ) {
		\WP_CLI\Utils\format_items( 'table', $changes, array( 'size-key', 'names', 'before', 'after' ) );
	}
}

/**
 * List the width x height sizes whose Object Lambda crop position differs between two sets of sizes.
 *
 * @since 1.3.0
 *
 * @param array $before Sizes in the stored record, empty if there is none.
 * @param array $after  Sizes the site registers now.
 * @return array[] Rows with 'size-key', 'names', 'before' and 'after'.
 */
function get_lambda_crop_changes( $before, $after ) {
	$before = get_lambda_crop_positions( $before );
	$after  = get_lambda_crop_positions( $after );

	$changes = array();
	foreach ( array_keys( $before + $after ) as $size_key ) {
		$from = isset( $before[ $size_key ] ) ? $before[ $size_key ]['position'] : 'center';
		$to   = isset( $after[ $size_key ] ) ? $after[ $size_key ]['position'] : 'center';

		if ( $from !== $to ) {
			$changes[] = array(
				'size-key' => $size_key,
				'names'    => isset( $after[ $size_key ] ) ? $after[ $size_key ]['names'] : $before[ $size_key ]['names'],
				'before'   => $from,
				'after'    => $to,
			);
		}
	}

	return $changes;
}

/**
 * Get the crop position the Object Lambda uses for each width x height.
 *
 * Like lookupCustomCrop.js and getOrCreateObject.js in bu-protected-s3-object-lambda, the first size with
 * a given width and height wins, and only 'top', 'bottom', 'left' and 'right' in an array crop count.
 * Anything else is a center crop.
 *
 * @since 1.3.0
 *
 * @param array $sizes Sizes keyed by name, each with 'width', 'height' and 'crop'.
 * @return array[] Keyed by 'WxH', each with 'position' and 'names'.
 */
function get_lambda_crop_positions( $sizes ) {
	$positions = array();

	foreach ( (array) $sizes as $name => $size ) {
		if ( ! isset( $size['width'], $size['height'] ) ) {
			continue;
		}

		$size_key = (int) $size['width'] . 'x' . (int) $size['height'];

		if ( isset( $positions[ $size_key ] ) ) {
			$positions[ $size_key ]['names'] .= ', ' . $name;
			continue;
		}

		$edges = array();
		if ( isset( $size['crop'] ) && is_array( $size['crop'] ) ) {
			$edges = array_intersect( $size['crop'], array( 'top', 'bottom', 'left', 'right' ) );
		}

		$positions[ $size_key ] = array(
			'position' => $edges ? implode( ',', $edges ) : 'center',
			'names'    => (string) $name,
		);
	}

	return $positions;
}

/**
 * Report on the custom crop factors for a site.
 *
 * @since 0.0.1
 *
 * @return void
 */
function get_custom_image_sizes() {
	$image_sizes = wp_get_registered_image_subsizes();

	$image_size_table = array();

	foreach ( $image_sizes as $name => $size ) {
		$size_key    = $size['width'] . 'x' . $size['height'];
		$crop_type   = gettype( $size['crop'] );
		$crop_string = 'array' === $crop_type ? implode( ' ', $size['crop'] ) : wp_json_encode( $size['crop'], true );

		$image_size_table[] = array(
			'name'     => $name,
			'width'    => $size['width'],
			'height'   => $size['height'],
			'crop'     => $crop_string,
			'size-key' => $size_key,
		);
	}

	\WP_CLI\Utils\format_items( 'table', $image_size_table, array( 'name', 'width', 'height', 'crop', 'size-key' ) );
}
\WP_CLI::add_command( 's3media get-custom-image-sizes', __NAMESPACE__ . '\\get_custom_image_sizes' );
