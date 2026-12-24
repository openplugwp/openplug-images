<?php
/**
 * The whole page, just before it leaves: banners, sliders, backgrounds, style sheets, and whatever themes and page
 * builders print. Your content is never changed: only the addresses in the page that goes out.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

add_action( 'template_redirect', __NAMESPACE__ . '\\open_page', 99999 );

/**
 * Whether the copies are shown in the whole page, and not only in the pictures WordPress prints.
 *
 * @return bool
 */
function is_wide() {
	return settings()->get( 'everywhere' ) && is_ready();
}

/**
 * Whether somebody is changing this page in a visual editor, which would save the addresses it sees.
 *
 * @return bool
 */
function is_being_edited() {
	$signs = array( 'elementor-preview', 'et_fb', 'fl_builder', 'ct_builder', 'oxygen_iframe', 'bricks', 'vc_editable', 'vc_action', 'tve', 'brizy-edit', 'brizy-edit-iframe', 'breakdance', 'breakdance_iframe', 'siteorigin_panels_live_editor', 'uxb_iframe', 'zionbuilder-preview', 'customize_changeset_uuid' );
	return is_customize_preview() || (bool) array_intersect_key( $_GET, array_flip( $signs ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only names.
}

/**
 * Starts to hold the page, as the last one: caches and the others who do the same get it with the lighter pictures.
 */
function open_page() {
	if ( ! is_visitor_page() || ! is_wide() || is_robots() || is_trackback() || is_being_edited() ) {
		return;
	}

	/**
	 * Filters whether the lighter pictures are put in the whole page.
	 *
	 * @param bool $yes Whether they are.
	 */
	if ( apply_filters( 'openplug_images_page', true ) ) {
		ob_start( __NAMESPACE__ . '\\page' );
	}
}

/**
 * Puts the lighter pictures in a page. If anything goes wrong, the page goes out as it was.
 *
 * @param string $html Page.
 * @return string
 */
function page( $html ) {
	static $is_page = null;
	if ( null === $is_page ) {
		$is_page = false !== stripos( substr( $html, 0, 10000 ), '<html' ); // Not a file, nor data for a script.
	}
	if ( ! $is_page || '' === $html ) {
		return $html;
	}
	try {
		$new = rewrite( $html );
	} catch ( \Throwable $error ) {
		$new = '';
	}
	return is_string( $new ) && '' !== $new ? $new : $html;
}

/**
 * Pattern of the address of a picture of this site, also as scripts write it, with \/ for each slash.
 *
 * @return string
 */
function address_pattern() {
	static $patterns = array();
	$site = get_current_blog_id();
	if ( ! isset( $patterns[ $site ] ) ) {
		$paths = array();
		foreach ( roots() as $root ) {
			$paths[] = str_replace( '/', '\\\\?/', preg_quote( $root[1], '~' ) );
		}
		$hosts             = implode( '|', array_map( function ( $host ) {
			return preg_quote( $host, '~' );
		}, hosts() ) );
		$patterns[ $site ] = '~(?<![^\s"\'=,(;])(?:(?i:(?:https?:)?\\\\?/\\\\?/(?:' . $hosts . '))(?::\d+)?)?(?:' . implode( '|', array_unique( $paths ) ) . ')\\\\?/(?:[^"\'\s<>(),?#&\\\\]|\\\\/)+?\.(?i:jpe?g|png|gif|webp)(?=["\'\s,?#)&;\\\\]|$)~';
	}
	return $patterns[ $site ];
}

/**
 * Row of a file, from those loaded for this page.
 *
 * @param string   $key  Short name.
 * @param string[] $load Short names to load first, all together.
 * @param int[]    $all  Pictures whose sizes are to be loaded, all together.
 * @return object|null
 */
function row( $key, array $load = array(), array $all = array() ) {
	global $wpdb;
	static $rows = array();
	$load = array_diff( $load, array_keys( $rows ) );
	if ( $load ) {
		$rows += rows( $load ) + array_fill_keys( $load, null );
	}
	foreach ( array_chunk( $all, 200 ) as $some ) {
		// phpcs:ignore WordPress.DB -- Only numbers.
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . table() . ' WHERE post IN (' . implode( ',', array_map( 'intval', $some ) ) . ')' ) as $row ) {
			$row->bytes         = (int) $row->bytes;
			$row->post          = (int) $row->post;
			$rows[ $row->path ] = $row;
		}
	}
	return isset( $rows[ $key ] ) ? $rows[ $key ] : null;
}

/**
 * Whether a copy is there, and its original is still the one it was made from.
 *
 * @param object|null $row  Row of the original.
 * @param string      $kind webp or avif.
 * @return bool
 */
function is_usable( $row, $kind ) {
	global $wpdb;
	static $seen = array();
	if ( ! $row || ! (int) $row->$kind ) {
		return false;
	}
	$name = $row->hash . $kind;
	if ( ! isset( $seen[ $name ] ) ) {
		$file          = file_of( $row->path );
		$seen[ $name ] = wp_is_stream( $file ) || ( is_file( file_of( copy_key( $row, $kind ) ) ) && is_file( $file ) && filesize( $file ) === $row->bytes ); // On another server, looking takes longer than the copy saves.
		if ( ! $seen[ $name ] && 'p' === $row->kind ) {
			plan( $row->post );
		} elseif ( ! $seen[ $name ] ) {
			$wpdb->update( table(), array( 'made' => '' ), array( 'hash' => $row->hash ) ); // phpcs:ignore WordPress.DB
			if ( settings()->get( 'auto' ) && ! paused() && ! wp_next_scheduled( 'openplug_images_queue' ) ) {
				wp_schedule_single_event( time(), 'openplug_images_queue' );
			}
		}
	}
	return $seen[ $name ];
}

/**
 * Address of the copy of a picture, written as the one of the picture was.
 *
 * @param string $written Address as it is in the page.
 * @param string $kind    webp or avif.
 * @return string Empty if there is none.
 */
function lighter( $written, $kind ) {
	$row = row( key_of_url( str_replace( '\\/', '/', $written ) ) );
	if ( ! is_usable( $row, $kind ) ) {
		return '';
	}
	if ( 'p' === $row->kind ) {
		return $written . '.' . $kind;
	}
	$url = set_url_scheme( url_of( copy_key( $row, $kind ) ) );
	return false === strpos( $written, '\\/' ) ? $url : str_replace( '/', '\\/', $url );
}

/**
 * Puts the copies in a piece of the page.
 *
 * @param string   $text  Piece.
 * @param string[] $kinds Kinds that can go there, the best first. AVIF alone only where a script can put the original back.
 * @return string
 */
function swap_text( $text, array $kinds = array( 'webp' ) ) {
	$new = preg_replace_callback(
		address_pattern(),
		function ( $found ) use ( $kinds ) {
			foreach ( $kinds as $kind ) {
				$url = lighter( $found[0], $kind );
				if ( '' !== $url ) {
					return $url;
				}
			}
			return $found[0];
		},
		$text
	);
	return null === $new ? $text : $new;
}

/**
 * An attribute of a tag, as it is written.
 *
 * @param string $tag  Tag.
 * @param string $name Attribute.
 * @return string|null Null if it is not there.
 */
function attribute( $tag, $name ) {
	return preg_match( '~\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $tag, $found ) ? end( $found ) : null;
}

/**
 * Finds the pictures of a page and puts the copies in their place.
 *
 * @param string $html Page.
 * @return string|null
 */
function rewrite( $html ) {
	// Everything the page needs to know, in one or two questions to the database.
	$keys = array();
	if ( preg_match_all( address_pattern(), $html, $found ) ) {
		foreach ( array_unique( $found[0] ) as $url ) {
			$keys[] = key_of_url( str_replace( '\\/', '/', $url ) );
		}
	}
	if ( preg_match_all( '~<link\b[^>]*\.css\b[^>]*>~i', $html, $found ) ) {
		foreach ( $found[0] as $tag ) {
			$key = key_of_url( html_entity_decode( (string) attribute( $tag, 'href' ) ) );
			if ( '' !== $key ) {
				$keys[] = 's:' . $key;
			}
		}
	}
	$keys = array_values( array_unique( array_filter( $keys ) ) );
	if ( ! $keys ) {
		return $html;
	}
	row( '', $keys );
	if ( settings()->get( 'fit' ) ) {
		$ids = array();
		foreach ( $keys as $key ) {
			$row = row( $key );
			if ( $row && $row->post ) {
				$ids[ $row->post ] = $row->post;
			}
		}
		if ( $ids ) {
			row( '', array(), $ids );
			update_meta_cache( 'post', $ids );
		}
	}

	$inside = 0; // Inside a picture with sources of its own.
	return preg_replace_callback(
		'~<!--.*?-->|<(script|textarea|style|title)\b[^>]*>.*?</\1\s*>|</?[a-z][a-z0-9:-]*+(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~is',
		function ( $found ) use ( &$inside, $html ) {
			$tag = $found[0];
			if ( '!' === $tag[1] ) {
				return $tag;
			}
			if ( ! empty( $found[1] ) ) {
				return 'style' === strtolower( $found[1] ) ? swap_text( $tag ) : $tag;
			}
			if ( preg_match( '~^<(/?)picture\b~i', $tag, $end ) ) {
				$inside = max( 0, $inside + ( $end[1] ? -1 : 1 ) );
				return $tag;
			}
			if ( '/' === $tag[1] ) {
				return $tag;
			}
			if ( preg_match( '~^<link\b~i', $tag ) ) {
				return link_tag( $tag, $html );
			}
			if ( ! preg_match( '~\.(?:jpe?g|png|gif|webp)~i', $tag ) ) {
				return $tag;
			}
			if ( preg_match( '~^<img\b~i', $tag ) ) {
				return img_tag( $tag, $inside > 0 );
			}
			// Of the other fields only the background: what a form sends must be the picture, or the address of a copy would be saved somewhere.
			if ( preg_match( '~^<(?:source|amp-img)\b~i', $tag ) || ( preg_match( '~^<input\b~i', $tag ) && 'image' === strtolower( (string) attribute( $tag, 'type' ) ) ) ) {
				return swap_text( $tag );
			}
			// Backgrounds, and what sliders and lazy loading keep for later. Links still lead to the original.
			$new = preg_replace_callback(
				'~(\s(?:style|poster|data-[\w-]+)\s*=\s*)("[^"]*"|\'[^\']*\')~i',
				function ( $attribute ) {
					return $attribute[1] . swap_text( $attribute[2] );
				},
				$tag
			);
			return null === $new ? $tag : $new;
		},
		$html
	);
}

/**
 * Whether the page follows rules that allow only some tags.
 *
 * @return bool
 */
function is_strict() {
	return function_exists( 'amp_is_request' ) && amp_is_request();
}

/**
 * A picture tag: the right sizes if it has none, the WebP copy in its place, and AVIF for the browsers that know it.
 *
 * @param string $tag    Tag.
 * @param bool   $inside Whether it is inside a picture with sources of its own.
 * @return string
 */
function img_tag( $tag, $inside ) {
	$src = attribute( $tag, 'src' );
	if ( null !== $src && false !== strpos( trim( $src ), ' ' ) && '' !== key_of_url( $src ) ) {
		$tag = str_replace( $src, str_replace( ' ', '%20', trim( $src ) ), $tag ); // A name with spaces, written as it is.
		$src = attribute( $tag, 'src' );
		row( '', array( key_of_url( $src ) ) );
	}
	if ( ! $inside && null !== $src && null === attribute( $tag, 'srcset' ) && settings()->get( 'fit' ) && ! is_strict() ) {
		$more = fitting( $src, $tag );
		$tag  = '' === $more ? $tag : (string) preg_replace( '~\s*/?>$~', $more . '$0', $tag );
	}
	$set  = attribute( $tag, 'srcset' );
	$avif = $inside || is_strict() || null === $src || 'both' !== settings()->get( 'format' ) ? '' : avif_set( null === $set ? $src : $set );
	$tag  = swap_text( $tag, 'avif' === settings()->get( 'format' ) ? array( 'webp', 'avif' ) : array( 'webp' ) );
	if ( '' === $avif ) {
		return $tag;
	}
	$sizes = null === $set ? null : attribute( $tag, 'sizes' );
	// "contents": for the layout of the page the tag around is as if it was not there.
	return '<picture data-openplug style="display:contents"><source type="image/avif" srcset="' . str_replace( '"', '&quot;', $avif ) . '"' . ( null === $sizes ? '' : ' sizes="' . str_replace( '"', '&quot;', $sizes ) . '"' ) . '>' . $tag . '</picture>';
}

/**
 * The AVIF copies of a picture, when each of its sizes has one and they weigh less than the WebP ones.
 *
 * @param string $set One address, or several with their width.
 * @return string Empty if WebP is better.
 */
function avif_set( $set ) {
	$avif = 0;
	$webp = 0;
	$new  = array();
	foreach ( explode( ',', $set ) as $one ) {
		if ( ! preg_match( '~^\s*(\S+)(\s+[\d.]+[wxh])*\s*$~', $one, $found ) ) {
			return '';
		}
		$row = row( key_of_url( $found[1] ) );
		$url = $row ? lighter( $found[1], 'avif' ) : '';
		if ( '' === $url ) {
			return '';
		}
		$avif += (int) $row->avif;
		$webp += (int) $row->webp ? (int) $row->webp : $row->bytes;
		$new[] = str_replace( $found[1], $url, trim( $one ) );
	}
	return $new && $avif < $webp ? implode( ', ', $new ) : '';
}

/**
 * The smaller sizes of a large photo that a theme or a page builder prints alone, so that each screen takes its own.
 *
 * @param string $src Address of the picture.
 * @param string $tag Its tag.
 * @return string Attributes to add. Empty if there are none.
 */
function fitting( $src, $tag ) {
	$row  = row( key_of_url( $src ) );
	$data = $row && $row->post ? wp_get_attachment_metadata( $row->post ) : null;
	if ( ! is_array( $data ) || empty( $data['width'] ) || empty( $data['height'] ) ) {
		return '';
	}
	$name  = wp_basename( substr( $row->path, 2 ) );
	$near  = substr( $row->path, 0, -strlen( $name ) );
	$all   = isset( $data['sizes'] ) && is_array( $data['sizes'] ) ? array_values( $data['sizes'] ) : array();
	$all[] = array(
		'file'   => wp_basename( (string) get_attached_file( $row->post ) ),
		'width'  => $data['width'],
		'height' => $data['height'],
	);
	$own   = null;
	foreach ( $all as $size ) {
		if ( isset( $size['file'], $size['width'], $size['height'] ) && $size['file'] === $name ) {
			$own = $size;
		}
	}
	if ( ! $own || $own['width'] < 700 ) {
		return ''; // Light already.
	}
	$folder = (string) preg_replace( '~[^/]+$~', '', $src );
	$set    = array();
	foreach ( $all as $size ) {
		// Never larger than the one in the page: this is only to download less.
		if ( isset( $size['file'], $size['width'], $size['height'] ) && $size['width'] >= 300 && $size['width'] <= $own['width'] && wp_image_matches_ratio( $size['width'], $size['height'], $own['width'], $own['height'] ) && row( $near . $size['file'] ) ) {
			$set[ (int) $size['width'] ] = $folder . rawurlencode( $size['file'] ) . ' ' . (int) $size['width'] . 'w';
		}
	}
	if ( count( $set ) < 2 ) {
		return '';
	}
	krsort( $set );
	$width = attribute( $tag, 'width' );
	$shown = ctype_digit( (string) $width ) && $width > 0 && $width < $own['width'] ? (int) $width : (int) $own['width'];
	// Some browsers know by themselves how large a picture that waits is shown.
	$auto = 'lazy' === strtolower( (string) attribute( $tag, 'loading' ) ) && null !== $width && null !== attribute( $tag, 'height' ) ? 'auto, ' : '';
	return sprintf( ' srcset="%s" sizes="%s(max-width: %dpx) 100vw, %dpx" data-openplug-fit', esc_attr( implode( ', ', $set ) ), $auto, $shown, $shown );
}

/**
 * A link tag: a style sheet, or a picture the browser is told to take early.
 *
 * @param string $tag  Tag.
 * @param string $html Page.
 * @return string
 */
function link_tag( $tag, $html ) {
	$rel  = strtolower( (string) attribute( $tag, 'rel' ) );
	$as   = strtolower( (string) attribute( $tag, 'as' ) );
	$href = (string) attribute( $tag, 'href' );
	if ( false !== strpos( $rel, 'stylesheet' ) || ( false !== strpos( $rel, 'preload' ) && 'style' === $as ) ) {
		$copy = '' === $href || null !== attribute( $tag, 'integrity' ) || is_strict() ? '' : style_copy( key_of_url( html_entity_decode( $href ) ) );
		return '' === $copy ? $tag : str_replace( $href, esc_url( $copy ), $tag );
	}
	if ( false === strpos( $rel, 'preload' ) || 'image' !== $as ) {
		return $tag; // Icons stay as they are.
	}
	// The same file the page will ask for, or it would be downloaded twice.
	$set = attribute( $tag, 'imagesrcset' );
	$one = null === $set ? $href : $set;
	if ( '' !== $one && 'both' === settings()->get( 'format' ) && ! is_strict() && null === attribute( $tag, 'type' ) && preg_match( '~<img\b[^>]*' . preg_quote( $one, '~' ) . '~i', $html ) ) {
		$avif = avif_set( $one );
		if ( '' !== $avif ) {
			$tag = str_replace( $one, $avif, $tag );
			$tag = null === $set || '' === $href || $one === $href ? $tag : str_replace( $href, (string) lighter( $href, 'avif' ), $tag );
			return (string) preg_replace( '~\s*/?>$~', ' type="image/avif"$0', $tag );
		}
	}
	return swap_text( $tag );
}

/**
 * A style sheet with the lighter pictures in it. Page builders write their backgrounds there, one sheet for each page.
 * The sheet itself is not touched: the page gets a copy, made again when the sheet or the pictures change.
 *
 * @param string $key Short name of the sheet.
 * @return string Address of the copy. Empty if the sheet has no picture of ours.
 */
function style_copy( $key ) {
	static $made = 0;
	$file = '' === $key || ! preg_match( '~\.css$~i', $key ) ? '' : file_of( $key );
	if ( '' === $file || wp_is_stream( $file ) || ! is_file( $file ) || 0 === strpos( $key, 'u:' . STORE . '/' ) ) {
		return '';
	}
	$now  = filemtime( $file ) . ':' . filesize( $file ) . ':' . get_option( STAMP, '0' ) . ':';
	$row  = row( 's:' . $key );
	$name = $row && 0 === strpos( $row->made, $now ) ? substr( $row->made, strlen( $now ) ) : null;
	if ( null === $name || ( '' !== $name && ! is_file( file_of( 'u:' . STORE . '/css/' . $name . '.css' ) ) ) ) {
		if ( ++$made > 6 ) {
			return ''; // A few at each visit: nobody waits.
		}
		$name = make_style( $key, $file );
		write_style( $key, $now . $name );
	}
	return '' === $name ? '' : set_url_scheme( url_of( 'u:' . STORE . '/css/' . $name . '.css' ) );
}

/**
 * Writes what is known of a style sheet, without saying that the list of the pictures has changed.
 *
 * @param string $key  Short name.
 * @param string $made When it was looked at, and the name of its copy.
 */
function write_style( $key, $made ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB
	$wpdb->replace(
		table(),
		array(
			'hash' => md5( 's:' . $key ),
			'kind' => 's',
			'path' => 's:' . $key,
			'made' => $made,
		)
	);
}

/**
 * Makes the copy of a style sheet.
 *
 * @param string $key  Short name.
 * @param string $file Path.
 * @return string Name of the copy. Empty if there is nothing to change, or it can't be done.
 */
function make_style( $key, $file ) {
	$css = filesize( $file ) < 2 * MB_IN_BYTES ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	if ( ! preg_match( '~\.(?:jpe?g|png|gif|webp)~i', $css ) || preg_match( '~(?:@import\s+|image-set\(\s*)["\']~i', $css ) ) {
		return ''; // Addresses written without url() would be lost.
	}
	$folder = dirname( url_of( $key ) );
	$each   = '~url\(\s*(["\']?)(.*?)\1\s*\)~i';
	$whole  = function ( $url ) use ( $folder ) {
		return '' === $url || preg_match( '~^(?:[a-z][a-z0-9+.-]*:|/|#)~i', $url ) ? $url : (string) preg_replace( '~^https?:~', '', resolve( $folder, $url ) );
	};
	$keys   = array();
	if ( preg_match_all( $each, $css, $found ) ) {
		foreach ( $found[2] as $url ) {
			$keys[] = key_of_url( $whole( $url ) );
		}
	}
	row( '', array_filter( $keys ) );
	$changed = 0;
	$new     = preg_replace_callback(
		$each,
		function ( $found ) use ( $whole, &$changed ) {
			$url  = $whole( $found[2] );
			$copy = preg_match( '~^([^?#]+\.(?:jpe?g|png|gif|webp))([?#].*)?$~i', $url, $parts ) ? lighter( $parts[1], 'webp' ) : '';
			if ( '' !== $copy ) {
				++$changed;
				$url = preg_replace( '~^https?:~', '', $copy ) . ( isset( $parts[2] ) ? $parts[2] : '' );
			}
			return $url === $found[2] ? $found[0] : 'url("' . str_replace( '"', '%22', $url ) . '")';
		},
		$css
	);
	if ( ! $changed || ! is_string( $new ) ) {
		return '';
	}
	$name = substr( md5( $new ), 0, 20 );
	$copy = file_of( 'u:' . STORE . '/css/' . $name . '.css' );
	if ( is_file( $copy ) ) {
		return $name;
	}
	$draft = $copy . '.' . wp_generate_password( 6, false );
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- A folder of ours. On a full disk the page keeps its own sheet.
	if ( ! wp_mkdir_p( dirname( $copy ) ) || strlen( $new ) !== @file_put_contents( $draft, $new ) || ! @rename( $draft, $copy ) ) {
		is_file( $draft ) && wp_delete_file( $draft );
		return '';
	}
	// phpcs:enable
	return $name;
}

/**
 * Whole address of something written from where a style sheet is.
 *
 * @param string $folder Address of the folder of the sheet.
 * @param string $url    What is written there.
 * @return string
 */
function resolve( $folder, $url ) {
	preg_match( '~^([^?#]*)(.*)$~s', $url, $parts );
	preg_match( '~^((?:https?:)?//[^/]+)(.*)$~i', $folder, $base );
	$path = array_values( array_filter( explode( '/', isset( $base[2] ) ? $base[2] : '' ), 'strlen' ) );
	foreach ( explode( '/', $parts[1] ) as $step ) {
		if ( '..' === $step ) {
			array_pop( $path );
		} elseif ( '.' !== $step ) {
			$path[] = $step;
		}
	}
	return ( isset( $base[1] ) ? $base[1] : '' ) . '/' . implode( '/', $path ) . $parts[2];
}

/**
 * Deletes the copies of style sheets that no page asks for any more. Not the recent ones: a page kept by a cache may still have them.
 */
function sweep_styles() {
	global $wpdb;
	$folder = file_of( 'u:' . STORE . '/css' );
	foreach ( is_dir( $folder ) ? (array) glob( $folder . '/*' ) : array() as $file ) {
		// phpcs:ignore WordPress.DB
		if ( filemtime( $file ) < time() - 30 * DAY_IN_SECONDS && ! $wpdb->get_var( $wpdb->prepare( 'SELECT hash FROM ' . table() . " WHERE kind = 's' AND made LIKE %s LIMIT 1", '%:' . $wpdb->esc_like( wp_basename( $file, '.css' ) ) ) ) ) {
			wp_delete_file( $file );
		}
	}
}
