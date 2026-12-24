<?php
/**
 * What comes here from other plugins. The page that does it is in move.php.
 *
 * @package OpenPlug\Images
 */

namespace OpenPlug\Images;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins that make pictures lighter.
 *
 * @return array[] See sdk/INTERFACE.md.
 */
function moves() {
	return Move::same(
		array(
			'Imagify' => array( 'imagify/imagify.php' ),
			'ShortPixel' => array( 'shortpixel-image-optimiser/wp-shortpixel.php' ),
			'EWWW Image Optimizer' => array( 'ewww-image-optimizer/ewww-image-optimizer.php' ),
			'Smush' => array( 'wp-smushit/wp-smush.php', 'wp-smush-pro/wp-smush.php' ),
			'WebP Express' => array( 'webp-express/webp-express.php' ),
			'Converter for Media' => array( 'webp-converter-for-media/webp-converter-for-media.php' ),
			'Optimole' => array( 'optimole-wp/optimole-wp.php' ),
			'TinyPNG' => array( 'tiny-compress-images/tiny-compress-images.php' ),
		),
		__( 'The pictures it made smaller stay as they are. Make the light copies here first, then turn it off.', 'openplug-images' )
	);
}
