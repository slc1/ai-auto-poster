<?php
/**
 * Plugin Name:       AI Auto Poster
 * Description:       Generates posts with AI (Groq or xAI Grok) from a master prompt and keywords, or copies new posts of a Facebook page, on a WP-Cron schedule.
 * Version:           1.1.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Text Domain:       ai-auto-poster
 * Domain Path:       /languages
 * Author:            slc1
 * Author URI:        https://github.com/slc1
 * Plugin URI:        https://github.com/slc1/ai-auto-poster
 * Update URI:        https://github.com/slc1/ai-auto-poster
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'GAP_VERSION', '1.1.2' );
define( 'GAP_DB_VERSION', '2' );
define( 'GAP_FILE', __FILE__ );
define( 'GAP_DIR', plugin_dir_path( __FILE__ ) );
define( 'GAP_URL', plugin_dir_url( __FILE__ ) );

require_once GAP_DIR . 'includes/class-gap-plugin.php';
require_once GAP_DIR . 'includes/class-gap-db.php';
require_once GAP_DIR . 'includes/class-gap-ai-client.php';
require_once GAP_DIR . 'includes/class-gap-image-client.php';
require_once GAP_DIR . 'includes/class-gap-lang.php';
require_once GAP_DIR . 'includes/class-gap-generator.php';
require_once GAP_DIR . 'includes/class-gap-facebook.php';
require_once GAP_DIR . 'includes/class-gap-scheduler.php';
require_once GAP_DIR . 'includes/class-gap-jobs.php';
require_once GAP_DIR . 'includes/class-gap-admin.php';
require_once GAP_DIR . 'includes/class-gap-updater.php';

register_activation_hook( __FILE__, array( 'GAP_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'GAP_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'GAP_Plugin', 'init' ) );
