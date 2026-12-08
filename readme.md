# BU Media S3

BU Media S3 is a WordPress plugin designed to work with the [Human Made S3 Uploads plugin](https://github.com/humanmade/S3-Uploads) and the BU Protected S3 Object Lambda stack. It provides additional handling for media coming from S3.

## Features

- **S3 Upload Directory**: The plugin filters the `upload_dir` hook and rewrites the values in a way that is compatible with the S3 Uploads plugin and the BU Protected S3 Object Lambda stack, redirecting all media uploads to the S3 bucket. It also changes the default upload location from `wp-content/uploads` to `files`, which is the convention for BU WordPress sites. This `/files/` path constraint is enforced on writes by this plugin and on reads by the Apache s3proxy Location regex, ensuring consistent media scoping across the system.

- **Prevent Image Scaling**: By default, WordPress generates scaled derivatives for every image size defined for the current site. This plugin sets a custom filter flag during the upload process and uses it to interpose a custom Image Editor object. This approach leverages the technique used by the S3 Uploads plugin, ensuring that the core WordPress image size metadata generation remains intact while skipping the actual resizing. This allows the BU Protected S3 Object Lambda stack to handle image resizing automatically, and preserves the attachment metadata for all defined sizes.

- **Suppress Big Image Threshold Resizing**: WordPress 5.3 introduced a feature that automatically resizes images to "web-ready" dimensions. This plugin suppresses this feature, allowing you to upload images at their full size.

- **DynamoDB Crop Data**: The BU Protected S3 Object Lambda crops each image size at the position stored in the site's `SIZES#<host>/<path>` record in DynamoDB, and center-crops when there is no record. The plugin writes that record from the site's admin screens:

  - On `admin_init` it hashes the table name, the record key and the registered image sizes. When the hash differs from the `bu_media_s3_sizes_hash` option, it writes the record and then stores the hash. A new site, a theme switch, a theme or plugin update that changes sizes, and a URL change all change the hash.
  - A failed write is logged and the hash is not stored. The next try waits 10 minutes.
  - The check runs only on a site's own admin screens and only for users who can `edit_posts`. It does not run in admin-ajax.php, admin-post.php, Network Admin, User Admin or a Customizer preview.
  - The write uses a 2-second connect timeout, a 3-second request timeout and no SDK retries.
  - Returning false from the `bu_media_s3_refresh_sizes_record` filter turns it off.

  A site nobody edits keeps its old record. After a deploy that changes image sizes, run the command below on every site. The record site-manager writes when it moves or clones a site can hold another theme's sizes until someone opens the site's admin screens. To fix it at once, run the command on the new URL.

- **Handle Site File Deletion**: When a site is deleted, this plugin handles the deletion of files from S3 and the corresponding crop data in DynamoDB. It deletes both the original and derivative images from S3.

- **WP-CLI Commands**: DynamoDB crop data can be updated via WP-CLI commands.

  - `wp s3media update-dynamodb-sizes`: Writes the site's registered image sizes to its DynamoDB record. It loads only the theme of the site given with `--url`, so a network needs one run per site:

    ```
    wp site list --field=url | xargs -I{} wp --url={} s3media update-dynamodb-sizes
    ```

  - `wp s3media get-custom-image-sizes`: Reports the custom image sizes for your site.

## Tests

Run `composer install`, then `composer test`. The PHPUnit tests in `phpunit/` use the WordPress and AWS SDK stand-ins in `phpunit/bootstrap.php`.
