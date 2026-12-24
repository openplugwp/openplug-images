<?php
/**
 * What goes wrong when nobody is looking: on Home, in Site Health, on the Dashboard and in the weekly summary.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_notices', __NAMESPACE__ . '\\print_notices' );
add_filter( 'site_status_tests', __NAMESPACE__ . '\\register_health_test' );
add_filter( 'openplug_weekly', __NAMESPACE__ . '\\weekly' );

/**
 * Address of a tab. The weekly summary runs where the settings page isn't loaded.
 *
 * @param string $tab Tab.
 * @return string
 */
function page_url( $tab = '' ) {
	return admin_url( 'admin.php?page=openplug-images' . ( '' === $tab ? '' : '&tab=' . $tab ) );
}

/**
 * Address that does something, for the buttons in a list of things to do.
 *
 * @param string $action See acts() in admin.php.
 * @return string
 */
function act_url( $action ) {
	return wp_nonce_url( admin_url( 'admin-post.php?action=openplug_images_' . $action ), 'openplug_images_' . $action );
}

/**
 * A weight in words, such as 310 KB or 2.4 MB.
 *
 * @param int $bytes Bytes.
 * @return string
 */
function weight( $bytes ) {
	foreach ( array( GB_IN_BYTES, MB_IN_BYTES ) as $unit ) {
		if ( $bytes >= $unit ) {
			return (string) size_format( $bytes, $bytes < 100 * $unit ? 1 : 0 );
		}
	}
	return (string) size_format( max( 0, $bytes ) );
}

/**
 * Numbers of the library.
 *
 * @return int[] all: pictures that can have a copy. waiting: those to convert. kept: those whose original was chosen.
 *               failed: with a file that could not be converted. outside and outside_left: pictures of the chosen folders, and
 *               those among them to convert. before: weight of the pictures already converted, in all
 *               their sizes. saved: how much less the copies weigh.
 */
function totals() {
	global $wpdb;
	// phpcs:disable WordPress.DB
	$out    = is_ready() ? $wpdb->get_row( 'SELECT COUNT(*) AS number, SUM(bytes) AS bytes, SUM(IF(webp + avif > 0, bytes - LEAST(IF(webp > 0, webp, bytes), IF(avif > 0, avif, bytes)), 0)) AS saved FROM ' . table() . " WHERE kind = 'f'" ) : null;
	$sum    = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, SUM(meta_value) AS total FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) GROUP BY meta_key", WEIGHT, SAVED ), OBJECT_K );
	$failed = '%' . $wpdb->esc_like( '"failed";a:' ) . '%';
	$none   = '%' . $wpdb->esc_like( '"failed";a:0:' ) . '%';
	return array(
		'all'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN (" . types_sql() . ')' ),
		'waiting' => format() ? waiting() : 0,
		'kept'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", KEEP ) ),
		'failed'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s AND meta_value NOT LIKE %s", META, $failed, $none ) ),
		'before'  => ( isset( $sum[ WEIGHT ] ) ? (int) $sum[ WEIGHT ]->total : 0 ) + ( $out ? (int) $out->bytes : 0 ),
		'saved'   => ( isset( $sum[ SAVED ] ) ? (int) $sum[ SAVED ]->total : 0 ) + ( $out ? (int) $out->saved : 0 ),
		'outside' => $out ? (int) $out->number : 0,

		'outside_left' => $out && (int) $out->number ? outside_waiting() : 0,
	);
	// phpcs:enable
}

/**
 * Pictures with copies made with another quality.
 *
 * @return int
 */
function other_quality() {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} m WHERE m.meta_key = %s AND ", META ) . other_quality_sql() ); // phpcs:ignore WordPress.DB
}

/**
 * What keeps the plugin from doing its work.
 *
 * @return array[] As Settings::todo() wants them.
 */
function problems() {
	$found = array();
	if ( ! formats() ) {
		$found[] = array(
			'state'  => 'bad',
			'title'  => __( 'This server can\'t make lighter pictures', 'openplug-images' ),
			'text'   => __( 'Its PHP has no tool that writes WebP. Your hosting can turn it on: the words for them are on the page of the plugin. Until then nothing changes on your site.', 'openplug-images' ),
			'url'    => page_url(),
			'button' => __( 'See what to ask', 'openplug-images' ),
		);
		return $found;
	}
	if ( 'disk' === paused() ) {
		$found[] = array(
			'state'  => 'bad',
			'title'  => __( 'There is no room left on the disk', 'openplug-images' ),
			'text'   => __( 'The lighter copies wait, and visitors get the original of the pictures not done. Free some room, or ask your hosting for more: then go on from here.', 'openplug-images' ),
			'url'    => act_url( 'resume' ),
			'button' => __( 'Go on', 'openplug-images' ),
		);
	}
	if ( settings()->get( '_blocked' ) && settings()->get( 'show' ) ) {
		$found[] = array(
			'state'  => 'bad',
			'title'  => __( 'Your server does not hand out the lighter copies', 'openplug-images' ),
			'text'   => __( 'A browser asked for one and did not get a picture, so visitors get the originals: nothing looks broken. Ask your hosting why files that end in .webp or .avif in the uploads folder do not open. Each time you open the page of the plugin, it is checked again.', 'openplug-images' ),
			'url'    => page_url(),
			'button' => __( 'Check again', 'openplug-images' ),
		);
	}
	return $found;
}

/**
 * Prints what is serious on the Dashboard and on the list of plugins.
 */
function print_notices() {
	$screen = get_current_screen();
	if ( ! $screen || ! current_user_can( 'manage_options' ) || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
		return;
	}
	foreach ( formats() ? problems() : array() as $problem ) {
		printf( '<div class="notice notice-error"><p><strong>%s</strong><br>%s</p><p><a class="button" href="%s">%s</a></p></div>', esc_html( $problem['title'] ), esc_html( $problem['text'] ), esc_url( $problem['url'] ), esc_html( $problem['button'] ) );
	}
}

/**
 * Adds a test to Site Health.
 *
 * @param array $tests Tests.
 * @return array
 */
function register_health_test( $tests ) {
	$tests['direct']['openplug_images'] = array(
		'label' => __( 'Lighter pictures', 'openplug-images' ),
		'test'  => __NAMESPACE__ . '\\health_test',
	);
	return $tests;
}

/**
 * Result for Site Health.
 *
 * @return array
 */
function health_test() {
	$problems = problems();
	$result   = array(
		'label'       => __( 'This site can make lighter pictures', 'openplug-images' ),
		'status'      => 'good',
		'badge'       => array(
			'label' => __( 'Performance' ), // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- The word WordPress uses.
			'color' => 'blue',
		),
		'description' => '<p>' . esc_html__( 'The server has what is needed to write the lighter formats, and nothing stopped the work.', 'openplug-images' ) . '</p>',
		'actions'     => '',
		'test'        => 'openplug_images',
	);
	if ( $problems ) {
		$result['label']       = $problems[0]['title'];
		$result['status']      = 'recommended';
		$result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', wp_list_pluck( $problems, 'text' ) ) ) . '</p>';
		$result['actions']     = current_user_can( 'manage_options' ) ? sprintf( '<p><a href="%s">%s</a></p>', esc_url( page_url() ), esc_html__( 'Open the page of the pictures', 'openplug-images' ) ) : '';
	}
	return $result;
}

/**
 * What the plugin did in the last seven days, for the summary of the suite.
 *
 * @param array $parts Parts of the summary.
 * @return array
 */
function weekly( $parts ) {
	$lines = array();
	foreach ( problems() as $problem ) {
		$lines[] = $problem['title'] . '. ' . $problem['text'];
	}
	$count = 0;
	$saved = 0;
	foreach ( (array) get_option( DAYS, array() ) as $day => $numbers ) {
		if ( is_array( $numbers ) && $day > gmdate( 'Y-m-d', time() - WEEK_IN_SECONDS ) ) {
			$count += $numbers[0];
			$saved += $numbers[1];
		}
	}
	if ( $count ) {
		/* translators: 1: number of pictures, 2: weight, such as 34 MB. */
		$lines[] = sprintf( _n( '%1$s picture was converted: %2$s less.', '%1$s pictures were converted: %2$s less, in all their sizes.', $count, 'openplug-images' ), number_format_i18n( $count ), weight( $saved ) );
	}
	if ( 'you' === paused() ) {
		$lines[] = __( 'The work on your pictures is paused, also for the new ones. Press "Go on" on its page when you like.', 'openplug-images' );
	}
	$parts['openplug-images'] = array(
		'name'       => __( 'Pictures', 'openplug-images' ),
		'url'        => page_url(),
		'capability' => 'manage_options',
		'lines'      => $lines,
	);
	return $parts;
}
