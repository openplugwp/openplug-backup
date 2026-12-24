/**
 * Sends a backup in small pieces, so that the upload limit of the server does not matter.
 */
document.querySelectorAll( '[data-openplug-upload]' ).forEach( ( box ) => {
	const data = JSON.parse( box.dataset.openplugUpload );
	const input = box.querySelector( 'input[type="file"]' );
	const button = box.querySelector( 'button' );
	const bar = box.querySelector( 'progress' );
	const text = box.querySelector( '[role="status"]' );
	const wait = ( time ) => new Promise( ( done ) => setTimeout( done, time ) );
	let working = false;

	const stop = ( message ) => {
		working = false;
		text.textContent = message;
		bar.hidden = true;
		button.disabled = input.disabled = false;
	};

	const send = async ( file ) => {
		let offset = 0;
		let failures = 0;
		let size = data.size;
		while ( offset < file.size ) {
			const body = new FormData();
			body.append( 'action', 'openplug_backup_upload' );
			body.append( '_ajax_nonce', data.nonce );
			body.append( 'offset', offset );
			body.append( 'total', file.size );
			body.append( 'piece', file.slice( offset, offset + size ), 'piece' );
			let answer = null;
			try {
				const response = await fetch( data.url, { method: 'POST', credentials: 'same-origin', body } );
				if ( response.status === 413 && size > 50000 ) {
					size = Math.floor( size / 2 ); // The web server accepts less than PHP does.
					continue;
				}
				answer = await response.json();
			} catch ( error ) {
				// The connection dropped, or the server did not answer: the same piece again.
			}
			if ( answer && answer.success ) {
				failures = 0;
				offset = answer.data.received;
				bar.value = 100 * offset / file.size;
				if ( answer.data.go ) {
					working = false;
					window.location.href = answer.data.go;
					return;
				}
			} else if ( answer && answer.data && answer.data.message ) {
				stop( answer.data.message );
				return;
			} else if ( ++failures > 5 ) {
				stop( data.stopped );
				return;
			} else {
				await wait( 2000 * failures );
			}
		}
	};

	input.addEventListener( 'change', () => {
		button.disabled = ! input.files.length;
		text.textContent = '';
	} );
	button.addEventListener( 'click', () => {
		working = true;
		button.disabled = input.disabled = true;
		bar.hidden = false;
		bar.value = 0;
		text.textContent = data.sending;
		send( input.files[ 0 ] );
	} );
	window.addEventListener( 'beforeunload', ( event ) => {
		if ( working ) {
			event.preventDefault();
		}
	} );
} );
