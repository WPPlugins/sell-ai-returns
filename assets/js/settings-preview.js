/**
 * Live previews on the Sell.AI Returns settings tabs (email, appearance, numbering).
 * Each block self-guards on element presence, so only the active tab runs.
 * Dynamic values are provided via wp_localize_script as window.sellaiReturnsSettings.
 */
( function () {
	'use strict';

	var data = window.sellaiReturnsSettings || {};

	/* ── Email tab preview ─────────────────────────────────────────── */
	( function () {
		var colorIn  = document.getElementById( 'email_accent_color' );
		var titleIn  = document.getElementById( 'email_header_title' );
		var footerIn = document.getElementById( 'email_footer_text' );
		if ( ! colorIn || ! titleIn || ! footerIn ) {
			return;
		}
		var dT = data.defaultTitle || '';
		var dF = data.defaultFooter || '';
		var ajaxUrl = data.ajaxUrl || '';

		function update() {
			var c = colorIn.value;
			var t = titleIn.value.trim() || dT;
			var f = footerIn.value.trim() || dF;
			var header = document.getElementById( 'email-preview-header' );
			var title  = document.getElementById( 'email-preview-title' );
			var footer = document.getElementById( 'email-preview-footer-text' );
			var code   = document.getElementById( 'email-color-code' );
			if ( header ) { header.style.background = c; }
			if ( title )  { title.textContent = t; }
			if ( footer ) { footer.textContent = f; }
			if ( code )   { code.textContent = c; }
			[ 'preview-customer-btn', 'preview-merchant-btn' ].forEach( function ( id, i ) {
				var a = document.getElementById( id );
				if ( ! a ) { return; }
				a.href = ajaxUrl + '?action=sellai_returns_email_preview&type=' +
					( i === 0 ? 'customer' : 'merchant' ) +
					'&color=' + encodeURIComponent( c ) +
					'&title=' + encodeURIComponent( t ) +
					'&footer=' + encodeURIComponent( f );
			} );
		}

		[ colorIn, titleIn, footerIn ].forEach( function ( el ) {
			el.addEventListener( 'input', update );
		} );
	} )();

	/* ── Appearance tab preview ────────────────────────────────────── */
	( function () {
		var c = document.getElementById( 'form_accent_color' );
		if ( ! c ) {
			return;
		}
		function tint( h, o ) {
			var x = h.replace( '#', '' );
			var r = parseInt( x.slice( 0, 2 ), 16 );
			var g = parseInt( x.slice( 2, 4 ), 16 );
			var b = parseInt( x.slice( 4, 6 ), 16 );
			return 'rgb(' + ( 255 - ( 255 - r ) * o | 0 ) + ',' +
				( 255 - ( 255 - g ) * o | 0 ) + ',' +
				( 255 - ( 255 - b ) * o | 0 ) + ')';
		}
		c.addEventListener( 'input', function () {
			var v = this.value;
			var code = document.getElementById( 'form-color-code' );
			var btn  = document.getElementById( 'form-preview-btn' );
			var bar  = document.getElementById( 'form-preview-bar' );
			var radio = document.getElementById( 'form-preview-radio' );
			if ( code ) { code.textContent = v; }
			if ( btn )  { btn.style.background = v; }
			if ( bar )  { bar.style.background = v; }
			if ( radio ) {
				radio.style.accentColor = v;
				var lbl = radio.parentElement;
				lbl.style.borderColor = v;
				lbl.style.background = tint( v, 0.08 );
			}
		} );
	} )();

	/* ── Numbering tab preview ─────────────────────────────────────── */
	( function () {
		var p  = document.getElementById( 'number_prefix' );
		var s  = document.getElementById( 'number_separator' );
		var y  = document.getElementById( 'number_include_year' );
		var d  = document.getElementById( 'number_padding' );
		var pr = document.getElementById( 'number-preview' );
		if ( ! p || ! s || ! y || ! d || ! pr ) {
			return;
		}
		var yr = new Date().getFullYear();
		function update() {
			var px  = ( p.value || 'ZWR' ).replace( /[^A-Za-z0-9\-_]/g, '' ).toUpperCase();
			var sep = s.value.slice( 0, 3 ) || '-';
			var pad = Math.max( 1, Math.min( 10, parseInt( d.value, 10 ) || 6 ) );
			var id  = String( 42 ).padStart( pad, '0' );
			pr.textContent = y.checked ? px + sep + yr + sep + id : px + sep + id;
		}
		[ p, s, y, d ].forEach( function ( el ) {
			el.addEventListener( 'input', update );
		} );
		update();
	} )();
} )();
