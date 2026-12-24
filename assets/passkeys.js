/**
 * Fingerprint or face: between the page and the device of the person. Loaded only when PASSKEYS is true.
 */
( () => {
	const data = window.openplugKeys;
	const login = document.querySelector( '[data-openplug-key-login]' );
	const add = document.querySelector( '[data-openplug-key-new]' );
	if ( ! window.PublicKeyCredential || ! navigator.credentials || ! data ) {
		return;
	}
	const toText = ( buffer ) => btoa( String.fromCharCode( ...new Uint8Array( buffer ) ) ).replace( /\+/g, '-' ).replace( /\//g, '_' ).replace( /=+$/, '' );
	const toBytes = ( text ) => Uint8Array.from( atob( text.replace( /-/g, '+' ).replace( /_/g, '/' ) ), ( letter ) => letter.charCodeAt( 0 ) );

	const send = async ( action, values ) => {
		let answer;
		try {
			const response = await fetch( data.url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( { action, _ajax_nonce: data.nonce, ...values } ) } );
			answer = await response.json();
		} catch ( error ) {
			throw new Error( data.failed );
		}
		if ( ! answer || ! answer.success ) {
			throw new Error( typeof answer?.data === 'string' ? answer.data : data.failed );
		}
		return answer.data;
	};
	// The device says only that it did not work, for the good of the person.
	const device = async ( job ) => {
		let result;
		try {
			result = await job();
		} catch ( error ) {
			throw new Error( data.cancel );
		}
		if ( ! result ) {
			throw new Error( data.cancel );
		}
		return result;
	};
	const run = async ( button, note, job ) => {
		button.disabled = true;
		note.textContent = '';
		try {
			await job();
		} catch ( error ) {
			note.textContent = error.message;
			button.disabled = false;
		}
	};

	if ( login ) {
		login.hidden = false;
		const button = login.querySelector( 'button' );
		button.addEventListener( 'click', () => run( button, login.querySelector( '[role="alert"]' ), async () => {
			const asked = await send( 'openplug_guard_key_ask', {} );
			const key = await device( () => navigator.credentials.get( { publicKey: { ...asked, challenge: toBytes( asked.challenge ) } } ) );
			const form = document.getElementById( 'loginform' );
			const answer = await send( 'openplug_guard_key_login', {
				id: toText( key.rawId ),
				client: toText( key.response.clientDataJSON ),
				authenticator: toText( key.response.authenticatorData ),
				signature: toText( key.response.signature ),
				user: key.response.userHandle ? toText( key.response.userHandle ) : '',
				remember: form?.elements.rememberme?.checked ? '1' : '',
				to: form?.elements.redirect_to?.value || '',
			} );
			window.location.assign( answer.to );
		} ) );
	}

	if ( add ) {
		add.hidden = false;
		add.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			run( add.querySelector( '[type="submit"]' ), add.querySelector( '[role="alert"]' ), async () => {
				const asked = await send( 'openplug_guard_key_new', Object.fromEntries( new FormData( add ) ) );
				const key = await device( () => navigator.credentials.create( { publicKey: {
					...asked,
					challenge: toBytes( asked.challenge ),
					user: { ...asked.user, id: toBytes( asked.user.id ) },
					excludeCredentials: asked.excludeCredentials.map( ( id ) => ( { type: 'public-key', id: toBytes( id ) } ) ),
				} } ) );
				await send( 'openplug_guard_key_save', { client: toText( key.response.clientDataJSON ), object: toText( key.response.attestationObject ) } );
				window.location.assign( data.back );
			} );
		} );
	}
} )();
