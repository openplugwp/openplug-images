<?php
/**
 * Before and after: three photos of the site, with a line to drag, for each quality one can choose.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

add_action( 'wp_ajax_openplug_images_sample', __NAMESPACE__ . '\\ajax_sample' );

/**
 * The only first step: how light, with the photos of the site to see it.
 *
 * @return array
 */
function setup_steps() {
	return array(
		'look' => array(
			'title'  => __( 'How light should your pictures be?', 'openplug-images' ),
			'text'   => esc_html__( 'Drag the line on your photos: the original on one side, the lighter one on the other. If you can\'t tell them apart, neither can your visitors.', 'openplug-images' ),
			'fields' => array( 'level' => array( 'options' => array_diff_key( level_field()['options'], array( 'custom' => 1 ) ) ) ),
			'render' => __NAMESPACE__ . '\\render_look',
			'button' => __( 'Make my pictures lighter', 'openplug-images' ),
			'save'   => __NAMESPACE__ . '\\save_look',
			'done'   => __( 'Done. From now on every new picture gets a lighter copy by itself.', 'openplug-images' ),
		),
	);
}

/**
 * Saves the quality and starts the work on the library.
 *
 * @param array $values Values of the step.
 * @return array
 */
function save_look( array $values ) {
	settings()->update( $values ); // Before the work starts.
	start_job();
	return $values;
}

/**
 * Three photos of the site to compare: recent ones, large enough to see something.
 *
 * @return int[]
 */
function photos() {
	global $wpdb;
	// phpcs:ignore WordPress.DB
	$ids   = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg', 'image/png') ORDER BY post_mime_type = 'image/png', ID DESC LIMIT 60" ) );
	$found = array();
	update_meta_cache( 'post', $ids );
	foreach ( $ids as $id ) {
		if ( '' !== sample_file( $id ) ) {
			$found[] = $id;
			if ( 3 === count( $found ) ) {
				break;
			}
		}
	}
	return $found;
}

/**
 * The file of a photo that is good to compare: not too small to see, not too large to be quick.
 *
 * @param int $id Attachment ID.
 * @return string Path. Empty if there is none.
 */
function sample_file( $id ) {
	$data   = wp_get_attachment_metadata( $id );
	$folder = folder( $id );
	$best   = '';
	$width  = 0;
	$all    = isset( $data['sizes'] ) && is_array( $data['sizes'] ) ? array_values( $data['sizes'] ) : array();
	$all[]  = array(
		'file'   => wp_basename( (string) get_attached_file( $id ) ),
		'width'  => isset( $data['width'] ) ? $data['width'] : 0,
		'height' => isset( $data['height'] ) ? $data['height'] : 0,
	);
	foreach ( '' === $folder ? array() : $all as $size ) {
		if ( isset( $size['file'], $size['width'], $size['height'] ) && $size['width'] >= 500 && $size['width'] <= 1600 && $size['height'] <= 1600 && $size['width'] > $width && is_file( $folder . '/' . wp_basename( $size['file'] ) ) ) {
			$width = (int) $size['width'];
			$best  = $folder . '/' . wp_basename( $size['file'] );
		}
	}
	return $best;
}

/**
 * Prints the comparison. The script fills it, and follows the choice in the form beside it.
 */
function render_look() {
	$ids = formats() ? photos() : array();
	if ( ! $ids ) {
		echo '<div class="card openplug-panel openplug-empty"><strong>' . esc_html__( 'Before and after', 'openplug-images' ) . '</strong><p>' . esc_html__( 'When there are photos in the Media Library, here you see three of them, before and after.', 'openplug-images' ) . '</p></div>';
		return;
	}
	$data = array(
		'url'    => admin_url( 'admin-ajax.php' ),
		'nonce'  => wp_create_nonce( 'openplug_images_sample' ),
		'ids'    => $ids,
		'wait'   => __( 'Preparing the comparison.', 'openplug-images' ),
		'failed' => __( 'This photo could not be prepared: the server did not answer, or has too little memory. The others may work.', 'openplug-images' ),
		/* translators: %s: number of a photo, from 1 to 3. */
		'photo'  => __( 'Photo %s', 'openplug-images' ),
	);
	echo '<div class="card openplug-panel openplug-images-look" data-openplug-look="' . esc_attr( wp_json_encode( $data ) ) . '"><div class="openplug-images-stage"></div><p role="status">' . esc_html__( 'Preparing the comparison.', 'openplug-images' ) . '</p><div class="openplug-images-choose" role="group" aria-label="' . esc_attr__( 'Photo to compare', 'openplug-images' ) . '"></div><noscript><p>' . esc_html__( 'The comparison needs JavaScript. The recommended quality is right for most sites.', 'openplug-images' ) . '</p></noscript></div>';
}

/**
 * Makes one photo lighter as it would be, without keeping anything on the server.
 */
function ajax_sample() {
	check_ajax_referer( 'openplug_images_sample' );
	$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	if ( ! current_user_can( 'manage_options' ) || ! can_convert( $id ) ) {
		wp_send_json_error( null, 403 );
	}
	$formats = formats();
	$format  = isset( $formats['webp'] ) && 'avif' !== format() ? 'webp' : 'avif';
	$level   = isset( $_POST['level'] ) ? sanitize_key( $_POST['level'] ) : 'balanced';
	$quality = quality( $format, $level, isset( $_POST[ $format ] ) ? absint( $_POST[ $format ] ) : null );
	$file    = sample_file( $id );
	if ( ! $formats || '' === $file ) {
		wp_send_json_error();
	}
	wp_raise_memory_limit( 'image' );
	$copy   = trailingslashit( get_temp_dir() ) . 'openplug-' . wp_generate_password( 12, false ) . '.' . $format;
	$result = make_copy( $file, $copy, $format, $quality, $copy );
	$answer = array(
		'name'     => get_the_title( $id ),
		'original' => dirname( (string) wp_get_attachment_url( $id ) ) . '/' . rawurlencode( wp_basename( $file ) ),
		'weights'  => array( weight( (int) filesize( $file ) ), weight( (int) filesize( $file ) ) ),
	);
	if ( 1 === $result[0] ) {
		$answer['lighter']    = 'data:image/' . $format . ';base64,' . base64_encode( (string) file_get_contents( $copy ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions -- A picture inside the answer: nothing stays on the server.
		$answer['weights'][1] = weight( (int) filesize( $copy ) );
		wp_delete_file( $copy );
	} elseif ( 0 === $result[0] ) {
		$answer['lighter'] = $answer['original'];
		$answer['note']    = reason( $result[1] );
	} else {
		wp_send_json_error();
	}
	wp_send_json_success( $answer );
}
