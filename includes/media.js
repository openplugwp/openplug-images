/**
 * The buttons of a picture, without leaving the page. Without this file they are links that do the same.
 */
( () => {
	const words = window.openplugImages;
	document.addEventListener( 'click', async ( event ) => {
		const button = event.target.closest( '[data-openplug-do]' );
		if ( ! button || event.metaKey || event.ctrlKey ) {
			return;
		}
		event.preventDefault();
		const box = button.closest( '[data-openplug-one]' );
		if ( box.classList.contains( 'is-busy' ) ) {
			return;
		}
		const status = box.querySelector( '[role="status"]' );
		const address = new URL( button.href );
		box.classList.add( 'is-busy' );
		status.textContent = words.busy;
		try {
			const response = await fetch( words.url, { method: 'POST', credentials: 'same-origin', body: address.searchParams } );
			const answer = await response.json();
			if ( ! answer.success ) {
				throw new Error();
			}
			const id = box.dataset.openplugOne;
			const model = window.wp?.media?.model?.Attachment?.all?.get( Number( id ) );
			if ( model ) {
				// The window of the media library keeps its own copy, and shows it when it is opened again.
				model.set( 'compat', { ...model.get( 'compat' ), item: answer.data.window }, { silent: true } );
			}
			document.querySelectorAll( `#post-${ id } .column-openplug_images` ).forEach( ( cell ) => ( cell.textContent = answer.data.column ) );
			const fresh = new DOMParser().parseFromString( answer.data.box, 'text/html' ).body.firstElementChild;
			box.replaceWith( fresh );
			( fresh.querySelector( `[data-openplug-do="${ button.dataset.openplugDo }"]` ) || fresh.querySelector( '.button' ) )?.focus();
		} catch ( error ) {
			box.classList.remove( 'is-busy' );
			status.textContent = words.failed;
		}
	} );
	document.addEventListener( 'keydown', ( event ) => {
		if ( ' ' === event.key && event.target.matches?.( '[data-openplug-do]' ) ) {
			event.preventDefault(); // They are links that act as buttons.
			event.target.click();
		}
	} );
} )();
