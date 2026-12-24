<?php
/**
 * Removes settings, lighter copies and everything else the plugin stored. Your pictures stay, and the large photos kept
 * for 30 days go back in their place.
 *
 * @package OpenPlug\Images
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/leave.php';

( static function () {
	global $wpdb;

	// Empties a folder of ours, and then deletes it.
	$empty = static function ( $folder ) use ( &$empty ) {
		foreach ( is_dir( $folder ) && ! is_link( $folder ) ? (array) scandir( $folder ) : array() as $name ) {
			if ( '.' === $name || '..' === $name || false === $name ) {
				continue;
			}
			is_dir( "$folder/$name" ) && ! is_link( "$folder/$name" ) ? $empty( "$folder/$name" ) : wp_delete_file( "$folder/$name" );
		}
		is_dir( $folder ) && ! is_link( $folder ) && @rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	};

	$sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );
	foreach ( $sites as $site ) {
		$site && switch_to_blog( $site );
		$base = wp_get_upload_dir()['basedir'];

		// Large photos made smaller less than 30 days ago.
		$last    = 0;
		$refused = false;
		do {
			// phpcs:ignore WordPress.DB
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_openplug_images_original' AND meta_id > %d ORDER BY meta_id LIMIT 200", $last ) );
			foreach ( $rows as $row ) {
				$last = (int) $row->meta_id;
				$kept = maybe_unserialize( $row->meta_value );
				$file = (string) get_attached_file( $row->post_id );
				$path = is_array( $kept ) && isset( $kept['file'], $kept['now'], $kept['width'], $kept['height'], $kept['bytes'] ) && is_string( $kept['file'] ) ? $kept['file'] : '';
				if ( 0 !== strpos( $path, 'openplug-images/originals/' ) || false !== strpos( $path, '..' ) || ! is_file( $file ) ) {
					continue;
				}
				$back = ! is_file( "$base/$path" ) && (int) filesize( $file ) === (int) $kept['bytes']; // PHP was stopped just after it went back.
				if ( ! $back && ( ! is_file( "$base/$path" ) || (int) filesize( $file ) !== (int) $kept['now'] ) ) {
					continue; // The picture was replaced meanwhile: the new one stays.
				}
				$back    = $back || @rename( "$base/$path", $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
				$refused = $refused || ! $back;
				if ( $back ) {
					// Sites in more languages have more pictures with the same file.
					// phpcs:ignore WordPress.DB
					$same = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s", get_post_meta( $row->post_id, '_wp_attached_file', true ) ) );
					foreach ( array_unique( array_merge( array( $row->post_id ), $same ) ) as $id ) {
						$data = get_post_meta( $id, '_wp_attachment_metadata', true );
						if ( is_array( $data ) ) {
							$data['width']    = (int) $kept['width'];
							$data['height']   = (int) $kept['height'];
							$data['filesize'] = (int) $kept['bytes'];
							update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $data ) );
						}
					}
				}
			}
			wp_cache_flush_runtime();
		} while ( $rows );

		// Copies next to the pictures of the library.
		$last = 0;
		do {
			// Some at a time: a large library would not fit in memory.
			// phpcs:ignore WordPress.DB
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_openplug_images' AND meta_id > %d ORDER BY meta_id LIMIT 500", $last ) );
			foreach ( $rows as $row ) {
				$last   = (int) $row->meta_id;
				$copies = maybe_unserialize( $row->meta_value );
				$file   = (string) get_attached_file( $row->post_id );
				if ( '' === $file || ! is_array( $copies ) || ! isset( $copies['files'], $copies['format'] ) ) {
					continue;
				}
				$kind  = 'avif' === $copies['format'] ? 'avif' : 'webp';
				$names = array();
				foreach ( array_filter( (array) $copies['files'], 'is_string' ) as $name ) {
					$names[] = wp_basename( $name ) . '.' . $kind;
				}
				foreach ( isset( $copies['avif'] ) && is_array( $copies['avif'] ) ? array_keys( $copies['avif'] ) : array() as $name ) {
					$names[] = wp_basename( (string) $name ) . '.avif';
				}
				if ( isset( $copies['doing'] ) && is_string( $copies['doing'] ) ) {
					$names[] = wp_basename( $copies['doing'] ) . '.openplug.webp';
					$names[] = wp_basename( $copies['doing'] ) . '.openplug.avif';
				}
				foreach ( $names as $name ) {
					wp_delete_file( dirname( $file ) . '/' . $name );
				}
			}
			wp_cache_flush_runtime();
		} while ( $rows );

		// If the server refused to put one back, the large photos stay where they are: they are the only ones.
		foreach ( $refused ? array( '/files', '/css' ) : array( '' ) as $folder ) {
			$empty( $base . '/openplug-images' . $folder );
		}
		foreach ( array( '_openplug_images', '_openplug_images_saved', '_openplug_images_weight', '_openplug_images_planned', '_openplug_images_keep', '_openplug_images_original', '_openplug_images_until' ) as $key ) {
			delete_post_meta_by_key( $key );
		}
		delete_option( 'openplug_images' );
		delete_option( 'openplug_images_db' );
		delete_option( 'openplug_images_stamp' );
		delete_option( 'openplug_images_job' );
		delete_option( 'openplug_images_paused' );
		delete_option( 'openplug_images_beat' );
		delete_option( 'openplug_images_days' );
		delete_option( 'openplug_images_lock' );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient%openplug\_images\_%'" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}openplug_images" ); // phpcs:ignore WordPress.DB
		wp_unschedule_hook( 'openplug_images_queue' );
		wp_unschedule_hook( 'openplug_images_convert' );
		wp_unschedule_hook( 'openplug_images_daily' );
		$site && restore_current_blog();
	}
} )();
