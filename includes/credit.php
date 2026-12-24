<?php
/**
 * Who made a picture and whose it is: read from the original, written in its copies. The place where a photo was taken stays out of them.
 *
 * The libraries of PHP lose these words, or keep everything, the place included. So they are written here, byte by byte.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

/**
 * Author and rights of a picture of the library.
 *
 * @param int $id Attachment ID.
 * @return string[] See read_credit().
 */
function credit( $id ) {
	$file  = (string) wp_get_original_image_path( $id );
	$file  = '' !== $file && ! wp_is_stream( $file ) && is_file( $file ) ? $file : (string) get_attached_file( $id );
	$found = ! wp_is_stream( $file ) && is_file( $file ) ? read_credit( $file ) : array();
	// What WordPress wrote down at the upload.
	$data = wp_get_attachment_metadata( $id );
	foreach ( array(
		'creator' => 'credit',
		'rights'  => 'copyright',
	) as $ours => $theirs ) {
		if ( empty( $found[ $ours ] ) && ! empty( $data['image_meta'][ $theirs ] ) && is_string( $data['image_meta'][ $theirs ] ) ) {
			$found[ $ours ] = clean_words( $data['image_meta'][ $theirs ] );
		}
	}

	/**
	 * Filters who made a picture and whose it is, as written in its lighter copies.
	 *
	 * @param string[] $found creator, rights, credit, statement (address of the rights) and licensor (address where to ask for them).
	 * @param int      $id    Attachment ID.
	 */
	return array_filter( array_map( 'strval', (array) apply_filters( 'openplug_images_credit', $found, $id ) ), 'strlen' );
}

/**
 * Reads author and rights in a file: from XMP, IPTC and Exif, in this order.
 *
 * @param string $file Path.
 * @return string[] creator, rights, credit, statement and licensor, those there are.
 */
function read_credit( $file ) {
	$head  = (string) file_get_contents( $file, false, null, 0, 2 * MB_IN_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$found = array();
	if ( preg_match( '~<x:xmpmeta\b.*?</x:xmpmeta>~s', $head, $xmp ) ) {
		foreach ( array(
			'creator'   => 'dc:creator',
			'rights'    => 'dc:rights',
			'credit'    => 'photoshop:Credit',
			'statement' => 'xmpRights:WebStatement',
			'licensor'  => 'plus:LicensorURL',
		) as $key => $name ) {
			if ( preg_match( '~<' . $name . '\b[^>]*>(.*?)</' . $name . '>~s', $xmp[0], $match ) ) {
				$items         = preg_match_all( '~<rdf:li\b[^>]*>(.*?)</rdf:li>~s', $match[1], $list ) ? $list[1] : array( $match[1] );
				$found[ $key ] = implode( ', ', array_unique( array_filter( array_map( __NAMESPACE__ . '\\clean_words', 'rights' === $key ? array_slice( $items, 0, 1 ) : $items ) ) ) );
			} elseif ( preg_match( '~\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~', $xmp[0], $match ) ) {
				$found[ $key ] = clean_words( end( $match ) );
			}
		}
	}
	$info = array();
	if ( "\xFF\xD8" === substr( $head, 0, 2 ) ) {
		wp_getimagesize( $file, $info );
	}
	$iptc = isset( $info['APP13'] ) ? iptcparse( $info['APP13'] ) : false;
	foreach ( array(
		'creator' => '2#080',
		'rights'  => '2#116',
		'credit'  => '2#110',
	) as $key => $name ) {
		if ( empty( $found[ $key ] ) && ! empty( $iptc[ $name ] ) ) {
			$found[ $key ] = clean_words( implode( ', ', $iptc[ $name ] ) );
		}
	}
	$exif = $info && is_callable( 'exif_read_data' ) ? @exif_read_data( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Warns about every odd file.
	foreach ( array(
		'creator' => 'Artist',
		'rights'  => 'Copyright',
	) as $key => $name ) {
		if ( empty( $found[ $key ] ) && ! empty( $exif[ $name ] ) && is_string( $exif[ $name ] ) ) {
			$found[ $key ] = clean_words( $exif[ $name ] );
		}
	}
	return array_filter( $found );
}

/**
 * Words found in a picture, as plain text of a reasonable length.
 *
 * @param string $text Text.
 * @return string
 */
function clean_words( $text ) {
	$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
	if ( ! preg_match( '//u', $text ) ) {
		$text = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $text, 'UTF-8', 'ISO-8859-1' ) : preg_replace( '/[^\x20-\x7E]/', '', $text );
	}
	$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text ) );
	return (string) preg_replace( '/^(.{300}).*$/us', '$1', $text );
}

/**
 * Writes author and rights in a copy, and takes the place out of it. A copy that can't be read as expected stays as it is.
 *
 * @param string   $file   Copy.
 * @param string   $format webp or avif.
 * @param string[] $credit See read_credit().
 */
function sign( $file, $format, array $credit ) {
	$data = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$new  = $data;
	if ( 'webp' === $format ) {
		$signed = webp_with( $data, $credit );
		$new    = '' === $signed ? $data : $signed;
	} elseif ( 'avif' === $format ) {
		$new = without_place( $data );
		// On very small ones the words would weigh more than the picture. Some libraries have already kept them.
		if ( $credit && strlen( $data ) > 5120 && false === strpos( $data, 'application/rdf+xml' ) ) {
			$signed = avif_with( $new, xmp( $credit ) );
			$new    = '' === $signed ? $new : $signed;
		}
	}
	if ( $new !== $data ) {
		$draft = $file . '.signed';
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( strlen( $new ) !== @file_put_contents( $draft, $new ) || ! @rename( $draft, $file ) ) {
			is_file( $draft ) && wp_delete_file( $draft );
		}
		// phpcs:enable
	}
}

/**
 * Author and rights as XMP.
 *
 * @param string[] $credit See read_credit().
 * @return string
 */
function xmp( array $credit ) {
	$credit += array_fill_keys( array( 'creator', 'rights', 'credit', 'statement', 'licensor' ), '' );
	$text    = function ( $value ) {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	};
	$xml = '';
	if ( '' !== $credit['creator'] ) {
		$xml .= '<dc:creator><rdf:Seq><rdf:li>' . $text( $credit['creator'] ) . '</rdf:li></rdf:Seq></dc:creator>';
	}
	if ( '' !== $credit['rights'] ) {
		$xml .= '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">' . $text( $credit['rights'] ) . '</rdf:li></rdf:Alt></dc:rights>';
	}
	if ( '' !== $credit['credit'] ) {
		$xml .= '<photoshop:Credit>' . $text( $credit['credit'] ) . '</photoshop:Credit>';
	}
	if ( '' !== $credit['statement'] ) {
		$xml .= '<xmpRights:WebStatement>' . $text( $credit['statement'] ) . '</xmpRights:WebStatement>';
	}
	if ( '' !== $credit['licensor'] ) {
		$xml .= '<plus:Licensor><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:LicensorURL>' . $text( $credit['licensor'] ) . '</plus:LicensorURL></rdf:li></rdf:Seq></plus:Licensor>';
	}
	return '<?xpacket begin="' . "\xEF\xBB\xBF" . '" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" xmlns:xmpRights="http://ns.adobe.com/xap/1.0/rights/" xmlns:plus="http://ns.useplus.org/ldf/xmp/1.0/">' . $xml . '</rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="r"?>';
}

/**
 * Author and rights as Exif, which older programs read.
 *
 * @param string[] $credit See read_credit().
 * @return string
 */
function exif( array $credit ) {
	$tags = array_filter(
		array(
			0x013B => isset( $credit['creator'] ) ? $credit['creator'] : '',
			0x8298 => isset( $credit['rights'] ) ? $credit['rights'] : '',
		),
		'strlen'
	);
	if ( ! $tags ) {
		return '';
	}
	$at      = 8 + 2 + 12 * count( $tags ) + 4; // Where the words start: after the header, the list and its end.
	$entries = '';
	$words   = '';
	foreach ( $tags as $tag => $text ) {
		$text    .= "\0";
		$length   = strlen( $text );
		$entries .= pack( 'vvV', $tag, 2, $length ) . ( $length > 4 ? pack( 'V', $at + strlen( $words ) ) : str_pad( $text, 4, "\0" ) );
		if ( $length > 4 ) {
			$words .= $text . ( $length % 2 ? "\0" : '' );
		}
	}
	return "II*\0" . pack( 'V', 8 ) . pack( 'v', count( $tags ) ) . $entries . pack( 'V', 0 ) . $words;
}

/**
 * Parts of a WebP file.
 *
 * @param string $data File.
 * @return array[]|null Name and content of each. Null if it is not as it should be.
 */
function webp_parts( $data ) {
	$end = strlen( $data );
	if ( $end < 20 || 'RIFF' !== substr( $data, 0, 4 ) || 'WEBP' !== substr( $data, 8, 4 ) ) {
		return null;
	}
	$parts = array();
	for ( $at = 12; $at + 8 <= $end; $at += 8 + $length + $length % 2 ) {
		$length = unpack( 'V', $data, $at + 4 )[1];
		if ( $at + 8 + $length > $end ) {
			return null;
		}
		$parts[] = array( substr( $data, $at, 4 ), substr( $data, $at + 8, $length ) );
	}
	return $parts;
}

/**
 * A WebP file with only our words about it.
 *
 * @param string   $data   File.
 * @param string[] $credit See read_credit().
 * @return string Empty if it can't be done.
 */
function webp_with( $data, array $credit ) {
	$parts = webp_parts( $data );
	if ( ! $parts ) {
		return '';
	}
	$head  = null;
	$rest  = array();
	$known = false;
	foreach ( $parts as $part ) {
		if ( 'VP8X' === $part[0] ) {
			$head = $part[1];
		} elseif ( 'EXIF' === $part[0] || 'XMP ' === $part[0] ) {
			$known = true; // Taken away: the place is there.
		} else {
			$rest[] = $part;
		}
	}
	$exif = $credit ? exif( $credit ) : '';
	$xmp  = $credit && strlen( $data ) > 5120 ? xmp( $credit ) : ''; // On very small ones it would weigh more than the picture.
	if ( ! $known && '' === $exif . $xmp ) {
		return $data;
	}
	if ( null === $head ) {
		$first = $rest[0];
		if ( 'VP8L' === $first[0] && strlen( $first[1] ) > 5 ) {
			$bits  = unpack( 'V', $first[1], 1 )[1];
			$width = ( $bits & 0x3FFF ) + 1;
			$tall  = ( $bits >> 14 & 0x3FFF ) + 1;
			$flags = $bits >> 28 & 1 ? 0x10 : 0;
		} elseif ( 'VP8 ' === $first[0] && strlen( $first[1] ) > 10 && "\x9D\x01\x2A" === substr( $first[1], 3, 3 ) ) {
			$width = unpack( 'v', $first[1], 6 )[1] & 0x3FFF;
			$tall  = unpack( 'v', $first[1], 8 )[1] & 0x3FFF;
			$flags = 0;
		} else {
			return '';
		}
		$head = chr( $flags ) . "\0\0\0" . substr( pack( 'V', $width - 1 ), 0, 3 ) . substr( pack( 'V', $tall - 1 ), 0, 3 );
	}
	if ( strlen( $head ) < 10 ) {
		return '';
	}
	$head[0] = chr( ord( $head[0] ) & ~0x0C | ( '' === $exif ? 0 : 0x08 ) | ( '' === $xmp ? 0 : 0x04 ) );
	array_unshift( $rest, array( 'VP8X', $head ) );
	if ( '' !== $exif ) {
		$rest[] = array( 'EXIF', $exif );
	}
	if ( '' !== $xmp ) {
		$rest[] = array( 'XMP ', $xmp );
	}
	$body = 'WEBP';
	foreach ( $rest as $part ) {
		$body .= $part[0] . pack( 'V', strlen( $part[1] ) ) . $part[1] . ( strlen( $part[1] ) % 2 ? "\0" : '' );
	}
	return 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
}

/**
 * Boxes an AVIF file, or one of its boxes, is made of.
 *
 * @param string $data  File.
 * @param int    $start Where to start.
 * @param int    $end   Where to stop.
 * @return array[]|null Each with name, start and end. Null if it is not as expected.
 */
function boxes( $data, $start, $end ) {
	$boxes = array();
	while ( $start + 8 <= $end ) {
		$length = unpack( 'N', $data, $start )[1];
		if ( $length < 8 || $start + $length > $end ) {
			return null; // Also the rare ways to write a length, which our libraries don't use.
		}
		$boxes[] = array( substr( $data, $start + 4, 4 ), $start, $start + $length );
		$start  += $length;
	}
	return $start === $end ? $boxes : null;
}

/**
 * Reads the list of an AVIF file that says where each of its items is.
 *
 * @param string $box The iloc box.
 * @return array|null version, sizes (of offset, length, base and index) and items: id, way, base and extents (index, offset, length).
 */
function places( $box ) {
	$version = ord( $box[8] );
	$sizes   = array( ord( $box[12] ) >> 4, ord( $box[12] ) & 15, ord( $box[13] ) >> 4, $version ? ord( $box[13] ) & 15 : 0 );
	if ( $version > 2 || array_diff( $sizes, array( 0, 4, 8 ) ) ) {
		return null;
	}
	$at     = 14;
	$number = function ( $size ) use ( $box, &$at ) {
		$at += $size;
		if ( $at > strlen( $box ) ) {
			throw new \LengthException( 'The list is cut.' );
		}
		return $size ? unpack( array( 2 => 'n', 4 => 'N', 8 => 'J' )[ $size ], $box, $at - $size )[1] : 0;
	};
	$list = array(
		'version' => $version,
		'sizes'   => $sizes,
		'items'   => array(),
	);
	for ( $left = $number( $version < 2 ? 2 : 4 ); $left > 0; $left-- ) {
		$item = array( 'id' => $number( $version < 2 ? 2 : 4 ) );

		$item['way']     = $version ? $number( 2 ) & 15 : 0;
		$item['source']  = $number( 2 );
		$item['base']    = $number( $sizes[2] );
		$item['extents'] = array();
		for ( $more = $number( 2 ); $more > 0; $more-- ) {
			$item['extents'][] = array( $number( $sizes[3] ), $number( $sizes[0] ), $number( $sizes[1] ) );
		}
		$list['items'][] = $item;
	}
	return $list;
}

/**
 * Writes the list read by places().
 *
 * @param array $list See places().
 * @return string
 */
function places_box( array $list ) {
	$number = function ( $value, $size ) {
		return $size ? pack( array( 2 => 'n', 4 => 'N', 8 => 'J' )[ $size ], $value ) : '';
	};
	$wide   = $list['version'] < 2 ? 2 : 4;
	$sizes  = $list['sizes'];
	$body   = chr( $list['version'] ) . "\0\0\0" . chr( $sizes[0] << 4 | $sizes[1] ) . chr( $sizes[2] << 4 | $sizes[3] ) . $number( count( $list['items'] ), $wide );
	foreach ( $list['items'] as $item ) {
		$body .= $number( $item['id'], $wide ) . ( $list['version'] ? pack( 'n', $item['way'] ) : '' ) . pack( 'n', $item['source'] ) . $number( $item['base'], $sizes[2] ) . pack( 'n', count( $item['extents'] ) );
		foreach ( $item['extents'] as $extent ) {
			$body .= $number( $extent[0], $sizes[3] ) . $number( $extent[1], $sizes[0] ) . $number( $extent[2], $sizes[1] );
		}
	}
	return pack( 'N', strlen( $body ) + 8 ) . 'iloc' . $body;
}

/**
 * An AVIF file with an XMP item added. Before giving it back, looks that every other item is still the same.
 *
 * @param string $data File.
 * @param string $xmp  See xmp().
 * @return string Empty if the file is not one we know how to write in.
 */
function avif_with( $data, $xmp ) {
	try {
		$top  = boxes( $data, 0, strlen( $data ) );
		$meta = null;
		foreach ( $top ? $top : array() as $box ) {
			$meta = 'meta' === $box[0] ? $box : $meta;
		}
		$parts = $meta ? boxes( $data, $meta[1] + 12, $meta[2] ) : null;
		$known = array();
		foreach ( $parts ? $parts : array() as $box ) {
			$known[ $box[0] ] = substr( $data, $box[1], $box[2] - $box[1] );
		}
		if ( ! isset( $known['pitm'], $known['iloc'], $known['iinf'] ) || "\0" !== $known['pitm'][8] || "\0" !== $known['iinf'][8] ) {
			return '';
		}
		$list = places( $known['iloc'] );
		if ( ! $list || ! $list['items'] || ! ( $list['sizes'][0] || $list['sizes'][2] ) || ! $list['sizes'][1] ) {
			return '';
		}
		$main = unpack( 'n', $known['pitm'], 12 )[1];
		$id   = 1 + max( array_column( $list['items'], 'id' ) );
		foreach ( (array) boxes( $known['iinf'], 14, strlen( $known['iinf'] ) ) as $box ) {
			$id = max( $id, 1 + unpack( 'n', $known['iinf'], $box[1] + 12 )[1] ); // Items without a place count too.
		}
		if ( $id > 0xFFFE ) {
			return '';
		}

		$body  = "\2\0\0\0" . pack( 'nn', $id, 0 ) . "mime\0application/rdf+xml\0";
		$entry = pack( 'N', strlen( $body ) + 8 ) . 'infe' . $body;
		$new   = array(
			'iinf' => 'iinf' . substr( $known['iinf'], 8, 4 ) . pack( 'n', unpack( 'n', $known['iinf'], 12 )[1] + 1 ) . substr( $known['iinf'], 14 ) . $entry,
		);
		$long  = isset( $known['iref'] ) && "\0" !== $known['iref'][8];
		$about = 'cdsc' . ( $long ? pack( 'NnN', $id, 1, $main ) : pack( 'nnn', $id, 1, $main ) );
		$about = pack( 'N', strlen( $about ) + 4 ) . $about;

		$new['iref'] = 'iref' . ( isset( $known['iref'] ) ? substr( $known['iref'], 8 ) : "\0\0\0\0" ) . $about;
		foreach ( $new as $name => $box ) {
			$new[ $name ] = pack( 'N', strlen( $box ) + 4 ) . $box;
		}

		$list['items'][] = array(
			'id'      => $id,
			'way'     => 0,
			'source'  => 0,
			'base'    => 0,
			'extents' => array( array( 0, 0, strlen( $xmp ) ) ),
		);
		// How much what comes after the list moves.
		$grown = strlen( places_box( $list ) ) - strlen( $known['iloc'] ) + strlen( $new['iinf'] ) - strlen( $known['iinf'] ) + strlen( $new['iref'] ) - ( isset( $known['iref'] ) ? strlen( $known['iref'] ) : 0 );
		$last  = count( $list['items'] ) - 1;
		foreach ( $list['items'] as $place => $item ) {
			$at = $place === $last ? strlen( $data ) + $grown + 8 : 0;
			if ( 0 === $item['way'] && $place !== $last ) {
				foreach ( $item['extents'] as $extent ) {
					if ( $item['base'] + $extent[1] < $meta[2] ) {
						return ''; // Something before the list, which does not move.
					}
				}
				$at = $grown;
			}
			if ( ! $at ) {
				continue;
			}
			if ( $list['sizes'][2] ) {
				$list['items'][ $place ]['base'] += $at;
			} else {
				foreach ( array_keys( $item['extents'] ) as $extent ) {
					$list['items'][ $place ]['extents'][ $extent ][1] += $at;
				}
			}
		}
		$new['iloc'] = places_box( $list );

		$inside = '';
		foreach ( $parts as $box ) {
			$inside .= isset( $new[ $box[0] ] ) ? $new[ $box[0] ] : substr( $data, $box[1], $box[2] - $box[1] );
		}
		$inside .= isset( $known['iref'] ) ? '' : $new['iref'];
		$result  = substr( $data, 0, $meta[1] ) . pack( 'N', strlen( $inside ) + 12 ) . substr( $data, $meta[1] + 4, 8 ) . $inside . substr( $data, $meta[2] ) . pack( 'N', strlen( $xmp ) + 8 ) . 'mdat' . $xmp;

		$before = avif_items( $data );
		$after  = avif_items( $result );
		if ( ! $before || ! isset( $after[ $id ] ) || $xmp !== $after[ $id ] ) {
			return '';
		}
		unset( $after[ $id ] );
		return $before === $after ? $result : '';
	} catch ( \Throwable $error ) {
		return '';
	}
}

/**
 * Content of the items of an AVIF file.
 *
 * @param string $data File.
 * @return string[] By ID.
 */
function avif_items( $data ) {
	$items = array();
	foreach ( (array) boxes( $data, 0, strlen( $data ) ) as $box ) {
		foreach ( 'meta' === $box[0] ? (array) boxes( $data, $box[1] + 12, $box[2] ) : array() as $part ) {
			$list = 'iloc' === $part[0] ? places( substr( $data, $part[1], $part[2] - $part[1] ) ) : null;
			foreach ( $list ? $list['items'] : array() as $item ) {
				$items[ $item['id'] ] = '';
				foreach ( 0 === $item['way'] ? $item['extents'] : array() as $extent ) {
					$items[ $item['id'] ] .= substr( $data, $item['base'] + $extent[1], $extent[2] );
				}
			}
		}
	}
	return $items;
}

/**
 * Goes through the first list of an Exif block, without ever leaving the file.
 *
 * @param string   $data File or part of it.
 * @param int      $at   Where the block starts: II or MM.
 * @param callable $do   Gets number of the tag, type, count, and position of the value.
 * @return callable Reads a number: position and size, 2 or 4.
 */
function each_tag( $data, $at, $do ) {
	$small = 'I' === $data[ $at ];
	$read  = function ( $place, $size ) use ( $data, $small ) {
		return $place >= 0 && $place + $size <= strlen( $data ) ? unpack( 2 === $size ? ( $small ? 'v' : 'n' ) : ( $small ? 'V' : 'N' ), $data, $place )[1] : 0;
	};
	$list  = $at + $read( $at + 4, 4 );
	$count = $read( $list, 2 );
	for ( $i = 0; $i < min( 200, $count ); $i++ ) {
		$entry = $list + 2 + 12 * $i;
		if ( $entry + 12 <= strlen( $data ) ) {
			call_user_func( $do, $read( $entry, 2 ), $read( $entry + 2, 2 ), $read( $entry + 4, 4 ), $entry + 8 );
		}
	}
	return $read;
}

/**
 * Takes the place where a photo was taken out of a file, without moving anything else: blanks instead of the numbers.
 *
 * @param string $data File.
 * @return string
 */
function without_place( $data ) {
	if ( preg_match_all( '~II\*\x00\x08\x00\x00\x00|MM\x00\*\x00\x00\x00\x08~', $data, $found, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $found[0] as $match ) {
			$at   = $match[1];
			$list = 0;
			$read = each_tag(
				$data,
				$at,
				function ( $tag, $type, $count, $value ) use ( &$list ) {
					if ( 0x8825 === $tag && 4 === $type ) {
						$list = $value;
					}
				}
			);
			if ( ! $list ) {
				continue;
			}
			$list  = $at + $read( $list, 4 );
			$count = $read( $list, 2 );
			if ( $count < 1 || $count > 64 || $list + 2 + 12 * $count > strlen( $data ) ) {
				continue;
			}
			for ( $i = 0; $i < $count; $i++ ) {
				$entry  = $list + 2 + 12 * $i;
				$sizes  = array( 1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 7 => 1, 9 => 4, 10 => 8 );
				$type   = $read( $entry + 2, 2 );
				$length = ( isset( $sizes[ $type ] ) ? $sizes[ $type ] : 0 ) * $read( $entry + 4, 4 );
				$value  = $at + $read( $entry + 8, 4 );
				if ( $length > 4 && $length <= 1024 && $value + $length <= strlen( $data ) ) {
					$data = substr_replace( $data, str_repeat( "\0", $length ), $value, $length );
				}
			}
			$data = substr_replace( $data, str_repeat( "\0", 2 + 12 * $count ), $list, 2 + 12 * $count );
		}
	}
	$blank = preg_replace_callback(
		'~(\b(?:exif:GPS\w+|photoshop:(?:City|State|Country)|Iptc4xmpCore:Location)(?:\s*=\s*"|\s*>))([^"<]{1,300})~',
		function ( $found ) {
			return $found[1] . str_repeat( ' ', strlen( $found[2] ) );
		},
		$data
	);
	return null === $blank ? $data : $blank;
}
