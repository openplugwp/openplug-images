<?php
/**
 * Plugin Name:       OPImages
 * Description:       Makes lighter WebP and AVIF copies of your pictures on your own server, and shows those to visitors.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            OpenPlugWP
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       openplug-images
 * Update URI:        https://openplugwp.com/plugins/openplug-images/
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.1.0';
const DB      = 'openplug_images_db';       // Option: version of the data, and what is known of the time before it.
const META    = '_openplug_images';         // Meta: the copies of a picture, see convert.php.
const SAVED   = '_openplug_images_saved';   // Meta: bytes its copies save.
const WEIGHT  = '_openplug_images_weight';  // Meta: bytes of its files, all the sizes together.
const PLANNED = '_openplug_images_planned'; // Meta: it is on the list of the next ones.
const KEEP    = '_openplug_images_keep';    // Meta: visitors get the original, by choice.

require_once __DIR__ . '/includes/suite.php';
require_once __DIR__ . '/includes/actions.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/job.php';
require_once __DIR__ . '/includes/index.php';
require_once __DIR__ . '/includes/credit.php';
require_once __DIR__ . '/includes/convert.php';
require_once __DIR__ . '/includes/shrink.php';
require_once __DIR__ . '/includes/folders.php';
require_once __DIR__ . '/includes/show.php';
require_once __DIR__ . '/includes/page.php';
require_once __DIR__ . '/includes/health.php';

/**
 * Loads what only the dashboard needs, and who asks for it from outside: see actions.php.
 */
function load_admin() {
	require_once __DIR__ . '/includes/one.php';
	require_once __DIR__ . '/includes/look.php';
	require_once __DIR__ . '/includes/admin.php';
	require_once __DIR__ . '/includes/abilities.php';
	require_once __DIR__ . '/includes/moves.php';
}
if ( is_admin() ) {
	load_admin();
}

/**
 * Settings of the plugin.
 *
 * @return Settings
 */
function settings() {
	static $settings = null;
	if ( null === $settings ) {
		$settings = new Settings(
			'openplug_images',
			array(
				'format'     => 'both',
				'level'      => 'balanced',
				'webp'       => 82,
				'avif'       => 60,
				'auto'       => 1,
				'show'       => 1,
				'everywhere' => 1,
				'fit'        => 1,
				'maximum'    => 2560,
				'folders'    => array(),
			),
			__NAMESPACE__ . '\\settings_page'
		);
	}
	return $settings;
}
settings();

register_activation_hook(
	__FILE__,
	function () {
		if ( prepare() ) {
			settings()->begin();
		}
		plan_daily();
		// Pictures that were waiting when the plugin was turned off.
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'openplug_images_queue' );
	}
);

register_deactivation_hook(
	__FILE__,
	function ( $network ) {
		foreach ( $network && is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $site ) {
			$site && switch_to_blog( $site );
			wp_unschedule_hook( 'openplug_images_queue' );
			wp_unschedule_hook( 'openplug_images_convert' );
			wp_unschedule_hook( 'openplug_images_daily' );
			$site && restore_current_blog();
		}
		clear_caches(); // Pages they keep still ask for the copies, which may be deleted soon.
	}
);
