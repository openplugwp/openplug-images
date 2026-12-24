/**
 * How far the work is, without reloading the page. Where the scheduled jobs don't run, the page asks for the work too.
 */
( () => {
	const box = document.querySelector( '[data-openplug-images]' );
	if ( ! box ) {
		return;
	}
	const data = JSON.parse( box.dataset.openplugImages );
	const ask = async ( action, more = {} ) => {
		const response = await fetch( data.url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( { action, _ajax_nonce: data.nonce, ...more } ) } );
		return response.json();
	};
	const text = document.querySelector( '.openplug-images-work [role="status"]' );
	const bar = document.querySelector( '.openplug-images-work progress' );
	const note = document.querySelector( '[data-openplug-note]' );
	let works = data.works;
	let failures = 0;

	const step = async () => {
		let wait = works ? 300 : 3000;
		try {
			const { success, data: now } = await ask( 'openplug_images_state', works ? { work: 1 } : {} );
			if ( ! success ) {
				throw new Error();
			}
			failures = 0;
			if ( now.id !== data.id || now.state !== data.state ) {
				window.location.href = data.back; // Finished, or paused from elsewhere: the page says how it is.
				return;
			}
			works = now.works;
			if ( bar ) {
				bar.value = now.percent;
				text.textContent = now.text;
				note.textContent = now.note;
			}
		} catch ( error ) {
			// A slow server may drop one answer: the next one goes on from the same point.
			failures++;
			wait = 3000 * failures;
			if ( failures > 6 ) {
				if ( text ) {
					text.textContent = data.lost;
				}
				return;
			}
		}
		setTimeout( step, wait );
	};
	if ( 'running' === data.state ) {
		setTimeout( step, works ? 0 : 1500 );
	}

	// Whether the server hands out the copies: asked to the server itself, as a visitor does.
	const probe = async () => {
		let good;
		try {
			const response = await fetch( `${ data.probe }?openplug=${ Date.now() }`, { cache: 'no-store', credentials: 'omit' } );
			const start = String.fromCharCode( ...new Uint8Array( await ( await response.blob() ).slice( 0, 12 ).arrayBuffer() ) );
			good = response.ok && ( start.startsWith( 'RIFF' ) || 'ftyp' === start.slice( 4, 8 ) );
		} catch ( error ) {
			return; // The pictures are on another domain, or the network is down: nothing can be said.
		}
		if ( good === data.blocked ) {
			const answer = await ask( 'openplug_images_probe', good ? { good: 1 } : {} );
			if ( answer.success ) {
				window.location.reload();
			}
		}
	};
	if ( data.probe ) {
		probe();
	}
} )();
