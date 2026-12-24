<?php
/**
 * What an AI, or any other program, can do with the plugin. How it is reached is in actions.php.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

/**
 * The actions of this plugin, besides those every plugin has.
 *
 * @return array[]
 */
function actions() {
	$ids = array(
		'type'        => 'array',
		'minItems'    => 1,
		'maxItems'    => 50,
		'items'       => array( 'type' => 'integer' ),
		'description' => 'IDs of the pictures in the Media Library, from list-pictures.',
	);
	return array(
		'get-numbers'      => array(
			'label'       => __( 'Numbers and progress', 'openplug-images' ),
			'description' => 'How many pictures there are, how much lighter they became, and how far the work in the background is.',
			'returns'     => 'pictures, waiting (without a lighter copy yet), originals_kept (chosen by a person), failed, weight_before and saved (in bytes), outside_library, giant_originals (large photos kept for 30 days: how many, and when the first ones go), work: state (none, running or paused), kind (make, remove, shrink or restore), percent, text, seconds_left, note.',
			'run'         => __NAMESPACE__ . '\\act_numbers',
		),
		'list-pictures'    => array(
			'label'       => __( 'Pictures', 'openplug-images' ),
			'description' => 'Lists the pictures of the Media Library, the newest first, with what visitors receive of each and why.',
			'input'       => array(
				'show'   => array(
					'type'        => 'string',
					'enum'        => array( 'all', 'failed', 'original_kept' ),
					'description' => 'failed: those where a copy could not be made. original_kept: those left as they are by choice.',
				),
				'search' => array(
					'type'        => 'string',
					'description' => 'Words in the title or in the name of the file.',
				),
				'page'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'Which piece of the list, from 1. Each one has 30.',
				),
			),
			'returns'     => 'total, page, more, and pictures: id, name, address, state (light, kept, waiting, none, best when a copy would not be better, failed), text (in words, with the weights).',
			'run'         => __NAMESPACE__ . '\\act_pictures',
		),
		'change-pictures'  => array(
			'label'       => __( 'Do something with some pictures', 'openplug-images' ),
			'told'        => __( 'Pictures changed', 'openplug-images' ),
			'description' => 'Works on a few pictures. For the whole library use make-lighter.',
			'kind'        => 'change',
			'input'       => array(
				'ids' => $ids,
				'do'  => array(
					'type'        => 'string',
					'enum'        => array( 'make', 'again', 'keep_original', 'large_back' ),
					'description' => 'make: makes the lighter copies, also of a picture whose original was kept. again: makes them again with the quality of now. keep_original: visitors get the original, for photos that must not change at all. large_back: puts back the large file of a photo made smaller in the last 30 days.',
				),
			),
			'required'    => array( 'ids', 'do' ),
			'returns'     => 'pictures: id, answer, state, text. Those left for lack of time say it: repeat it for them.',
			'run'         => __NAMESPACE__ . '\\act_some',
		),
		'make-lighter'     => array(
			'label'       => __( 'Make all pictures lighter', 'openplug-images' ),
			'told'        => __( 'Pictures made lighter', 'openplug-images' ),
			'description' => 'Makes the lighter copies of the whole library, in the background. The original pictures are never touched. See how it goes with get-numbers.',
			'kind'        => 'change',
			'input'       => array(
				'again' => array(
					'type'        => 'boolean',
					'description' => 'true: makes again also the copies with another quality. For after the quality was changed.',
				),
			),
			'returns'     => 'done, message, work (as in get-numbers).',
			'run'         => static function ( $input ) {
				return told( empty( $input['again'] ) ? act_start() : act_again() );
			},
		),
		'pause-work'       => array(
			'silent'      => true, // It changes nothing of the site: not in the history.
			'label'       => __( 'Pause the work, or go on', 'openplug-images' ),
			'description' => 'Pauses the work in the background, or makes it go on from where it was.',
			'kind'        => 'change',
			'input'       => array( 'pause' => array( 'type' => 'boolean' ) ),
			'required'    => array( 'pause' ),
			'returns'     => 'done, message, work (as in get-numbers).',
			'run'         => static function ( $input ) {
				return told( $input['pause'] ? act_pause() : act_resume() );
			},
		),
		'shrink-originals' => array(
			'label'       => __( 'Make giant photos smaller', 'openplug-images' ),
			'told'        => __( 'Giant photos made smaller', 'openplug-images' ),
			'description' => 'Makes the photos larger than the setting "maximum" smaller, to free space on the disk. The address stays the same. Large files are kept for 30 days, and can be put back until then with "back".',
			'kind'        => 'delete',
			'input'       => array(
				'back' => array(
					'type'        => 'boolean',
					'description' => 'true: puts all the large files still kept back in their place.',
				),
			),
			'warning'     => static function ( $input ) {
				return empty( $input['back'] ) ? sprintf( 'Photos with a side longer than %d pixels are made smaller in the Media Library. The large files are kept for 30 days, then deleted for good: who needs them, such as for printing, should download them first.', shrink_limit() ) : 'The large photos go back in their place, and take room on the disk again.';
			},
			'returns'     => 'done, message, work (as in get-numbers).',
			'run'         => static function ( $input ) {
				return told( empty( $input['back'] ) ? act_shrink() : act_large() );
			},
		),
		'delete-originals' => array(
			'label'       => __( 'Delete the large photos now', 'openplug-images' ),
			'told'        => __( 'Large photos deleted', 'openplug-images' ),
			'description' => 'Deletes the large files kept by shrink-originals, without waiting for the 30 days.',
			'kind'        => 'delete',
			'warning'     => static function () {
				return originals()[0] . ' large files are deleted for good. The smaller photos stay on the site; the large ones cannot be brought back.';
			},
			'returns'     => 'done, message, work (as in get-numbers).',
			'run'         => static function () {
				return told( act_forget() );
			},
		),
		'remove-copies'    => array(
			'label'       => __( 'Delete all the lighter copies', 'openplug-images' ),
			'told'        => __( 'Lighter copies deleted', 'openplug-images' ),
			'description' => 'Deletes every lighter copy made by the plugin. To stop showing them without deleting them, use change-settings with show: false.',
			'kind'        => 'delete',
			'warning'     => 'Every lighter copy is deleted, and visitors get the original pictures, which are heavier. The originals are not touched. The copies can be made again, but it takes time.',
			'returns'     => 'done, message, work (as in get-numbers).',
			'run'         => static function () {
				return told( act_remove() );
			},
		),
	);
}

/**
 * The answer of a button of the page, for who is not looking at it.
 *
 * @param string|string[] $message Message, with its type if it is not good news.
 * @return array
 */
function told( $message ) {
	return array(
		'done'    => ! is_array( $message ),
		'message' => is_array( $message ) ? $message[0] : $message,
		'work'    => describe_work(),
	);
}

/**
 * How far the work is, for the answers.
 *
 * @return array
 */
function describe_work() {
	$now = progress();
	return array(
		'state'        => $now['state'],
		'kind'         => $now['kind'],
		'percent'      => $now['percent'],
		'text'         => $now['text'],
		'seconds_left' => $now['left'],
		'note'         => 'none' === $now['state'] ? '' : $now['note'],
	);
}

/**
 * Action: numbers of the library.
 *
 * @return array
 */
function act_numbers() {
	$totals           = totals();
	list( $kept, $go ) = originals();
	return array(
		'pictures'        => $totals['all'],
		'waiting'         => $totals['waiting'],
		'originals_kept'  => $totals['kept'],
		'failed'          => $totals['failed'],
		'weight_before'   => $totals['before'],
		'saved'           => $totals['saved'],
		'outside_library' => $totals['outside'],
		'giant_originals' => array(
			'kept'       => $kept,
			'deleted_on' => $kept ? wp_date( 'Y-m-d', $go ) : '',
		),
		'work'            => describe_work(),
	);
}

/**
 * Action: pictures of the library.
 *
 * @param array $input Input.
 * @return array
 */
function act_pictures( array $input ) {
	global $wpdb;
	$size  = 30;
	$page  = isset( $input['page'] ) ? $input['page'] : 1;
	$show  = isset( $input['show'] ) ? $input['show'] : 'all';
	$where = "p.post_type = 'attachment' AND p.post_mime_type IN (" . types_sql() . ')';
	if ( 'original_kept' === $show ) {
		$where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s)", KEEP );
	} elseif ( 'failed' === $show ) {
		$where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value LIKE %s AND m.meta_value NOT LIKE %s)", META, '%' . $wpdb->esc_like( '"failed";a:' ) . '%', '%' . $wpdb->esc_like( '"failed";a:0:' ) . '%' );
	}
	if ( isset( $input['search'] ) && '' !== trim( $input['search'] ) ) {
		$like   = '%' . $wpdb->esc_like( trim( $input['search'] ) ) . '%';
		$where .= $wpdb->prepare( " AND (p.post_title LIKE %s OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} f WHERE f.post_id = p.ID AND f.meta_key = '_wp_attached_file' AND f.meta_value LIKE %s))", $like, $like );
	}
	// phpcs:disable WordPress.DB -- Prepared above.
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE $where" );
	$ids   = array_map( 'intval', $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p WHERE $where ORDER BY p.ID DESC " . $wpdb->prepare( 'LIMIT %d OFFSET %d', $size, ( $page - 1 ) * $size ) ) );
	// phpcs:enable
	return array(
		'total'    => $total,
		'page'     => $page,
		'more'     => $page * $size < $total,
		'pictures' => array_map( __NAMESPACE__ . '\\describe_picture', $ids ),
	);
}

/**
 * A picture, for the answers.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function describe_picture( $id ) {
	$now = describe( $id );
	return array(
		'id'      => $id,
		'name'    => get_the_title( $id ),
		'address' => (string) wp_get_attachment_url( $id ),
		'state'   => $now['state'],
		'text'    => $now['text'],
	);
}

/**
 * Action: works on some pictures.
 *
 * @param array $input Input.
 * @return array
 */
function act_some( array $input ) {
	$names = array(
		'keep_original' => 'keep',
		'large_back'    => 'large',
	);
	$do    = isset( $names[ $input['do'] ] ) ? $names[ $input['do'] ] : $input['do'];
	$end   = microtime( true ) + 20;
	$list  = array();
	foreach ( $input['ids'] as $id ) {
		if ( 'attachment' !== get_post_type( $id ) || ! can_convert( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			$list[] = array(
				'id'     => $id,
				'answer' => 'This is not a picture that can have a lighter copy, or the person signed in may not change it. Nothing has changed.',
			);
			continue;
		}
		if ( microtime( true ) > $end ) {
			$list[] = array(
				'id'     => $id,
				'answer' => 'Not done, for lack of time. Repeat it for this one.',
			);
			continue;
		}
		$answer = do_one( $id, 'make' === $do && is_kept( $id ) ? 'light' : $do );
		$list[] = array(
			'id'     => $id,
			'answer' => $answer,
		) + array_intersect_key( describe_picture( $id ), array_flip( array( 'state', 'text' ) ) );
	}
	return array( 'pictures' => $list );
}
