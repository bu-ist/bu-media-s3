<?php
/**
 * Media handling for S3 storage and multisite installations.
 *
 * This file contains functions to modify WordPress's default media handling behavior for multisite installations.
 * It changes the upload directory paths to use Amazon S3 instead of the local filesystem, and suppresses the generation
 * of additional image sizes during the upload process. Instead, it pre-generates metadata for these sizes without
 * creating the actual resized images. It also disables the big image size threshold to prevent WordPress from doing any resizing
 * on original media. It writes the site's custom crop record to DynamoDB from the site's admin screens.
 * When a site is deleted, it hooks into the 'wp_delete_site' action to delete the corresponding
 * media library originals and custom crop factors from AWS resources.
 *
 * @link https://developer.wordpress.org/reference/hooks/upload_dir/
 * @link https://developer.wordpress.org/reference/hooks/wp_handle_upload_prefilter/
 *
 * @package BU MediaS3
 */

namespace BU\Plugins\MediaS3;

/**
 * Modifies the upload directory paths for multisite installations to use Amazon S3.
 *
 * This function changes the base URL and directory paths of the upload directory
 * to point to an Amazon S3 bucket instead of the local filesystem. It changes the
 * the default upload directory to 'files' for all sites, accounting for both root network
 * sites and subsites.
 *
 * This function is hooked to the 'upload_dir' filter.
 *
 * @global S3_UPLOADS_BUCKET The name of the S3 bucket to use for uploads; defined in wp-config.php.
 * @param array $upload An array containing the paths and URLs for the upload directory.
 * @return array The modified array with the new paths and URLs.
 */
function s3_multisite_upload_dir( $upload ) {
	$pattern     = '#wp-content/uploads/sites/\d+#';
	$replacement = 'files';

	// If this is a subsite, replace the site-specific subdirectory with 'files'.
	if ( preg_match( $pattern, $upload['baseurl'] ) ) {
		$upload['baseurl'] = preg_replace( $pattern, $replacement, $upload['baseurl'] );
	} else {
		// If this is the main site, replace the root specific uploads directory with 'files'.
		$upload['baseurl'] = str_replace( 'wp-content/uploads', $replacement, $upload['baseurl'] );
	}

	// Change the base URL and directory paths to point to the S3 bucket.
	$upload['basedir'] = str_replace( array( 'http://', 'https://' ), 's3://' . S3_UPLOADS_BUCKET . '/', $upload['baseurl'] );
	$upload['path']    = $upload['basedir'] . $upload['subdir'];
	$upload['url']     = $upload['baseurl'] . $upload['subdir'];

	return $upload;
}
add_filter( 'upload_dir', __NAMESPACE__ . '\s3_multisite_upload_dir' );

// Add a custom filter to indicate that this is an upload request.
add_filter(
	'wp_handle_upload',
	function ( $file ) {
		// Set a custom flag to indicate that this is an upload request.
		add_filter( 'is_upload_request', '__return_true' );

		// May still want to set a generate_metadata filter here to add the file size, which seems to be getting dropped.

		// We need to pass along the original prefilter value unaltered; we're not actually changing it, just using it as a hook for the resize filter.
		return $file;
	}
);

// Add a custom filter to suppress resized image generation during the upload process.
add_filter( 'wp_image_editors', function( $editors ) {
	// Check if the custom flag indicating an upload request is set.
	if ( apply_filters('is_upload_request', false) || apply_filters('is_image_edit_request', false) ) {
		// This is an upload request, so we should use the custom image editor that skips saving the image to S3.
		// Include the custom image editor that skips saving the image to S3.
		require_once dirname( __FILE__ ) . '/s3uploads-plugin/class-skip-save-image-editor.php';

		// Add the custom image editor to the list of available editors as the first editor, so that's what WordPress uses.
		array_unshift( $editors, 'BU\Plugins\MediaS3\Skip_Save_Image_Editor' );
	}

	// Return the list of editors.
	return $editors;
} );

// Requests to edit existing images (crop/rotate/flip) need the same derivative suppression that uploads get,
// but core has no single hook that fires when an edit starts. This declares an is_image_edit_request flag
// for the REST API path and the classic admin-ajax path, so they can be detected in the wp_image_editors filter.

// This is the REST API path (block editor's edit modal). Must return $response as received.
add_filter(
	'rest_request_before_callbacks',
	function ( $response, $handler, $request ) {
		if ( 'POST' === $request->get_method() && preg_match( '#^/wp/v2/media/\d+/edit$#', $request->get_route() ) ) {
			add_filter( 'is_image_edit_request', '__return_true' );
		}

		return $response;
	},
	10,
	3
);

// Classic (non-block-editor) crop/rotate UI, via admin-ajax. Only 'save'/'scale' write new
// derivatives; 'restore' reverts to the backed-up original through a different function.
// A 'save' with target 'thumbnail' stays on the default editor: core deletes the edited full-size
// file once it has made the thumbnail, so the thumbnail itself is written to original_media, where
// the Object Lambda serves it as a pre-scaled original.
// Priority 0 is required: core's own handler for this action registers at priority 1.
add_action(
	'wp_ajax_image-editor',
	function () {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only; this action's own handler (priority 1, runs after this) nonce-checks via check_ajax_referer() before anything consequential happens, and wp_die()s if it fails.
		$do = isset( $_POST['do'] ) ? sanitize_text_field( wp_unslash( $_POST['do'] ) ) : '';
		// Read as wp_save_image() reads it. A non-string target is not 'thumbnail', so it is left to core.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the pattern keeps only [a-z0-9_-].
		$target = isset( $_REQUEST['target'] ) && is_string( $_REQUEST['target'] ) ? preg_replace( '/[^a-z0-9_-]+/i', '', wp_unslash( $_REQUEST['target'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification

		if ( 'save' === $do && 'thumbnail' === $target ) {
			return;
		}

		if ( in_array( $do, array( 'save', 'scale' ), true ) ) {
			add_filter( 'is_image_edit_request', '__return_true' );
		}
	},
	0
);

// Core's retry of an upload that failed partway creates the missing sub-sizes in a new request:
// REST post-process from the block editor, admin-ajax media-create-image-subsizes from the Media Library.
add_filter(
	'rest_request_before_callbacks',
	function ( $response, $handler, $request ) {
		if ( 'POST' === $request->get_method() && preg_match( '#^/wp/v2/media/\d+/post-process$#', $request->get_route() ) ) {
			add_filter( 'is_upload_request', '__return_true' );
		}

		return $response;
	},
	10,
	3
);

// Priority 0, before core's handler at 1.
add_action(
	'wp_ajax_media-create-image-subsizes',
	function () {
		add_filter( 'is_upload_request', '__return_true' );
	},
	0
);

// Disable WP 7.1's client-side media processing; no-op on WP < 7.1, where this filter doesn't exist yet.
add_filter( 'wp_client_side_media_processing_enabled', '__return_false' );

// Disable the big image threshold, we don't want WordPress to do any resizing at all.
add_filter( 'big_image_size_threshold', '__return_false' );

// Disable core's media deletion in wp_uninitialize_site(), which deletes everything under the upload
// basedir. That basedir can resolve to another site's media when the delete runs from Network Admin.
// An empty path disables it, leaving the wp_delete_site hook below as the only media deletion.
add_filter( 'wpmu_delete_blog_upload_dir', '__return_empty_string' );

// Write the site's sizes record from its own admin screens, where its theme is loaded.
add_action( 'admin_init', __NAMESPACE__ . '\maybe_refresh_dynamodb_sizes' );

// Add a hook to delete AWS resources when a site is deleted.
add_action(
	'wp_delete_site',
	function ( $old_site ) {
		// Add logging for site deletion actions to help with debugging and auditing.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( 'wp_delete_site: initial hook, deleting S3 files and DynamoDB entries for site %s (ID: %d)', $old_site->siteurl, $old_site->id ) );

		// Verify that this site belongs to the current network.
		if ( ! site_belongs_to_current_network( $old_site ) ) {
			// Log the attempted deletion of a site that doesn't belong to the current network.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( 'Attempted to delete S3 files for site %s which does not belong to the current network.', $old_site->siteurl ) );
			// Skip deletion to avoid accidental data loss.
			return;
		}

		// Defense in depth: refuse main-site deletion without explicit override.
		// WordPress core already prevents main site deletion from wp-admin, but this provides
		// an additional safety check at the authorization boundary where we have the site object.
		$main_site_id = get_main_site_id( $old_site->network_id );
		if ( (int) $old_site->blog_id === (int) $main_site_id ) {
			if ( ! apply_filters( 'bu_media_s3_allow_main_site_deletion', false ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'Refused to delete main-site media for %s (ID: %d) without explicit override.', $old_site->siteurl, $old_site->blog_id ) );
				return;
			}
		}

		// Delete the media library originals.
		// This may need to be wrapped in a queued job, because we can't necessarily
		// predict how long it takes to delete the files.
		delete_full_media_library( $old_site );

		// Delete the custom crop factors from DynamoDB.
		delete_dynamodb_sizes( $old_site->siteurl );

		// Log completion of site deletion actions.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( 'wp_delete_site: completed deletion of S3 files and DynamoDB entries for site %s (ID: %d)', $old_site->siteurl, $old_site->id ) );
	},
	10,
	2
);

/**
 * Check if a site belongs to the current WordPress installation.
 *
 * Protects against accidental deletion of content from mismatched sites
 * when a site has been incorrectly copied between environments. For example,
 * if a failed site content copy from www.example.edu to www-test.example.edu leaves
 * behind references to www.example.edu in the staging environment, this function
 * ensures we don't accidentally delete the www.example.edu media library from S3.
 *
 * In a multi-network installation, this checks if the site's domain matches
 * any network domain in the current installation's wp_site table.
 *
 * This check is only performed right now on site deletion, which is an infrequent action
 * that requires a high level of access. So we are not using caching or a lot of validation
 * in order to keep the code simple and reliable.
 *
 * @param WP_Site $old_site The site object being deleted.
 * @return bool True if the site belongs to the current installation, false otherwise.
 */
function site_belongs_to_current_network( $old_site ) {
	global $wpdb;

	if ( ! is_multisite() ) {
		// In non-multisite, compare the domain with current site domain.
		$current_domain = wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST );
		return wp_parse_url( $old_site->siteurl, PHP_URL_HOST ) === $current_domain;
	}

	// For multisite/multi-network, check if the domain exists in any network in this installation.
	// Query the wp_site table directly to get all network domains.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	$network_domains = $wpdb->get_col( "SELECT domain FROM {$wpdb->base_prefix}site" );

	if ( empty( $network_domains ) ) {
		// If we can't get network domains, fail safe and block deletion.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( 'Unable to retrieve network domains from wp_site table. Blocking deletion as a safety measure.' );
		return false;
	}

	// Extract domain from siteurl (which might be malformed, this is what we want to verify).
	// The siturl is what is used to delete S3 files, so we want to verify it here.
	$site_domain_from_siteurl = wp_parse_url( $old_site->siteurl, PHP_URL_HOST );

	// Check if the site's domain matches any network domain in this installation.
	foreach ( $network_domains as $network_domain ) {
		// Require exact domain match to prevent cross-environment deletion.
		// For example, this prevents sandbox.cms-devl.bu.edu from deleting www.bu.edu content.
		if ( $site_domain_from_siteurl === $network_domain ) {
			return true;
		}
	}

	// Domain not found in any network in this installation.
	return false;
}

/**
 * Add a filter to the wp_handle_replace event, declared by the enable-media-replace plugin.
 * The filter passes the post ID of the file being replaced, and we use this to delete the old rendered media library files.
 * Otherwise, the old scaled versions of the file won't be replaced with updated versions.
 */
add_filter(
	'wp_handle_replace',
	function ( $post_details ) {
		// Get the file path from the attachment ID.
		$file = get_attached_file( $post_details['post_id'] );

		// Delete the old rendered media library files for the file being replaced.
		delete_scaled_for_s3_key( $file );
	}
);
