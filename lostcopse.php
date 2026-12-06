<?php
/**
 * Plugin Name:       Lostcopse
 * Description:       Lightweight 404 logging with CSV export and simple 301/302 redirects. IP addresses are not stored. Nothing is sent off-site.
 * Version:           1.0.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Wood Between Studio
 * Author URI:        https://woodbetweenstudio.gumroad.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lostcopse
 *
 * @package Lostcopse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LOSTCOPSE_VERSION', '1.0.2' );
define( 'LOSTCOPSE_FILE', __FILE__ );
define( 'LOSTCOPSE_DIR', plugin_dir_path( __FILE__ ) );

require_once LOSTCOPSE_DIR . 'includes/helpers.php';
require_once LOSTCOPSE_DIR . 'includes/plugin.php';

register_activation_hook( __FILE__, 'lostcopse_activate' );
register_deactivation_hook( __FILE__, 'lostcopse_deactivate' );
