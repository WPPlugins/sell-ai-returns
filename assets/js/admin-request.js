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

// Refund panel: recompute amounts from quantities, total, complaint resolution.
( function () {
	'use strict';

	var form = document.querySelector( '.sellai-returns-refund-form' );
	if ( ! form ) return;

	var decimals = parseInt( form.dataset.decimals, 10 );
	if ( isNaN( decimals ) ) decimals = 2;

	function num( v ) {
		var n = parseFloat( String( v || '' ).replace( ',', '.' ) );
		return isNaN( n ) ? 0 : n;
	}

	function recalcTotal() {
		var total = 0;
		form.querySelectorAll( '.sellai-returns-refund-amount' ).forEach( function ( input ) {
			if ( ! input.disabled ) total += num( input.value );
		} );
		form.querySelectorAll( '.sellai-returns-refund-shipping' ).forEach( function ( row ) {
			var cb  = row.querySelector( '.sellai-returns-refund-ship-include' );
			var amt = row.querySelector( '.sellai-returns-refund-ship-amount' );
			if ( cb && cb.checked && ! cb.disabled && amt ) total += num( amt.value );
		} );
		var out = form.querySelector( '.sellai-returns-refund-total' );
		if ( out ) out.textContent = total.toFixed( decimals ) + ' ' + ( out.dataset.currency || '' );
	}

	form.addEventListener( 'input', function ( e ) {
		var qty = e.target.closest( '.sellai-returns-refund-qty' );
		if ( qty ) {
			var row    = qty.closest( '.sellai-returns-refund-line' );
			var amount = row && row.querySelector( '.sellai-returns-refund-amount' );
			if ( amount && ! amount.disabled ) {
				var value = Math.min( num( row.dataset.unit ) * num( qty.value ), num( row.dataset.max ) );
				amount.value = value.toFixed( decimals );
			}
		}
		recalcTotal();
	} );
	form.addEventListener( 'change', recalcTotal );

	// Complaints: repair/replacement → nothing to refund; price reduction → amount only.
	var resolution = form.querySelector( '.sellai-returns-refund-resolution' );
	if ( resolution ) {
		var applyResolution = function () {
			var val      = resolution.value;
			var noRefund = val === '' || val === 'repair' || val === 'replacement';
			var priceRed = val === 'price_reduction';
			var info     = form.querySelector( '.sellai-returns-refund-norefund' );
			if ( info ) info.style.display = ( val === 'repair' || val === 'replacement' ) ? '' : 'none';

			form.querySelectorAll( '.sellai-returns-refund-qty, .sellai-returns-refund-restock' ).forEach( function ( el ) {
				el.closest( 'td' ).style.opacity = ( noRefund || priceRed ) ? '.4' : '';
			} );
			form.querySelectorAll( '.sellai-returns-refund-table, button[type="submit"]' ).forEach( function ( el ) {
				el.style.opacity = noRefund ? '.4' : '';
				if ( el.tagName === 'BUTTON' ) el.disabled = noRefund;
			} );
		};
		resolution.addEventListener( 'change', applyResolution );
		applyResolution();
	}

	recalcTotal();
} )();
