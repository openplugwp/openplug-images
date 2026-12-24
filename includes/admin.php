<?php
/**
 * The page of the plugin: how the pictures are, the work on them, the settings.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue' );
add_action( 'wp_ajax_openplug_images_state', __NAMESPACE__ . '\\ajax_state' );
add_action( 'wp_ajax_openplug_images_probe', __NAMESPACE__ . '\\ajax_probe' );
foreach ( array_keys( acts() ) as $openplug_images_act ) {
	add_action( 'admin_post_openplug_images_' . $openplug_images_act, __NAMESPACE__ . '\\handle_act' );
}
unset( $openplug_images_act );

/**
 * What the buttons of the page do.
 *
 * @return string[] Name => function that does it and returns the message, with its type if it is not good news.
 */
function acts() {
	return array(
		'start'  => __NAMESPACE__ . '\\act_start',
		'again'  => __NAMESPACE__ . '\\act_again',
		'pause'  => __NAMESPACE__ . '\\act_pause',
		'resume' => __NAMESPACE__ . '\\act_resume',
		'show'   => __NAMESPACE__ . '\\act_show',
		'wide'   => __NAMESPACE__ . '\\act_wide',
		'remove' => __NAMESPACE__ . '\\act_remove',
		'shrink' => __NAMESPACE__ . '\\act_shrink',
		'large'  => __NAMESPACE__ . '\\act_large',
		'forget' => __NAMESPACE__ . '\\act_forget',
	);
}

/**
 * Loads the scripts of the page.
 */
function enqueue() {
	if ( ! settings()->is_here() ) {
		return;
	}
	enqueue_media();
	wp_enqueue_script( 'openplug-images-work', plugins_url( 'work.js', __FILE__ ), array(), VERSION, true );
	wp_enqueue_script( 'openplug-images-look', plugins_url( 'look.js', __FILE__ ), array( 'openplug-images-compare' ), VERSION, true );
}

/**
 * Describes the page.
 *
 * @return array
 */
function settings_page() {
	$formats = formats();
	// phpcs:ignore WordPress.Security.NonceVerification -- Only to look at the disk no more than needed.
	$here  = ( isset( $_GET['page'] ) && 'openplug-images' === $_GET['page'] ) || ( isset( $_POST['option_page'] ) && 'openplug_images' === $_POST['option_page'] );
	$found = found_folders( $here );
	$page  = array(
		'name'     => 'OPImages',
		'title'    => __( 'Lighter pictures', 'openplug-images' ),
		'menu'     => __( 'Pictures', 'openplug-images' ),
		'intro'    => esc_html__( 'Makes lighter copies of your pictures and shows them to visitors, so that pages open sooner. Your files stay as they are.', 'openplug-images' ),
		'overview' => __NAMESPACE__ . '\\overview',
		'setup'    => $formats ? setup_steps() : array(),
		'tabs'     => array(
			'library'  => array(
				'title'  => __( 'Pictures', 'openplug-images' ),
				'render' => __NAMESPACE__ . '\\render_library',
			),
			'settings' => array(
				'title'    => __( 'Settings', 'openplug-images' ),
				'preview'  => __NAMESPACE__ . '\\render_look',
				'sections' => array(
					array(
						'id'     => 'quality',
						'title'  => __( 'Quality', 'openplug-images' ),
						'text'   => __( 'How much lighter. Drag the line on your photos to see the difference.', 'openplug-images' ),
						'fields' => array(
							'level' => level_field(),
							'webp'  => array(
								'type'  => 'number',
								'label' => __( 'WebP quality', 'openplug-images' ),
								'after' => __( 'out of 100', 'openplug-images' ),
								'min'   => 30,
								'max'   => 100,
								'help'  => __( 'Around 80 nobody sees the difference. Higher: heavier files.', 'openplug-images' ),
								'when'  => array( 'level' => array( 'custom' ) ),
							),
							'avif'  => array(
								'type'  => 'number',
								'label' => __( 'AVIF quality', 'openplug-images' ),
								'after' => __( 'out of 100', 'openplug-images' ),
								'min'   => 20,
								'max'   => 100,
								'help'  => __( 'Its numbers are lower: 60 here looks like 82 in WebP.', 'openplug-images' ),
								'when'  => array( 'level' => array( 'custom' ) ),
							),
						),
					),
					array(
						'id'     => 'site',
						'title'  => __( 'On the site', 'openplug-images' ),
						'text'   => __( 'What visitors get.', 'openplug-images' ),
						'fields' => array(
							'show'       => array(
								'type'  => 'checkbox',
								'label' => __( 'Show the lighter copies', 'openplug-images' ),
								'text'  => __( 'Give visitors the lighter copies', 'openplug-images' ),
								'help'  => __( 'Off, everybody gets the originals, and the copies stay ready.', 'openplug-images' ),
							),
							'everywhere' => array(
								'type'  => 'checkbox',
								'label' => __( 'In the whole page', 'openplug-images' ),
								'text'  => __( 'Also in banners, sliders, backgrounds and whatever the theme and page builders print', 'openplug-images' ),
								'help'  => __( 'Nothing changes in your pages: only what is sent to visitors. If a banner looks wrong, turn this off: the photos in your texts stay light.', 'openplug-images' ),
								'when'  => array( 'show' => array( 1 ) ),
							),
							'fit'        => array(
								'type'  => 'checkbox',
								'label' => __( 'Right size for each screen', 'openplug-images' ),
								'text'  => __( 'Where a page has only the largest photo, let phones take a smaller one', 'openplug-images' ),
								'help'  => __( 'WordPress does it for the photos in your texts. This does it for those that themes and page builders print at full size.', 'openplug-images' ),
								'when'  => array(
									'show'       => array( 1 ),
									'everywhere' => array( 1 ),
								),
							),
						),
					),
					array(
						'id'     => 'new',
						'title'  => __( 'New uploads', 'openplug-images' ),
						'text'   => __( 'What happens when you add a picture to the library.', 'openplug-images' ),
						'fields' => array(
							'auto'    => array(
								'type'  => 'checkbox',
								'label' => __( 'Make it lighter by itself', 'openplug-images' ),
								'text'  => __( 'Make the lighter copy after each upload', 'openplug-images' ),
							),
							'maximum' => array(
								'type'  => 'number',
								'label' => __( 'Longest side', 'openplug-images' ),
								'after' => __( 'pixels', 'openplug-images' ),
								'min'   => 0,
								'max'   => 10000,
								'help'  => __( 'Larger photos are made smaller on arrival, and WordPress keeps the file you uploaded. No screen needs more than 2560. 0: never make them smaller.', 'openplug-images' ),
							),
						),
					),
				),
			),
		),
	);
	if ( $found ) {
		$page['tabs']['settings']['sections'][] = array(
			'id'     => 'folders',
			'title'  => __( 'Outside the Media Library', 'openplug-images' ),
			'text'   => __( 'Pictures of the theme, and those that galleries keep in folders of their own.', 'openplug-images' ),
			'fields' => array(
				'folders' => array(
					'local'   => true, // Not for another site.
					'type'    => 'checks',
					'label'   => __( 'Make lighter also', 'openplug-images' ),
					'options' => $found,
					'help'    => __( 'Nothing is written in these folders: the copies go in one of their own, among the uploads. New pictures are found once a day. They are shown when "In the whole page" is on.', 'openplug-images' ),
				),
			),
		);
	}
	if ( count( $formats ) > 1 ) {
		$page['tabs']['settings']['sections'][] = array(
			'id'     => 'advanced',
			'title'  => __( 'Advanced', 'openplug-images' ),
			'text'   => __( 'The kind of file of the copies.', 'openplug-images' ),
			'closed' => true,
			'fields' => array(
				'format' => format_field( $formats ),
			),
		);
	}
	return $page;
}

/**
 * The choice of the quality, for the settings and the first step.
 *
 * @return array
 */
function level_field() {
	return array(
		'type'        => 'cards',
		'label'       => __( 'How light', 'openplug-images' ),
		'recommended' => 'balanced',
		'options'     => array(
			'light'    => array( __( 'Lightest', 'openplug-images' ), __( 'The smallest files. In skies and soft shades you may notice it.', 'openplug-images' ) ),
			'balanced' => array( __( 'Balanced', 'openplug-images' ), __( 'Much lighter, and it looks the same.', 'openplug-images' ) ),
			'best'     => array( __( 'Best quality', 'openplug-images' ), __( 'For photographers and artists: a little lighter, with every detail.', 'openplug-images' ) ),
			'custom'   => array( __( 'My own numbers', 'openplug-images' ), __( 'If you know the quality you want.', 'openplug-images' ) ),
		),
	);
}

/**
 * The choice of the format.
 *
 * @param string[] $formats Formats this server can write.
 * @return array
 */
function format_field( array $formats ) {
	return array(
		'type'        => 'radio',
		'label'       => __( 'Format', 'openplug-images' ),
		'recommended' => 'both',
		'options'     => array_intersect_key(
			array(
				'both' => array( __( 'WebP and AVIF', 'openplug-images' ), __( 'Each browser gets the lightest it can open. It takes twice the time and the room, once.', 'openplug-images' ) ),
				'webp' => array( __( 'Only WebP', 'openplug-images' ), __( 'Light, quick to make, and every current browser shows it.', 'openplug-images' ) ),
				'avif' => array( __( 'Only AVIF', 'openplug-images' ), __( 'Browsers from before 2023 get the originals, and backgrounds stay as they are.', 'openplug-images' ) ),
			),
			$formats + array( 'both' => 1 )
		),
	);
}

/**
 * How the plugin is, in few words, for Home.
 *
 * @return array
 */
function overview() {
	$problems = problems();
	$totals   = totals();
	$now      = progress();
	$state    = 'good';
	$title    = __( 'Every picture is lighter', 'openplug-images' );
	$todo     = $problems;
	if ( $problems ) {
		$state = $problems[0]['state'];
		$title = $problems[0]['title'];
	} elseif ( ! $totals['all'] ) {
		$state = 'off';
		$title = __( 'No pictures yet', 'openplug-images' );
	} elseif ( '' !== $now['id'] ) {
		$state = 'paused' === $now['state'] ? 'warning' : 'good';
		$title = 'paused' === $now['state'] ? __( 'The work is paused', 'openplug-images' ) : $now['text'];
	} elseif ( ! settings()->get( 'show' ) ) {
		$state = 'warning';
		$title = __( 'The lighter copies are not shown', 'openplug-images' );
	} elseif ( $totals['waiting'] && ! planned() ) {
		$state = 'warning';
		/* translators: %s: number of pictures. */
		$title  = sprintf( _n( '%s picture can be lighter', '%s pictures can be lighter', $totals['waiting'], 'openplug-images' ), number_format_i18n( $totals['waiting'] ) );
		$todo[] = array(
			'state'  => 'warning',
			'title'  => $title,
			'text'   => __( 'Until then visitors download the original ones.', 'openplug-images' ),
			'url'    => act_url( 'start' ),
			'button' => __( 'Make them lighter', 'openplug-images' ),
		);
	}
	return array(
		'state'  => $state,
		'title'  => $title,
		'number' => $totals['saved'] > 0 ? weight( $totals['saved'] ) : '',
		'label'  => __( 'less to download', 'openplug-images' ),
		'todo'   => $todo,
	);
}

/**
 * A button that does something and comes back.
 *
 * @param string $act   See acts().
 * @param string $words Its words.
 * @param bool   $main  Whether it is the main one.
 */
function print_button( $act, $words, $main = true ) {
	printf( '<a class="button%s" href="%s">%s</a>', $main ? ' button-primary' : '', esc_url( act_url( $act ) ), esc_html( $words ) );
}

/**
 * Prints how the pictures are and what there is to do.
 */
function render_library() {
	if ( ! formats() ) {
		render_unable();
		return;
	}
	$totals   = totals();
	$now      = progress();
	$problems = problems();
	$facts    = array();
	if ( $totals['all'] ) {
		/* translators: 1: pictures done, 2: all pictures. */
		$facts[ __( 'Done', 'openplug-images' ) ] = sprintf( __( '%1$s of %2$s', 'openplug-images' ), number_format_i18n( max( 0, $totals['all'] - $totals['waiting'] - $totals['kept'] ) ), number_format_i18n( $totals['all'] - $totals['kept'] ) );
		if ( $totals['before'] ) {
			$facts[ __( 'Before', 'openplug-images' ) ] = weight( $totals['before'] );
			$facts[ __( 'Now', 'openplug-images' ) ]    = weight( max( 0, $totals['before'] - $totals['saved'] ) );
			/* translators: %s: percentage, such as 62. */
			$facts[ __( 'Lighter by', 'openplug-images' ) ] = sprintf( __( '%s%%', 'openplug-images' ), number_format_i18n( round( 100 * $totals['saved'] / $totals['before'] ) ) );
		}
		if ( $totals['kept'] ) {
			$facts[ __( 'Original by choice', 'openplug-images' ) ] = number_format_i18n( $totals['kept'] );
		}
	}
	if ( $totals['outside'] ) {
		/* translators: 1: pictures done, 2: all pictures. */
		$facts[ __( 'Outside the library', 'openplug-images' ) ] = sprintf( __( '%1$s of %2$s', 'openplug-images' ), number_format_i18n( $totals['outside'] - $totals['outside_left'] ), number_format_i18n( $totals['outside'] ) );
	}

	if ( '' !== $now['id'] ) {
		render_work( $now, $facts );
	} elseif ( $problems ) {
		$first = array_shift( $problems );
		settings()->status(
			$first['state'],
			$first['title'],
			esc_html( $first['text'] ),
			$facts,
			function () use ( $first ) {
				printf( '<a class="button button-primary" href="%s">%s</a>', esc_url( $first['url'] ), esc_html( $first['button'] ) );
			}
		);
	} else {
		render_state( $totals, $facts );
	}
	settings()->todo( array_merge( '' !== $now['id'] ? $problems : array(), suggestions( $totals, $now ) ) );
	render_without();
	render_shrink( $now );
	render_back( $totals );
	printf( '<div hidden data-openplug-images="%s"></div>', esc_attr( wp_json_encode( work_data( $now ) ) ) );
}

/**
 * Prints what to ask to the hosting, when this server can't write any lighter format.
 */
function render_unable() {
	settings()->status( 'bad', __( 'This server can\'t make lighter pictures', 'openplug-images' ), esc_html__( 'Its PHP has no tool that writes WebP. It costs your hosting a minute to turn it on: send them the words below. Until then nothing changes on your site.', 'openplug-images' ) );
	settings()->open_panel( __( 'What to write to your hosting', 'openplug-images' ) );
	echo '<div class="openplug-body"><p>';
	/* translators: 1: address of the site, 2: version of PHP. */
	settings()->copy( sprintf( __( 'Hello, my site %1$s needs the GD or Imagick extension of PHP with WebP support, and AVIF if you have it. It runs PHP %2$s. Can you turn it on? Thank you.', 'openplug-images' ), home_url(), PHP_VERSION ), __( 'Copy the message', 'openplug-images' ) );
	echo '</p></div>';
	settings()->close_panel();
}

/**
 * Prints the work being done, with how far it is.
 *
 * @param array $now   See progress().
 * @param array $facts Facts about the library.
 */
function render_work( array $now, array $facts ) {
	$titles = array(
		'make'    => __( 'Your pictures are getting lighter', 'openplug-images' ),
		'remove'  => __( 'The lighter copies are being deleted', 'openplug-images' ),
		'shrink'  => __( 'Looking for giant photos, and making them smaller', 'openplug-images' ),
		'restore' => __( 'The large photos are going back in their place', 'openplug-images' ),
	);
	$paused = 'paused' === $now['state'];
	$title  = isset( $titles[ $now['kind'] ] ) ? $titles[ $now['kind'] ] : $titles['make'];
	if ( $paused ) {
		$title = 'disk' === $now['why'] ? __( 'There is no room left on the disk', 'openplug-images' ) : __( 'The work is paused', 'openplug-images' );
	}
	settings()->status(
		$paused ? ( 'disk' === $now['why'] ? 'bad' : 'warning' ) : 'good',
		$title,
		( 'disk' === $now['why'] ? esc_html__( 'Free some room, or ask your hosting for more, then go on from here.', 'openplug-images' ) . ' ' : '' ) . '<span data-openplug-note>' . esc_html( $now['note'] ) . '</span>',
		$facts,
		function () use ( $paused ) {
			$paused ? print_button( 'resume', __( 'Go on', 'openplug-images' ) ) : print_button( 'pause', __( 'Pause', 'openplug-images' ), false );
		}
	);
	echo '<section class="card openplug-panel openplug-images-work"><div class="openplug-body"><p><progress max="100" value="' . esc_attr( $now['percent'] ) . '" aria-label="' . esc_attr( $title ) . '"></progress></p><p role="status">' . esc_html( $now['text'] ) . '</p></div></section>';
}

/**
 * Prints how the library is, when no work is going on.
 *
 * @param int[] $totals See totals().
 * @param array $facts  Facts about the library.
 */
function render_state( array $totals, array $facts ) {
	$action  = null;
	$planned = planned();
	if ( ! $totals['all'] ) {
		$state = 'off';
		$title = __( 'No pictures yet', 'openplug-images' );
		$text  = __( 'Add photos to the Media Library as you always do: their lighter copies are made by themselves.', 'openplug-images' );
	} elseif ( ! settings()->get( 'show' ) ) {
		$state  = 'warning';
		$title  = __( 'Visitors still get the original pictures', 'openplug-images' );
		$text   = __( 'The lighter copies are there, but the settings say not to show them.', 'openplug-images' );
		$action = function () {
			print_button( 'show', __( 'Show the lighter copies', 'openplug-images' ) );
		};
	} elseif ( $planned ) {
		$state = 'good';
		/* translators: %s: number of pictures. */
		$title = sprintf( _n( '%s new picture is getting lighter', '%s new pictures are getting lighter', $planned, 'openplug-images' ), number_format_i18n( $planned ) );
		$text  = progress()['note'];
		if ( paused() ) {
			$state = 'warning';
			/* translators: %s: number of pictures. */
			$title  = sprintf( _n( '%s picture waits, because the work is paused', '%s pictures wait, because the work is paused', $planned, 'openplug-images' ), number_format_i18n( $planned ) );
			$text   = __( 'You paused it. Until it goes on, visitors get the original of the new pictures.', 'openplug-images' );
			$action = function () {
				print_button( 'resume', __( 'Go on', 'openplug-images' ) );
			};
		}
	} elseif ( $totals['waiting'] + ( settings()->get( 'auto' ) ? 0 : $totals['outside_left'] ) ) {
		$state = 'warning';
		$left  = $totals['waiting'] + $totals['outside_left'];
		/* translators: %s: number of pictures. */
		$title  = sprintf( _n( '%s picture can be lighter', '%s pictures can be lighter', $left, 'openplug-images' ), number_format_i18n( $left ) );
		$text   = __( 'Until then visitors download the original ones. It goes on in the background, and you can pause it when you like.', 'openplug-images' );
		$action = function () {
			print_button( 'start', __( 'Make them lighter', 'openplug-images' ) );
		};
	} elseif ( $totals['failed'] ) {
		$state = 'warning';
		/* translators: %s: number of pictures. */
		$title = sprintf( _n( '%s picture needs a look', '%s pictures need a look', $totals['failed'], 'openplug-images' ), number_format_i18n( $totals['failed'] ) );
		$text  = __( 'All the others are done. Below, one by one, it says what happened and what you can do.', 'openplug-images' );
	} else {
		$state = 'good';
		$title = __( 'Every picture is lighter', 'openplug-images' );
		$text  = settings()->get( 'auto' ) ? __( 'New ones are done by themselves after the upload. There is nothing to do here.', 'openplug-images' ) : __( 'New ones wait here until you ask, as the settings say.', 'openplug-images' );
	}
	settings()->status( $state, $title, esc_html( $text ), $facts, $action );
}

/**
 * What could be better, and is not a problem.
 *
 * @param int[] $totals See totals().
 * @param array $now    See progress().
 * @return array[] As Settings::todo() wants them.
 */
function suggestions( array $totals, array $now ) {
	$found = array();
	if ( ! settings()->get( 'everywhere' ) && $totals['before'] && is_shown() ) {
		$found[] = array(
			'state'  => 'off',
			'title'  => __( 'Banners, sliders and backgrounds can be lighter too', 'openplug-images' ),
			'text'   => __( 'New in this version: the lighter copies in the whole page, the right size for each screen, and AVIF for the browsers that know it. Your pages are not changed, and in the settings you can go back.', 'openplug-images' ),
			'url'    => act_url( 'wide' ),
			'button' => __( 'Turn it on', 'openplug-images' ),
		);
	}
	if ( '' === $now['id'] && ! $totals['waiting'] ) {
		$other = other_quality() + outside_waiting( true );
		if ( $other ) {
			$found[] = array(
				'state'  => 'off',
				/* translators: %s: number of pictures. */
				'title'  => sprintf( _n( '%s picture has the quality you chose before', '%s pictures have the quality you chose before', $other, 'openplug-images' ), number_format_i18n( $other ) ),
				'text'   => __( 'The new quality is for the next ones. These can have it too: until they are done, visitors get the copies there are now.', 'openplug-images' ),
				'url'    => act_url( 'again' ),
				'button' => __( 'Make them again', 'openplug-images' ),
			);
		}
	}
	return $found;
}

/**
 * Prints the pictures without a lighter copy, and why.
 */
function render_without() {
	global $wpdb;
	$like = '%' . $wpdb->esc_like( '"failed";a:0:' ) . '%';
	$none = '%' . $wpdb->esc_like( '"files";a:0:' ) . '%';
	$both = $wpdb->esc_like( '"avif";a:' );
	// phpcs:disable WordPress.DB
	$where = $wpdb->prepare( "FROM {$wpdb->postmeta} WHERE meta_key = %s AND ( meta_value NOT LIKE %s OR ( meta_value LIKE %s AND ( meta_value LIKE %s OR meta_value NOT LIKE %s ) ) )", META, $like, $none, "%{$both}0:%", "%$both%" );
	$count = (int) $wpdb->get_var( "SELECT COUNT(*) $where" );
	$others = $wpdb->get_results( 'SELECT path, why FROM ' . table() . " WHERE kind = 'f' AND why IN ('damaged', 'memory', 'write', 'stopped') LIMIT 20" );
	if ( ! $count && ! $others ) {
		return;
	}
	// Those that went wrong first.
	$ids = $wpdb->get_col( "SELECT post_id $where " . $wpdb->prepare( 'ORDER BY meta_value LIKE %s, meta_id DESC LIMIT 20', $like ) );
	// phpcs:enable
	_prime_post_caches( $ids, false, true );
	$failed = totals()['failed'] + count( $others );
	settings()->open_panel( __( 'Pictures without a lighter copy, and why', 'openplug-images' ), $failed ? '' : __( 'Nothing is wrong: for these the original is the best there is.', 'openplug-images' ), ! $failed );
	echo '<div class="openplug-body"><ul class="openplug-images-list">';
	foreach ( $ids as $id ) {
		if ( ! current_user_can( 'edit_post', $id ) ) {
			continue;
		}
		printf(
			'<li>%s<div><a href="%s"><strong>%s</strong></a>%s</div></li>',
			wp_get_attachment_image( (int) $id, array( 60, 60 ), true, array( 'alt' => '' ) ),
			esc_url( (string) get_edit_post_link( $id ) ),
			esc_html( wp_basename( (string) get_attached_file( $id ) ) ),
			box( (int) $id ) // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped by box().
		);
	}
	foreach ( $others as $other ) {
		printf( '<li><div><strong>%s</strong><p>%s</p></div></li>', esc_html( substr( $other->path, 2 ) ), esc_html( reason( $other->why ) ) );
	}
	echo '</ul>';
	if ( $count > 20 ) {
		/* translators: %s: number of pictures. */
		echo '<p>' . esc_html( sprintf( _n( 'And %s more. In the Media Library, seen as a list, the column "Lighter copy" says it for each one.', 'And %s more. In the Media Library, seen as a list, the column "Lighter copy" says it for each one.', $count - 20, 'openplug-images' ), number_format_i18n( $count - 20 ) ) ) . '</p>';
	}
	echo '</div>';
	settings()->close_panel( ! $failed );
}

/**
 * Prints what there is to do about the giant photos of before.
 *
 * @param array $now See progress().
 */
function render_shrink( array $now ) {
	list( $kept, $until ) = originals();

	$job  = job();
	$last = $job && 'shrink' === $job['kind'] && $job['finished'] > time() - DAY_IN_SECONDS;
	/* translators: %s: number of pixels. */
	settings()->open_panel( __( 'Make old giant photos smaller', 'openplug-images' ), sprintf( __( 'Photos uploaded before, larger than %s pixels: no screen needs them, and they fill the disk. Nothing happens until you ask.', 'openplug-images' ), number_format_i18n( shrink_limit() ) ), ! $last );
	echo '<div class="openplug-body">';
	if ( $last ) {
		echo '<p role="status"><strong>' . esc_html(
			$job['changed']
				/* translators: 1: number of photos, 2: weight, such as 310 MB. */
				? sprintf( _n( 'Done: %1$s photo is smaller, %2$s less.', 'Done: %1$s photos are smaller, %2$s less.', $job['changed'], 'openplug-images' ), number_format_i18n( $job['changed'] ), weight( $job['freed'] ) )
				: __( 'Done: there was no giant photo to make smaller.', 'openplug-images' )
		) . '</strong></p>';
	}
	if ( $kept ) {
		/* translators: 1: number of photos, 2: date. */
		echo '<p>' . esc_html( sprintf( _n( 'The file you uploaded is kept for %1$s photo until %2$s, then it is deleted to free the disk.', 'The files you uploaded are kept for %1$s photos: they are deleted from %2$s on, to free the disk.', $kept, 'openplug-images' ), number_format_i18n( $kept ), wp_date( (string) get_option( 'date_format' ), $until ) ) ) . '</p>';
	} elseif ( ! $last ) {
		echo '<p>' . esc_html__( 'They keep their place, their address, and the author and rights written in them. The files you uploaded are kept for 30 days, and until then you can put them back.', 'openplug-images' ) . '</p>';
	}
	echo '<p>' . esc_html__( 'Don\'t do it if your site sells large photos or gives them to print.', 'openplug-images' ) . '</p>';
	if ( '' !== $now['id'] ) {
		echo '<p>' . esc_html__( 'You can start when the work above is finished.', 'openplug-images' ) . '</p></div>';
		settings()->close_panel( ! $last );
		return;
	}
	echo '<div class="openplug-images-buttons">';
	/* translators: %s: number of pixels. */
	print_form( 'shrink', __( 'Make them smaller', 'openplug-images' ), sprintf( __( 'Make the photos larger than %s pixels smaller? The files you uploaded are kept for 30 days, then deleted. Before going on, it is wise to have a backup.', 'openplug-images' ), number_format_i18n( shrink_limit() ) ), __( 'Make them smaller', 'openplug-images' ) );
	if ( $kept ) {
		print_form( 'large', __( 'Put the large ones back', 'openplug-images' ), __( 'Put back the files you uploaded? The site goes back to the large photos, and their lighter copies are made again.', 'openplug-images' ), __( 'Put them back', 'openplug-images' ) );
		print_form( 'forget', __( 'Delete the large ones now', 'openplug-images' ), __( 'Delete the large files now, without waiting? They can\'t be put back any more. The smaller photos stay.', 'openplug-images' ), __( 'Delete them', 'openplug-images' ) );
	}
	echo '</div></div>';
	settings()->close_panel( ! $last );
}

/**
 * A button that asks before doing something.
 *
 * @param string $act      See acts().
 * @param string $words    Its words.
 * @param string $question What it asks.
 * @param string $yes      The answer that goes on.
 */
function print_form( $act, $words, $question, $yes ) {
	settings()->open_form( 'openplug_images_' . $act );
	printf( '<button type="submit" class="button" data-openplug-confirm="%s" data-openplug-yes="%s">%s</button></form>', esc_attr( $question ), esc_attr( $yes ), esc_html( $words ) );
}

/**
 * Prints the way back to the original pictures.
 *
 * @param int[] $totals See totals().
 */
function render_back( array $totals ) {
	if ( $totals['all'] <= $totals['waiting'] + $totals['kept'] && ! $totals['before'] ) {
		return;
	}
	settings()->open_panel( __( 'Go back to the original pictures', 'openplug-images' ), __( 'Deletes all the lighter copies. The originals are still there, as you uploaded them.', 'openplug-images' ), true );
	echo '<div class="openplug-body"><p>' . esc_html__( 'If you only want to compare, you don\'t have to delete anything: in the settings you can stop showing them.', 'openplug-images' ) . '</p>';
	print_form( 'remove', __( 'Delete the lighter copies', 'openplug-images' ), __( 'Delete all the lighter copies? Visitors go back to the original pictures. To have the copies again they must be made from the start.', 'openplug-images' ), __( 'Delete the copies', 'openplug-images' ) );
	echo '</div>';
	settings()->close_panel( true );
}

/**
 * What the script of the page needs.
 *
 * @param array $now See progress().
 * @return array
 */
function work_data( array $now ) {
	return array(
		'url'     => admin_url( 'admin-ajax.php' ),
		'nonce'   => wp_create_nonce( 'openplug_images_work' ),
		'id'      => $now['id'],
		'state'   => $now['state'],
		'works'   => in_array( $now['background'], array( 'no', 'slow' ), true ),
		'back'    => settings()->url( 'library' ),
		'probe'   => probe_url(),
		'blocked' => (bool) settings()->get( '_blocked' ),
		'lost'    => __( 'The server does not answer. Nothing is lost: reload the page to see how it is.', 'openplug-images' ),
	);
}

/**
 * Address of a copy, to see if the server hands it out.
 *
 * @return string Empty if there is none.
 */
function probe_url() {
	global $wpdb;
	if ( ! settings()->get( 'show' ) ) {
		return '';
	}
	// phpcs:ignore WordPress.DB
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id DESC LIMIT 10", META ) ) as $id ) {
		$copies = copies( (int) $id );
		$file   = (string) get_attached_file( $id );
		$name   = $copies && $copies['files'] ? end( $copies['files'] ) : '';
		$kind   = $copies ? kinds( $copies['format'] )[0] : '';
		if ( '' !== $name && ! wp_is_stream( $file ) && is_file( dirname( $file ) . "/$name.$kind" ) ) {
			return dirname( (string) wp_get_attachment_url( $id ) ) . '/' . rawurlencode( $name ) . '.' . $kind;
		}
	}
	return '';
}

/**
 * Says how far the work is. Where nobody else does it, does some of it too.
 */
function ajax_state() {
	check_ajax_referer( 'openplug_images_work' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( null, 403 );
	}
	if ( ! empty( $_POST['work'] ) && ! paused() ) {
		work( min( 8, turn_seconds() ) );
	}
	$now          = progress();
	$now['works'] = in_array( $now['background'], array( 'no', 'slow' ), true );
	wp_send_json_success( $now );
}

/**
 * Takes note of whether the server hands out the copies: a browser asked for one.
 */
function ajax_probe() {
	check_ajax_referer( 'openplug_images_work' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( null, 403 );
	}
	$blocked = empty( $_POST['good'] );
	if ( (bool) settings()->get( '_blocked' ) !== $blocked ) {
		settings()->update( array( '_blocked' => $blocked ? 1 : 0 ) );
	}
	wp_send_json_success();
}

/**
 * Does what a button of the page asks, and comes back.
 */
function handle_act() {
	$act = str_replace( 'admin_post_openplug_images_', '', (string) current_action() );
	settings()->verify( 'openplug_images_' . $act );
	$answer = (array) call_user_func( acts()[ $act ] );
	if ( in_array( $act, array( 'start', 'again', 'remove', 'shrink', 'large', 'forget' ), true ) ) {
		History::way();
	}
	settings()->finish( 'library', $answer[0], isset( $answer[1] ) ? $answer[1] : 'success' );
}

/**
 * Starts the work on the library.
 *
 * @return string|string[]
 */
function act_start() {
	return start_job() ? '' : array( __( 'There is nothing to do: every picture is done.', 'openplug-images' ), 'info' );
}

/**
 * Makes the copies again with the quality of now.
 *
 * @return string|string[]
 */
function act_again() {
	return start_job( 'make', true ) ? '' : array( __( 'There is nothing to do: every picture has this quality.', 'openplug-images' ), 'info' );
}

/**
 * Stops for a while.
 *
 * @return string
 */
function act_pause() {
	pause();
	return '';
}

/**
 * Goes on after a pause.
 *
 * @return string
 */
function act_resume() {
	resume();
	return '';
}

/**
 * Shows the copies to visitors.
 *
 * @return string
 */
function act_show() {
	settings()->update( array( 'show' => 1 ) );
	return __( 'Done: visitors get the lighter copies.', 'openplug-images' );
}

/**
 * For who comes from an older version: the copies in the whole page, in both formats.
 *
 * @return string
 */
function act_wide() {
	settings()->update(
		array(
			'everywhere' => 1,
			'fit'        => 1,
			'format'     => 'both',
		)
	);
	return start_job() ? __( 'Done. The AVIF copies are on their way: until they are ready, visitors get the WebP ones.', 'openplug-images' ) : __( 'Done: the whole page is lighter.', 'openplug-images' );
}

/**
 * Deletes all the copies.
 *
 * @return string|string[]
 */
function act_remove() {
	$outside = totals()['outside'];
	if ( settings()->get( 'folders' ) ) {
		settings()->update( array( 'folders' => array() ) ); // Or they would be made again tomorrow.
	}
	return start_job( 'remove' ) || $outside ? '' : array( __( 'There were no copies to delete.', 'openplug-images' ), 'info' );
}

/**
 * Makes the giant photos smaller.
 *
 * @return string|string[]
 */
function act_shrink() {
	if ( is_open( job() ) ) {
		return array( __( 'Another work is going on. Start this one when it is finished.', 'openplug-images' ), 'warning' );
	}
	return start_job( 'shrink' ) ? '' : array( __( 'There are no photos in the library.', 'openplug-images' ), 'info' );
}

/**
 * Puts the large photos back.
 *
 * @return string|string[]
 */
function act_large() {
	if ( is_open( job() ) ) {
		return array( __( 'Another work is going on. Start this one when it is finished.', 'openplug-images' ), 'warning' );
	}
	return start_job( 'restore' ) ? '' : array( __( 'There are no large photos to put back: their 30 days are over.', 'openplug-images' ), 'info' );
}

/**
 * Deletes the large photos without waiting for the 30 days.
 *
 * @return string
 */
function act_forget() {
	global $wpdb;
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => 1 ), array( 'meta_key' => UNTIL ) ); // phpcs:ignore WordPress.DB
	wp_cache_flush();
	expire( 15 );
	return originals()[0] ? __( 'They are being deleted: the last ones go within a day.', 'openplug-images' ) : __( 'Done: the large files are deleted.', 'openplug-images' );
}
