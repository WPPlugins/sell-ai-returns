/* global SellAiReturnsWizard */
( function () {
	'use strict';

	var wizard = document.getElementById( 'sar-wizard' );
	if ( ! wizard ) return;

	var cfg  = window.SellAiReturnsWizard || {};

	// Fallbacks in case wp_localize_script didn't run (e.g. page cache) --
	// both read from data attributes rendered server-side via admin_url(),
	// never a hardcoded path (breaks on subdirectory installs).
	if ( ! cfg.nonce )   cfg.nonce   = wizard.dataset.nonce || '';
	if ( ! cfg.ajaxUrl ) cfg.ajaxUrl = wizard.dataset.ajaxUrl || '';
	if ( ! cfg.actions ) cfg.actions = {
		sendCode:   'sellai_returns_send_code',
		verifyCode: 'sellai_returns_verify_code',
		submit:     'sellai_returns_submit',
		wcSession:  'sellai_returns_wc_session',
	};

	var i18n = cfg.i18n  || {};
	var acts = cfg.actions;

	function formatPrice( amount ) {
		var num      = parseFloat( amount ) || 0;
		var decimals = parseInt( cfg.priceDecimals, 10 ) || 2;
		var decSep   = cfg.decimalSep   || ',';
		var thouSep  = cfg.thousandSep  || ' ';
		var symbol   = cfg.currencySymbol || '';
		var pos      = cfg.currencyPos  || 'right';

		var parts  = num.toFixed( decimals ).split( '.' );
		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, thouSep );
		var formatted = parts.join( decSep );

		switch ( pos ) {
			case 'left':        return symbol + formatted;
			case 'left_space':  return symbol + ' ' + formatted;
			case 'right_space': return formatted + ' ' + symbol;
			default:            return formatted + symbol;
		}
	}

	// ── State ─────────────────────────────────────────────────────────────────

	var state = {
		step:          1,
		phase:         'email',   // 'email' | 'code' | 'orders'
		email:         '',
		sessionToken:  '',
		orders:        [],
		selectedOrder: null,
		products:      [],        // [{product_id, variation_id, item_id, name, qty, qty_selected, price, sku, image, reason}]
		description:   '',
		files:         [],        // File objects
	};

	// Per-product reason → legal basis (mirrors SellAI_Returns_Request::reason_to_basis()).
	var reasonToBasis = {
		defect:           'warranty',
		not_as_described: 'warranty',
		missing_item:     'warranty',
		damage:           'transport_damage',
		wrong_item:       'other',
		mind_change:      'withdrawal',
		other:            'other'
	};

	// Aggregate per-product reasons into a single request-level basis slug.
	function deriveBasis( products ) {
		var bases = [];
		( products || [] ).forEach( function ( p ) {
			var b = reasonToBasis[ p.reason ];
			if ( b && bases.indexOf( b ) === -1 ) bases.push( b );
		} );
		if ( bases.length === 1 ) return bases[0];
		if ( bases.length === 0 ) return 'other';
		return 'mixed';
	}

	// ── DOM refs ──────────────────────────────────────────────────────────────

	function $( sel, ctx ) { return ( ctx || wizard ).querySelector( sel ); }
	function $$( sel, ctx ) { return Array.from( ( ctx || wizard ).querySelectorAll( sel ) ); }

	var panes = {
		1: $( '#sar-pane-1' ),
		2: $( '#sar-pane-2' ),
		3: $( '#sar-pane-3' ),
		4: $( '#sar-pane-4' ),
		success: $( '#sar-pane-success' ),
	};

	var phases = {
		email:  $( '#sar-phase-email' ),
		code:   $( '#sar-phase-code' ),
		orders: $( '#sar-phase-orders' ),
	};

	// ── Step/phase rendering ──────────────────────────────────────────────────

	function showStep( step ) {
		state.step = step;
		Object.keys( panes ).forEach( function ( k ) {
			if ( panes[ k ] ) panes[ k ].hidden = k !== String( step );
		} );
		updateProgress();
		wizard.scrollIntoView( { behavior: 'smooth', block: 'start' } );
	}

	function showPhase( phase ) {
		state.phase = phase;
		Object.keys( phases ).forEach( function ( k ) {
			if ( phases[ k ] ) phases[ k ].hidden = k !== phase;
		} );
	}

	function showSuccess() {
		Object.keys( panes ).forEach( function ( k ) {
			if ( panes[ k ] ) panes[ k ].hidden = true;
		} );
		panes.success.hidden = false;
		wizard.scrollIntoView( { behavior: 'smooth', block: 'start' } );
	}

	function updateProgress() {
		var step = state.step;
		var dots = $$( '.sar-step-dot' );
		var lines = $$( '.sar-step-line' );
		var caption = $( '#sar-step-caption' );

		dots.forEach( function ( dot ) {
			var n = parseInt( dot.dataset.step, 10 );
			dot.classList.remove( 'sar-step-dot--active', 'sar-step-dot--done' );
			dot.textContent = String( n );
			if ( n < step ) {
				dot.classList.add( 'sar-step-dot--done' );
				dot.textContent = '';
			} else if ( n === step ) {
				dot.classList.add( 'sar-step-dot--active' );
			}
		} );

		lines.forEach( function ( line ) {
			var after = parseInt( line.dataset.after, 10 );
			line.classList.toggle( 'sar-step-line--done', after < step );
		} );

		var names = i18n.stepNames || [];
		if ( caption && names[ step - 1 ] ) {
			caption.textContent = ( i18n.stepLabel || 'Krok %1$d z %2$d: %3$s' )
				.replace( '%1$d', String( step ) )
				.replace( '%2$d', '4' )
				.replace( '%3$s', names[ step - 1 ] );
		}
	}

	// ── Messages ──────────────────────────────────────────────────────────────

	function showMsg( el, text, type ) {
		el.innerHTML = '<div class="sar-msg sar-msg--' + escAttr( type ) + '">' + escHtml( text ) + '</div>';
		el.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
	}

	function clearMsg( el ) { if ( el ) el.innerHTML = ''; }

	var globalMsg = $( '#sar-global-msg' );

	// ── Ajax ──────────────────────────────────────────────────────────────────

	function setLoading( btn, loading ) {
		if ( ! btn ) return;
		btn.disabled = loading;
		if ( loading ) {
			btn.dataset.originalText = btn.innerHTML;
			btn.innerHTML = '<span class="sar-btn-spinner"></span>';
		} else {
			btn.innerHTML = btn.dataset.originalText || btn.innerHTML;
		}
	}

	function ajax( action, data, onSuccess, onError, btn ) {
		var fd = new FormData();
		fd.append( 'action', action );
		fd.append( 'nonce', cfg.nonce || '' );
		fd.append( 'sellai_returns_nonce', cfg.nonce || '' );
		Object.keys( data ).forEach( function ( k ) {
			if ( data[ k ] instanceof FileList || Array.isArray( data[ k ] ) ) {
				var arr = Array.from( data[ k ] );
				arr.forEach( function ( f ) { fd.append( k + '[]', f ); } );
			} else {
				fd.append( k, data[ k ] );
			}
		} );

		if ( btn ) setLoading( btn, true );

		fetch( cfg.ajaxUrl, {
			method: 'POST',
			body: fd,
			credentials: 'same-origin',
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( json ) {
				if ( json.success ) {
					onSuccess( json.data );
				} else {
					var msg = ( json.data && json.data.message ) ? json.data.message : ( i18n.errorGeneric || 'Błąd.' );
					onError( msg, json.data );
				}
			} )
			.catch( function () { onError( i18n.errorGeneric || 'Błąd.' ); } )
			.finally( function () { if ( btn ) setLoading( btn, false ); } );
	}

	// ── Step 1: Email ─────────────────────────────────────────────────────────

	var btnSend  = $( '#sar-btn-send-code' );
	var emailIn  = $( '#sar-email' );
	var emailMsg = $( '#sar-phase-email .sar-field' );

	function doSendCode() {
		clearMsg( globalMsg );
		var email = ( emailIn ? emailIn.value : '' ).trim();
		if ( ! email ) { return; }
		state.email = email;

		ajax( acts.sendCode, { email: email }, function () {
			$( '#sar-email-display' ).textContent = email;
			$( '#sar-email-display-2' ).textContent = email;
			showPhase( 'code' );
		}, function ( msg ) {
			showMsg( globalMsg, msg, 'error' );
		}, btnSend );
	}

	if ( btnSend ) {
		btnSend.addEventListener( 'click', doSendCode );
	}
	if ( emailIn ) {
		emailIn.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' ) { e.preventDefault(); doSendCode(); }
		} );
	}

	// ── Step 1: Back to email ─────────────────────────────────────────────────

	var btnBackEmail = $( '#sar-btn-back-to-email' );
	if ( btnBackEmail ) {
		btnBackEmail.addEventListener( 'click', function () {
			showPhase( 'email' );
		} );
	}

	// ── Step 1: Resend ────────────────────────────────────────────────────────

	var btnResend = $( '#sar-btn-resend' );
	if ( btnResend ) {
		btnResend.addEventListener( 'click', function () {
			ajax( acts.sendCode, { email: state.email }, function () {
				showMsg( globalMsg, '✓ ' + ( i18n.codeResent || 'Kod wysłany ponownie.' ), 'success' );
			}, function ( msg ) {
				showMsg( globalMsg, msg, 'error' );
			} );
		} );
	}

	// ── Step 1: Verify code ───────────────────────────────────────────────────

	var btnVerify = $( '#sar-btn-verify-code' );
	var codeIn    = $( '#sar-code' );

	function doVerify() {
		clearMsg( globalMsg );
		var code = ( codeIn ? codeIn.value : '' ).replace( /\D/g, '' );

		ajax( acts.verifyCode, { email: state.email, code: code },
			function ( data ) {
				state.sessionToken = data.sessionToken;
				state.orders       = data.orders || [];
				renderOrders( state.orders );
				showPhase( 'orders' );
				// Auto-advance to step 2 if order was pre-selected from URL
				if ( parseInt( wizard.dataset.preselectOrder || '0', 10 ) && state.selectedOrder ) {
					setTimeout( function () {
						var btn = $( '#sar-btn-to-step2' );
						if ( btn && ! btn.disabled ) { btn.click(); }
					}, 350 );
				}
			},
			function ( msg ) { showMsg( globalMsg, msg, 'error' ); },
			btnVerify
		);
	}

	if ( btnVerify ) {
		btnVerify.addEventListener( 'click', doVerify );
	}
	if ( codeIn ) {
		codeIn.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' ) { e.preventDefault(); doVerify(); }
		} );
	}

	// ── Step 1: Render orders ─────────────────────────────────────────────────

	function renderOrders( orders ) {
		var list = $( '#sar-orders-list' );
		if ( ! list ) return;
		list.innerHTML = '';

		orders.forEach( function ( order ) {
			var id   = 'sar-order-' + order.id;
			var item = document.createElement( 'label' );
			item.className = 'sar-order-pick';
			item.setAttribute( 'for', id );

			var badge = order.eligible_for_withdrawal
				? '<span class="sar-order-withdrawal-badge">✓ ' + escHtml( i18n.withdrawalAvailable || 'Dostępne odstąpienie (14 dni)' ) + '</span>'
				: '';

			item.innerHTML =
				'<input type="radio" name="sar_order" id="' + escAttr( id ) + '" value="' + escAttr( String( order.id ) ) + '">' +
				'<div class="sar-order-pick-info">' +
					'<div class="sar-order-pick-number">' + escHtml( i18n.order || 'Zamówienie' ) + ' #' + escHtml( String( order.number ) ) + '</div>' +
					'<div class="sar-order-pick-meta">' +
						escHtml( order.date ) + ' · ' + escHtml( order.total ) + ' · ' +
						escHtml( String( order.days_ago ) ) + ' ' + ( i18n.daysAgo || 'dni temu' ) +
					'</div>' +
					badge +
				'</div>';

			var radio = item.querySelector( 'input' );
			radio.addEventListener( 'change', function () {
				$$( '.sar-order-pick' ).forEach( function ( el ) { el.classList.remove( 'sar-order-pick--selected' ); } );
				item.classList.add( 'sar-order-pick--selected' );
				state.selectedOrder = order;
				var btn = $( '#sar-btn-to-step2' );
				if ( btn ) btn.disabled = false;
			} );

			list.appendChild( item );
		} );

		// Auto-select if ?order_id= came from URL (e.g. WC My Account button)
		var preselectId = parseInt( wizard.dataset.preselectOrder || '0', 10 );
		if ( preselectId ) {
			var matchRadio = list.querySelector( 'input[value="' + preselectId + '"]' );
			if ( matchRadio ) {
				matchRadio.checked = true;
				matchRadio.dispatchEvent( new Event( 'change' ) );
			}
		}
	}

	// ── Step 1 → Step 2 ───────────────────────────────────────────────────────

	var btnBackCode = $( '#sar-btn-back-to-code' );
	if ( btnBackCode ) {
		btnBackCode.addEventListener( 'click', function () { showPhase( 'code' ); } );
	}

	var btnToStep2 = $( '#sar-btn-to-step2' );
	if ( btnToStep2 ) {
		btnToStep2.addEventListener( 'click', function () {
			if ( ! state.selectedOrder ) return;
			renderProducts( state.selectedOrder );
			updateWithdrawalAlert( state.selectedOrder );
			var lbl = $( '#sar-order-number-label' );
			if ( lbl ) lbl.textContent = '#' + state.selectedOrder.number;
			showStep( 2 );
		} );
	}

	// ── Step 2: Products ──────────────────────────────────────────────────────

	var productReasons = [
		{ value: '',                label: i18n.reasonSelect         || 'Wybierz powód…' },
		{ value: 'defect',          label: i18n.reasonDefect         || 'Wada / uszkodzenie towaru' },
		{ value: 'damage',          label: i18n.reasonDamage         || 'Uszkodzenie w transporcie' },
		{ value: 'wrong_item',      label: i18n.reasonWrongItem      || 'Pomyłka — zły towar' },
		{ value: 'missing_item',    label: i18n.reasonMissingItem    || 'Brakujące elementy / akcesoria' },
		{ value: 'not_as_described',label: i18n.reasonNotAsDescribed || 'Niezgodność z opisem' },
		{ value: 'mind_change',     label: i18n.reasonMindChange     || 'Zmiana decyzji (odstąpienie)' },
		{ value: 'other',           label: i18n.reasonOther          || 'Inne' },
	];

	function renderProducts( order ) {
		var list = $( '#sar-products-list' );
		if ( ! list ) return;
		list.innerHTML = '';
		state.products = [];

		( order.products || [] ).forEach( function ( p ) {
			var pid = 'sar-prod-' + p.item_id;
			var item = document.createElement( 'div' );
			item.className = 'sar-product-pick';

			var imgHtml = p.image
				? '<img src="' + escAttr( p.image ) + '" alt="" loading="lazy">'
				: '<span class="sar-product-thumb-placeholder">📦</span>';

			var reasonOptions = productReasons.map( function ( r ) {
				// art. 38 UPC: block "mind_change" (odstąpienie) when the order has exempt products.
				if ( r.value === 'mind_change' && order.withdrawal_blocked ) {
					return '<option value="' + escAttr( r.value ) + '" disabled>' +
						escHtml( r.label ) + ' — ' + escHtml( i18n.withdrawalBlocked || 'niedostępne (art. 38)' ) +
						'</option>';
				}
				return '<option value="' + escAttr( r.value ) + '">' + escHtml( r.label ) + '</option>';
			} ).join( '' );

			item.innerHTML =
				'<label class="sar-product-pick-main" for="' + escAttr( pid ) + '">' +
					'<input type="checkbox" id="' + escAttr( pid ) + '" value="' + escAttr( String( p.item_id ) ) + '">' +
					'<div class="sar-product-thumb">' + imgHtml + '</div>' +
					'<div class="sar-product-info">' +
						'<div class="sar-product-name">' + escHtml( p.name ) + '</div>' +
						'<div class="sar-product-meta">' +
							( p.sku ? escHtml( p.sku ) + ' · ' : '' ) +
							escHtml( String( p.qty ) ) + ' ' + escHtml( i18n.pcs || 'szt.' ) + ' · ' + escHtml( formatPrice( p.price ) ) +
						'</div>' +
					'</div>' +
					'<div class="sar-product-qty">' +
						'<label for="' + escAttr( pid ) + '-qty">' + ( i18n.qty || 'Ilość:' ) + '</label>' +
						'<input type="number" id="' + escAttr( pid ) + '-qty" min="1" max="' + escAttr( String( p.qty ) ) +
							'" value="' + escAttr( String( p.qty ) ) + '" disabled>' +
					'</div>' +
				'</label>' +
				'<div class="sar-product-reason" hidden>' +
					'<label for="' + escAttr( pid ) + '-reason" class="sar-product-reason-label">' +
						escHtml( i18n.reasonLabel || 'Powód dla tego produktu:' ) +
					'</label>' +
					'<select id="' + escAttr( pid ) + '-reason" class="sar-product-reason-select">' +
						reasonOptions +
					'</select>' +
				'</div>';

			var cb        = item.querySelector( 'input[type="checkbox"]' );
			var qIn       = item.querySelector( 'input[type="number"]' );
			var reasonBox = item.querySelector( '.sar-product-reason' );

			cb.addEventListener( 'change', function () {
				item.classList.toggle( 'sar-product-pick--selected', cb.checked );
				if ( qIn ) qIn.disabled = ! cb.checked;
				if ( reasonBox ) reasonBox.hidden = ! cb.checked;
			} );

			list.appendChild( item );
		} );
	}

	function updateWithdrawalAlert( order ) {
		var alertEl = $( '#sar-withdrawal-alert' );
		if ( ! alertEl ) return;

		if ( order.withdrawal_blocked ) {
			var msg = order.withdrawal_block_reason === 'virtual'
				? ( i18n.withdrawalBlockedVirtual || 'To zamówienie zawiera produkty cyfrowe lub wirtualne — prawo odstąpienia od umowy nie przysługuje (art. 38 pkt 13 ustawy o prawach konsumenta).' )
				: ( i18n.withdrawalBlockedPersonalized || 'To zamówienie zawiera produkty wytworzone na indywidualne zamówienie lub spersonalizowane — prawo odstąpienia od umowy nie przysługuje (art. 38 pkt 3 ustawy o prawach konsumenta).' );

			alertEl.className = 'sar-alert sar-alert--warning';
			alertEl.innerHTML = '<span aria-hidden="true">⚠️</span><div>' + escHtml( msg ) + '</div>';
			alertEl.hidden = false;
			return;
		}

		if ( order.eligible_for_withdrawal ) {
			var tpl = i18n.eligibleAlert || 'Twoje zamówienie ma %d dni — możesz skorzystać z prawa odstąpienia od umowy bez podawania przyczyny (14-dniowy termin).';
			alertEl.className = 'sar-alert sar-alert--info';
			alertEl.innerHTML = '<span aria-hidden="true">ℹ️</span><div>' + tpl.replace( '%d', escHtml( String( order.days_ago ) ) ) + '</div>';
			alertEl.hidden = false;
		} else {
			alertEl.hidden = true;
		}
	}

	function collectProducts() {
		var items = [];
		$$( '.sar-product-pick' ).forEach( function ( item ) {
			var cb     = item.querySelector( 'input[type="checkbox"]' );
			var qIn    = item.querySelector( 'input[type="number"]' );
			var reason = item.querySelector( '.sar-product-reason-select' );
			if ( ! cb || ! cb.checked ) return;

			var itemId = parseInt( cb.value, 10 );
			var order  = state.selectedOrder;
			var prod   = ( order && order.products || [] ).find( function ( p ) { return p.item_id === itemId; } );
			if ( ! prod ) return;

			items.push( {
				item_id:      prod.item_id,
				product_id:   prod.product_id,
				variation_id: prod.variation_id,
				name:         prod.name,
				sku:          prod.sku,
				image:        prod.image || '',
				reason:       reason ? reason.value : '',
				qty_ordered:  prod.qty,
				qty_selected: qIn ? Math.max( 1, Math.min( parseInt( qIn.value, 10 ) || 1, prod.qty ) ) : prod.qty,
				price:        prod.price,
			} );
		} );

		return items;
	}

	// ── Step 2 → Step 3 ───────────────────────────────────────────────────────

	var btnBackStep1 = $( '#sar-btn-back-to-step1' );
	if ( btnBackStep1 ) {
		btnBackStep1.addEventListener( 'click', function () {
			showStep( 1 );
			if ( state.orders.length ) {
				renderOrders( state.orders );
				showPhase( 'orders' );
			} else {
				showPhase( 'email' );
			}
		} );
	}

	var btnToStep3 = $( '#sar-btn-to-step3' );
	if ( btnToStep3 ) {
		btnToStep3.addEventListener( 'click', function () {
			clearMsg( globalMsg );
			var products = collectProducts();
			if ( ! products.length ) {
				showMsg( globalMsg, i18n.noProducts || 'Wybierz produkt.', 'error' );
				return;
			}
			var missingReason = products.some( function ( p ) { return ! p.reason; } );
			if ( missingReason ) {
				showMsg( globalMsg, i18n.noReason || 'Wybierz powód zwrotu dla każdego produktu.', 'error' );
				return;
			}
			state.products = products;
			showStep( 3 );
		} );
	}

	// ── Step 3: Upload zone ───────────────────────────────────────────────────

	var uploadZone = $( '#sar-upload-zone' );
	var filesInput = $( '#sar-files' );
	var previews   = $( '#sar-file-previews' );

	if ( uploadZone && filesInput ) {
		uploadZone.addEventListener( 'click', function ( e ) {
			if ( e.target !== filesInput ) filesInput.click();
		} );

		uploadZone.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' || e.key === ' ' ) { e.preventDefault(); filesInput.click(); }
		} );

		uploadZone.addEventListener( 'dragover', function ( e ) {
			e.preventDefault();
			uploadZone.classList.add( 'sar-upload-zone--dragover' );
		} );

		uploadZone.addEventListener( 'dragleave', function () {
			uploadZone.classList.remove( 'sar-upload-zone--dragover' );
		} );

		uploadZone.addEventListener( 'drop', function ( e ) {
			e.preventDefault();
			uploadZone.classList.remove( 'sar-upload-zone--dragover' );
			addFiles( e.dataTransfer.files );
		} );

		filesInput.addEventListener( 'change', function () {
			addFiles( filesInput.files );
			filesInput.value = '';
		} );
	}

	function addFiles( newFiles ) {
		var max = 3;
		Array.from( newFiles ).forEach( function ( f ) {
			if ( state.files.length < max ) state.files.push( f );
		} );
		renderPreviews();
	}

	function renderPreviews() {
		if ( ! previews ) return;
		previews.innerHTML = '';

		state.files.forEach( function ( f, idx ) {
			var wrap = document.createElement( 'div' );
			wrap.className = 'sar-file-thumb';

			var isImg = f.type.startsWith( 'image/' );
			if ( isImg ) {
				var img = document.createElement( 'img' );
				img.alt = '';
				var reader = new FileReader();
				reader.onload = function ( e ) { img.src = e.target.result; };
				reader.readAsDataURL( f );
				wrap.appendChild( img );
			} else {
				wrap.textContent = '📄';
			}

			var rmBtn = document.createElement( 'button' );
			rmBtn.type      = 'button';
			rmBtn.className = 'sar-file-remove';
			rmBtn.innerHTML = '×';
			rmBtn.setAttribute( 'aria-label', i18n.removeFile || 'Usuń plik' );
			rmBtn.dataset.idx = String( idx );
			rmBtn.addEventListener( 'click', function ( e ) {
				e.stopPropagation();
				state.files.splice( idx, 1 );
				renderPreviews();
			} );

			wrap.appendChild( rmBtn );
			previews.appendChild( wrap );
		} );
	}

	// ── Step 3 → Step 4 ───────────────────────────────────────────────────────

	var btnBackStep2 = $( '#sar-btn-back-to-step2' );
	if ( btnBackStep2 ) {
		btnBackStep2.addEventListener( 'click', function () { showStep( 2 ); } );
	}

	var btnToStep4 = $( '#sar-btn-to-step4' );
	if ( btnToStep4 ) {
		btnToStep4.addEventListener( 'click', function () {
			clearMsg( globalMsg );
			var desc = $( '#sar-description' );
			state.description = desc ? desc.value.trim() : '';
			if ( state.description.length < 10 ) {
				showMsg( globalMsg, i18n.noDescription || 'Napisz opis.', 'error' );
				return;
			}
			renderSummary();
			showStep( 4 );
		} );
	}

	// ── Step 4: Summary ───────────────────────────────────────────────────────

	function renderSummary() {
		var container = $( '#sar-summary' );
		if ( ! container ) return;

		var basisLabels = i18n.basisLabels || {};
		var basis       = deriveBasis( state.products );
		var basisLabel  = basisLabels[ basis ] || basis;
		var reasonMap   = {};
		productReasons.forEach( function ( r ) { reasonMap[ r.value ] = r.label; } );
		var order       = state.selectedOrder || {};
		var prodNames   = state.products.map( function ( p ) {
			var reasonTxt = reasonMap[ p.reason ] ? ' — ' + escHtml( reasonMap[ p.reason ] ) : '';
			return escHtml( p.name ) + ' ×' + escHtml( String( p.qty_selected ) ) + reasonTxt;
		} ).join( '<br>' );

		container.innerHTML =
			row( i18n.summaryEmail || 'E-mail', state.email ) +
			row( i18n.order || 'Zamówienie', '#' + ( order.number || '' ) + ' (' + ( order.date || '' ) + ')' ) +
			row( i18n.summaryProducts || 'Produkty', prodNames, true ) +
			row( i18n.basisSummaryLabel || 'Podstawa prawna', basisLabel ) +
			'<div class="sar-summary-row"><div class="sar-summary-label">' + escHtml( i18n.summaryDescription || 'Opis' ) + '</div>' +
				'<div class="sar-summary-value"><p class="sar-summary-desc">' + escHtml( state.description ) + '</p></div></div>' +
			( state.files.length
				? row( i18n.summaryPhotos || 'Zdjęcia', ( i18n.filesCount || '%d plik(i)' ).replace( '%d', String( state.files.length ) ) )
				: '' );
	}

	function row( label, val, raw ) {
		return '<div class="sar-summary-row">' +
			'<div class="sar-summary-label">' + escHtml( label ) + '</div>' +
			'<div class="sar-summary-value">' + ( raw ? val : escHtml( val ) ) + '</div>' +
			'</div>';
	}

	// ── Step 4 → Submit ───────────────────────────────────────────────────────

	var btnBackStep3 = $( '#sar-btn-back-to-step3' );
	if ( btnBackStep3 ) {
		btnBackStep3.addEventListener( 'click', function () { showStep( 3 ); } );
	}

	var btnSubmit = $( '#sar-btn-submit' );
	if ( btnSubmit ) {
		btnSubmit.addEventListener( 'click', function () {
			clearMsg( globalMsg );

			var submitData = {
				session_token: state.sessionToken,
				order_id:      String( state.selectedOrder ? state.selectedOrder.id : 0 ),
				// Server rebuilds product data from the order; only the selection is sent.
				products_json: JSON.stringify( state.products.map( function ( p ) {
					return { item_id: p.item_id, qty_selected: p.qty_selected, reason: p.reason };
				} ) ),
				description:   state.description,
				attachments:   state.files,
			};

			ajax( acts.submit, submitData,
				function ( data ) {
					var msg = $( '#sar-success-msg' );
					if ( msg ) msg.textContent = data.message || '';
					showSuccess();
				},
				function ( msg ) { showMsg( globalMsg, msg, 'error' ); },
				btnSubmit
			);
		} );
	}

	// ── Utilities ─────────────────────────────────────────────────────────────

	function escHtml( str ) {
		return String( str )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	function escAttr( str ) {
		return String( str ).replace( /"/g, '&quot;' );
	}

	// ── WC Session (logged-in + ?order_id) ───────────────────────────────────

	function initWcSession( orderId ) {
		// Show a loading placeholder while we fetch the session.
		var phaseEmail = phases.email;
		if ( phaseEmail ) {
			phaseEmail.innerHTML =
				'<div class="sar-card" style="text-align:center;padding:32px 20px;">' +
				'<span class="sar-btn-spinner" style="display:inline-block;margin-right:8px;"></span>' +
				escHtml( i18n.loadingOrder || 'Wczytywanie zamówienia…' ) +
				'</div>';
		}
		showStep( 1 );
		showPhase( 'email' );

		ajax(
			acts.wcSession,
			{ order_id: String( orderId ) },
			function ( data ) {
				state.sessionToken = data.sessionToken;
				state.email        = data.email || '';
				state.orders       = data.orders || [];

				var found = state.orders.find( function ( o ) { return o.id === orderId; } );
				if ( found ) {
					state.selectedOrder = found;
					renderProducts( found );
					updateWithdrawalAlert( found );
					var lbl = $( '#sar-order-number-label' );
					if ( lbl ) lbl.textContent = '#' + found.number;
					showStep( 2 );
				} else {
					// Order not in eligible list — show normal flow.
					showMsg( globalMsg, i18n.errorGeneric || 'Błąd.', 'error' );
					showStep( 1 );
					showPhase( 'email' );
				}
			},
			function ( msg ) {
				// On error fall back to normal email verification.
				showMsg( globalMsg, msg, 'error' );
				showStep( 1 );
				showPhase( 'email' );
			}
		);
	}

	// ── Init ──────────────────────────────────────────────────────────────────

	var initPreselectId = parseInt( wizard.dataset.preselectOrder || '0', 10 );
	if ( initPreselectId && cfg.isLoggedIn === 'yes' && acts.wcSession ) {
		initWcSession( initPreselectId );
	} else {
		showStep( 1 );
		showPhase( 'email' );
	}

} )();
