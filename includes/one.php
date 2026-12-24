<?php
/**
 * The controls of a single picture: in its window in the Media Library, on its page, and in the list.
 *
 * What is shown here is read from the data WordPress has already loaded: a library of any size opens as before.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

add_filter( 'attachment_fields_to_edit', __NAMESPACE__ . '\\add_field', 20, 2 );
add_action( 'wp_enqueue_media', __NAMESPACE__ . '\\enqueue_media' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_on_pages' );
add_action( 'wp_ajax_openplug_images_one', __NAMESPACE__ . '\\handle_one' );
add_action( 'admin_post_openplug_images_one', __NAMESPACE__ . '\\handle_one' );
add_filter( 'manage_media_columns', __NAMESPACE__ . '\\add_column' );
add_action( 'manage_media_custom_column', __NAMESPACE__ . '\\print_column', 10, 2 );
add_filter( 'media_row_actions', __NAMESPACE__ . '\\add_row_actions', 10, 2 );
add_filter( 'bulk_actions-upload', __NAMESPACE__ . '\\add_bulk_action' );
add_filter( 'handle_bulk_actions-upload', __NAMESPACE__ . '\\handle_bulk', 10, 3 );
add_action( 'admin_notices', __NAMESPACE__ . '\\bulk_notice' );
add_filter(
	'removable_query_args',
	function ( $args ) {
		return array_merge( $args, array( 'openplug_converted', 'openplug_later', 'openplug_kept', 'openplug_back', 'openplug_one' ) );
	}
);

/**
 * Loads what the window of a picture needs.
 */
function enqueue_media() {
	if ( ! is_admin() || ! current_user_can( 'upload_files' ) ) {
		return;
	}
	enqueue_compare();
	wp_enqueue_script( 'openplug-images-media', plugins_url( 'media.js', __FILE__ ), array( 'openplug-images-compare' ), VERSION, true );
	wp_localize_script(
		'openplug-images-media',
		'openplugImages',
		array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'busy'   => __( 'Working on it. It can take half a minute.', 'openplug-images' ),
			'failed' => __( 'The server did not answer in time. Close this window and open it again: if nothing has changed, try once more.', 'openplug-images' ),
		)
	);
}

/**
 * Loads the comparison with the line to drag.
 */
function enqueue_compare() {
	wp_enqueue_style( 'openplug-images', plugins_url( 'images.css', __FILE__ ), array(), VERSION );
	wp_enqueue_script( 'openplug-images-compare', plugins_url( 'compare.js', __FILE__ ), array(), VERSION, true );
	wp_localize_script(
		'openplug-images-compare',
		'openplugCompare',
		array(
			'original' => __( 'Original', 'openplug-images' ),
			'lighter'  => __( 'Lighter', 'openplug-images' ),
			/* translators: %s: name of a picture. */
			'line'     => __( 'Line between the original and the lighter picture: %s', 'openplug-images' ),
			/* translators: %s: number from 0 to 100. */
			'part'     => __( 'Original on %s percent of the width', 'openplug-images' ),
			'close'    => __( 'Close', 'openplug-images' ),
			'browser'  => __( 'This browser can\'t show the lighter format. Visitors who have one like it get the original.', 'openplug-images' ),
		)
	);
}

/**
 * Loads the same on the page of a picture and in the list, where there may be no media window.
 *
 * @param string $hook Current page.
 */
function enqueue_on_pages( $hook ) {
	if ( 'upload.php' === $hook || ( 'post.php' === $hook && 'attachment' === get_post_type() ) ) {
		enqueue_media();
	}
}

/**
 * How a picture is, from what is known of it.
 *
 * @param int $id Attachment ID.
 * @return array state (kept, waiting, none, light, best, failed), text, and actions. For light also original and copy, as addresses.
 */
function describe( $id ) {
	$file   = (string) get_attached_file( $id );
	$name   = wp_basename( $file );
	$copies = copies( $id );
	$local  = $file && ! wp_is_stream( $file );
	$own    = $local ? (int) @filesize( $file ) : ( isset( $copies['bytes'][ $name ] ) ? (int) $copies['bytes'][ $name ] : 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- The file may be missing.
	$plan   = get_post_meta( $id, PLANNED, true );
	$weight = weight( $own );
	if ( is_kept( $id ) ) {
		return array(
			'state'   => 'kept',
			/* translators: %s: weight, such as 2.4 MB. */
			'text'    => sprintf( __( 'You chose the original: visitors receive %s.', 'openplug-images' ), $weight ),
			'actions' => array( 'light' ),
		);
	}
	if ( $plan ) {
		return array(
			'state'   => 'waiting',
			'text'    => $copies ? __( 'New copies are on their way.', 'openplug-images' ) : __( 'Its lighter copy is on its way.', 'openplug-images' ),
			'actions' => array( 'now', 'keep' ),
		);
	}
	if ( ! $copies ) {
		return array(
			'state'   => 'none',
			/* translators: %s: weight, such as 2.4 MB. */
			'text'    => sprintf( __( 'No lighter copy yet: visitors receive the original, %s.', 'openplug-images' ), $weight ),
			'actions' => array( 'make', 'keep' ),
		);
	}
	$light = array();
	foreach ( light( $copies, $name ) as $kind => $bytes ) {
		if ( ! $local ) {
			$light[ $kind ] = $bytes;
		} elseif ( is_file( "$file.$kind" ) && ( ! isset( $copies['bytes'][ $name ] ) || $own === $copies['bytes'][ $name ] ) ) {
			$light[ $kind ] = (int) filesize( "$file.$kind" );
		}
	}
	$rest = count( array_diff( array_unique( array_merge( $copies['files'], array_map( 'strval', array_keys( $copies['avif'] ) ) ) ), array( $name ) ) );
	if ( $light ) {
		asort( $light );
		$url  = wp_get_attachment_url( $id );
		$kind = isset( $light['webp'] ) ? 'webp' : 'avif'; // The one every browser can compare.
		// The file WordPress keeps when it makes a large photo smaller is what the person uploaded.
		$whole = $local ? (string) wp_get_original_image_path( $id ) : '';
		$whole = $whole && $whole !== $file && is_file( $whole ) ? (int) filesize( $whole ) : $own;
		if ( ! is_shown() ) {
			/* translators: 1: weight of the original, 2: weight of the copy. */
			$text = sprintf( __( 'Original %1$s, lighter copy %2$s. Visitors still receive the original, because the lighter copies are not shown on the site.', 'openplug-images' ), weight( $whole ), weight( reset( $light ) ) );
		} elseif ( count( $light ) > 1 && is_wide() && weight( reset( $light ) ) !== weight( $light['webp'] ) && $light['avif'] < $light['webp'] ) {
			/* translators: 1: weight of the original, 2: weight of the lightest copy, 3: weight of the other one. */
			$text = sprintf( __( 'Original %1$s, visitors receive %2$s, or %3$s where the browser is older.', 'openplug-images' ), weight( $whole ), weight( $light['avif'] ), weight( $light['webp'] ) );
		} else {
			/* translators: 1: weight of the original, 2: weight of the copy. */
			$text = sprintf( __( 'Original %1$s, visitors receive %2$s.', 'openplug-images' ), weight( $whole ), weight( $light[ $kind ] ) );
		}
		return array(
			'state'    => 'light',
			'text'     => $text,
			'original' => $url,
			'copy'     => $url . '.' . $kind,
			'weights'  => array( weight( $own ), weight( $light[ $kind ] ) ),
			'actions'  => array( 'compare', 'again', 'keep' ),
		);
	}
	if ( $copies['failed'] || isset( $copies['doing'] ) ) {
		$why = isset( $copies['why'][ $name ] ) ? $copies['why'][ $name ] : ( $copies['why'] ? reset( $copies['why'] ) : '' );
		return array(
			'state'   => 'failed',
			/* translators: 1: weight, such as 2.4 MB, 2: reason. */
			'text'    => sprintf( __( 'Visitors receive the original, %1$s. %2$s', 'openplug-images' ), $weight, reason( $why ) ),
			'actions' => array( 'again', 'keep' ),
		);
	}
	$why = isset( $copies['why'][ $name ] ) ? $copies['why'][ $name ] : '';
	/* translators: 1: weight, such as 2.4 MB, 2: reason. */
	$text = sprintf( __( 'Visitors receive the original, %1$s. %2$s', 'openplug-images' ), $weight, $why ? reason( $why ) : __( 'A copy would not be better.', 'openplug-images' ) );
	if ( $rest ) {
		/* translators: %s: number of sizes. */
		$text .= ' ' . sprintf( _n( '%s of its smaller sizes is lighter.', '%s of its smaller sizes are lighter.', $rest, 'openplug-images' ), number_format_i18n( $rest ) );
	}
	return array(
		'state'   => 'best',
		'text'    => $text,
		'actions' => $rest ? array( 'again', 'keep' ) : array( 'again' ),
	);
}

/**
 * Why there is no copy, in words.
 *
 * @param string $why See make_copy().
 * @return string
 */
function reason( $why ) {
	$reasons = array(
		'heavier' => __( 'A copy would weigh more.', 'openplug-images' ),
		'already' => __( 'It is light already: a copy would save almost nothing.', 'openplug-images' ),
		'look'    => __( 'A copy would not look the same: it has colors made for print or for special screens.', 'openplug-images' ),
		'moves'   => __( 'It moves, and this server can only make copies that stand still. With Imagick, which your hosting may turn on, GIFs that move get a lighter copy too.', 'openplug-images' ),
		'long'    => __( 'It moves, and is too long or too large for this server. As a video it would weigh much less.', 'openplug-images' ),
		'large'   => __( 'It is larger than WebP allows.', 'openplug-images' ),
		'damaged' => __( 'The file is damaged. Upload it again.', 'openplug-images' ),
		'memory'  => __( 'It is too large for the memory of this server. Upload it smaller, or ask your hosting for more memory.', 'openplug-images' ),
		'write'   => __( 'The copy could not be written in the folder of the picture. Ask your hosting if WordPress can write there.', 'openplug-images' ),
		'name'    => __( 'Next to it there is already a file with the name of the copy, made by something else.', 'openplug-images' ),
		'stopped' => __( 'The server stopped twice while making the copy. The picture may be too large for it.', 'openplug-images' ),
	);
	return isset( $reasons[ $why ] ) ? $reasons[ $why ] : __( 'It is damaged, too large for this server, or next to a file with the name of the copy.', 'openplug-images' );
}

/**
 * Words of the buttons.
 *
 * @return string[]
 */
function action_names() {
	return array(
		'make'  => __( 'Make it lighter', 'openplug-images' ),
		'now'   => __( 'Do it now', 'openplug-images' ),
		'again' => __( 'Do it again', 'openplug-images' ),
		'keep'  => __( 'Keep the original', 'openplug-images' ),
		'light' => __( 'Make it lighter', 'openplug-images' ),
		'large' => __( 'Put the large one back', 'openplug-images' ),
	);
}

/**
 * Address of a button. It works also without JavaScript.
 *
 * @param int    $id Attachment ID.
 * @param string $do Action.
 * @return string
 */
function one_url( $id, $do ) {
	return wp_nonce_url( admin_url( 'admin-post.php?action=openplug_images_one&do=' . $do . '&id=' . (int) $id ), 'openplug_images_one_' . (int) $id );
}

/**
 * The controls of a picture.
 *
 * @param int    $id      Attachment ID.
 * @param string $message What has just happened.
 * @return string HTML.
 */
function box( $id, $message = '' ) {
	$now   = describe( $id );
	$until = (int) get_post_meta( $id, UNTIL, true );
	if ( $until ) {
		$kept = get_post_meta( $id, ORIGINAL, true );
		/* translators: 1: weight, such as 8 MB, 2: date. */
		$now['text']     .= ' ' . sprintf( __( 'It was made smaller: the file you uploaded, %1$s, is kept until %2$s.', 'openplug-images' ), weight( isset( $kept['bytes'] ) ? (int) $kept['bytes'] : 0 ), wp_date( (string) get_option( 'date_format' ), $until ) );
		$now['actions'][] = 'large';
	}
	$html = '<div class="openplug-images-one" data-openplug-one="' . (int) $id . '"><p>' . esc_html( $now['text'] ) . '</p><p role="status">' . esc_html( $message ) . '</p><p class="openplug-images-buttons">';
	if ( 'light' === $now['state'] ) {
		$html .= sprintf(
			'<button type="button" class="button button-small hide-if-no-js" data-openplug-compare="%s">%s</button> ',
			esc_attr(
				wp_json_encode(
					array(
						'name'     => get_the_title( $id ),
						'original' => $now['original'],
						'lighter'  => add_query_arg( 'openplug', (int) get_post_meta( $id, SAVED, true ), $now['copy'] ), // Another address for a new copy: browsers keep the old one.
						'weights'  => $now['weights'],
					)
				)
			),
			esc_html__( 'Compare', 'openplug-images' )
		);
	}
	foreach ( action_names() as $do => $name ) {
		if ( in_array( $do, $now['actions'], true ) ) {
			$html .= sprintf( '<a class="button button-small" role="button" href="%s" data-openplug-do="%s">%s</a> ', esc_url( one_url( $id, $do ) ), esc_attr( $do ), esc_html( $name ) );
		}
	}
	return $html . '</p></div>';
}

/**
 * Adds the controls to the window and to the page of a picture.
 *
 * @param array    $fields Fields.
 * @param \WP_Post $post   Attachment.
 * @return array
 */
function add_field( $fields, $post ) {
	if ( can_convert( $post->ID ) && format() && current_user_can( 'edit_post', $post->ID ) ) {
		$fields['openplug_images'] = array(
			'tr' => '<tr class="compat-field-openplug-images"><th scope="row" class="label"><span class="alignleft">' . esc_html__( 'Lighter copy', 'openplug-images' ) . '</span><br class="clear"></th><td class="field">' . box( $post->ID ) . '</td></tr>',
		);
	}
	return $fields;
}

/**
 * Does what a button asks.
 *
 * @param int    $id Attachment ID.
 * @param string $do make, now, again, keep, light or large.
 * @return string What happened, in words.
 */
function do_one( $id, $do ) {
	$busy = __( 'Another picture is being worked on, and nothing has changed. Try again in a moment.', 'openplug-images' );
	if ( 'keep' === $do ) {
		if ( ! keep_original( $id, true ) ) {
			return $busy;
		}
		clear_caches();
		return __( 'Done: visitors get the original, and it stays so.', 'openplug-images' );
	}
	if ( 'light' === $do && ! keep_original( $id, false ) ) {
		return $busy;
	}
	if ( 'large' === $do ) {
		if ( ! lock( 8 ) ) {
			return $busy;
		}
		$back = put_back( $id );
		unlock();
		if ( ! $back ) {
			return __( 'Nothing has changed: the large file is no longer there, or this picture was replaced or edited after it was made smaller.', 'openplug-images' );
		}
		clear_caches();
		return __( 'Done: it is the file you uploaded. Its lighter copies are on their way.', 'openplug-images' );
	}
	$end    = microtime( true ) + turn_seconds();
	$result = convert_now(
		$id,
		'again' === $do,
		function () use ( $end ) {
			return microtime( true ) > $end;
		}
	);
	if ( in_array( $result[0], array( 'busy', 'part' ), true ) ) {
		return paused() ? __( 'It is on the list, but the work is paused: it goes on when you press "Go on" on the page of the pictures.', 'openplug-images' ) : __( 'It is on the list, and goes on in the background.', 'openplug-images' );
	}
	if ( 'room' === $result[0] ) {
		return __( 'There is no room left on the disk. Free some, then try again.', 'openplug-images' );
	}
	if ( 'done' !== $result[0] ) {
		return __( 'This picture can\'t have a lighter copy.', 'openplug-images' );
	}
	$now = describe( $id );
	return 'light' === $now['state'] ? __( 'Done.', 'openplug-images' ) : __( 'Tried again: it stays as it was.', 'openplug-images' );
}

/**
 * Answers to the buttons, from the window or as a page.
 */
function handle_one() {
	$id = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- Checked in the next line.
	check_ajax_referer( 'openplug_images_one_' . $id );
	$do = isset( $_REQUEST['do'] ) ? sanitize_key( $_REQUEST['do'] ) : '';
	if ( ! $id || 'attachment' !== get_post_type( $id ) || ! can_convert( $id ) || ! current_user_can( 'edit_post', $id ) || ! isset( action_names()[ $do ] ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'openplug-images' ), '', array( 'response' => 403 ) );
	}
	$message = do_one( $id, $do );
	if ( wp_doing_ajax() ) {
		wp_send_json_success(
			array(
				'box'    => box( $id, $message ),
				'window' => get_compat_media_markup( $id, array( 'in_modal' => true ) )['item'],
				'column' => describe( $id )['text'],
			)
		);
	}
	set_transient( 'openplug_images_told_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
	$back = wp_get_referer();
	wp_safe_redirect( add_query_arg( 'openplug_one', 1, $back ? remove_query_arg( array( 'openplug_converted', 'openplug_later', 'openplug_kept', 'openplug_back' ), $back ) : admin_url( 'upload.php' ) ) );
	exit;
}

/**
 * Adds a column to the media list.
 *
 * @param array $columns Columns.
 * @return array
 */
function add_column( $columns ) {
	$columns['openplug_images'] = __( 'Lighter copy', 'openplug-images' );
	return $columns;
}

/**
 * Prints the column.
 *
 * @param string $column Column.
 * @param int    $id     Attachment ID.
 */
function print_column( $column, $id ) {
	if ( 'openplug_images' === $column && can_convert( $id ) && format() ) {
		echo esc_html( describe( $id )['text'] );
	}
}

/**
 * Adds the same buttons under the name of a picture in the list.
 *
 * @param array    $actions Links.
 * @param \WP_Post $post    Attachment.
 * @return array
 */
function add_row_actions( $actions, $post ) {
	if ( can_convert( $post->ID ) && format() && current_user_can( 'edit_post', $post->ID ) ) {
		$names = action_names();
		foreach ( array_diff( describe( $post->ID )['actions'], array( 'compare' ) ) as $do ) {
			$actions[ 'openplug_images_' . $do ] = sprintf( '<a href="%s">%s</a>', esc_url( one_url( $post->ID, $do ) ), esc_html( $names[ $do ] ) );
		}
	}
	return $actions;
}

/**
 * Adds the bulk actions.
 *
 * @param array $actions Actions.
 * @return array
 */
function add_bulk_action( $actions ) {
	$actions['openplug_images']      = __( 'Make lighter copies', 'openplug-images' );
	$actions['openplug_images_keep'] = __( 'Keep the originals', 'openplug-images' );
	return $actions;
}

/**
 * Runs the bulk actions. WordPress has checked the nonce.
 *
 * @param string $back   Where to go next.
 * @param string $action Action.
 * @param int[]  $ids    Attachments.
 * @return string
 */
function handle_bulk( $back, $action, $ids ) {
	if ( ! in_array( $action, array( 'openplug_images', 'openplug_images_keep' ), true ) ) {
		return $back;
	}
	$done  = 0;
	$later = 0;
	$kept  = 0;
	$end   = microtime( true ) + turn_seconds();
	$stop  = function () use ( $end ) {
		return microtime( true ) > $end;
	};
	foreach ( array_map( 'absint', (array) $ids ) as $id ) {
		if ( ! can_convert( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			continue;
		}
		if ( 'openplug_images_keep' === $action ) {
			keep_original( $id, true ) ? ++$done : ++$later;
			continue;
		}
		if ( is_kept( $id ) ) {
			++$kept; // A choice made for one picture is not undone together with a hundred others.
			continue;
		}
		if ( ! $stop() && in_array( convert_now( $id, true, $stop )[0], array( 'done', 'none' ), true ) ) {
			++$done;
		} else {
			get_post_meta( $id, PLANNED, true ) ? plan( $id ) : plan( $id, true );
			++$later;
		}
	}
	if ( 'openplug_images_keep' === $action ) {
		clear_caches();
		return add_query_arg( array( 'openplug_back' => $done, 'openplug_later' => $later ), $back );
	}
	return add_query_arg( array( 'openplug_converted' => $done, 'openplug_later' => $later, 'openplug_kept' => $kept ), $back );
}

/**
 * Says what a button or a bulk action did.
 */
function bulk_notice() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only prints numbers.
	$text = array();
	$type = 'success';
	$get  = function ( $name ) {
		return isset( $_GET[ $name ] ) ? absint( $_GET[ $name ] ) : 0;
	};
	if ( isset( $_GET['openplug_one'] ) ) {
		$text[] = (string) get_transient( 'openplug_images_told_' . get_current_user_id() );
		$type   = 'info';
		delete_transient( 'openplug_images_told_' . get_current_user_id() );
	}
	if ( isset( $_GET['openplug_converted'] ) ) {
		$done = $get( 'openplug_converted' );
		/* translators: %s: number of pictures. */
		$text[] = $done || ! $get( 'openplug_kept' ) + $get( 'openplug_later' ) ? sprintf( _n( '%s picture converted.', '%s pictures converted.', $done, 'openplug-images' ), number_format_i18n( $done ) ) : '';
		$later  = $get( 'openplug_later' );
		if ( $later && paused() ) {
			/* translators: %s: number of pictures. */
			$text[] = sprintf( _n( '%s more is on the list, but the work is paused: press "Go on" on the page of the pictures.', '%s more are on the list, but the work is paused: press "Go on" on the page of the pictures.', $later, 'openplug-images' ), number_format_i18n( $later ) );
			$type   = 'warning';
		} elseif ( $later ) {
			/* translators: %s: number of pictures. */
			$text[] = sprintf( _n( '%s more is being converted in the background.', '%s more are being converted in the background.', $later, 'openplug-images' ), number_format_i18n( $later ) );
		}
		$kept = $get( 'openplug_kept' );
		if ( $kept ) {
			/* translators: %s: number of pictures. */
			$text[] = sprintf( _n( '%s keeps its original, as you chose.', '%s keep their original, as you chose.', $kept, 'openplug-images' ), number_format_i18n( $kept ) );
		}
	} elseif ( isset( $_GET['openplug_back'] ) ) {
		$done = $get( 'openplug_back' );
		/* translators: %s: number of pictures. */
		$text[] = sprintf( _n( '%s picture: visitors get the original, and it stays so.', '%s pictures: visitors get the originals, and it stays so.', $done, 'openplug-images' ), number_format_i18n( $done ) );
		if ( $get( 'openplug_later' ) ) {
			/* translators: %s: number of pictures. */
			$text[] = sprintf( _n( '%s was being worked on and has not changed. Try again in a moment.', '%s were being worked on and have not changed. Try again in a moment.', $get( 'openplug_later' ), 'openplug-images' ), number_format_i18n( $get( 'openplug_later' ) ) );
			$type   = 'warning';
		}
	}
	// phpcs:enable
	$text = trim( implode( ' ', array_filter( $text ) ) );
	if ( '' !== $text ) {
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}
}
