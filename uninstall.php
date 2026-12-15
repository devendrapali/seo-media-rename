<?php
/**
 * Remove plugin settings on uninstall. Renamed files are left as they are.
 *
 * @package SEO_Media_Rename
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'seomr_settings' );
