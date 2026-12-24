<?php
/**
 * Makes the copies. Each one sits next to its original: photo.jpg, photo.jpg.webp and photo.jpg.avif.
 *
 * What we know of a picture is in one meta: format (webp, avif or both), quality (of the first format), second (quality
 * of AVIF, when there are both), files (those with a copy in the first format), light (the weight of each copy), avif
 * (with both: files with an AVIF copy, and its weight), bytes (the weight of each original when it was converted, to see
 * if it changes), failed, why (for each file without a copy, the reason), stops (how many times PHP stopped at a file),
 * doing (the file at work) and making (the kind of copy being made of it). Older data has only format, files, bytes, failed and doing.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

add_filter( 'wp_generate_attachment_metadata', __NAMESPACE__ . '\\after_upload', 20, 2 );
add_filter( 'wp_update_attachment_metadata', __NAMESPACE__ . '\\after_change', 20, 2 );
add_filter( 'update_attached_file', __NAMESPACE__ . '\\before_move', 20, 2 );
add_action( 'added_post_meta', __NAMESPACE__ . '\\after_share', 10, 3 );
add_action( 'openplug_images_convert', __NAMESPACE__ . '\\convert' );
add_action( 'delete_attachment', __NAMESPACE__ . '\\delete_copies' );
add_filter( 'big_image_size_threshold', __NAMESPACE__ . '\\maximum_side' );

/**
 * Formats this server can write.
 *
 * @return array
 */
function formats() {
	$formats = array(
		'webp' => 'WebP',
		'avif' => 'AVIF',
	);
	foreach ( array_keys( $formats ) as $format ) {
		if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/' . $format ) ) ) {
			unset( $formats[ $format ] );
		}
	}
	return $formats;
}

/**
 * Format of the copies: the one in the settings, or what this server can write.
 *
 * @return string webp, avif or both. Empty if it can write none.
 */
function format() {
	$formats = formats();
	$format  = settings()->get( 'format' );
	if ( 'both' === $format && count( $formats ) > 1 ) {
		return 'both';
	}
	return isset( $formats[ $format ] ) ? $format : (string) key( $formats );
}

/**
 * Files a format is made of. The first is the one every page can show.
 *
 * @param string $format webp, avif or both.
 * @return string[]
 */
function kinds( $format ) {
	return 'both' === $format ? array( 'webp', 'avif' ) : array_filter( array( $format ) );
}

/**
 * How copies are made now: format, quality of the first kind, and of the second.
 *
 * @return array{string,int,int}
 */
function manner() {
	$format = format();
	return array( $format, $format ? quality( kinds( $format )[0] ) : 0, 'both' === $format ? quality( 'avif' ) : 0 );
}

/**
 * The copies of a file.
 *
 * @param array  $copies See copies().
 * @param string $name   File name.
 * @return int[] Weight by kind, webp and avif, the lightest first. 0 if it is not known.
 */
function light( array $copies, $name ) {
	$light = array();
	if ( in_array( $name, $copies['files'], true ) ) {
		$light[ kinds( $copies['format'] )[0] ] = isset( $copies['light'][ $name ] ) ? (int) $copies['light'][ $name ] : 0;
	}
	if ( isset( $copies['avif'][ $name ] ) ) {
		$light['avif'] = (int) $copies['avif'][ $name ];
	}
	asort( $light );
	return $light;
}

/**
 * The kinds of picture that can have a lighter copy.
 *
 * @return string[]
 */
function types() {
	return array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
}

/**
 * The same, for a query.
 *
 * @return string
 */
function types_sql() {
	return "'" . implode( "', '", types() ) . "'";
}

/**
 * Quality of the copies.
 *
 * @param string      $format  webp or avif.
 * @param string|null $level   light, balanced, best or custom. Null: the one of the settings.
 * @param int|null    $numbers For custom, the number from 1 to 100. Null: the one of the settings.
 * @return int
 */
function quality( $format, $level = null, $numbers = null ) {
	$levels = array(
		'light'    => array(
			'webp' => 70,
			'avif' => 48,
		),
		'balanced' => array(
			'webp' => 82,
			'avif' => 60,
		),
		'best'     => array(
			'webp' => 90,
			'avif' => 74,
		),
	);
	$level  = null === $level ? settings()->get( 'level' ) : $level;
	if ( isset( $levels[ $level ] ) ) {
		return $levels[ $level ][ $format ];
	}
	return max( 1, min( 100, (int) ( null === $numbers ? settings()->get( $format ) : $numbers ) ) );
}

/**
 * Quality a picture was converted with. Older copies don't say it: they have the one of the settings at the update.
 *
 * @param array $copies See copies().
 * @return int
 */
function quality_of( array $copies ) {
	if ( null !== $copies['quality'] ) {
		return $copies['quality'];
	}
	$before = get_option( DB );
	$kind   = kinds( $copies['format'] )[0];
	return is_array( $before ) && isset( $before[ $kind ] ) ? (int) $before[ $kind ] : quality( $kind );
}

/**
 * Whether somebody chose that visitors get the original of this picture.
 *
 * @param int $id Attachment ID.
 * @return bool
 */
function is_kept( $id ) {
	return (bool) get_post_meta( $id, KEEP, true );
}

/**
 * Largest side of a new picture.
 *
 * @param int|false $size Limit of WordPress.
 * @return int|false
 */
function maximum_side( $size ) {
	$ours = (int) settings()->get( 'maximum' );
	return $ours > 0 ? $ours : ( 0 === $ours ? false : $size );
}

/**
 * What we know of the copies of a picture.
 *
 * @param int $id Attachment ID.
 * @return array|null Null if it was never converted.
 */
function copies( $id ) {
	$copies = get_post_meta( $id, META, true );
	if ( ! is_array( $copies ) || ! isset( $copies['format'], $copies['files'] ) || ! in_array( $copies['format'], array( 'webp', 'avif', 'both' ), true ) ) {
		return null;
	}
	// An import can write anything here.
	$copies['files'] = array_values( array_unique( array_map( 'wp_basename', array_filter( (array) $copies['files'], 'is_string' ) ) ) );
	foreach ( array( 'bytes', 'failed', 'light', 'avif', 'why', 'stops' ) as $key ) {
		$copies[ $key ] = isset( $copies[ $key ] ) && is_array( $copies[ $key ] ) ? $copies[ $key ] : array();
	}
	$copies['quality'] = isset( $copies['quality'] ) && is_int( $copies['quality'] ) ? $copies['quality'] : null;
	$copies['second']  = isset( $copies['second'] ) ? (int) $copies['second'] : 0;
	foreach ( array_keys( $copies['avif'] ) as $name ) {
		if ( wp_basename( (string) $name ) !== (string) $name ) {
			unset( $copies['avif'][ $name ] );
		}
	}
	return $copies;
}

/**
 * Folder of the files of a picture.
 *
 * @param int $id Attachment ID.
 * @return string Empty if it is not among the uploads, where we don't write.
 */
function folder( $id ) {
	$file    = wp_normalize_path( (string) get_attached_file( $id ) );
	$uploads = trailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) );
	return 0 === strpos( $file, $uploads ) && false === strpos( $file, '../' ) ? dirname( $file ) : '';
}

/**
 * Plans the conversion of a new picture, so that the upload stays quick.
 *
 * @param array $data Details of the picture.
 * @param int   $id   Attachment ID.
 * @return array
 */
function after_upload( $data, $id ) {
	if ( copies( $id ) ) {
		delete_copies( $id ); // Its sizes have just been made again.
		plan( $id );
	} elseif ( settings()->get( 'auto' ) ) {
		plan( $id );
	}
	return $data;
}

/**
 * New copies for a picture that was edited, replaced or made lighter by others.
 *
 * @param array $data Details of the picture.
 * @param int   $id   Attachment ID.
 * @return array
 */
function after_change( $data, $id ) {
	$copies = copies( $id );
	if ( $copies && ! isset( $copies['doing'] ) ) {
		$known = array_keys( $copies['bytes'] );
		$now   = array_keys( weights( folder( $id ), files( $id, $data ) ) );
		sort( $known );
		sort( $now );
		if ( $known !== $now || array_diff_assoc( weights( folder( $id ), $now ), $copies['bytes'] ) ) {
			delete_copies( $id );
			plan( $id );
		}
	}
	return $data;
}

/**
 * The copies don't follow a file that gets another name or folder: they are made again.
 *
 * @param string $file New path.
 * @param int    $id   Attachment ID.
 * @return string
 */
function before_move( $file, $id ) {
	if ( copies( $id ) && _wp_relative_upload_path( $file ) !== _wp_relative_upload_path( (string) get_attached_file( $id, true ) ) ) {
		delete_copies( $id );
		plan( $id );
	}
	return $file;
}

/**
 * Whether a file is a picture we convert.
 *
 * @param int $id Attachment ID.
 * @return bool
 */
function can_convert( $id ) {
	return in_array( get_post_mime_type( $id ), types(), true );
}

/**
 * Names of the files of a picture: the picture and all its sizes.
 *
 * @param int        $id   Attachment ID.
 * @param array|null $data Details of the picture, if they are not saved yet.
 * @return string[]
 */
function files( $id, $data = null ) {
	$main  = (string) get_attached_file( $id );
	$data  = null === $data ? wp_get_attachment_metadata( $id ) : $data;
	$files = $main ? array( wp_basename( $main ) ) : array();
	foreach ( isset( $data['sizes'] ) && is_array( $data['sizes'] ) ? $data['sizes'] : array() as $size ) {
		if ( isset( $size['file'] ) && is_string( $size['file'] ) && preg_match( '/\.(?:jpe?g|png|gif|webp)$/i', $size['file'] ) ) {
			$files[] = wp_basename( $size['file'] );
		}
	}
	return array_values( array_unique( $files ) );
}

/**
 * Weight of the files that exist, the lightest first.
 *
 * @param string   $folder Folder.
 * @param string[] $names  File names.
 * @return int[]
 */
function weights( $folder, array $names ) {
	$weights = array();
	foreach ( $folder ? $names : array() as $name ) {
		clearstatcache( true, "$folder/$name" );
		$weights[ $name ] = is_file( "$folder/$name" ) ? (int) filesize( "$folder/$name" ) : 0;
	}
	$weights = array_filter( $weights );
	asort( $weights );
	return $weights;
}

/**
 * Other pictures of the library with the same file. Sites in more languages have one for each language.
 *
 * @param int $id Attachment ID.
 * @return int[]
 */
function twins( $id ) {
	global $wpdb;
	$file = (string) get_post_meta( $id, '_wp_attached_file', true );
	$ids  = array();
	if ( '' !== $file ) {
		// phpcs:ignore WordPress.DB
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d", $file, $id ) ) as $row ) {
			if ( $row->meta_value === $file ) { // For the database, accents and capitals are the same.
				$ids[] = (int) $row->post_id;
			}
		}
	}
	return $ids;
}

/**
 * Copies that other pictures have for the same file.
 *
 * @param int        $id    Attachment ID.
 * @param int[]|null $twins Pictures with the same file, if they are known.
 * @return array[] By file: bytes (weight of the original), light (see light()) and quality (by kind).
 */
function shared_copies( $id, $twins = null ) {
	$shared = array();
	foreach ( null === $twins ? twins( $id ) : $twins as $twin ) {
		$copies = copies( $twin );
		foreach ( $copies ? array_unique( array_merge( $copies['files'], array_map( 'strval', array_keys( $copies['avif'] ) ) ) ) : array() as $name ) {
			$one = isset( $shared[ $name ] ) ? $shared[ $name ] : array( 'light' => array(), 'quality' => array() );
			$shared[ $name ] = array(
				'bytes'   => isset( $copies['bytes'][ $name ] ) ? $copies['bytes'][ $name ] : 0,
				'light'   => light( $copies, $name ) + $one['light'],
				'quality' => array( kinds( $copies['format'] )[0] => quality_of( $copies ) ) + ( 'both' === $copies['format'] ? array( 'avif' => $copies['second'] ) : array() ) + $one['quality'],
			);
		}
	}
	return $shared;
}

/**
 * A translation of a picture takes its file without an upload: it needs the same copies.
 *
 * @param int    $meta_id Meta ID.
 * @param int    $id      Attachment ID.
 * @param string $key     Meta key.
 */
function after_share( $meta_id, $id, $key ) {
	if ( ! in_array( $key, array( '_wp_attached_file', '_wp_attachment_metadata' ), true ) || ! get_post_meta( $id, '_wp_attachment_metadata', true ) ) {
		return;
	}
	$twins = twins( $id );
	if ( array_filter( $twins, __NAMESPACE__ . '\\is_kept' ) ) {
		update_post_meta( $id, KEEP, 1 ); // One file, one choice.
	} elseif ( $twins && settings()->get( 'auto' ) ) {
		plan( $id );
	}
}

/**
 * Puts a picture among those to convert in the background.
 *
 * @param int  $id    Attachment ID.
 * @param bool $again Make again also the copies that are fine.
 */
function plan( $id, $again = false ) {
	if ( ! can_convert( $id ) || is_kept( $id ) ) {
		return;
	}
	if ( $again || ! get_post_meta( $id, PLANNED, true ) ) {
		update_post_meta( $id, PLANNED, $again ? 2 : 1 );
	}
	if ( ! paused() && ! wp_next_scheduled( 'openplug_images_queue' ) ) {
		wp_schedule_single_event( time(), 'openplug_images_queue' );
	}
}

/**
 * Lets one conversion run at a time, on the whole site. If PHP stops, the database frees the lock.
 *
 * @param int $wait Seconds to wait for the other to finish.
 * @return bool
 */
function lock( $wait = 0 ) {
	global $wpdb;
	$held = turn();
	if ( $held[0] ) {
		turn( $held[0] + 1, $held[1] ); // Ours already.
		return true;
	}
	$quiet = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB
	$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', 'openplug_images_' . md5( DB_NAME . $wpdb->prefix ), $wait ) );
	$wpdb->suppress_errors( $quiet );
	if ( null !== $got ) {
		'0' !== $got && turn( 1, 'database' );
		return '0' !== $got;
	}
	// Some databases have no locks: a row does the same. It is old after three minutes, if PHP stopped.
	$end = time() + $wait;
	do {
		// phpcs:disable WordPress.DB
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = 'openplug_images_lock' AND option_value < %d", time() - 180 ) );
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('openplug_images_lock', %d, 'no')", time() ) ) ) {
			turn( 1, 'row' );
			return true;
		}
		// phpcs:enable
	} while ( time() < $end && ! sleep( 1 ) );
	return false;
}

/**
 * How many times this request has taken the lock, and which one.
 *
 * @param int|null $times New number, or null to only read it.
 * @param string   $kind  database or row.
 * @return array{int,string}
 */
function turn( $times = null, $kind = '' ) {
	static $held = array( 0, '' );
	if ( null !== $times ) {
		$held = array( $times, $kind );
	}
	return $held;
}

/**
 * Says that who has the lock is still alive, before something slow.
 */
function hold() {
	global $wpdb;
	if ( 'row' === turn()[1] ) {
		$wpdb->update( $wpdb->options, array( 'option_value' => time() ), array( 'option_name' => 'openplug_images_lock' ) ); // phpcs:ignore WordPress.DB
	}
}

/**
 * Leaves the turn to others.
 */
function unlock() {
	global $wpdb;
	list( $times, $kind ) = turn();
	if ( $times > 1 ) {
		turn( $times - 1, $kind );
		return;
	}
	turn( 0 );
	if ( 'row' === $kind ) {
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'openplug_images_lock' ) ); // phpcs:ignore WordPress.DB
	} elseif ( $times ) {
		// phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'openplug_images_' . md5( DB_NAME . $wpdb->prefix ) ) );
	}
}

/**
 * Converts what is missing or has changed of a picture and its sizes.
 *
 * @param int  $id    Attachment ID.
 * @param bool $again Make again also the copies that are fine.
 * @return int|null Bytes saved. Null if another conversion is running: this one is planned.
 */
function convert( $id, $again = false ) {
	$result = convert_now( $id, $again );
	return 'busy' === $result[0] ? null : $result[1];
}

/**
 * Converts a picture, and says how it went.
 *
 * @param int           $id    Attachment ID.
 * @param bool          $again Make again also the copies that are fine.
 * @param callable|null $stop  Asked between a file and the next: true to leave the rest for later.
 * @return array How it went and bytes saved. done; busy: another conversion is running, this one is planned;
 *               part: some files are left, and it stays planned; room: the disk is full, the same; none: nothing to do.
 */
function convert_now( $id, $again = false, $stop = null ) {
	prepare();
	$id     = (int) $id;
	$format = format();
	if ( ! can_convert( $id ) || ! $format || is_kept( $id ) ) {
		delete_post_meta( $id, PLANNED );
		return array( 'none', 0 );
	}
	if ( ! lock() ) {
		plan( $id, $again );
		return array( 'busy', 0 );
	}
	try {
		wp_cache_delete( $id, 'post_meta' ); // The other conversion may have done it.
		$result = is_kept( $id ) ? null : convert_files( $id, $format, $again, $stop );
	} finally {
		unlock();
	}
	if ( ! $result ) {
		return array( 'none', 0 );
	}
	if ( 'done' === $result[0] ) {
		/**
		 * Fires after a picture is converted.
		 *
		 * @param int      $id     Attachment ID.
		 * @param string[] $copies Files that have a lighter copy.
		 * @param int      $saved  Bytes saved.
		 */
		do_action( 'openplug_images_converted', $id, $result[2], $result[1] );
	}
	return $result;
}

/**
 * Does the work of convert_now(). After each file it writes how far it is: if PHP stops, the next run goes on from there.
 *
 * @param int           $id     Attachment ID.
 * @param string        $format Format of the copies.
 * @param bool          $again  Make again also the copies that are fine.
 * @param callable|null $stop   See convert_now().
 * @return array|null How it went, bytes saved and files with a copy. Null if the picture was deleted meanwhile.
 */
function convert_files( $id, $format, $again, $stop ) {
	global $wpdb;
	$kinds = kinds( $format );
	$old   = copies( $id );
	if ( $old && kinds( $old['format'] )[0] !== $kinds[0] ) {
		delete_copies( $id );
		$old = null;
	}
	$folder  = folder( $id );
	$bytes   = weights( $folder, files( $id ) );
	$twins   = twins( $id );
	$shared  = shared_copies( $id, $twins );
	$quality = array();
	$had     = array(); // Quality of the copies there are, by kind.
	foreach ( $kinds as $kind ) {
		$quality[ $kind ] = quality( $kind );
	}
	$doing  = '';
	$making = '';
	$state  = array(
		'format'  => $format,
		'quality' => $quality[ $kinds[0] ],
		'second'  => 'both' === $format ? $quality['avif'] : 0,
		'files'   => array(),
		'bytes'   => array(),
		'light'   => array(),
		'avif'    => array(),
		'failed'  => array(),
		'why'     => array(),
		'stops'   => array(),
	);
	if ( $old ) {
		$had[ $kinds[0] ] = quality_of( $old );
		if ( 'both' === $old['format'] ) {
			$had['avif'] = $old['second'];
		}
		// Copies whose original is gone, or of a kind nobody wants any more.
		foreach ( array_unique( array_merge( $old['files'], array_map( 'strval', array_keys( $old['avif'] ) ) ) ) as $name ) {
			foreach ( array_keys( light( $old, $name ) ) as $kind ) {
				if ( $folder && ( ! isset( $bytes[ $name ] ) || ! in_array( $kind, $kinds, true ) ) && ! isset( $shared[ $name ]['light'][ $kind ] ) ) {
					wp_delete_file( "$folder/$name.$kind" );
				}
			}
		}
		$state['files'] = array_values( array_intersect( $old['files'], array_map( 'strval', array_keys( $bytes ) ) ) );
		$state['light'] = array_intersect_key( $old['light'], array_flip( $state['files'] ) );
		$state['avif']  = 'both' === $format ? array_intersect_key( $old['avif'], $bytes ) : array();
		$doing          = isset( $old['doing'] ) && is_string( $old['doing'] ) && isset( $bytes[ $old['doing'] ] ) ? $old['doing'] : '';
		$making         = isset( $old['making'] ) ? $old['making'] : $kinds[0];
		foreach ( '' === $doing ? array() : array( 'webp', 'avif' ) as $kind ) {
			wp_delete_file( "$folder/$doing.openplug.$kind" );
		}
		if ( '' !== $doing && ! $again ) {
			// PHP stopped at this file. Once, it may only be that the time was over: it gets another turn.
			$state['stops'][ $doing ] = 1 + ( isset( $old['stops'][ $doing ] ) ? (int) $old['stops'][ $doing ] : 0 );
			unset( $old['bytes'][ $doing ] );
			if ( $state['stops'][ $doing ] > 1 && 'both' === $format && 'avif' === $making && isset( $state['light'][ $doing ] ) && is_file( "$folder/$doing.webp" ) ) {
				// AVIF is too much for this server here: the WebP copy, already made, is enough.
				$state['bytes'][ $doing ] = $bytes[ $doing ];
				if ( isset( $state['avif'][ $doing ] ) && ! isset( $shared[ $doing ]['light']['avif'] ) ) {
					wp_delete_file( "$folder/$doing.avif" );
				}
				unset( $state['avif'][ $doing ] );
			} elseif ( $state['stops'][ $doing ] > 1 ) {
				foreach ( array_keys( light( $old, $doing ) ) as $kind ) {
					if ( ! isset( $shared[ $doing ]['light'][ $kind ] ) ) {
						wp_delete_file( "$folder/$doing.$kind" );
					}
				}
				$state['files']           = array_values( array_diff( $state['files'], array( $doing ) ) );
				$state['bytes'][ $doing ] = $bytes[ $doing ];
				$state['failed'][]        = $doing;
				$state['why'][ $doing ]   = 'stopped';
				unset( $state['light'][ $doing ], $state['avif'][ $doing ] );
			}
		}
	}
	// What is already as it should be: kinds by file.
	$fine = array();
	foreach ( $old && ! $again ? $bytes : array() as $name => $weight ) {
		if ( isset( $state['bytes'][ $name ] ) || ! isset( $old['bytes'][ $name ] ) || $old['bytes'][ $name ] !== $weight ) {
			continue;
		}
		$has = light( $old, (string) $name );
		foreach ( $kinds as $kind ) {
			if ( isset( $had[ $kind ] ) && $had[ $kind ] === $quality[ $kind ] && ( ! isset( $has[ $kind ] ) || is_file( "$folder/$name.$kind" ) ) ) {
				$fine[ $name ][] = $kind;
			}
		}
		if ( isset( $fine[ $name ] ) && $fine[ $name ] === $kinds ) {
			$state['bytes'][ $name ] = $weight;
			if ( ! $has && in_array( (string) $name, $old['failed'], true ) ) {
				$state['failed'][] = (string) $name;
			}
			if ( ! $has && isset( $old['why'][ $name ] ) ) {
				$state['why'][ $name ] = $old['why'][ $name ];
			}
		}
	}
	if ( '' !== $doing && 'avif' === $making && 'both' === $format && ! $again && isset( $state['light'][ $doing ] ) && ! isset( $state['bytes'][ $doing ] ) && $had['webp'] === $quality['webp'] && is_file( "$folder/$doing.webp" ) ) {
		$fine[ $doing ] = array( 'webp' ); // It had just been made.
	}
	wp_raise_memory_limit( 'image' );
	if ( $again && get_post_meta( $id, PLANNED, true ) ) {
		update_post_meta( $id, PLANNED, 1 ); // From here on the state says what is left: it does not start again from the first file.
	}
	$done   = 0;
	$room   = true;
	$credit = null;
	foreach ( array_diff_key( $bytes, $state['bytes'] ) as $name => $weight ) {
		$name = (string) $name;
		if ( $done && $stop && call_user_func( $stop ) ) {
			break;
		}
		$light = $old ? light( $old, $name ) : array();
		$left  = array(); // The kinds that turned out to be useful, with their weight.
		$whys  = array();
		$worst = 0;
		foreach ( $kinds as $kind ) {
			$copy = "$folder/$name.$kind";
			$why  = '';
			$mine = isset( $light[ $kind ] );
			$also = isset( $shared[ $name ]['light'][ $kind ] );
			if ( isset( $fine[ $name ] ) && in_array( $kind, $fine[ $name ], true ) ) {
				$result = $mine ? 1 : 0;
				$why    = isset( $old['why'][ $name ] ) ? $old['why'][ $name ] : 'heavier';
			} elseif ( ! $again && $also && $shared[ $name ]['bytes'] === $weight && $shared[ $name ]['quality'][ $kind ] === $quality[ $kind ] && is_file( $copy ) ) {
				$result = 1; // Another picture has already made it, for the same file.
			} else {
				// Older data has no weights, and lost track of the copies when PHP stopped.
				$ours = $mine || $also || ( $old && ! $old['bytes'] && $kind === $kinds[0] ) || ( $doing === $name && $making === $kind );
				$room = has_room( $folder, $weight );
				if ( ! $room ) {
					break 2;
				}
				$result = -1;
				$why    = 'name'; // Never over a file of others.
				if ( $ours || ! file_exists( $copy ) ) {
					$state['doing']  = $name;
					$state['making'] = $kind;
					update_post_meta( $id, META, wp_slash( $state ) );
					hold();
					$credit = null === $credit ? credit( $id ) : $credit;

					list( $result, $why ) = make_copy( "$folder/$name", $copy, $kind, $quality[ $kind ], '', $credit );
					unset( $state['doing'], $state['making'] );
				}
				// phpcs:ignore WordPress.DB -- Not from the cache: somebody may have deleted the picture while we were working.
				if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $id ) ) ) {
					foreach ( array_keys( $left + ( $result > 0 ? array( $kind => 1 ) : array() ) ) as $made ) {
						if ( ! isset( $shared[ $name ]['light'][ $made ] ) ) {
							wp_delete_file( "$folder/$name.$made" );
						}
					}
					wp_cache_delete( $id, 'post_meta' );
					foreach ( array( META, SAVED, WEIGHT, PLANNED ) as $key ) {
						delete_post_meta( $id, $key );
					}
					return null;
				}
				if ( 'write' === $why && is_writable( $folder ) && ! can_write( $folder, $weight ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
					$room = false; // The disk is full: it is not the fault of the picture, and the copy of before stays.
					break 2;
				}
				// A copy of the same original, made before, is better than none.
				if ( $result < 0 && $mine && isset( $old['bytes'][ $name ] ) && $old['bytes'][ $name ] === $weight && is_complete( $copy, $kind ) ) {
					$result = 1;
				}
				if ( $result < 1 && $ours && is_file( $copy ) ) {
					wp_delete_file( $copy );
				}
			}
			if ( $result > 0 ) {
				clearstatcache( true, $copy );
				$left[ $kind ] = (int) filesize( $copy );
				// Written down at once: if PHP stops at the next kind, this one is still known as ours.
				if ( $kind === $kinds[0] ) {
					$state['files']          = array_values( array_unique( array_merge( $state['files'], array( $name ) ) ) );
					$state['light'][ $name ] = $left[ $kind ];
				}
			} else {
				$whys[] = $why;
				$worst  = min( $worst, $result );
			}
			if ( in_array( $why, array( 'damaged', 'memory', 'look' ), true ) ) {
				break; // It would be the same for the other kind.
			}
		}
		++$done;
		$state['files'] = array_values( array_diff( $state['files'], array( $name ) ) );
		unset( $state['stops'][ $name ], $state['light'][ $name ], $state['avif'][ $name ] );
		if ( isset( $left[ $kinds[0] ] ) ) {
			$state['files'][]        = $name;
			$state['light'][ $name ] = $left[ $kinds[0] ];
		}
		if ( 'both' === $format && isset( $left['avif'] ) ) {
			$state['avif'][ $name ] = $left['avif'];
		}
		if ( ! $left ) {
			$state['why'][ $name ] = $whys ? $whys[0] : '';
			if ( $worst < 0 ) {
				$state['failed'][] = $name;
			}
		}
		$state['bytes'][ $name ] = $weight;
	}
	if ( array_diff_key( $bytes, $state['bytes'] ) ) {
		update_post_meta( $id, META, wp_slash( $state ) );
		wp_cache_delete( $id, 'post_meta' );
		update_post_meta( $id, PLANNED, 1 );
		plan( $id );
		return array( $room ? 'part' : 'room', 0, $state['files'] );
	}
	foreach ( $state['files'] as $name ) {
		if ( ! isset( $state['light'][ $name ] ) ) { // Older data.
			clearstatcache( true, "$folder/$name.{$kinds[0]}" );
			$state['light'][ $name ] = (int) filesize( "$folder/$name.{$kinds[0]}" );
		}
	}
	unset( $state['stops'] );
	update_post_meta( $id, META, wp_slash( $state ) );
	$saved = count_weight( $id, $state, $twins );
	wp_cache_delete( $id, 'post_meta' );
	if ( weights( folder( $id ), files( $id ) ) == $bytes ) { // phpcs:ignore Universal.Operators.StrictComparisons -- In any order.
		delete_post_meta( $id, PLANNED );
	} else {
		plan( $id ); // Somebody edited the picture while we were working.
	}
	return array( 'done', $saved, array_values( array_unique( array_merge( $state['files'], array_map( 'strval', array_keys( $state['avif'] ) ) ) ) ) );
}

/**
 * Writes how much a picture weighs in all its sizes, and how much its copies save. A file shared by two pictures counts once.
 *
 * @param int   $id     Attachment ID.
 * @param array $copies See copies().
 * @param int[] $twins  Pictures with the same file.
 * @return int Bytes saved.
 */
function count_weight( $id, array $copies, array $twins ) {
	$weight = 0;
	$saved  = 0;
	if ( ! array_filter( $twins, function ( $twin ) {
		return (int) get_post_meta( $twin, WEIGHT, true ) > 0;
	} ) ) {
		$weight = array_sum( array_map( 'intval', $copies['bytes'] ) );
		foreach ( $copies['bytes'] as $name => $bytes ) {
			$light  = light( $copies, (string) $name );
			$saved += $light ? max( 0, (int) $bytes - reset( $light ) ) : 0;
		}
	}
	update_post_meta( $id, WEIGHT, $weight );
	update_post_meta( $id, SAVED, $saved );
	return $saved;
}

/**
 * Whether the disk has room for a copy, and for the site to go on after it.
 *
 * @param string $folder Folder.
 * @param int    $weight Weight of the original: the copy weighs less.
 * @return bool
 */
function has_room( $folder, $weight ) {
	$free = is_callable( 'disk_free_space' ) && ! wp_is_stream( $folder ) ? @disk_free_space( $folder ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Some hosts forbid it.

	/**
	 * Filters the free room on the disk, in bytes. PHP only knows the whole disk: who has a smaller share can say how much is left of it.
	 *
	 * @param float|null $free   Bytes, or null if nobody knows.
	 * @param string     $folder Folder where a copy goes.
	 */
	$free = apply_filters( 'openplug_images_free_space', false === $free ? null : (float) $free, $folder );
	return ! is_numeric( $free ) || $free > $weight + 20 * MB_IN_BYTES;
}

/**
 * Whether a file of this weight can be written to the end. Asked only after a copy failed: a full disk, or an account
 * that has used all its share, cuts files and says nothing.
 *
 * @param string $folder Folder.
 * @param int    $weight Bytes, one megabyte at most.
 * @return bool
 */
function can_write( $folder, $weight ) {
	$file    = $folder . '/openplug-' . wp_generate_password( 8, false ) . '.tmp';
	$weight  = min( MB_IN_BYTES, max( 65536, $weight ) );
	$written = @file_put_contents( $file, str_repeat( 'x', $weight ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	clearstatcache( true, $file );
	$whole = $weight === $written && is_file( $file ) && filesize( $file ) === $weight;
	if ( is_file( $file ) ) {
		wp_delete_file( $file );
	}
	return $whole;
}

/**
 * Makes one copy. A copy that is already there is replaced only by a good one.
 *
 * @param string $source  Original.
 * @param string $copy    Where the copy goes.
 * @param string $format  Format of the copy.
 * @param int    $quality Quality, from 1 to 100.
 * @param string $draft   Where it is written first. Empty: next to the original.
 * @param array  $credit  Author and rights to write in it, see credit().
 * @return array 1 if there is a lighter copy, 0 if the original is better, -1 if something went wrong; and why there is none:
 *               heavier, already (light enough), look (it would not look the same), moves, long, large, damaged, memory, write.
 */
function make_copy( $source, $copy, $format, $quality, $draft = '', array $credit = array() ) {
	$mime = 'image/' . $format;
	$kind = array( 'mime_type' => $mime );
	$size = wp_getimagesize( $source );
	$gd   = is_a( (string) _wp_image_editor_choose( $kind + array( 'path' => $source ) ), 'WP_Image_Editor_GD', true );
	if ( ! $size || ! in_array( $size['mime'], types(), true ) ) {
		return $size ? array( 0, 'look' ) : array( -1, 'damaged' );
	}
	if ( frames( $source, $size['mime'] ) > 1 ) {
		return 'image/gif' === $size['mime'] && 'webp' === $format ? make_moving( $source, $copy, $quality, '' === $draft ? "$source.openplug.webp" : $draft, $size, $credit ) : array( 0, 'moves' );
	}
	if ( 'webp' === $format && max( $size[0], $size[1] ) > 16383 ) {
		return array( 0, 'large' );
	}
	if ( ! survives( $source, $size, $gd ) ) {
		return array( 0, 'look' );
	}
	$turned = is_turned( $source, $size['mime'] );
	if ( $gd && ! has_memory( $source, $size, $turned ) ) {
		return array( -1, 'memory' );
	}
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- For each file: AVIF is slow.
	}
	// Written beside and then moved, so that visitors never get half a file.
	$draft   = '' === $draft ? "$source.openplug.$format" : $draft;
	$chosen  = function () use ( $quality ) {
		return $quality;
	};
	$written = $draft;
	$result  = array( -1, 'damaged' );
	// WordPress goes back to its own quality while it saves in another format.
	add_filter( 'wp_editor_set_quality', $chosen, PHP_INT_MAX );
	try {
		$editor = wp_get_image_editor( $source, $kind );
		if ( ! is_wp_error( $editor ) ) {
			$done = $turned ? upright( $editor, $source ) : true;
			if ( $gd && ( 'image/gif' === $size['mime'] || ( 'image/png' === $size['mime'] && "\x03" === file_get_contents( $source, false, null, 25, 1 ) ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				$done = $editor->crop( 0, 0, $size[0], $size[1] ); // GD can't write a picture with a palette: this one has all the colors.
			}
			$done   = is_wp_error( $done ) ? $done : $editor->save( $draft, $mime );
			$result = array( -1, 'write' );
			if ( ! is_wp_error( $done ) && ! empty( $done['path'] ) ) {
				$written = $done['path']; // Another plugin may have chosen another format.
			}
			if ( $written === $draft && is_complete( $draft, $format ) ) {
				sign( $draft, $format, $credit );
				$result = is_lighter( $draft, $source, $size['mime'] );
			}
		}
	} catch ( \Throwable $error ) {
		$result = array( -1, 'damaged' );
	}
	remove_filter( 'wp_editor_set_quality', $chosen, PHP_INT_MAX );
	unset( $editor );
	// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	if ( 1 === $result[0] && ( $draft === $copy || @rename( $draft, $copy ) ) ) {
		return $result;
	}
	foreach ( array_unique( array( $draft, $written ) ) as $file ) {
		if ( $file !== $source && is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}
	return 1 === $result[0] ? array( -1, 'write' ) : $result;
}

/**
 * Whether the camera was turned, and the photo has to be turned to look right.
 *
 * @param string $file File.
 * @param string $mime Its type.
 * @return bool
 */
function is_turned( $file, $mime ) {
	$exif = is_callable( 'exif_read_data' ) && 'image/jpeg' === $mime ? @exif_read_data( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Warns about every odd file.
	return is_array( $exif ) && isset( $exif['Orientation'] ) && (int) $exif['Orientation'] > 1;
}

/**
 * Turns a photo as the camera says, also where the site asked WordPress not to: browsers show it upright, and what we
 * write does not say any more that it is to be turned.
 *
 * @param \WP_Image_Editor $editor Editor, with the photo open.
 * @param string           $file   File.
 * @return true|\WP_Error
 */
function upright( $editor, $file ) {
	$camera = function () use ( $file ) {
		$exif = @exif_read_data( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Read already once, by is_turned().
		return (int) $exif['Orientation'];
	};
	add_filter( 'wp_image_maybe_exif_rotate', $camera, PHP_INT_MAX );
	$done = $editor->maybe_exif_rotate();
	remove_filter( 'wp_image_maybe_exif_rotate', $camera, PHP_INT_MAX );
	return false === $done ? new \WP_Error( 'openplug', 'The photo could not be turned.' ) : $done;
}

/**
 * Whether GD can open a picture without filling the memory PHP has.
 *
 * @param string $file   File.
 * @param array  $size   Its getimagesize().
 * @param bool   $turned Whether it has to be turned: then there are two of them.
 * @return bool
 */
function has_memory( $file, array $size, $turned ) {
	$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
	return $limit <= 0 || memory_get_usage() + $size[0] * $size[1] * ( $turned ? 10 : 5 ) + 2 * filesize( $file ) <= $limit;
}

/**
 * Whether a copy is worth having. For a picture that is already in a light format, only if it saves something real.
 *
 * @param string $copy   Copy.
 * @param string $source Original.
 * @param string $mime   Type of the original.
 * @return array As make_copy().
 */
function is_lighter( $copy, $source, $mime ) {
	clearstatcache( true, $copy );
	$ratio = filesize( $copy ) / max( 1, filesize( $source ) );
	if ( 'image/webp' === $mime ) {
		return $ratio < 0.9 ? array( 1, '' ) : array( 0, 'already' );
	}
	return $ratio < 1 ? array( 1, '' ) : array( 0, 'heavier' );
}

/**
 * How many pictures a file is made of: more than one, and it moves.
 *
 * @param string $source File.
 * @param string $mime   Its type.
 * @return int Two or more are not always counted to the end.
 */
function frames( $source, $mime ) {
	if ( 'image/gif' === $mime ) {
		// A GIF has a short block before each picture.
		return max( 1, (int) preg_match_all( '~\x21\xF9\x04.{4}\x00[\x21\x2C]~s', (string) file_get_contents( $source, false, null, 0, 64 * MB_IN_BYTES ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	$head = (string) file_get_contents( $source, false, null, 0, MB_IN_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	if ( 'image/webp' === $mime ) {
		return 'VP8X' === substr( $head, 12, 4 ) && ord( substr( $head, 20, 1 ) ) & 2 ? 2 : 1;
	}
	return 'image/png' === $mime && false !== strpos( (string) strstr( $head . 'IDAT', 'IDAT', true ), 'acTL' ) ? 2 : 1;
}

/**
 * Makes a WebP that moves from a GIF that moves. Only Imagick can, and not all of its versions: what comes out is counted.
 *
 * @param string $source  Original.
 * @param string $copy    Where the copy goes.
 * @param int    $quality Quality, from 1 to 100.
 * @param string $draft   Where it is written first.
 * @param array  $size    Its getimagesize().
 * @param array  $credit  Author and rights to write in it.
 * @return array As make_copy().
 */
function make_moving( $source, $copy, $quality, $draft, array $size, array $credit ) {
	if ( ! class_exists( 'Imagick', false ) || ! \Imagick::queryFormats( 'WEBP' ) ) {
		return array( 0, 'moves' );
	}
	$frames = frames( $source, 'image/gif' );
	if ( $frames * $size[0] * $size[1] > 120000000 ) {
		return array( 0, 'long' );
	}
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 180 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
	}
	$result = array( 0, 'moves' );
	try {
		$file = new \Imagick( $source );
		$all  = $file->coalesceImages(); // Each picture whole, and not only what changes.
		foreach ( $all as $frame ) {
			$frame->setImageFormat( 'webp' );
			$frame->setImageCompressionQuality( $quality );
		}
		$all->writeImages( 'webp:' . $draft, true );
		$all->clear();
		$file->clear();
		$parts = is_complete( $draft, 'webp' ) ? webp_parts( (string) file_get_contents( $draft ) ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $parts && count( array_keys( array_column( $parts, 0 ), 'ANMF', true ) ) > 1 ) {
			sign( $draft, 'webp', $credit );
			$result = is_lighter( $draft, $source, 'image/gif' );
		}
	} catch ( \Throwable $error ) {
		$result = array( 0, 'moves' );
	}
	if ( 1 === $result[0] && ( $draft === $copy || @rename( $draft, $copy ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		return $result;
	}
	is_file( $draft ) && wp_delete_file( $draft );
	return 1 === $result[0] ? array( -1, 'write' ) : $result;
}

/**
 * Whether a copy would look like its original.
 *
 * @param string $source Original.
 * @param array  $size   Its getimagesize().
 * @param bool   $gd     Whether GD makes the copy: it loses the color profile.
 * @return bool
 */
function survives( $source, array $size, $gd ) {
	if ( isset( $size['channels'] ) && 4 === (int) $size['channels'] ) {
		return false; // CMYK, for print: every library turns it into other colors.
	}
	$head = (string) file_get_contents( $source, false, null, 0, MB_IN_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	if ( 'image/gif' === $size['mime'] ) {
		return true;
	}
	if ( 'image/webp' === $size['mime'] ) {
		$at      = strpos( $head, 'ICCP' );
		$profile = false === $at || $at > 64 ? 'sRGB' : substr( $head, $at, 65536 );
		if ( ! $gd ) {
			return true;
		}
	} elseif ( 'image/png' === $size['mime'] ) {
		$head = (string) strstr( $head . 'IDAT', 'IDAT', true );
		$at   = strpos( $head, 'iCCP' );
		if ( ! $gd || ! $at ) {
			return true;
		}
		$chunk   = substr( $head, $at + 4, (int) unpack( 'N', substr( $head, $at - 4, 4 ) )[1] );
		$profile = $chunk . ( function_exists( 'gzuncompress' ) ? @gzuncompress( (string) substr( (string) strstr( $chunk, "\0" ), 2 ), MB_IN_BYTES ) : '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	} else {
		if ( $gd && ! is_callable( 'exif_read_data' ) && false !== strpos( $head, "Exif\0\0" ) ) {
			return false; // It may have to be turned, and there is no way to know.
		}
		$at = strpos( $head, "ICC_PROFILE\0" );
		if ( ! $gd || false === $at ) {
			return true;
		}
		$profile = substr( $head, $at, 65536 );
	}
	return false !== strpos( str_replace( "\0", '', $profile ), 'sRGB' );
}

/**
 * Whether a copy was written to the end. On a full disk it is cut, and nobody says so.
 *
 * @param string $file   Copy.
 * @param string $format Its format.
 * @return bool
 */
function is_complete( $file, $format ) {
	clearstatcache( true, $file );
	$weight = is_file( $file ) ? (int) filesize( $file ) : 0;
	if ( $weight < 16 || 'image/' . $format !== wp_get_image_mime( $file ) ) {
		return false;
	}
	// A WebP file starts with its own length.
	return 'webp' !== $format || unpack( 'V', file_get_contents( $file, false, null, 4, 4 ) )[1] + 8 <= $weight; // phpcs:ignore WordPress.WP.AlternativeFunctions
}

/**
 * Deletes the copies of a picture. The original is never touched.
 *
 * @param int  $id  Attachment ID.
 * @param bool $all Also those of files that other pictures share.
 */
function delete_copies( $id, $all = false ) {
	$copies = copies( $id );
	if ( ! $copies ) {
		return;
	}
	$file   = (string) get_attached_file( $id );
	$twins  = twins( $id );
	$shared = shared_copies( $id, $twins );
	$gone   = array();
	foreach ( array_unique( array_merge( $copies['files'], array_map( 'strval', array_keys( $copies['avif'] ) ) ) ) as $name ) {
		foreach ( array_keys( light( $copies, $name ) ) as $kind ) {
			if ( $all || ! isset( $shared[ $name ]['light'][ $kind ] ) ) {
				$gone[] = "$name.$kind";
			}
		}
	}
	if ( isset( $copies['doing'] ) && is_string( $copies['doing'] ) ) {
		foreach ( kinds( $copies['format'] ) as $kind ) {
			$gone[] = wp_basename( $copies['doing'] ) . '.openplug.' . $kind; // Left by a conversion that stopped.
		}
	}
	foreach ( $file ? $gone : array() as $name ) {
		wp_delete_file( dirname( $file ) . '/' . $name );
	}
	$counted = (int) get_post_meta( $id, WEIGHT, true ) > 0;
	foreach ( array( META, SAVED, WEIGHT ) as $key ) {
		delete_post_meta( $id, $key );
	}
	// The files are still there for another picture, which now counts them.
	foreach ( $counted && ! $all ? $twins : array() as $twin ) {
		$left = copies( $twin );
		if ( $left ) {
			count_weight( $twin, $left, array() );
			break;
		}
	}
	foreach ( $all || ! is_ready() ? array() : $twins as $twin ) {
		index_files( $twin ); // Its rows had the name of this one.
	}
}

/**
 * Whether visitors get the original of a picture, whatever the settings say.
 *
 * @param int  $id   Attachment ID.
 * @param bool $keep True: the copies go away and are not made again. False: it is as the others.
 * @return bool False if a conversion is running, and nothing changed.
 */
function keep_original( $id, $keep ) {
	if ( ! lock( 8 ) ) {
		return false;
	}
	foreach ( array_merge( array( (int) $id ), twins( $id ) ) as $one ) {
		if ( $keep ) {
			update_post_meta( $one, KEEP, 1 );
			delete_copies( $one, true );
			delete_post_meta( $one, PLANNED );
		} else {
			delete_post_meta( $one, KEEP );
		}
	}
	unlock();
	return true;
}
