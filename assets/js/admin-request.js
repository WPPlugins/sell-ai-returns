( function () {
	'use strict';

	// Confirm before any delete link / button marked with .sellai-returns-delete-link
	document.addEventListener( 'click', function ( e ) {
		var el = e.target.closest( '.sellai-returns-delete-link' );
		if ( ! el ) return;

		var message = el.dataset.confirm || 'Czy na pewno?';
		if ( ! window.confirm( message ) ) {
			e.preventDefault();
		}
	} );
} )();
