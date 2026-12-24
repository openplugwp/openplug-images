<?php
/**
 * Shows the copies to visitors, in the pictures that WordPress prints; for the whole page see page.php. The addresses change only while the page is printed, never in your content.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

add_filter( 'wp_content_img_tag', __NAMESPACE__ . '\\content_image', 20, 3 );
add_filter( 'wp_get_attachment_image_attributes', __NAMESPACE__ . '\\image_attributes', 20, 2 );
add_action( 'wp_head', __NAMESPACE__ . '\\print_way_back', 0 );
add_action( 'update_option_openplug_images', __NAMESPACE__ . '\\shown_or_not', 10, 2 );
add_filter( 'wp_mail', __NAMESPACE__ . '\\originals_in_mail', 20 );
add_action( 'template_redirect', __NAMESPACE__ . '\\back_to_original', 1 );

/**
 * Whether visitors get the copies: the owner wants it, and the server hands them out.
 *
 * @return bool
 */
function is_shown() {
	return settings()->get( 'show' ) && ! settings()->get( '_blocked' );
}

/**
 * Empties the page caches when the copies start or stop being shown.
 *
 * @param mixed $old Settings of before.
 * @param mixed $new Settings of now.
 */
function shown_or_not( $old, $new ) {
	$shown = function ( $values ) {
		$values = is_array( $values ) ? $values : array();
		return ( ! isset( $values['show'] ) || $values['show'] ) && empty( $values['_blocked'] );
	};
	$wide = function ( $values ) {
		$values = is_array( $values ) ? $values : array();
		return array_map( 'strval', array_intersect_key( $values + array( 'everywhere' => 1, 'fit' => 1, 'format' => 'both' ), array( 'everywhere' => 1, 'fit' => 1, 'format' => 1 ) ) );
	};
	if ( $shown( $old ) !== $shown( $new ) || $wide( $old ) != $wide( $new ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- In any order.
		clear_caches();
	}
}

/**
 * Prints a few lines that put the original back where a copy can't be shown: in a browser that does not know the format, or
 * when a page kept by a cache asks for a copy that is gone. They are in the page itself, so they work with any cache.
 *
 * They also step aside when a script of the page changes a picture, as a slider or the colors of a product do: what we
 * added around it would keep the old one in sight.
 */
function print_way_back() {
	if ( ! is_visitor_page() || ( function_exists( 'amp_is_request' ) && amp_is_request() ) ) {
		return;
	}
	$stores = array();
	foreach ( array( 'u', 'c' ) as $letter ) {
		$from           = preg_replace( '~^https?:~', '', url_of( 'u:' . STORE . '/files/' . $letter ) ) . '/';
		$stores[ $from ] = preg_replace( '~^https?:~', '', roots()[ $letter ][2] ) . '/';
	}
	wp_print_inline_script_tag(
		"(function(d,s){var c=/(\\.(?:jpe?g|png|gif|webp))\\.(?:webp|avif)(?=[\\s,?#]|$)/gi;"
		. 'function was(v){for(var k in s)v=v.split(k).join(s[k]);return v.replace(c,"$1")}'
		. "function fix(e){['srcset','src'].forEach(function(n){var v=e.getAttribute(n),o=v&&was(v);if(o&&o!==v)e.setAttribute(n,o)})}"
		. "function own(p){return p&&p.tagName==='PICTURE'&&p.hasAttribute('data-openplug')}"
		. "function bare(p){[].slice.call(p.querySelectorAll('source')).forEach(function(e){p.removeChild(e)})}"
		. "function back(i){var p=i.parentNode;if(own(p))bare(p);else if(p&&p.tagName==='PICTURE')[].forEach.call(p.querySelectorAll('source'),fix);fix(i)}"
		. "d.addEventListener('error',function(e){if(e.target&&e.target.tagName==='IMG')back(e.target)},true);"
		. "d.addEventListener('DOMContentLoaded',function(){[].forEach.call(d.images,function(i){if(i.complete&&!i.naturalWidth&&i.getAttribute('src'))back(i)})});"
		. "if(window.MutationObserver)new MutationObserver(function(l){l.forEach(function(m){var i=m.target;if(i.tagName!=='IMG')return;if(own(i.parentNode))bare(i.parentNode);if(m.attributeName==='src'&&i.hasAttribute('data-openplug-fit')&&!l.some(function(o){return o.target===i&&o.attributeName==='srcset'})){i.removeAttribute('data-openplug-fit');i.removeAttribute('srcset')}})}).observe(d,{subtree:true,attributes:true,attributeFilter:['src','srcset']})"
		. '})(document,' . wp_json_encode( $stores ) . ');'
	);
}

/**
 * Whether this is a page for visitors. Editors and apps must see the real addresses.
 *
 * @return bool
 */
function is_visitor_page() {
	// A page is being printed: not content made by a command, a scheduled task or an import, which would be saved.
	return is_shown() && did_action( 'template_redirect' ) && ! is_admin() && ! is_feed() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
}

/**
 * Domains of this site. A picture of another site can have the same name as one of ours.
 *
 * @return string[]
 */
function hosts() {
	static $known = array();
	$site = get_current_blog_id();
	if ( isset( $known[ $site ] ) ) {
		return $known[ $site ];
	}
	$hosts = array();
	foreach ( array( wp_get_upload_dir()['baseurl'], home_url(), site_url() ) as $url ) {
		$hosts[] = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}
	$known[ $site ] = array_values( array_unique( array_filter( $hosts ) ) );
	return $known[ $site ];
}

/**
 * Whether a copy can be shown: it exists, and its original is still the one it was made from.
 *
 * @param string $file   Original.
 * @param string $name   Its name.
 * @param array  $copies What we know of the copies.
 * @return bool
 */
function is_current( $file, $name, array $copies ) {
	if ( wp_is_stream( $file ) ) {
		return true; // On another server, where looking takes longer than the copy saves.
	}
	return is_file( "$file." . kinds( $copies['format'] )[0] ) && ( ! isset( $copies['bytes'][ $name ] ) || ( is_file( $file ) && filesize( $file ) === $copies['bytes'][ $name ] ) );
}

/**
 * Replaces the addresses of a picture in a piece of HTML.
 *
 * @param string $html Tag or attribute.
 * @param int    $id   Attachment ID.
 * @return string
 */
function swap( $html, $id ) {
	$copies = $id ? copies( $id ) : null;
	$file   = $copies && $copies['files'] ? (string) get_attached_file( $id ) : '';
	$path   = '' === $file ? '' : _wp_relative_upload_path( $file );
	if ( '' === $path || $path === $file ) {
		return $html;
	}
	$folder = dirname( $file );
	$path   = wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) . '/' . ( '.' === dirname( $path ) ? '' : dirname( $path ) . '/' );
	$quote  = function ( $text ) {
		return str_replace( array( '\ ', ' ' ), '(?: |%20)', preg_quote( $text, '~' ) ); // WordPress writes spaces in both ways.
	};
	$stale  = false;
	$result = preg_replace_callback(
		'~(?<![^\s"\'=,(])((?:(?i:(?:https?:)?//(?:' . implode( '|', array_map( $quote, hosts() ) ) . ')(?::\d+)?))?' . $quote( $path ) . ')(' . implode( '|', array_map( $quote, $copies['files'] ) ) . ')(?=["\'\s,?#)]|$)~',
		function ( $found ) use ( $copies, $folder, &$stale ) {
			$name = str_replace( '%20', ' ', $found[2] );
			if ( ! is_current( "$folder/$name", $name, $copies ) ) {
				$stale = true;
				return $found[0];
			}
			return $found[0] . '.' . kinds( $copies['format'] )[0];
		},
		$html
	);
	if ( $stale ) {
		plan( $id );
	}
	return null === $result ? $html : $result;
}

/**
 * Pictures in the content.
 *
 * @param string $tag     Image tag.
 * @param string $context Where it is.
 * @param int    $id      Attachment ID.
 * @return string
 */
function content_image( $tag, $context, $id ) {
	return is_visitor_page() && ! is_wide() ? swap( $tag, (int) $id ) : $tag;
}

/**
 * Pictures printed by themes and blocks.
 *
 * @param array    $attributes Attributes.
 * @param \WP_Post $attachment Attachment.
 * @return array
 */
function image_attributes( $attributes, $attachment ) {
	if ( is_visitor_page() && ! is_wide() ) {
		foreach ( array( 'src', 'srcset' ) as $name ) {
			if ( isset( $attributes[ $name ] ) ) {
				$attributes[ $name ] = swap( $attributes[ $name ], $attachment->ID );
			}
		}
	}
	return $attributes;
}

/**
 * Original of a copy.
 *
 * @param string $path Path of the address of a copy, such as /wp-content/uploads/2026/12/photo.jpg.webp.
 * @return string Path of the address of the original. Empty if it is not one of ours.
 */
function original_of( $path ) {
	$base = wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) . '/';
	if ( 0 !== strpos( $path, $base ) || ! preg_match( '~\.(?:jpe?g|png|gif|webp)\.(?:webp|avif)$~i', $path ) ) {
		return '';
	}
	$path  = substr( $path, 0, -5 );
	$store = $base . STORE . '/files/';
	if ( 0 === strpos( $path, $store ) ) { // The copy of a picture outside the library.
		$rest = substr( $path, strlen( $store ) + 2 );
		$key  = substr( $path, strlen( $store ), 1 ) . ':' . rawurldecode( $rest );
		return preg_match( '~^[uc]:~', $key ) && ! preg_match( '~[\x00-\x1f\\\\]|(?:^|/|:)\.~', $key ) && is_file( file_of( $key ) ) ? roots()[ $key[0] ][1] . '/' . $rest : '';
	}
	$file = rawurldecode( substr( $path, strlen( $base ) ) );
	if ( preg_match( '~[\x00-\x1f\\\\]|(?:^|/)\.~', $file ) ) {
		return '';
	}
	return is_file( wp_get_upload_dir()['basedir'] . '/' . $file ) ? $path : '';
}

/**
 * Original pictures in emails, also those sent by a page, such as the ones of an order: many mail programs don't show the lighter formats.
 *
 * @param array $mail Email.
 * @return array
 */
function originals_in_mail( $mail ) {
	if ( isset( $mail['message'] ) && is_string( $mail['message'] ) && preg_match( '~\.(?:jpe?g|png|gif|webp)\.(?:webp|avif)~i', $mail['message'] ) ) {
		$site    = '(?:https?:)?//(?:' . implode( '|', array_map( 'preg_quote', hosts() ) ) . ')(?::\d+)?';
		$copy    = '\.(?:jpe?g|png|gif|webp)\.(?:webp|avif)';
		$message = preg_replace_callback(
			array(
				'~(["\']' . $site . ')(/[^"\'<>?#]{1,1000}?' . $copy . ')(?=["\'?#])~i', // Between quotes there may be spaces.
				'~(' . $site . ')(/[^\s"\'<>()?#,]{1,1000}?' . $copy . ')(?=["\'\s?#),<]|$)~i',
			),
			function ( $found ) {
				$original = original_of( $found[2] );
				return $original ? $found[1] . $original : $found[0];
			},
			$mail['message']
		);
		if ( null !== $message ) {
			$mail['message'] = $message;
		}
	}
	return $mail;
}

/**
 * A page kept by a cache can ask for a copy that is no longer there: it gets the original.
 */
function back_to_original() {
	if ( is_404() && isset( $_SERVER['REQUEST_URI'] ) ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only used if it is the path of a file among the uploads.
		$original = original_of( (string) strtok( wp_unslash( $_SERVER['REQUEST_URI'] ), '?' ) );
		if ( $original && wp_safe_redirect( $original, 302, 'OPImages' ) ) {
			exit;
		}
	}
}
