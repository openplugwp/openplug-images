<?php
/**
 * Pictures outside the library: those of the theme, and the folders where galleries keep theirs. Only the folders chosen
 * in the settings. Their copies go in a folder of ours among the uploads: nothing is written in the theme.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

add_action( 'update_option_openplug_images', __NAMESPACE__ . '\\folders_changed', 20, 2 );
add_action( 'add_option_openplug_images', __NAMESPACE__ . '\\folders_added', 20, 2 );

/**
 * Folders chosen in the settings.
 *
 * @return string[] Short names, such as c:themes/mine or u:gallery.
 */
function folders() {
	/**
	 * Filters the folders outside the library whose pictures get a lighter copy.
	 *
	 * @param string[] $folders u: and a path among the uploads, or c: and a path in the content folder.
	 */
	$all = (array) apply_filters( 'openplug_images_folders', (array) settings()->get( 'folders' ) );
	return array_values(
		array_filter(
			$all,
			function ( $key ) {
				return is_string( $key ) && preg_match( '~^[uc]:[^./][^\x00-\x1f\\\\]*$~', $key ) && false === strpos( $key, '..' ) && 0 !== strpos( $key, 'u:' . STORE );
			}
		)
	);
}

/**
 * Folders with pictures that a person may want lighter: the theme in use, and those among the uploads or in the content
 * folder that the library does not know.
 *
 * @param bool $look Whether to look on the disk, if it was not done in the last minutes.
 * @return array[] By short name: name in words, and what is there.
 */
function found_folders( $look ) {
	$found = get_transient( 'openplug_images_folders' );
	if ( ! is_array( $found ) && $look ) {
		$found = array();
		$try   = array();
		foreach ( array_unique( array( get_stylesheet(), get_template() ) ) as $name ) {
			$theme = wp_get_theme( $name );
			/* translators: %s: name of the theme. */
			$try[ key_of_file( get_theme_root( $name ) . '/' . $name ) ] = sprintf( __( 'Theme: %s', 'openplug-images' ), $theme->exists() ? $theme->get( 'Name' ) : $name );
		}
		$no = '~^(?:\.|themes$|plugins$|mu-plugins$|uploads$|languages$|upgrade|wflogs$|sites$|blogs\.dir$|elementor$|fonts$|' . STORE . '|\d{4}$)|cache|backup|log|tmp|temp|updraft|private~i';
		foreach ( roots() as $letter => $root ) {
			foreach ( is_dir( $root[0] ) && ! wp_is_stream( $root[0] ) ? (array) @scandir( $root[0] ) : array() as $name ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Some hosts close folders.
				if ( ! preg_match( $no, $name ) && is_dir( $root[0] . '/' . $name ) ) {
					/* translators: %s: name of a folder. */
					$try[ $letter . ':' . $name ] = sprintf( __( 'Folder: %s', 'openplug-images' ), $name );
				}
			}
		}
		foreach ( $try as $key => $name ) {
			$count = '' === $key ? 0 : count_folder( $key );
			if ( $count ) {
				/* translators: %s: number of pictures. */
				$found[ $key ] = array( $name, $count >= 300 ? __( 'More than 300 pictures.', 'openplug-images' ) : sprintf( _n( '%s picture.', '%s pictures.', $count, 'openplug-images' ), number_format_i18n( $count ) ) );
			}
		}
		set_transient( 'openplug_images_folders', $found, 10 * MINUTE_IN_SECONDS );
	}
	$found = is_array( $found ) ? $found : array();
	foreach ( folders() as $key ) {
		$found += array( $key => array( substr( $key, 2 ), __( 'Chosen before.', 'openplug-images' ) ) );
	}
	return $found;
}

/**
 * Counts the pictures of a folder, without going too far.
 *
 * @param string $key Short name.
 * @return int 300 at most.
 */
function count_folder( $key ) {
	$count = 0;
	$seen  = 0;
	$left  = array( $key );
	while ( $left && $count < 300 && $seen < 5000 ) {
		list( $files, $more ) = read_folder( array_shift( $left ) );

		$count += count( $files );
		$seen  += count( $files ) + count( $more ) + 1;
		$left   = array_merge( $left, $more );
	}
	return min( 300, $count );
}

/**
 * Pictures and folders inside a folder. Not the pictures of the library, nor copies made by somebody.
 *
 * @param string $key Short name of the folder.
 * @return array[] Short names of the pictures, and of the folders.
 */
function read_folder( $key ) {
	global $wpdb;
	$folder  = file_of( $key );
	$files   = array();
	$folders = array();
	$library = array();
	if ( 'u' === $key[0] ) {
		// phpcs:ignore WordPress.DB
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s", $wpdb->esc_like( substr( $key, 2 ) . '/' ) . '%' ) ) as $file ) {
			$library[ bare_name( $file ) ] = true;
		}
	}
	foreach ( is_dir( $folder ) ? (array) @scandir( $folder ) : array() as $name ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Some hosts close folders.
		$name = (string) $name;
		if ( '' === $name || '.' === $name[0] || is_link( "$folder/$name" ) ) {
			continue;
		}
		if ( is_dir( "$folder/$name" ) ) {
			if ( ! preg_match( '~^(?:node_modules|vendor|tests?|src)$|cache|backup~i', $name ) && substr_count( $key, '/' ) < 8 ) {
				$folders[] = "$key/$name";
			}
		} elseif ( preg_match( '~^(.+)\.(?:jpe?g|png|gif|webp)$~i', $name, $found ) && filesize( "$folder/$name" ) > 3072 && ! preg_match( '~\.(?:jpe?g|png|gif)$~i', $found[1] ) && ! isset( $library[ bare_name( substr( $key, 2 ) . '/' . $name ) ] ) ) {
			$files[] = "$key/$name";
		}
	}
	return array( $files, $folders );
}

/**
 * Name of a file without what WordPress adds for its sizes.
 *
 * @param string $file File.
 * @return string
 */
function bare_name( $file ) {
	return (string) preg_replace( '~(?:-\d+x\d+|-scaled|-rotated)?\.\w+$~', '', $file );
}

/**
 * Goes through the folders when the choice changes.
 *
 * @param mixed $old Settings of before.
 * @param mixed $new Settings of now.
 */
function folders_changed( $old, $new ) {
	$before = isset( $old['folders'] ) ? (array) $old['folders'] : array();
	$now    = isset( $new['folders'] ) ? (array) $new['folders'] : array();
	if ( array_diff( $before, $now ) || array_diff( $now, $before ) ) {
		start_job( 'make', false, true );
	}
}

/**
 * The same, the first time the settings are saved.
 *
 * @param string $name Option.
 * @param mixed  $new  Settings.
 */
function folders_added( $name, $new ) {
	folders_changed( array(), $new );
}

/**
 * Pictures outside the library that wait.
 *
 * @param bool $again Also those made with another quality.
 * @return string SQL, from FROM on.
 */
function outside_sql( $again ) {
	global $wpdb;
	$sql = ' FROM ' . table() . " WHERE kind = 'f' AND ";
	return $sql . ( $again ? $wpdb->prepare( 'made <> %s', implode( '-', manner() ) ) : $wpdb->prepare( 'made NOT LIKE %s', format() . '-%' ) );
}

/**
 * How many of them there are.
 *
 * @param bool $again Also those made with another quality.
 * @return int
 */
function outside_waiting( $again = false ) {
	global $wpdb;
	return is_ready() ? (int) $wpdb->get_var( 'SELECT COUNT(*)' . outside_sql( $again ) ) : 0; // phpcs:ignore WordPress.DB
}

/**
 * The next one of them.
 *
 * @param bool $again Also those made with another quality.
 * @return object|null Row of the list.
 */
function outside_next( $again = false ) {
	global $wpdb;
	return is_ready() ? $wpdb->get_row( 'SELECT *' . outside_sql( $again ) . ' LIMIT 1' ) : null; // phpcs:ignore WordPress.DB
}

/**
 * Looks in some folders for new and changed pictures, and forgets those of the folders no longer chosen.
 *
 * @param array    $job  See job().
 * @param callable $stop Tells when to leave the rest for later.
 */
function walk_folders( array $job, $stop ) {
	do {
		$key = array_shift( $job['dirs'] );
		if ( '-' === $key ) {
			if ( ! forget_outside( $stop ) ) {
				array_unshift( $job['dirs'], '-' );
			}
			continue;
		}
		list( $files, $more ) = read_folder( $key );

		$job['dirs'] = array_slice( array_merge( $more, $job['dirs'] ), 0, 3000 );
		$known       = rows( $files );
		$new         = array();
		foreach ( $files as $file ) {
			$row = isset( $known[ $file ] ) ? $known[ $file ] : null;
			if ( ! $row || ( 'f' === $row->kind && '' !== $row->made && (int) @filesize( file_of( $file ) ) !== $row->bytes ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- It may be gone.
				$new[] = array(
					'path' => $file,
					'kind' => 'f',
				);
			}
		}
		if ( $new ) {
			write_rows( $new );
			$job['total'] += count( $new );
		}
	} while ( $job['dirs'] && ! call_user_func( $stop ) );
	$job['seen'] = time();
	$now         = job();
	if ( $now && $now['id'] === $job['id'] ) {
		update_option( JOB, $job, false );
	}
}

/**
 * Makes the copies of a picture outside the library.
 *
 * @param object $row Row of the list.
 * @return string done, or room when the disk is full.
 */
function convert_outside( $row ) {
	global $wpdb;
	$file = file_of( $row->path );
	if ( ! is_file( $file ) ) {
		delete_outside( $row );
		return 'done';
	}
	$manner = manner();
	$weight = (int) filesize( $file );
	$new    = array(
		'path'  => $row->path,
		'kind'  => 'f',
		'bytes' => $weight,
		'made'  => implode( '-', $manner ),
		'why'   => 'stopped',
	);
	$uploads = roots()['u'][0];
	if ( ! has_room( $uploads, $weight ) ) {
		return 'room';
	}
	// If PHP stops at this one, it is not tried again until the quality changes.
	$wpdb->update( table(), array( 'made' => $new['made'], 'why' => 'stopped' ), array( 'hash' => $row->hash ) ); // phpcs:ignore WordPress.DB
	hold();
	wp_raise_memory_limit( 'image' );
	$credit = read_credit( $file );
	$whys   = array();
	foreach ( array( 'webp', 'avif' ) as $kind ) {
		$copy = file_of( copy_key( $row, $kind ) );
		if ( in_array( $kind, kinds( $manner[0] ), true ) ) {
			wp_mkdir_p( dirname( $copy ) );
			list( $result, $why ) = make_copy( $file, $copy, $kind, quality( $kind ), "$copy.openplug.$kind", $credit );
			if ( $result > 0 ) {
				clearstatcache( true, $copy );
				$new[ $kind ] = (int) filesize( $copy );
				continue;
			}
			if ( 'write' === $why && ! can_write( $uploads, $weight ) ) {
				$wpdb->update( table(), array( 'made' => '' ), array( 'hash' => $row->hash ) ); // phpcs:ignore WordPress.DB
				return 'room';
			}
			$whys[] = $why;
		}
		is_file( $copy ) && wp_delete_file( $copy );
	}
	$new['why'] = isset( $new['webp'] ) || isset( $new['avif'] ) ? '' : (string) reset( $whys );
	write_rows( array( $new ) );
	count_day( isset( $new['webp'] ) || isset( $new['avif'] ) ? $weight - min( array_intersect_key( $new, array( 'webp' => 1, 'avif' => 1 ) ) ) : 0 );
	return 'done';
}

/**
 * Deletes the copies of a picture outside the library, and its row.
 *
 * @param object $row Row of the list.
 */
function delete_outside( $row ) {
	global $wpdb;
	foreach ( array( 'webp', 'avif' ) as $kind ) {
		$copy = file_of( copy_key( $row, $kind ) );
		foreach ( array( $copy, "$copy.openplug.$kind" ) as $file ) {
			is_file( $file ) && wp_delete_file( $file );
		}
	}
	$wpdb->delete( table(), array( 'hash' => $row->hash ) ); // phpcs:ignore WordPress.DB
	list_changed();
}

/**
 * Deletes the copies of the folders that are no longer chosen, and of the pictures that are no longer there.
 *
 * @param callable $stop Tells when to leave the rest for later.
 * @return bool Whether all of them are done.
 */
function forget_outside( $stop ) {
	global $wpdb;
	$folders = folders();
	$last    = '';
	do {
		// phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . table() . " WHERE kind = 'f' AND hash > %s ORDER BY hash LIMIT 200", $last ) );
		foreach ( $rows as $row ) {
			$last = $row->hash;
			$in   = false;
			foreach ( $folders as $folder ) {
				$in = $in || 0 === strpos( $row->path, $folder . '/' );
			}
			if ( ! $in || ! is_file( file_of( $row->path ) ) ) {
				delete_outside( $row );
			}
		}
		if ( $rows && call_user_func( $stop ) ) {
			return false;
		}
	} while ( $rows );
	return true;
}
