/**
 * Two pictures one over the other, with a line to drag. It is a slider, so the arrows of the keyboard move it too.
 */
( () => {
	const words = window.openplugCompare || {};
	const make = ( tag, options = {}, ...children ) => {
		const element = Object.assign( document.createElement( tag ), options );
		element.append( ...children );
		return element;
	};

	/**
	 * Builds the comparison: name, original and lighter (addresses), weights (two texts).
	 */
	const build = ( data ) => {
		const line = make( 'input', { type: 'range', min: 0, max: 100, value: 50 } );
		const lighter = make( 'img', { src: data.lighter, alt: '', className: 'openplug-compare-lighter' } );
		const original = make( 'img', { src: data.original, alt: '', className: 'openplug-compare-original' } );
		const pictures = make( 'div', { className: 'openplug-compare-pictures' }, lighter, original, make( 'span', { className: 'openplug-compare-line' } ), line );
		const note = make( 'p', { className: 'openplug-compare-note', hidden: true } );
		const box = make(
			'figure',
			{ className: 'openplug-compare' },
			pictures,
			make( 'figcaption', {}, make( 'span', {}, make( 'b', { textContent: words.original } ), ` ${ data.weights[ 0 ] }` ), make( 'span', {}, make( 'b', { textContent: words.lighter } ), ` ${ data.weights[ 1 ] }` ) ),
			note
		);
		line.setAttribute( 'aria-label', words.line.replace( '%s', () => data.name ) );
		const move = () => {
			box.style.setProperty( '--line', `${ line.value }%` );
			line.setAttribute( 'aria-valuetext', words.part.replace( '%s', line.value ) );
		};
		line.addEventListener( 'input', move );
		move();
		const tell = ( text ) => {
			note.textContent = text;
			note.hidden = false;
		};
		lighter.addEventListener( 'error', () => tell( words.browser ) );
		if ( data.note ) {
			tell( data.note );
		}
		return box;
	};
	window.openplugImagesCompare = build;

	// The button "Compare" of a picture opens it in a window.
	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-openplug-compare]' );
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		const data = JSON.parse( button.dataset.openplugCompare );
		const box = make( 'dialog', { className: 'openplug-images-window' }, build( data ), make( 'form', { method: 'dialog' }, make( 'button', { type: 'submit', className: 'button', textContent: words.close } ) ) );
		box.setAttribute( 'aria-label', data.name );
		box.addEventListener( 'close', () => {
			box.remove();
			button.focus();
		} );
		box.addEventListener( 'click', ( click ) => click.target === box && box.close() );
		// The window of the media library also listens to the keys.
		box.addEventListener( 'keydown', ( key ) => key.stopPropagation() );
		document.body.append( box );
		box.showModal();
	} );
} )();
