/**
 * Backup codes: to a file, or on paper. On a phone, the link that opens the app comes first.
 */
( () => {
	document.querySelectorAll( '[data-openplug-download]' ).forEach( ( button ) => button.addEventListener( 'click', () => {
		const link = document.createElement( 'a' );
		link.href = URL.createObjectURL( new Blob( [ button.dataset.openplugDownload ], { type: 'text/plain' } ) );
		link.download = button.dataset.openplugName;
		link.click();
		setTimeout( () => URL.revokeObjectURL( link.href ), 1000 );
	} ) );
	document.querySelectorAll( '[data-openplug-print]' ).forEach( ( button ) => button.addEventListener( 'click', () => window.print() ) );
} )();
