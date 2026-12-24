<?php
/**
 * Photos of before, larger than any screen: made smaller where they are, with the same address. Only when asked. What was
 * uploaded is kept for 30 days, and can be put back.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

const ORIGINAL = '_openplug_images_original'; // Meta: file (where the large photo is kept, among the uploads), bytes, width, height, and now (weight of the small one).
const UNTIL    = '_openplug_images_until';    // Meta: when the large photo is deleted.

add_action( 'delete_attachment', __NAMESPACE__ . '\\leave_original', 5 );

/**
 * Longest side of the photos.
 *
 * @return int
 */
function shrink_limit() {
	$limit = (int) settings()->get( 'maximum' );
	return $limit > 0 ? $limit : 2560;
}

/**
 * Photos the work looks at.
 *
 * @return string SQL, from FROM on.
 */
function shrink_sql() {
	global $wpdb;
	return "FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg', 'image/png')";
}

/**
 * Looks at some photos, and makes the giant ones smaller.
 *
 * @param array    $job  See job().
 * @param callable $stop Tells when to leave the rest for later.
 * @return string idle when there is nothing left, or more.
 */
function shrink_some( array $job, $stop ) {
	global $wpdb;
	$file = (string) get_attached_file( $job['last'] );
	foreach ( '' === $file ? array() : array( '', '.signed' ) as $end ) { // PHP may have been stopped while it wrote this one.
		$draft = $file . '.openplug.' . pathinfo( $file, PATHINFO_EXTENSION ) . $end;
		is_file( $draft ) && wp_delete_file( $draft );
	}
	do {
		// phpcs:ignore WordPress.DB
		$ids = array_map( 'intval', $wpdb->get_col( 'SELECT p.ID ' . shrink_sql() . $wpdb->prepare( ' AND p.ID < %d ORDER BY p.ID DESC LIMIT 50', $job['last'] ) ) );
		update_meta_cache( 'post', $ids );
		$looked = 0;
		foreach ( $ids as $id ) {
			++$looked;
			$job['last'] = $id; // Written before the work: a photo that stops PHP is not tried twice.
			++$job['done'];
			$data = wp_get_attachment_metadata( $id );
			if ( isset( $data['width'], $data['height'] ) && max( $data['width'], $data['height'] ) > shrink_limit() ) {
				if ( ! save_turn( $job ) ) {
					return 'more';
				}
				$saved = shrink( $id );
				if ( null === $saved ) {
					--$job['done'];
					$job['last'] = $id + 1;
					save_turn( $job );
					pause( 'disk' );
					return 'more';
				}
				$job['changed'] += $saved ? 1 : 0;
				$job['freed']   += $saved;
			}
			if ( call_user_func( $stop ) ) {
				break;
			}
		}
		if ( ! save_turn( $job, $looked ) ) {
			return 'more';
		}
	} while ( $ids && ! call_user_func( $stop ) );
	if ( $ids ) {
		return 'more';
	}
	finish_job( $job );
	return planned() ? 'more' : 'idle';
}

/**
 * Writes how far a work is, unless another one took its place.
 *
 * @param array $job  See job(). Its times are brought up to now.
 * @param int   $made How many were done since the last time.
 * @return bool
 */
function save_turn( array &$job, $made = 0 ) {
	$now = job();
	if ( ! $now || $now['id'] !== $job['id'] ) {
		return false;
	}
	$time         = time();
	$job['time'] += min( 2 * MINUTE_IN_SECONDS, max( 0, $time - $job['seen'] ) );
	$job['seen']  = $time;
	$job['made'] += $made;
	$job['done']  = min( $job['total'], $job['done'] );
	update_option( JOB, $job, false );
	return true;
}

/**
 * Makes one photo smaller.
 *
 * @param int $id Attachment ID.
 * @return int|null Bytes saved, 0 if it stays as it is. Null if the disk is full.
 */
function shrink( $id ) {
	$file   = (string) get_attached_file( $id );
	$folder = folder( $id );
	if ( '' === $folder || wp_is_stream( $file ) || ! is_file( $file ) || is_kept( $id ) ) {
		return 0;
	}
	$twins = twins( $id );
	foreach ( array_merge( array( $id ), $twins ) as $one ) {
		if ( get_post_meta( $one, UNTIL, true ) && ! is_undone( $one, $file ) ) {
			return 0; // Done already.
		}
	}
	$size = wp_getimagesize( $file );
	$mime = $size ? $size['mime'] : '';
	if ( ! in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) || max( $size[0], $size[1] ) <= shrink_limit() || frames( $file, $mime ) > 1 ) {
		return 0;
	}
	$gd     = is_a( (string) _wp_image_editor_choose( array( 'path' => $file, 'mime_type' => $mime ) ), 'WP_Image_Editor_GD', true );
	$turned = is_turned( $file, $mime );
	// The profile of the colors of a JPEG is written back below.
	if ( ( isset( $size['channels'] ) && 4 === (int) $size['channels'] ) || ( 'image/png' === $mime && ! survives( $file, $size, $gd ) ) || ( $gd && ! has_memory( $file, $size, $turned ) ) ) {
		return 0;
	}
	$weight = (int) filesize( $file );
	if ( ! has_room( $folder, 2 * $weight ) ) {
		return null;
	}
	hold();
	wp_raise_memory_limit( 'image' );
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
	}
	$draft   = $file . '.openplug.' . pathinfo( $file, PATHINFO_EXTENSION );
	$quality = function () {
		return 88; // The copies are made from this one.
	};
	add_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
	$small = false;
	try {
		$editor = wp_get_image_editor( $file );
		$done   = is_wp_error( $editor ) ? $editor : ( $turned ? upright( $editor, $file ) : true );
		$done   = is_wp_error( $done ) ? $done : $editor->resize( shrink_limit(), shrink_limit() );
		$done   = is_wp_error( $done ) ? $done : $editor->save( $draft, $mime );
		if ( ! is_wp_error( $done ) && ! empty( $done['path'] ) && $draft === $done['path'] ) {
			carry( $file, $draft, $mime, $turned );
			clearstatcache( true, $draft );
			$small = wp_getimagesize( $draft );
		} elseif ( ! is_wp_error( $done ) && ! empty( $done['path'] ) && $done['path'] !== $file && is_file( $done['path'] ) ) {
			wp_delete_file( $done['path'] ); // Another plugin chose another format.
		}
	} catch ( \Throwable $error ) {
		$small = false;
	}
	remove_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
	unset( $editor );
	$path  = STORE . '/originals/' . _wp_relative_upload_path( $file );
	$store = file_of( 'u:' . $path );
	$now   = $small ? (int) filesize( $draft ) : 0;
	// A gray profile in a photo that has become of three colors would show it wrong.
	$gray  = $small && isset( $size['channels'], $small['channels'] ) && $size['channels'] !== $small['channels'] && false !== strpos( (string) file_get_contents( $file, false, null, 0, MB_IN_BYTES ), "ICC_PROFILE\0" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$fine  = $small && ! $gray && $small['mime'] === $mime && max( $small[0], $small[1] ) <= shrink_limit() && min( $small[0], $small[1] ) > 0 && $now < 0.95 * $weight;
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Copied first and then replaced in one step: the photo is never missing.
	if ( $fine && ( ! wp_mkdir_p( dirname( $store ) ) || ! @copy( $file, $store ) || (int) filesize( $store ) !== $weight ) ) {
		is_file( $store ) && wp_delete_file( $store );
		$fine = false;
	}
	if ( $fine ) {
		$kept = array(
			'file'   => $path,
			'bytes'  => $weight,
			'width'  => (int) $size[0],
			'height' => (int) $size[1],
			'turned' => $turned ? 1 : 0,
			'now'    => $now,
		);
		update_post_meta( $id, ORIGINAL, wp_slash( $kept ) );
		update_post_meta( $id, UNTIL, time() + 30 * DAY_IN_SECONDS );
		$fine = @rename( $draft, $file );
		if ( ! $fine ) {
			delete_post_meta( $id, ORIGINAL );
			delete_post_meta( $id, UNTIL );
			wp_delete_file( $store );
		}
	}
	// phpcs:enable
	if ( ! $fine ) {
		is_file( $draft ) && wp_delete_file( $draft );
		return 0;
	}
	clearstatcache( true, $file );
	foreach ( array_merge( array( $id ), $twins ) as $one ) {
		measure( $one, (int) $small[0], (int) $small[1], $now );
	}
	return $weight - $now;
}

/**
 * Looks at a photo that is written down as made smaller. If PHP was stopped before the exchange, nothing was done, and it
 * can be tried again; if it was stopped just after, WordPress does not know the new measures yet.
 *
 * @param int    $id   Attachment ID.
 * @param string $file Path.
 * @return bool Whether it is still the large one.
 */
function is_undone( $id, $file ) {
	$kept = get_post_meta( $id, ORIGINAL, true );
	clearstatcache( true, $file );
	$weight = (int) filesize( $file );
	if ( ! is_array( $kept ) || $weight === (int) $kept['bytes'] ) {
		delete_original( $id );
		return true;
	}
	$size = $weight === (int) $kept['now'] ? wp_getimagesize( $file ) : null;
	foreach ( $size ? array_merge( array( $id ), twins( $id ) ) : array() as $one ) {
		$data = wp_get_attachment_metadata( $one );
		if ( is_array( $data ) && ( (int) $data['width'] !== $size[0] || (int) $data['height'] !== $size[1] ) ) {
			measure( $one, $size[0], $size[1], $weight );
		}
	}
	return false;
}

/**
 * Writes the new measures of a photo in the data of WordPress. Its copies are made again.
 *
 * @param int $id     Attachment ID.
 * @param int $width  Width.
 * @param int $height Height.
 * @param int $bytes  Weight.
 */
function measure( $id, $width, $height, $bytes ) {
	$data = wp_get_attachment_metadata( $id );
	if ( is_array( $data ) ) {
		$data['width']    = $width;
		$data['height']   = $height;
		$data['filesize'] = $bytes;
		wp_update_attachment_metadata( $id, $data );
	}
	if ( settings()->get( 'auto' ) || copies( $id ) ) {
		plan( $id );
	}
}

/**
 * Puts the large photo back.
 *
 * @param int $id Attachment ID.
 * @return bool False if it is not there any more, or the picture was replaced meanwhile.
 */
function put_back( $id ) {
	$kept  = get_post_meta( $id, ORIGINAL, true );
	$file  = (string) get_attached_file( $id );
	$store = is_array( $kept ) && isset( $kept['file'] ) && 0 === strpos( (string) $kept['file'], STORE . '/originals/' ) && false === strpos( $kept['file'], '..' ) ? file_of( 'u:' . $kept['file'] ) : '';
	clearstatcache( true, $file );
	if ( '' === $store || ! is_file( $file ) ) {
		return false;
	}
	$back = ! is_file( $store ) && (int) filesize( $file ) === (int) $kept['bytes']; // PHP was stopped just after the exchange.
	if ( ! $back && ( ! is_file( $store ) || (int) filesize( $file ) !== (int) $kept['now'] || ! @rename( $store, $file ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		return false;
	}
	clearstatcache( true, $file );
	foreach ( array_merge( array( $id ), twins( $id ) ) as $one ) {
		measure( $one, (int) $kept['width'], (int) $kept['height'], (int) $kept['bytes'] );
	}
	delete_post_meta( $id, ORIGINAL ); // Last: until here, it can start again from where it was stopped.
	delete_post_meta( $id, UNTIL );
	return true;
}

/**
 * Puts some of the large photos back.
 *
 * @param array    $job  See job().
 * @param callable $stop Tells when to leave the rest for later.
 * @return string idle when there is nothing left, or more.
 */
function restore_some( array $job, $stop ) {
	global $wpdb;
	do {
		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id < %d ORDER BY post_id DESC LIMIT 20", UNTIL, $job['last'] ) );
		foreach ( $ids as $id ) {
			hold();
			$job['changed'] += put_back( (int) $id ) ? 1 : 0;
			$job['last']     = (int) $id;
			++$job['done'];
		}
		if ( ! save_turn( $job, count( $ids ) ) ) {
			return 'more';
		}
	} while ( $ids && ! call_user_func( $stop ) );
	if ( $ids ) {
		return 'more';
	}
	finish_job( $job );
	return planned() ? 'more' : 'idle';
}

/**
 * Deletes the large photo kept for a picture.
 *
 * @param int $id Attachment ID.
 */
function delete_original( $id ) {
	$kept = get_post_meta( $id, ORIGINAL, true );
	if ( is_array( $kept ) && isset( $kept['file'] ) && 0 === strpos( (string) $kept['file'], STORE . '/originals/' ) && false === strpos( $kept['file'], '..' ) ) {
		$file = file_of( 'u:' . $kept['file'] );
		is_file( $file ) && wp_delete_file( $file );
	}
	delete_post_meta( $id, ORIGINAL );
	delete_post_meta( $id, UNTIL );
}

/**
 * A picture is deleted. If its file is of another language too, that one keeps the large photo.
 *
 * @param int $id Attachment ID.
 */
function leave_original( $id ) {
	$kept  = get_post_meta( $id, ORIGINAL, true );
	$twins = $kept ? twins( $id ) : array();
	if ( ! $twins ) {
		delete_original( $id );
		return;
	}
	update_post_meta( $twins[0], ORIGINAL, wp_slash( $kept ) );
	update_post_meta( $twins[0], UNTIL, get_post_meta( $id, UNTIL, true ) );
	delete_post_meta( $id, ORIGINAL );
	delete_post_meta( $id, UNTIL );
}

/**
 * Deletes the large photos whose 30 days are over.
 *
 * @param int $seconds How long.
 */
function expire( $seconds ) {
	global $wpdb;
	$end = microtime( true ) + $seconds;
	do {
		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) < %d LIMIT 50", UNTIL, time() ) );
		array_map( __NAMESPACE__ . '\\delete_original', array_map( 'intval', $ids ) );
	} while ( $ids && microtime( true ) < $end );
}

/**
 * Large photos that are kept.
 *
 * @return int[] How many, and when the first ones are deleted.
 */
function originals() {
	global $wpdb;
	// phpcs:ignore WordPress.DB
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS number, MIN(CAST(meta_value AS UNSIGNED)) AS until FROM {$wpdb->postmeta} WHERE meta_key = %s", UNTIL ) );
	return array( (int) $row->number, (int) $row->until );
}

/**
 * Writes in the small photo what the large one says of itself: author, rights, camera, and the profile of its colors.
 *
 * @param string $from   Large photo.
 * @param string $to     Small one.
 * @param string $mime   Type of both.
 * @param bool   $turned Whether it was turned, so it must not be turned again.
 */
function carry( $from, $to, $mime, $turned ) {
	// phpcs:disable WordPress.WP.AlternativeFunctions
	$old  = (string) file_get_contents( $from, false, null, 0, 8 * MB_IN_BYTES );
	$data = (string) file_get_contents( $to );
	$new  = 'image/jpeg' === $mime ? carry_jpeg( $old, $data, $turned ) : carry_png( $old, $data );
	if ( '' !== $new && $new !== $data ) {
		$draft = $to . '.signed';
		if ( strlen( $new ) !== file_put_contents( $draft, $new ) || ! wp_getimagesize( $draft ) || ! rename( $draft, $to ) ) {
			is_file( $draft ) && wp_delete_file( $draft );
		}
	}
	// phpcs:enable
}

/**
 * Parts of a JPEG before the picture itself.
 *
 * @param string $data File.
 * @return array|null List of marker and whole part, and where the rest starts. Null if it is not as it should be.
 */
function jpeg_parts( $data ) {
	if ( "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
		return null;
	}
	$parts = array();
	$at    = 2;
	while ( $at + 4 <= strlen( $data ) && "\xFF" === $data[ $at ] ) {
		$marker = ord( $data[ $at + 1 ] );
		if ( 0xFF === $marker ) {
			++$at; // Filling.
			continue;
		}
		if ( $marker < 0xE0 || ( $marker > 0xEF && 0xFE !== $marker ) ) {
			return array( $parts, $at );
		}
		$length = 2 + unpack( 'n', $data, $at + 2 )[1];
		if ( $length < 4 || $at + $length > strlen( $data ) ) {
			return null;
		}
		$parts[] = array( $marker, substr( $data, $at, $length ) );
		$at     += $length;
	}
	return null;
}

/**
 * The same for a JPEG. See carry().
 *
 * @param string $old    Large photo.
 * @param string $data   Small one.
 * @param bool   $turned Whether it was turned.
 * @return string Empty if it can't be done.
 */
function carry_jpeg( $old, $data, $turned ) {
	$from = jpeg_parts( $old );
	$to   = jpeg_parts( $data );
	if ( ! $from || ! $to ) {
		return '';
	}
	$words = array( 0xE1, 0xE2, 0xED ); // Exif and XMP, profile of the colors, IPTC.
	$head  = "\xFF\xD8";
	foreach ( $to[0] as $part ) {
		$head .= in_array( $part[0], $words, true ) ? '' : $part[1];
	}
	foreach ( $from[0] as $part ) {
		if ( ! in_array( $part[0], $words, true ) || ( 0xE2 === $part[0] && 'ICC_PROFILE' !== substr( $part[1], 4, 11 ) ) ) {
			continue;
		}
		$text = $part[1];
		if ( $turned && 0xE1 === $part[0] && "Exif\0\0" === substr( $text, 4, 6 ) && strlen( $text ) > 20 ) {
			$small = 'I' === $text[10];
			$place = 0;
			each_tag(
				$text,
				10,
				function ( $tag, $type, $count, $value ) use ( &$place ) {
					$place = 0x0112 === $tag ? $value : $place;
				}
			);
			$text = $place ? substr_replace( $text, pack( $small ? 'v' : 'n', 1 ), $place, 2 ) : $text;
		}
		$head .= $text;
	}
	return $head . substr( $data, $to[1] );
}

/**
 * The same for a PNG, whose colors are already as they should be. See carry().
 *
 * @param string $old  Large picture.
 * @param string $data Small one.
 * @return string
 */
function carry_png( $old, $data ) {
	$words = '';
	for ( $at = 33; $at + 12 <= strlen( $old ); $at += 12 + $length ) {
		$length = unpack( 'N', $old, $at )[1];
		$name   = substr( $old, $at + 4, 4 );
		if ( 'IDAT' === $name || $at + 12 + $length > strlen( $old ) ) {
			break;
		}
		if ( in_array( $name, array( 'eXIf', 'iTXt', 'tEXt', 'zTXt' ), true ) && false === strpos( substr( $data, 0, 65536 ), $name ) ) {
			$words .= substr( $old, $at, 12 + $length );
		}
	}
	return '' === $words || 'IHDR' !== substr( $data, 12, 4 ) ? $data : substr( $data, 0, 33 ) . $words . substr( $data, 33 );
}
