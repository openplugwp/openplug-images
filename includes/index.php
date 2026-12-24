<?php
/**
 * The list of the files, to find the copy of a picture from its address in one step.
 *
 * One row for each file: those of the library, those of the folders chosen in the settings, and the style sheets that
 * show some of them. The library also has its own data in each picture, see convert.php: its rows follow it.
 *
 * A file is called by a short name: u: and its path among the uploads, or c: and its path in the content folder.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

const STORE = 'openplug-images';       // Folder among the uploads, for what does not go next to an original.
const STAMP = 'openplug_images_stamp'; // Option: changes when the list changes.

add_action( 'added_post_meta', __NAMESPACE__ . '\\follow_meta', 10, 4 );
add_action( 'updated_post_meta', __NAMESPACE__ . '\\follow_meta', 10, 4 );
add_action( 'deleted_post_meta', __NAMESPACE__ . '\\follow_meta', 10, 3 );

/**
 * Name of the table.
 *
 * @return string
 */
function table() {
	global $wpdb;
	return $wpdb->prefix . 'openplug_images';
}

/**
 * Makes the table.
 */
function install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = table();
	$collate = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE $table (
  hash char(32) NOT NULL,
  kind char(1) NOT NULL,
  post bigint(20) unsigned NOT NULL DEFAULT 0,
  path text NOT NULL,
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  webp bigint(20) unsigned NOT NULL DEFAULT 0,
  avif bigint(20) unsigned NOT NULL DEFAULT 0,
  made varchar(60) NOT NULL DEFAULT '',
  why varchar(12) NOT NULL DEFAULT '',
  PRIMARY KEY  (hash),
  KEY post (post),
  KEY kind (kind,made)
) $collate;"
	);
}

/**
 * Whether the list is there: on a site just updated it is made at the first visit to the dashboard, or by the first scheduled job.
 *
 * @return bool
 */
function is_ready() {
	$known = get_option( DB );
	return is_array( $known ) && isset( $known['version'] );
}

/**
 * Where the names u: and c: start, as a folder and as the path of an address.
 *
 * @return array[]
 */
function roots() {
	static $roots = array();
	$site = get_current_blog_id();
	if ( ! isset( $roots[ $site ] ) ) {
		$uploads        = wp_get_upload_dir();
		$roots[ $site ] = array(
			'u' => array( untrailingslashit( wp_normalize_path( $uploads['basedir'] ) ), untrailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) ), untrailingslashit( $uploads['baseurl'] ) ),
			'c' => array( untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ), untrailingslashit( (string) wp_parse_url( content_url(), PHP_URL_PATH ) ), untrailingslashit( content_url() ) ),
		);
	}
	return $roots[ $site ];
}

/**
 * Short name of a file.
 *
 * @param string $file Path.
 * @return string Empty if it is not among the uploads or in the content folder.
 */
function key_of_file( $file ) {
	$file = wp_normalize_path( $file );
	foreach ( roots() as $letter => $root ) {
		if ( 0 === strpos( $file, $root[0] . '/' ) && false === strpos( $file, '../' ) ) {
			return $letter . ':' . substr( $file, strlen( $root[0] ) + 1 );
		}
	}
	return '';
}

/**
 * Short name of the file an address is about.
 *
 * @param string $url Address, or the path of one.
 * @return string Empty if it is not of this site, or of its uploads.
 */
function key_of_url( $url ) {
	$url   = (string) preg_replace( '~[?#].*$~s', '', trim( $url ) );
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
		return '';
	}
	$host = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
	if ( '' !== $host && ! in_array( $host, hosts(), true ) ) {
		return '';
	}
	$path = rawurldecode( $parts['path'] );
	if ( preg_match( '~[\x00-\x1f\\\\]|(?:^|/)\.\.?/~', $path ) ) {
		return '';
	}
	foreach ( roots() as $letter => $root ) {
		// Uploads on a domain of their own, without a folder: only with that domain.
		if ( 0 === strpos( $path, $root[1] . '/' ) && ( '' !== $root[1] || strtolower( (string) wp_parse_url( $root[2], PHP_URL_HOST ) ) === $host ) ) {
			return $letter . ':' . substr( $path, strlen( $root[1] ) + 1 );
		}
	}
	return '';
}

/**
 * Path of a file from its short name.
 *
 * @param string $key Short name.
 * @return string
 */
function file_of( $key ) {
	return roots()[ $key[0] ][0] . '/' . substr( $key, 2 );
}

/**
 * Address of a file from its short name.
 *
 * @param string $key Short name.
 * @return string
 */
function url_of( $key ) {
	return roots()[ $key[0] ][2] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', substr( $key, 2 ) ) ) );
}

/**
 * Short name of a copy: next to a picture of the library, in our folder for the others.
 *
 * @param object $row    Row of the list.
 * @param string $format webp or avif.
 * @return string
 */
function copy_key( $row, $format ) {
	return ( 'f' === $row->kind ? 'u:' . STORE . '/files/' . $row->path[0] . '/' . substr( $row->path, 2 ) : $row->path ) . '.' . $format;
}

/**
 * Rows of the list.
 *
 * @param string[] $keys Short names.
 * @return object[] By short name.
 */
function rows( array $keys ) {
	global $wpdb;
	$rows = array();
	foreach ( array_chunk( array_unique( array_filter( $keys ) ), 300 ) as $some ) {
		$marks = implode( ',', array_fill( 0, count( $some ), '%s' ) );
		// phpcs:ignore WordPress.DB
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . table() . " WHERE hash IN ($marks)", array_map( 'md5', $some ) ) ) as $row ) {
			$row->bytes         = (int) $row->bytes;
			$row->post          = (int) $row->post;
			$rows[ $row->path ] = $row;
		}
	}
	return $rows;
}

/**
 * Writes rows in the list.
 *
 * @param array[] $rows Each with path, kind, post, bytes, webp, avif, made and why; what is missing is empty.
 */
function write_rows( array $rows ) {
	global $wpdb;
	foreach ( array_chunk( $rows, 50 ) as $some ) {
		$values = array();
		foreach ( $some as $row ) {
			$row     += array( 'post' => 0, 'bytes' => 0, 'webp' => 0, 'avif' => 0, 'made' => '', 'why' => '' );
			$values[] = $wpdb->prepare( '(%s, %s, %d, %s, %d, %d, %d, %s, %s)', md5( $row['path'] ), $row['kind'], $row['post'], $row['path'], $row['bytes'], $row['webp'], $row['avif'], $row['made'], $row['why'] );
		}
		$wpdb->query( 'REPLACE INTO ' . table() . ' (hash, kind, post, path, bytes, webp, avif, made, why) VALUES ' . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB -- Prepared above.
	}
	list_changed();
}

/**
 * Takes note that the list has changed: what was written from it is looked at again.
 */
function list_changed() {
	static $done = array();
	$site = get_current_blog_id();
	if ( ! isset( $done[ $site ] ) ) {
		$done[ $site ] = true;
		update_option( STAMP, wp_generate_password( 8, false ) );
	}
}

/**
 * Keeps the list like the data of a picture.
 *
 * @param mixed  $meta_id Meta ID.
 * @param int    $id      Attachment ID.
 * @param string $key     Meta key.
 * @param mixed  $value   Value.
 */
function follow_meta( $meta_id, $id, $key, $value = null ) {
	if ( META === $key && $id && ! isset( $value['doing'] ) && is_ready() ) {
		index_files( (int) $id );
	}
}

/**
 * Writes in the list the files of a picture of the library, from what is known of it.
 *
 * @param int $id Attachment ID.
 */
function index_files( $id ) {
	global $wpdb;
	$had    = $wpdb->delete( table(), array( 'post' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
	$copies = copies( $id );
	$file   = $copies ? (string) get_attached_file( $id ) : '';
	$path   = '' === $file ? '' : _wp_relative_upload_path( $file );
	if ( '' === $path || $path === $file ) {
		$had && list_changed();
		return;
	}
	$folder = '.' === dirname( $path ) ? '' : dirname( $path ) . '/';
	$rows   = array();
	foreach ( $copies['bytes'] ? $copies['bytes'] : weights( dirname( $file ), $copies['files'] ) as $name => $bytes ) {
		$light = light( $copies, (string) $name );
		foreach ( $light as $kind => $weight ) { // Older data does not have it.
			$light[ $kind ] = $weight ? $weight : (int) @filesize( dirname( $file ) . "/$name.$kind" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- It may be gone.
		}
		$rows[] = array(
			'path'  => 'u:' . $folder . $name,
			'kind'  => 'p',
			'post'  => $id,
			'bytes' => (int) $bytes,
			'webp'  => isset( $light['webp'] ) ? $light['webp'] : 0,
			'avif'  => isset( $light['avif'] ) ? $light['avif'] : 0,
		);
	}
	if ( $rows ) {
		write_rows( $rows );
	} elseif ( $had ) {
		list_changed();
	}
}
