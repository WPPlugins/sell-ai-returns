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
		sendCode:    'sellai_returns_send_code',
		verifyCode:  'sellai_returns_verify_code',
		submit:      'sellai_returns_submit',
		wcSession:   'sellai_returns_wc_session',
		keySession:  'sellai_returns_key_session',
		orderLookup: 'sellai_returns_order_lookup',
		withdraw:    'sellai_returns_withdraw',
	};

	var i18n = cfg.i18n  || {};
	var acts = cfg.actions;

	var withdrawalEnabled = cfg.withdrawalEnabled === 'yes';
	var guestCodeRequired = cfg.guestCodeRequired === 'yes';
	var preselectId       = parseInt( wizard.dataset.preselectOrder || '0', 10 );
	var orderKey          = wizard.dataset.orderKey || '';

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
			case 'left_space':  return symbol + ' ' + formatted;
			case 'right_space': return formatted + ' ' + symbol;
			default:            return formatted + symbol;
		}
	}

	// ── State ─────────────────────────────────────────────────────────────────

	var state = {
		mode:          'complaint', // 'complaint' | 'withdrawal'
		step:          1,
		phase:         'email',   // 'loading' | 'lookup' | 'email' | 'code' | 'orders'
		identifiedBy:  '',        // 'account' | 'key' | 'lookup' | 'code'
		email:         '',
		sessionToken:  '',
		orders:        [],
		selectedOrder: null,
		products:      [],        // [{product_id, variation_id, item_id, name, qty, qty_selected, price, sku, image, reason}]
		description:   '',
		files:         [],        // File objects
	};

	// Panes counted by the progress indicator, per flow.
	var flows = {
		complaint:  [ 1, 2, 3, 4 ],
		withdrawal: [ 1, 'withdraw' ],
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
		mode:     $( '#sar-pane-mode' ),
		1:        $( '#sar-pane-1' ),
		2:        $( '#sar-pane-2' ),
		3:        $( '#sar-pane-3' ),
		4:        $( '#sar-pane-4' ),
		withdraw: $( '#sar-pane-withdraw' ),
		success:  $( '#sar-pane-success' ),
	};

	var phases = {
		loading: $( '#sar-phase-loading' ),
		lookup:  $( '#sar-phase-lookup' ),
		email:   $( '#sar-phase-email' ),
		code:    $( '#sar-phase-code' ),
		orders:  $( '#sar-phase-orders' ),
	};

	var progress   = $( '#sar-progress' );
	var modeSwitch = $( '#sar-mode-switch' );

	// ── Step/phase rendering ──────────────────────────────────────────────────

	function showStep( step ) {
		state.step = step;
		Object.keys( panes ).forEach( function ( k ) {
			if ( panes[ k ] ) panes[ k ].hidden = k !== String( step );
		} );
		if ( progress ) progress.hidden = step === 'mode';
		if ( modeSwitch ) modeSwitch.hidden = state.mode !== 'withdrawal' || step === 'mode';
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
		if ( modeSwitch ) modeSwitch.hidden = true;
		panes.success.hidden = false;
		wizard.scrollIntoView( { behavior: 'smooth', block: 'start' } );
	}

	function updateProgress() {
		var flow    = flows[ state.mode ];
		var total   = flow.length;
		var step    = flow.indexOf( state.step ) + 1;
		var dots    = $$( '.sar-step-dot' );
		var lines   = $$( '.sar-step-line' );
		var caption = $( '#sar-step-caption' );

		dots.forEach( function ( dot ) {
			var n = parseInt( dot.dataset.step, 10 );
			dot.hidden = n > total;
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
			line.hidden = after >= total;
			line.classList.toggle( 'sar-step-line--done', after < step );
		} );

		var names = ( state.mode === 'withdrawal' ? i18n.withdrawalStepNames : i18n.stepNames ) || [];
		if ( caption && names[ step - 1 ] ) {
			caption.textContent = fmt( i18n.stepLabel || 'Krok %1$d z %2$d: %3$s', [ step, total, names[ step - 1 ] ] );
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

	// ── Mode and identification ───────────────────────────────────────────────

	// Mode tiles, the "file a complaint instead" link and the step 2 hint carry data-mode.
	wizard.addEventListener( 'click', function ( e ) {
		var el = e.target.closest( '[data-mode]' );
		if ( ! el || ! wizard.contains( el ) ) return;
		e.preventDefault();
		setMode( el.dataset.mode );
	} );

	// Switching modes keeps the verified session and the selected order.
	function setMode( mode ) {
		clearMsg( globalMsg );
		state.mode = mode === 'withdrawal' ? 'withdrawal' : 'complaint';

		if ( state.selectedOrder ) {
			openOrder( state.selectedOrder );
		} else if ( state.sessionToken ) {
			showOrders();
		} else {
			identify();
		}
	}

	// Order key from an email link, then the logged-in account, then a form.
	function identify() {
		if ( orderKey && preselectId ) {
			loadSession( acts.keySession, { order_id: String( preselectId ), key: orderKey }, 'key', function ( msg ) {
				showMsg( globalMsg, msg, 'error' );
				orderKey = '';
				identify();
			} );
		} else if ( cfg.isLoggedIn === 'yes' ) {
			loadSession( acts.wcSession, { order_id: String( preselectId ) }, 'account', function ( msg ) {
				// Without an order in the URL an account without orders is not an error.
				if ( preselectId ) showMsg( globalMsg, msg, 'error' );
				showManual();
			} );
		} else {
			showManual();
		}
	}

	function showManual() {
		showStep( 1 );
		showPhase( state.mode === 'withdrawal' && ! guestCodeRequired && phases.lookup ? 'lookup' : 'email' );
	}

	function loadSession( action, data, via, onFail ) {
		showStep( 1 );
		showPhase( 'loading' );
		ajax( action, data, function ( res ) { onIdentified( res, via ); }, onFail );
	}

	function onIdentified( data, via ) {
		state.sessionToken  = data.sessionToken;
		state.email         = data.email || state.email;
		state.orders        = data.orders || [];
		state.identifiedBy  = via;
		state.selectedOrder = null;

		var emailDisplay = $( '#sar-email-display-2' );
		if ( emailDisplay ) emailDisplay.textContent = state.email;

		// A link or lookup identifies exactly one order; ?order_id= preselects one.
		var single = ( via === 'key' || via === 'lookup' ) ? state.orders[0] : null;
		var pick   = state.orders.find( function ( o ) { return o.id === preselectId; } ) || single;

		if ( pick ) {
			openOrder( pick );
		} else {
			showOrders();
		}
	}

	function ordersForMode() {
		if ( state.mode === 'withdrawal' ) return state.orders;
		return state.orders.filter( function ( o ) { return o.complaint_open; } );
	}

	function showOrders() {
		renderOrders( ordersForMode() );

		var other = $( '#sar-orders-other' );
		if ( other ) other.hidden = state.identifiedBy !== 'account' && state.identifiedBy !== 'key';

		var next = $( '#sar-btn-to-step2' );
		if ( next && i18n.nextProducts ) {
			next.textContent = state.mode === 'withdrawal' ? i18n.nextStatement : i18n.nextProducts;
		}

		var back = $( '#sar-btn-back-to-code' );
		if ( back ) {
			back.hidden = ! ( state.identifiedBy === 'code' || state.identifiedBy === 'lookup' || panes.mode );
			back.parentNode.classList.toggle( 'sar-actions--right', back.hidden );
		}

		showStep( 1 );
		showPhase( 'orders' );
	}

	function openOrder( order ) {
		if ( state.mode === 'withdrawal' ) {
			state.selectedOrder = order;
			renderWithdrawal( order );
			showStep( 'withdraw' );
		} else if ( order.complaint_open ) {
			state.selectedOrder = order;
			renderProducts( order );
			updateWithdrawalAlert( order );
			var lbl = $( '#sar-order-number-label' );
			if ( lbl ) lbl.textContent = '#' + order.number;
			showStep( 2 );
		} else {
			state.selectedOrder = null;
			showOrders();
		}
	}

	// ── Step 1: Order number + email (withdrawal) ─────────────────────────────

	var btnLookup   = $( '#sar-btn-lookup' );
	var lookupNum   = $( '#sar-lookup-number' );
	var lookupEmail = $( '#sar-lookup-email' );

	function doLookup() {
		clearMsg( globalMsg );
		var number = lookupNum.value.trim();
		var email  = lookupEmail.value.trim();
		if ( ! number || ! email ) {
			showMsg( globalMsg, t( 'lookupMissing' ), 'error' );
			return;
		}
		state.email = email;

		ajax( acts.orderLookup, { order_number: number, email: email },
			function ( data ) { onIdentified( data, 'lookup' ); },
			function ( msg ) { showMsg( globalMsg, msg, 'error' ); },
			btnLookup
		);
	}

	if ( btnLookup ) {
		btnLookup.addEventListener( 'click', doLookup );
		[ lookupNum, lookupEmail ].forEach( function ( input ) {
			input.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' ) { e.preventDefault(); doLookup(); }
			} );
		} );
	}

	// ── Step 1: Email ─────────────────────────────────────────────────────────

	var btnSend  = $( '#sar-btn-send-code' );
	var emailIn  = $( '#sar-email' );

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
			function ( data ) { onIdentified( data, 'code' ); },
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
		var next = $( '#sar-btn-to-step2' );
		if ( ! list ) return;

		// Keep the current choice when coming back; otherwise use ?order_id= from the URL.
		var keepId = state.selectedOrder ? state.selectedOrder.id : preselectId;
		state.selectedOrder = null;
		if ( next ) next.disabled = true;
		list.innerHTML = '';

		if ( ! orders.length ) {
			list.innerHTML = '<p class="sar-hint">' + escHtml( t( 'noOrders' ) ) + '</p>';
			return;
		}

		orders.forEach( function ( order ) {
			var id   = 'sar-order-' + order.id;
			var item = document.createElement( 'label' );
			item.className = 'sar-order-pick';
			item.setAttribute( 'for', id );

			var badgeText = withdrawalEnabled
				? ( order.withdrawal_open ? t( 'withdrawalOpenBadge' ) : '' )
				: ( order.eligible_for_withdrawal ? ( i18n.withdrawalAvailable || 'Dostępne odstąpienie (14 dni)' ) : '' );
			var badge = badgeText
				? '<span class="sar-order-withdrawal-badge">✓ ' + escHtml( badgeText ) + '</span>'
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
				if ( next ) next.disabled = false;
			} );

			list.appendChild( item );
		} );

		if ( keepId ) {
			var matchRadio = list.querySelector( 'input[value="' + keepId + '"]' );
			if ( matchRadio ) {
				matchRadio.checked = true;
				matchRadio.dispatchEvent( new Event( 'change' ) );
			}
		}
	}

	// ── Step 1: Order list navigation ─────────────────────────────────────────

	var btnBackCode = $( '#sar-btn-back-to-code' );
	if ( btnBackCode ) {
		btnBackCode.addEventListener( 'click', function () {
			clearMsg( globalMsg );
			if ( state.identifiedBy === 'code' ) {
				showPhase( 'code' );
			} else if ( state.identifiedBy === 'lookup' ) {
				showPhase( 'lookup' );
			} else if ( panes.mode ) {
				state.selectedOrder = null;
				showStep( 'mode' );
			}
		} );
	}

	var btnOtherOrder = $( '#sar-btn-other-order' );
	if ( btnOtherOrder ) {
		btnOtherOrder.addEventListener( 'click', function () {
			clearMsg( globalMsg );
			showManual();
		} );
	}

	var btnToStep2 = $( '#sar-btn-to-step2' );
	if ( btnToStep2 ) {
		btnToStep2.addEventListener( 'click', function () {
			if ( state.selectedOrder ) openOrder( state.selectedOrder );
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

	function productThumb( p ) {
		return p.image
			? '<img src="' + escAttr( p.image ) + '" alt="" loading="lazy">'
			: '<span class="sar-product-thumb-placeholder">📦</span>';
	}

	function productMeta( p ) {
		return ( p.sku ? escHtml( p.sku ) + ' · ' : '' ) +
			escHtml( String( p.qty ) ) + ' ' + escHtml( i18n.pcs || 'szt.' ) + ' · ' + escHtml( formatPrice( p.price ) );
	}

	function renderProducts( order ) {
		var list = $( '#sar-products-list' );
		if ( ! list ) return;
		list.innerHTML = '';
		state.products = [];

		// With the withdrawal module on, withdrawal has its own statement flow.
		var reasons = withdrawalEnabled
			? productReasons.filter( function ( r ) { return r.value !== 'mind_change'; } )
			: productReasons;

		( order.products || [] ).forEach( function ( p ) {
			var pid = 'sar-prod-' + p.item_id;
			var item = document.createElement( 'div' );
			item.className = 'sar-product-pick';

			var reasonOptions = reasons.map( function ( r ) {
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
					'<div class="sar-product-thumb">' + productThumb( p ) + '</div>' +
					'<div class="sar-product-info">' +
						'<div class="sar-product-name">' + escHtml( p.name ) + '</div>' +
						'<div class="sar-product-meta">' + productMeta( p ) + '</div>' +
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

		if ( withdrawalEnabled ) {
			alertEl.hidden = ! order.withdrawal_open;
			if ( order.withdrawal_open ) {
				alertEl.className = 'sar-alert sar-alert--info';
				alertEl.innerHTML = '<span aria-hidden="true">ℹ️</span><div>' + escHtml( t( 'withdrawalHint' ) ) + ' ' +
					'<button type="button" class="sar-btn-link" data-mode="withdrawal">' + escHtml( t( 'withdrawalHintLink' ) ) + '</button></div>';
			}
			return;
		}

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
		$$( '.sar-product-pick', $( '#sar-products-list' ) ).forEach( function ( item ) {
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
			if ( state.orders.length ) {
				showOrders();
			} else {
				showManual();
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

	// ── Withdrawal: statement ─────────────────────────────────────────────────

	var wForm       = $( '#sar-withdraw-form' );
	var wClosed     = $( '#sar-withdraw-closed' );
	var wItems      = $( '#sar-withdraw-items' );
	var wName       = $( '#sar-w-name' );
	var wEmail      = $( '#sar-w-email' );
	var wNotes      = $( '#sar-w-notes' );
	var wPreview    = $( '#sar-statement-preview' );
	var btnWithdraw = $( '#sar-btn-withdraw' );

	function renderWithdrawal( order ) {
		if ( ! wForm ) return;

		wClosed.hidden = !! order.withdrawal_open;
		wForm.hidden   = ! order.withdrawal_open;

		// Keep what the customer typed when coming back to the same order.
		if ( ! order.withdrawal_open || wForm.dataset.orderId === String( order.id ) ) return;
		wForm.dataset.orderId = String( order.id );

		$( '#sar-withdraw-order' ).textContent = fmt( t( 'orderHeading' ), [ order.number, order.date ] );
		wName.value  = order.customer_name || '';
		wEmail.value = order.email || state.email || '';
		wNotes.value = '';

		wItems.innerHTML = '';
		( order.products || [] ).forEach( function ( p ) {
			wItems.appendChild( renderWithdrawalItem( p ) );
		} );

		updateStatement();
	}

	function renderWithdrawalItem( p ) {
		var pid  = 'sar-w-prod-' + p.item_id;
		var left = parseInt( p.withdrawable_qty, 10 ) || 0;
		var note = '';
		if ( p.exemption ) {
			note = p.exemption === 'virtual' ? t( 'exemptVirtual' ) : t( 'exemptOther' );
		} else if ( left < 1 ) {
			note = t( 'alreadyWithdrawn' );
		}

		var qtyHtml = '';
		if ( ! note ) {
			var options = '';
			for ( var q = 1; q <= left; q++ ) {
				options += '<option value="' + q + '"' + ( q === left ? ' selected' : '' ) + '>' + q + '</option>';
			}
			qtyHtml =
				'<div class="sar-product-qty">' +
					'<label for="' + escAttr( pid ) + '-qty">' + escHtml( t( 'qty' ) ) + '</label>' +
					'<select id="' + escAttr( pid ) + '-qty">' + options + '</select>' +
				'</div>';
		}

		var item = document.createElement( 'div' );
		item.className = 'sar-product-pick ' + ( note ? 'sar-product-pick--disabled' : 'sar-product-pick--selected' );
		item.innerHTML =
			'<label class="sar-product-pick-main" for="' + escAttr( pid ) + '">' +
				'<input type="checkbox" id="' + escAttr( pid ) + '" value="' + escAttr( String( p.item_id ) ) + '"' + ( note ? ' disabled' : ' checked' ) + '>' +
				'<div class="sar-product-thumb">' + productThumb( p ) + '</div>' +
				'<div class="sar-product-info">' +
					'<div class="sar-product-name">' + escHtml( p.name ) + '</div>' +
					'<div class="sar-product-meta">' + productMeta( p ) + '</div>' +
					( note ? '<div class="sar-product-note">' + escHtml( note ) + '</div>' : '' ) +
				'</div>' +
				qtyHtml +
			'</label>';

		var cb  = item.querySelector( 'input[type="checkbox"]' );
		var sel = item.querySelector( 'select' );

		cb.addEventListener( 'change', function () {
			item.classList.toggle( 'sar-product-pick--selected', cb.checked );
			if ( sel ) sel.disabled = ! cb.checked;
			updateStatement();
		} );
		if ( sel ) sel.addEventListener( 'change', updateStatement );

		return item;
	}

	function collectWithdrawalItems() {
		var products = ( state.selectedOrder && state.selectedOrder.products ) || [];
		var items    = [];

		$$( '.sar-product-pick', wItems ).forEach( function ( item ) {
			var cb  = item.querySelector( 'input[type="checkbox"]' );
			var sel = item.querySelector( 'select' );
			if ( ! cb || ! cb.checked || cb.disabled || ! sel ) return;

			var itemId = parseInt( cb.value, 10 );
			var prod   = products.find( function ( p ) { return p.item_id === itemId; } );
			if ( prod ) items.push( { item_id: itemId, qty: parseInt( sel.value, 10 ), name: prod.name } );
		} );

		return items;
	}

	// Same wording as SellAI_Returns_Form::withdrawal_statement() — templates come from the server.
	function statementText( name, items, order, notes ) {
		var tpl   = i18n.statement || {};
		var lines = [ tpl.title, '', fmt( tpl.intro, [ name || '…' ] ) ];

		items.forEach( function ( it ) {
			lines.push( fmt( tpl.line, [ it.name, it.qty ] ) );
		} );
		lines.push( '', fmt( tpl.order, [ order.number, order.date ] ) );

		var text = lines.join( '\n' );
		return notes ? text + '\n\n' + fmt( tpl.notes, [ notes ] ) : text;
	}

	function updateStatement() {
		var order = state.selectedOrder;
		if ( ! order || ! wPreview ) return;

		var items = collectWithdrawalItems();
		var name  = wName.value.trim();
		var email = wEmail.value.trim();

		wPreview.textContent  = statementText( name, items, order, wNotes.value.trim() );
		btnWithdraw.disabled  = ! items.length || ! name || ! email || ! wEmail.checkValidity();
	}

	[ wName, wEmail, wNotes ].forEach( function ( input ) {
		if ( input ) input.addEventListener( 'input', updateStatement );
	} );

	$$( '.sar-btn-back-to-orders' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			clearMsg( globalMsg );
			showOrders();
		} );
	} );

	if ( btnWithdraw ) {
		btnWithdraw.addEventListener( 'click', function () {
			clearMsg( globalMsg );
			if ( ! state.selectedOrder ) return;

			var data = {
				session_token: state.sessionToken,
				order_id:      String( state.selectedOrder.id ),
				items_json:    JSON.stringify( collectWithdrawalItems().map( function ( it ) {
					return { item_id: it.item_id, qty: it.qty };
				} ) ),
				name:          wName.value.trim(),
				email:         wEmail.value.trim(),
				notes:         wNotes.value.trim(),
			};

			ajax( acts.withdraw, data,
				showWithdrawalSuccess,
				function ( msg ) { showMsg( globalMsg, msg, 'error' ); },
				btnWithdraw
			);
		} );
	}

	function showWithdrawalSuccess( data ) {
		var title   = $( '#sar-success-title' );
		var msg     = $( '#sar-success-msg' );
		var details = $( '#sar-success-details' );

		if ( title ) title.textContent = t( 'withdrawalSuccessTitle' );
		if ( msg ) msg.textContent = fmt( t( 'confirmationSentTo' ), [ data.email ] );

		if ( details ) {
			details.innerHTML =
				row( t( 'requestNumber' ), data.request_number ) +
				row( t( 'submittedAt' ), data.submitted_at ) +
				( data.instructions
					? '<div class="sar-success-instructions">' +
						'<strong>' + escHtml( t( 'returnInstructions' ) ) + '</strong>' +
						'<p>' + escHtml( data.instructions ).replace( /\r?\n/g, '<br>' ) + '</p>' +
					'</div>'
					: '' );
			details.hidden = false;
		}

		showSuccess();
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

	function t( key ) {
		return i18n[ key ] || '';
	}

	// sprintf-style %s / %d / %1$s placeholders; values are inserted verbatim (escape at output).
	function fmt( tpl, args ) {
		var i = 0;
		return String( tpl || '' ).replace( /%(?:(\d+)\$)?[sd]/g, function ( m, n ) {
			var v = n ? args[ n - 1 ] : args[ i++ ];
			return v === undefined || v === null ? '' : String( v );
		} );
	}

	// ── Init ──────────────────────────────────────────────────────────────────

	if ( withdrawalEnabled && ! cfg.preselectMode ) {
		showStep( 'mode' );
	} else {
		state.mode = withdrawalEnabled && cfg.preselectMode === 'withdrawal' ? 'withdrawal' : 'complaint';
		identify();
	}

} )();
