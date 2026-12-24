/**
 * Fills the comparison with the photos of the site, and follows the quality chosen in the form.
 */
document.querySelectorAll( '[data-openplug-look]' ).forEach( ( box ) => {
	const data = JSON.parse( box.dataset.openplugLook );
	const stage = box.querySelector( '.openplug-images-stage' );
	const note = box.querySelector( '[role="status"]' );
	const choose = box.querySelector( '.openplug-images-choose' );
	const kept = new Map();
	let photo = data.ids[ 0 ];
	let wanted = { level: 'balanced' };
	let line = '50';
	let timer;

	const ask = ( id, choice ) => {
		const key = JSON.stringify( [ id, choice ] );
		if ( ! kept.has( key ) ) {
			const answer = fetch( data.url, {
				method: 'POST',
				credentials: 'same-origin',
				body: new URLSearchParams( { action: 'openplug_images_sample', _ajax_nonce: data.nonce, id, ...choice } ),
			} ).then( ( response ) => response.json() ).then( ( result ) => {
				if ( ! result.success ) {
					throw new Error();
				}
				return result.data;
			} );
			answer.catch( () => kept.delete( key ) ); // It can be tried again.
			kept.set( key, answer );
		}
		return kept.get( key );
	};

	const show = async () => {
		const now = JSON.stringify( [ photo, wanted ] );
		const same = () => now === JSON.stringify( [ photo, wanted ] );
		note.textContent = data.wait;
		note.hidden = false;
		box.classList.add( 'is-waiting' );
		try {
			const answer = await ask( photo, wanted );
			if ( ! same() ) {
				return;
			}
			const compare = window.openplugImagesCompare( answer );
			const slider = compare.querySelector( 'input' );
			slider.value = line; // The line stays where it was, to compare one quality with another.
			slider.dispatchEvent( new Event( 'input' ) );
			slider.addEventListener( 'input', () => ( line = slider.value ) );
			stage.replaceChildren( compare );
			note.hidden = true;
		} catch ( error ) {
			if ( ! same() ) {
				return;
			}
			stage.replaceChildren();
			note.textContent = data.failed;
		}
		box.classList.remove( 'is-waiting' );
	};

	if ( data.ids.length > 1 ) {
		data.ids.forEach( ( id, place ) => {
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'openplug-pill';
			button.textContent = data.photo.replace( '%s', place + 1 );
			button.setAttribute( 'aria-pressed', String( 0 === place ) );
			button.addEventListener( 'click', () => {
				choose.querySelectorAll( 'button' ).forEach( ( other ) => other.setAttribute( 'aria-pressed', String( other === button ) ) );
				photo = id;
				show();
			} );
			choose.append( button );
		} );
	}

	// The form says its values once at the start, and then at each change.
	document.addEventListener( 'openplug-change', ( event ) => {
		const level = event.detail.values( 'level' )[ 0 ];
		const choice = 'custom' === level ? { level, webp: event.detail.values( 'webp' )[ 0 ], avif: event.detail.values( 'avif' )[ 0 ] } : { level };
		if ( JSON.stringify( choice ) !== JSON.stringify( wanted ) ) {
			wanted = choice;
			clearTimeout( timer );
			timer = setTimeout( show, 'custom' === level ? 700 : 0 );
		}
	} );
	timer = setTimeout( show, 50 );
} );
