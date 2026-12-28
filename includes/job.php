<?php
/**
 * The work on the whole library, in the background: how far it is, pause, and going on by itself.
 *
 * WordPress runs it as a scheduled job, in turns of a few seconds, and each turn calls the next. While the page is
 * open and the scheduled jobs don't run, the page does the work.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

const JOB    = 'openplug_images_job';    // Option: the work on the library.
const PAUSED = 'openplug_images_paused'; // Option: you or disk, while everything waits.
const BEAT   = 'openplug_images_beat';   // Option: when a scheduled job last ran.
const DAYS   = 'openplug_images_days';   // Option: pictures and bytes of each of the last days, for the weekly summary.

add_action( 'openplug_images_queue', __NAMESPACE__ . '\\run_queue' );
add_action( 'openplug_images_daily', __NAMESPACE__ . '\\daily' );
add_action( 'admin_init', __NAMESPACE__ . '\\prepare', 5 );

/**
 * An option as it is now in the database: another request may have just changed it.
 *
 * @param string $name Name.
 * @return mixed Null if it is not there.
 */
function fresh( $name ) {
	global $wpdb;
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
	return null === $value ? null : maybe_unserialize( $value );
}

/**
 * Why everything waits.
 *
 * @return string Empty when it does not; you, or disk when there is no room left.
 */
function paused() {
	return (string) fresh( PAUSED );
}

/**
 * The work on the library.
 *
 * @return array|null id, kind (make, remove, shrink or restore), again (also the copies made with another quality), only
 *                    (not the library, but the folders chosen in the settings), dirs (folders still to look in), total,
 *                    done, top (the newest picture at the start), last (where it is: from the newest to the oldest),
 *                    changed and freed (photos made smaller, and their bytes), time and made (to say how long it takes),
 *                    seen (last sign of life), since (start, or end of the last pause) and finished.
 *                    Null if there was never one.
 */
function job() {
	$job = fresh( JOB );
	return is_array( $job ) && isset( $job['id'], $job['kind'], $job['total'], $job['done'], $job['since'], $job['dirs'] ) ? $job : null;
}

/**
 * Whether there is a work not finished yet.
 *
 * @param array|null $job See job().
 * @return bool
 */
function is_open( $job ) {
	return $job && ! $job['finished'];
}

/**
 * Condition for the pictures that need work: never converted, changed since then, left halfway, or in another format.
 *
 * @param bool $again Also those with copies of another quality.
 * @return string SQL, from FROM on.
 */
function waiting_sql( $again = false ) {
	global $wpdb;
	$format = format();
	$has    = '%' . $wpdb->esc_like( '"format";' . serialize( $format ) ) . '%'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As WordPress writes it in the database.
	$sql    = $wpdb->prepare( 'm.meta_id IS NULL OR w.meta_id IS NOT NULL OR m.meta_value NOT LIKE %s OR m.meta_value LIKE %s', $has, '%' . $wpdb->esc_like( '"doing";s:' ) . '%' );
	if ( $again ) {
		$sql .= ' OR ' . other_quality_sql();
	}
	return $wpdb->prepare( "FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s LEFT JOIN {$wpdb->postmeta} w ON w.post_id = p.ID AND w.meta_key = %s LEFT JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = %s", META, PLANNED, KEEP )
		. " WHERE p.post_type = 'attachment' AND p.post_mime_type IN (" . types_sql() . ") AND k.meta_id IS NULL AND ($sql)";
}

/**
 * Condition for the copies made with a quality that is not the one of now.
 *
 * @return string SQL about m, the meta of the picture.
 */
function other_quality_sql() {
	global $wpdb;
	list( $format, $now, $second ) = manner();

	$before = get_option( DB );
	$same   = $wpdb->prepare( 'm.meta_value LIKE %s', '%' . $wpdb->esc_like( '"quality";i:' . $now . ';' ) . '%' );
	if ( 'both' === $format ) {
		$same .= $wpdb->prepare( ' AND m.meta_value LIKE %s', '%' . $wpdb->esc_like( '"second";i:' . $second . ';' ) . '%' );
	} elseif ( ! is_array( $before ) || ! isset( $before[ $format ] ) || (int) $before[ $format ] === $now ) {
		$same .= $wpdb->prepare( ' OR m.meta_value NOT LIKE %s', '%' . $wpdb->esc_like( '"quality";i:' ) . '%' ); // Copies that don't say it.
	}
	return "NOT ($same)";
}

/**
 * Pictures that still need work.
 *
 * @param int  $limit  How many to return, the newest first. 0: only count.
 * @param bool $again  Also those with copies of another quality.
 * @param int  $before Only pictures older than this ID. 0: all.
 * @return int[]|int
 */
function waiting( $limit = 0, $again = false, $before = 0 ) {
	global $wpdb;
	$from = waiting_sql( $again );
	// phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB
	if ( $limit ) {
		$from .= $before ? ' AND p.ID < ' . (int) $before : '';
		return array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT p.ID $from ORDER BY p.ID DESC LIMIT " . (int) $limit ) );
	}
	return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT p.ID) $from" );
	// phpcs:enable
}

/**
 * Pictures on the list of the next ones: new uploads, and those that changed.
 *
 * @return int
 */
function planned() {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", PLANNED ) ); // phpcs:ignore WordPress.DB
}

/**
 * Starts a work.
 *
 * @param string $kind  make: the copies; remove: deletes them; shrink: makes giant photos smaller; restore: puts them back.
 * @param bool   $again Also the copies made with another quality.
 * @param bool   $only  Not the library, but the folders chosen in the settings.
 * @return bool False if there is nothing to do.
 */
function start_job( $kind = 'make', $again = false, $only = false ) {
	global $wpdb;
	prepare();
	$old  = job();
	$dirs = array();
	if ( $only && is_open( $old ) ) {
		if ( 'make' === $old['kind'] ) { // They join the work there is.
			$old['dirs'] = array_merge( array( '-' ), folders() );
			update_option( JOB, $old, false );
		}
		return true; // Otherwise tomorrow, by themselves.
	}
	// phpcs:disable WordPress.DB
	$top = 1 + (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
	if ( 'remove' === $kind ) {
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", META ) );
		$top   = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(meta_id) FROM {$wpdb->postmeta} WHERE meta_key = %s", META ) );
		$total && delete_post_meta_by_key( PLANNED );
	} elseif ( 'shrink' === $kind ) {
		$total = (int) $wpdb->get_var( 'SELECT COUNT(*) ' . shrink_sql() );
	} elseif ( 'restore' === $kind ) {
		$total = originals()[0];
	} else {
		// Who asks for new copies while the first ones are being made gets both.
		$again = $again || ( is_open( $old ) && 'make' === $old['kind'] && $old['again'] );
		$total = ( $only ? 0 : waiting( 0, $again ) ) + outside_waiting( $again );
		$dirs  = $only || folders() ? array_merge( array( '-' ), folders() ) : array();
	}
	// phpcs:enable
	$only || delete_option( PAUSED ); // Who chooses a folder while everything is paused finds it when the work goes on.
	if ( ! $total && ! $dirs ) {
		return false;
	}
	$now = time();
	update_option(
		JOB,
		array(
			'id'       => wp_generate_password( 12, false ),
			'kind'     => $kind,
			'again'    => $again,
			'only'     => $only,
			'dirs'     => $dirs,
			'total'    => $total,
			'done'     => 0,
			'top'      => $top - 1,
			'last'     => $top,
			'changed'  => 0,
			'freed'    => 0,
			'time'     => 0,
			'made'     => 0,
			'seen'     => $now,
			'since'    => $now,
			'finished' => 0,
		),
		false
	);
	arrange( 0 );
	return true;
}

/**
 * Makes everything wait.
 *
 * @param string $why you or disk.
 */
function pause( $why = 'you' ) {
	update_option( PAUSED, $why, false );
	wp_clear_scheduled_hook( 'openplug_images_queue' );
}

/**
 * Goes on after a pause.
 */
function resume() {
	delete_option( PAUSED );
	$job = job();
	if ( is_open( $job ) ) {
		$job['seen']  = time();
		$job['since'] = time();
		update_option( JOB, $job, false );
	}
	arrange( 0 );
}

/**
 * Has the plans of WordPress read again before they are written.
 *
 * They are one list for the whole site. A turn lasts long, and the list it read at its start would bring back what was
 * taken away meanwhile, and take away what others planned.
 */
function read_plans() {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'cron', 'options' );
}

/**
 * Whether the plugin is among the active ones. It may be turned off while a turn is at work.
 *
 * @return bool
 */
function is_active() {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'active_plugins', 'options' );
	$name = plugin_basename( dirname( __DIR__ ) . '/openplug-images.php' );
	return in_array( $name, (array) get_option( 'active_plugins' ), true ) || ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins' )[ $name ] ) );
}

/**
 * Plans the next turn.
 *
 * @param int $seconds In how many seconds.
 */
function arrange( $seconds ) {
	read_plans();
	wp_clear_scheduled_hook( 'openplug_images_queue' );
	wp_schedule_single_event( time() + $seconds, 'openplug_images_queue' );
}

/**
 * A turn of the scheduled job. If there is more to do, it calls the next one.
 */
function run_queue() {
	update_option( BEAT, time(), false );
	prepare();
	if ( paused() ) {
		return;
	}
	$active = is_active(); // Not when a site loads it in a way of its own.
	arrange( MINUTE_IN_SECONDS ); // Planned before starting: if a picture stops PHP, the others go on.
	$left = work( turn_seconds(), true );
	if ( 'idle' === $left || ( $active && ! is_active() ) ) {
		read_plans();
		wp_clear_scheduled_hook( 'openplug_images_queue' );
	} elseif ( ! paused() ) {
		arrange( 0 );
		add_action( 'shutdown', __NAMESPACE__ . '\\call_next', 99 );
	}
}

/**
 * How long a turn may last on this server.
 *
 * @return int Seconds.
 */
function turn_seconds() {
	$limit = (int) ini_get( 'max_execution_time' );
	return $limit > 0 ? max( 5, min( 20, (int) ( $limit * 0.6 ) ) ) : 20;
}

/**
 * Opens the address of the scheduled jobs of this site, as WordPress does at each visit: without visits the work would stand still.
 */
function call_next() {
	if ( ! wp_doing_cron() || defined( 'WP_CLI' ) || ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
		return; // The server has its own way to call them.
	}
	$key  = sprintf( '%.22F', microtime( true ) );
	$url  = site_url( 'wp-cron.php' );
	$call = apply_filters( // phpcs:ignore WordPress.NamingConventions -- Filter of WordPress, for sites that need another address or a password.
		'cron_request',
		array(
			'url'  => $url,
			'key'  => $key,
			'args' => array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions
			),
		),
		$key
	);
	wp_remote_post( $call['url'], $call['args'] );
}

/**
 * Works for some seconds, a picture at a time.
 *
 * @param int  $seconds    How long. The file at work is always finished.
 * @param bool $background Whether nobody is waiting: then it leaves the server some rest.
 * @return string idle: nothing left. more: time is over. busy: somebody else is at work. paused.
 */
function work( $seconds, $background = false ) {
	$end  = microtime( true ) + $seconds;
	$stop = function () use ( $end ) {
		return microtime( true ) > $end || '' !== paused();
	};
	if ( ! weigh_old( min( 5, $seconds ) ) ) {
		return 'more';
	}
	do {
		if ( '' !== paused() ) {
			return 'paused';
		}
		$from = microtime( true );
		if ( ! lock() ) {
			if ( ! $background ) {
				return 'busy';
			}
			sleep( 2 );
			$how = 'busy';
			continue;
		}
		try {
			$how = step( $stop );
		} finally {
			unlock();
		}
		if ( 'idle' === $how ) {
			return 'idle';
		}
		if ( $background ) {
			usleep( (int) min( 500000, ( microtime( true ) - $from ) * 200000 ) );
		}
	} while ( microtime( true ) < $end );
	return 'busy' === $how ? 'busy' : 'more';
}

/**
 * Does the next thing: a picture on the list, then the next one of the library.
 *
 * @param callable $stop Tells when to leave the rest for later.
 * @return string idle, or more.
 */
function step( $stop ) {
	global $wpdb;
	$job = job();
	if ( is_open( $job ) && 'remove' === $job['kind'] ) {
		return remove_some( $job, $stop );
	}
	// phpcs:ignore WordPress.DB
	$next = format() ? $wpdb->get_row( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id LIMIT 1", PLANNED ) ) : null;
	if ( ! $next && is_open( $job ) && 'make' !== $job['kind'] ) {
		return 'shrink' === $job['kind'] ? shrink_some( $job, $stop ) : restore_some( $job, $stop );
	}
	if ( ! format() ) {
		return 'idle';
	}
	if ( ! $next && is_open( $job ) ) {
		if ( $job['dirs'] ) {
			walk_folders( $job, $stop );
			return 'more';
		}
		$found = $job['only'] ? array() : waiting( 1, $job['again'], $job['last'] );
		if ( ! $found ) {
			$row = outside_next( $job['again'] );
			if ( ! $row ) {
				finish_job( $job );
				return 'idle';
			}
			return one_outside( $row );
		}
		$job['last'] = $found[0];
		update_option( JOB, $job, false );
		update_post_meta( $found[0], PLANNED, 1 );
		$next = (object) array(
			'post_id'    => $found[0],
			'meta_value' => 1, // phpcs:ignore WordPress.DB.SlowDBQuery -- Not a query.
		);
	}
	if ( ! $next && settings()->get( 'auto' ) ) {
		$row = outside_next(); // Pictures of the chosen folders that changed.
		if ( $row ) {
			return one_outside( $row );
		}
	}
	if ( ! $next ) {
		return 'idle';
	}
	$id    = (int) $next->post_id;
	$again = 2 === (int) $next->meta_value % 10;
	$tries = (int) ( (int) $next->meta_value / 10 );
	if ( $tries >= 5 ) {
		// It always stops PHP, or never stays the same: the others go on.
		delete_post_meta( $id, PLANNED );
		$copies = copies( $id );
		if ( ! $copies || isset( $copies['doing'] ) ) {
			give_up( $id );
		}
		count_done( $id );
		return 'more';
	}
	update_post_meta( $id, PLANNED, (int) $next->meta_value + 10 );
	$result = convert_now( $id, $again, $stop );
	if ( 'room' === $result[0] ) {
		pause( 'disk' );
	} elseif ( 'part' !== $result[0] ) {
		if ( 'done' === $result[0] ) {
			count_day( $result[1] );
		}
		count_done( $id );
	} else {
		count_done( 0 );
	}
	return 'more';
}

/**
 * Works on a picture outside the library.
 *
 * @param object $row Row of the list.
 * @return string more.
 */
function one_outside( $row ) {
	if ( 'room' === convert_outside( $row ) ) {
		pause( 'disk' );
	} else {
		count_done( 0, true );
	}
	return 'more';
}

/**
 * Marks a picture that can't be converted because PHP stops before the first file.
 *
 * @param int $id Attachment ID.
 */
function give_up( $id ) {
	$bytes = weights( folder( $id ), files( $id ) );
	$names = array_map( 'strval', array_keys( $bytes ) );
	update_post_meta(
		$id,
		META,
		wp_slash(
			array(
				'format'  => manner()[0],
				'quality' => manner()[1],
				'second'  => manner()[2],
				'files'   => array(),
				'bytes'   => $bytes,
				'light'   => array(),
				'avif'    => array(),
				'failed'  => $names ? $names : array( '?' ),
				'why'     => array_fill_keys( $names, 'stopped' ),
			)
		)
	);
}

/**
 * Writes that a picture is done, and how long it took.
 *
 * @param int  $id      Attachment ID. 0: part of a picture.
 * @param bool $outside Whether it is one outside the library.
 */
function count_done( $id, $outside = false ) {
	$job = job(); // Read again: somebody may have started another work meanwhile.
	if ( ! is_open( $job ) || 'make' !== $job['kind'] ) {
		return;
	}
	$now          = time();
	$job['time'] += min( 2 * MINUTE_IN_SECONDS, max( 0, $now - $job['seen'] ) );
	$job['seen']  = $now;
	if ( $id > $job['top'] ) { // Uploaded meanwhile: it joins.
		++$job['total'];
	}
	if ( $outside || ( $id && ( $id > $job['top'] || $id <= $job['last'] ) ) ) {
		$job['done'] = min( $job['total'], $job['done'] + 1 );
		++$job['made'];
		if ( $job['made'] >= 60 ) { // The last ones say more than the first.
			$job['made'] /= 2;
			$job['time'] /= 2;
		}
	}
	update_option( JOB, $job, false );
}

/**
 * Ends the work.
 *
 * @param array $job See job().
 */
function finish_job( array $job ) {
	$job['finished'] = time();
	update_option( JOB, $job, false );
	if ( $job['done'] ) {
		clear_caches(); // The pages they keep have the heavy pictures, or ask for copies that are gone.
	}
}

/**
 * Deletes copies until the time is over.
 *
 * @param array    $job  See job().
 * @param callable $stop Tells when to leave the rest for later.
 * @return string idle when there is nothing left, or more.
 */
function remove_some( array $job, $stop ) {
	global $wpdb;
	do {
		// Copies made after the start, of pictures uploaded meanwhile, stay. phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id <= %d LIMIT 50", META, $job['top'] ) ); // phpcs:ignore WordPress.DB
		update_meta_cache( 'post', $ids );
		foreach ( $ids as $id ) {
			delete_copies( (int) $id, true );
			delete_post_meta( (int) $id, META ); // Also if it could not be read.
			++$job['done'];
		}
		$now          = time();
		$job['time'] += min( 2 * MINUTE_IN_SECONDS, max( 0, $now - $job['seen'] ) );
		$job['made'] += count( $ids );
		$job['seen']  = $now;
		$job['done']  = min( $job['total'], $job['done'] );
		$now_job      = job();
		if ( ! $now_job || $now_job['id'] !== $job['id'] ) {
			return 'more';
		}
		update_option( JOB, $job, false );
	} while ( $ids && ! call_user_func( $stop ) );
	if ( ! $ids && forget_outside( $stop ) ) {
		finish_job( $job );
		return planned() ? 'more' : 'idle';
	}
	return 'more';
}

/**
 * How far the work is, in numbers and words.
 *
 * @return array id, state (none, running, paused), why (of the pause), kind, percent, text, left (seconds, or null if nobody knows
 *               yet), background (yes, slow, no, or unknown while it is too early to say) and note, which says it in words.
 */
function progress() {
	$job  = job();
	$why  = paused();
	$open = is_open( $job );
	$now  = array(
		'id'         => $open ? $job['id'] : '',
		'state'      => $open || planned() ? ( $why ? 'paused' : 'running' ) : 'none',
		'why'        => $why,
		'kind'       => $open ? $job['kind'] : 'make',
		'percent'    => 0,
		'text'       => '',
		'left'       => null,
		'background' => background( $open ? $job['since'] : time() ),
		'note'       => '',
	);
	if ( $open ) {
		$left           = max( 0, $job['total'] - $job['done'] );
		$now['percent'] = $job['total'] ? min( 99, (int) floor( 100 * $job['done'] / $job['total'] ) ) : 0;
		$now['left']    = $job['made'] >= 3 && $job['time'] >= 2 ? (int) ceil( $left * $job['time'] / $job['made'] ) : null;
		/* translators: 1: pictures done, 2: all the pictures. */
		$now['text'] = sprintf( __( '%1$s of %2$s pictures', 'openplug-images' ), number_format_i18n( $job['done'] ), number_format_i18n( $job['total'] ) );
		if ( 'running' === $now['state'] && $left ) {
			$now['text'] .= ', ' . ( null === $now['left'] ? __( 'seeing how long it takes', 'openplug-images' ) : how_long( $now['left'] ) );
		}
	}
	$notes       = array(
		'yes'     => __( 'You can close this page: it goes on by itself.', 'openplug-images' ),
		'slow'    => __( 'You can close this page: it goes on by itself, but more slowly, each time your server runs the scheduled jobs of WordPress.', 'openplug-images' ),
		'no'      => __( 'Keep this page open. The scheduled jobs of WordPress do not run on this site, so it goes on only while the page is here. If you close it nothing is lost: open it again, and it goes on from the same point.', 'openplug-images' ),
		'unknown' => __( 'Keep this page open for a moment, to see whether it goes on by itself on this server.', 'openplug-images' ),
	);
	$now['note'] = 'paused' === $now['state'] ? __( 'Nothing is lost: it goes on from the same point.', 'openplug-images' ) : $notes[ $now['background'] ];
	return $now;
}

/**
 * Whether the work goes on when nobody is looking, from what was seen and not from what is hoped.
 *
 * @param int $since When the work started, or went on after a pause.
 * @return string yes, slow, no or unknown.
 */
function background( $since ) {
	$beat = (int) fresh( BEAT );
	$own  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON; // The server calls the scheduled jobs, every few minutes or hours.
	if ( $own ) {
		return $beat > time() - 2 * HOUR_IN_SECONDS ? 'slow' : ( $since > time() - 2 * HOUR_IN_SECONDS ? 'unknown' : 'no' );
	}
	if ( $beat > time() - 90 && $beat >= $since ) {
		return 'yes';
	}
	return $since > time() - 45 ? 'unknown' : 'no';
}

/**
 * A time in words.
 *
 * @param int $seconds Seconds.
 * @return string
 */
function how_long( $seconds ) {
	if ( $seconds < 50 ) {
		return __( 'less than a minute', 'openplug-images' );
	}
	if ( $seconds < 90 * MINUTE_IN_SECONDS ) {
		$minutes = max( 1, (int) round( $seconds / 60 ) );
		$minutes = $minutes > 20 ? (int) round( $minutes / 5 ) * 5 : $minutes;
		/* translators: %s: number of minutes. */
		return sprintf( _n( 'about %s minute', 'about %s minutes', $minutes, 'openplug-images' ), number_format_i18n( $minutes ) );
	}
	$hours = max( 2, (int) round( $seconds / HOUR_IN_SECONDS ) );
	/* translators: %s: number of hours. */
	return sprintf( _n( 'about %s hour', 'about %s hours', $hours, 'openplug-images' ), number_format_i18n( $hours ) );
}

/**
 * Counts a picture for the weekly summary.
 *
 * @param int $saved Bytes saved.
 */
function count_day( $saved ) {
	$days = get_option( DAYS );
	$days = is_array( $days ) ? $days : array();
	$day  = gmdate( 'Y-m-d' );
	$was  = isset( $days[ $day ] ) ? $days[ $day ] : array( 0, 0 );

	$days[ $day ] = array( $was[0] + 1, $was[1] + $saved );
	ksort( $days );
	update_option( DAYS, array_slice( $days, -8, null, true ), false );
}

/**
 * Keeps the daily look planned.
 */
function plan_daily() {
	if ( ! wp_next_scheduled( 'openplug_images_daily' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'openplug_images_daily' );
	}
}

/**
 * Once a day: new pictures in the chosen folders, large photos whose 30 days are over, style sheets nobody asks for.
 */
function daily() {
	prepare();
	expire( 10 );
	sweep_styles();
	if ( folders() && settings()->get( 'auto' ) && ! paused() ) {
		start_job( 'make', false, true );
	}
}

/**
 * Prepares the data. A site that had an older version keeps the pictures and the choices it has.
 *
 * @return bool Whether the plugin was never on this site.
 */
function prepare() {
	global $wpdb;
	$known = get_option( DB );
	if ( is_array( $known ) && isset( $known['version'] ) && VERSION === $known['version'] ) {
		return false;
	}
	$new = false;
	if ( ! is_array( $known ) ) {
		// phpcs:ignore WordPress.DB
		$old   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", META ) );
		$saved = get_option( 'openplug_images' );
		$new   = ! $old && ! is_array( $saved );
		if ( ! $new ) {
			$saved  = is_array( $saved ) ? $saved : array();
			$before = array_merge( array( 'format' => 'webp', 'webp' => 82, 'avif' => 60 ), $saved );
			settings()->update(
				array(
					'format'     => $before['format'],
					'webp'       => $before['webp'],
					'avif'       => $before['avif'],
					'level'      => 82 === (int) $before['webp'] && 60 === (int) $before['avif'] ? 'balanced' : 'custom',
					// Offered on the page, with what they do.
					'everywhere' => 0,
					'fit'        => 0,
				)
			);
		}
		$known = array(
			// The quality of the copies that don't say theirs.
			'webp'    => quality( 'webp' ),
			'avif'    => quality( 'avif' ),
			'weighed' => $old ? 0 : true,
		);
	}
	install();
	$known['version'] = VERSION;
	update_option( DB, $known );
	plan_daily();
	if ( true !== $known['weighed'] && ! wp_next_scheduled( 'openplug_images_queue' ) ) {
		wp_schedule_single_event( time(), 'openplug_images_queue' );
	}
	return $new;
}

/**
 * Writes the weight of the pictures that don't have it yet, and puts their files in the list, from what is already known of them.
 *
 * @param int $seconds How long.
 * @return bool Whether all of them are done.
 */
function weigh_old( $seconds ) {
	global $wpdb;
	$known = fresh( DB );
	if ( ! is_array( $known ) || ! isset( $known['weighed'] ) || true === $known['weighed'] ) {
		return true;
	}
	if ( ! lock() ) {
		return true; // Next time.
	}
	$end = microtime( true ) + $seconds;
	// Files that two pictures share count once. phpcs:ignore WordPress.DB
	$shared = array_fill_keys( $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' GROUP BY meta_value HAVING COUNT(*) > 1 LIMIT 5000" ), true ); // phpcs:ignore WordPress.DB
	do {
		// phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id LIMIT 200", META, $known['weighed'] ) );
		update_meta_cache( 'post', wp_list_pluck( $rows, 'post_id' ) );
		foreach ( $rows as $row ) {
			$id     = (int) $row->post_id;
			$copies = copies( $id );
			if ( $copies ) {
				index_files( $id );
			}
			if ( $copies && '' === get_post_meta( $id, WEIGHT, true ) ) {
				$bytes  = $copies['bytes'] ? $copies['bytes'] : weights( folder( $id ), files( $id ) );
				$file   = (string) get_post_meta( $id, '_wp_attached_file', true );
				$others = isset( $shared[ $file ] ) ? twins( $id ) : array();
				foreach ( $others as $other ) {
					$bytes = (int) get_post_meta( $other, WEIGHT, true ) > 0 ? array() : $bytes;
				}
				update_post_meta( $id, WEIGHT, array_sum( array_map( 'intval', $bytes ) ) );
			}
			$known['weighed'] = (int) $row->meta_id;
		}
		wp_cache_flush_runtime();
	} while ( $rows && microtime( true ) < $end );
	if ( ! $rows ) {
		$known['weighed'] = true;
	}
	update_option( DB, $known );
	unlock();
	return ! $rows;
}

/**
 * Empties the page caches: ours, and the ones people use most.
 */
function clear_caches() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;
	foreach ( array( '\\OpenPlug\\Cache\\purge_all', 'wp_cache_clear_cache', 'w3tc_flush_all', 'rocket_clean_domain', 'wpfc_clear_all_cache', 'sg_cachepress_purge_cache', 'wphb_clear_page_cache' ) as $function ) {
		if ( function_exists( $function ) ) {
			call_user_func( $function );
		}
	}
	foreach ( array( 'cache_enabler_clear_complete_cache', 'litespeed_purge_all', 'breeze_clear_all_cache', 'wphb_clear_page_cache' ) as $action ) {
		do_action( $action ); // phpcs:ignore WordPress.NamingConventions -- Actions the page caches listen to.
	}

	// A page builder keeps the pieces of its pages for a day, with the pictures inside, and makes them again by itself.
	delete_post_meta_by_key( '_elementor_element_cache' );

	/**
	 * Fires when the pages kept by a cache have old pictures. For caches we do not know.
	 */
	do_action( 'openplug_images_clear_caches' );
}
