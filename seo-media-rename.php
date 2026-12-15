<?php
/**
 * Plugin Name:       SEO Media Rename
 * Description:       Rename media files with SEO-friendly names on upload (post title, site URL, date, custom fields and more), clean accents and special characters, auto-fill ALT text and titles, rename existing media in bulk and keep post content links in sync.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Devendra Pali
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       seo-media-rename
 *
 * @package SEO_Media_Rename
 */

defined( 'ABSPATH' ) || exit;

define( 'SEOMR_VERSION', '1.0.0' );
define( 'SEOMR_FILE', __FILE__ );
define( 'SEOMR_DIR', plugin_dir_path( __FILE__ ) );
define( 'SEOMR_URL', plugin_dir_url( __FILE__ ) );

require_once SEOMR_DIR . 'includes/class-seomr-settings.php';
require_once SEOMR_DIR . 'includes/class-seomr-namer.php';
require_once SEOMR_DIR . 'includes/class-seomr-file-renamer.php';
require_once SEOMR_DIR . 'includes/class-seomr-upload.php';
require_once SEOMR_DIR . 'includes/class-seomr-admin.php';

SEOMR_Settings::init();
SEOMR_Upload::init();
SEOMR_Admin::init();

register_activation_hook(
	__FILE__,
	static function () {
		add_option( SEOMR_Settings::OPTION, SEOMR_Settings::defaults() );
	}
);
