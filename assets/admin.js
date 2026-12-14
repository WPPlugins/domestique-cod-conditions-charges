/* COD Conditions & Charges settings page: tabs and percentage-only fee options. */
( function () {
	var tabs = document.querySelectorAll( '.codrf-tabs .nav-tab' );
	var panes = document.querySelectorAll( '.codrf-tab' );
	var current = document.getElementById( 'codrf-current-tab' );

	function show( name ) {
		var found = false;
		tabs.forEach( function ( t ) {
			var on = t.getAttribute( 'data-tab' ) === name;
			found = found || on;
			t.classList.toggle( 'nav-tab-active', on );
			t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
		} );
		if ( ! found ) {
			return show( 'rules' );
		}
		panes.forEach( function ( p ) {
			p.hidden = p.getAttribute( 'data-tab' ) !== name;
		} );
		if ( current ) {
			current.value = name;
		}
	}

	tabs.forEach( function ( t ) {
		t.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			var name = t.getAttribute( 'data-tab' );
			show( name );
			if ( window.history && window.history.replaceState ) {
				window.history.replaceState( null, '', '#' + name );
			}
		} );
	} );
	if ( tabs.length ) {
		show( ( window.location.hash || '#rules' ).slice( 1 ) );
	}

	if ( window.jQuery && window.jQuery.fn.tipTip ) {
		window.jQuery( '.codrf .woocommerce-help-tip' ).tipTip( {
			attribute: 'data-tip',
			fadeIn: 50,
			fadeOut: 50,
			delay: 200,
			keepAlive: true,
		} );
	}

	// Warn before leaving with unsaved changes (same behaviour as WooCommerce settings).
	var form = document.getElementById( 'codrf-form' );
	if ( form ) {
		var dirty = false;
		var mark = function () {
			dirty = true;
		};
		form.addEventListener( 'input', mark );
		form.addEventListener( 'change', mark );
		if ( window.jQuery ) {
			window.jQuery( form ).on( 'change', 'select', mark ); // select2 fires jQuery-only change events.
		}
		form.addEventListener( 'submit', function () {
			dirty = false;
		} );
		window.addEventListener( 'beforeunload', function ( e ) {
			if ( dirty ) {
				e.preventDefault();
				e.returnValue = '';
			}
		} );
	}

	var type = document.getElementById( 'codrf-fee-type' );
	if ( type ) {
		var sync = function () {
			var on = type.value === 'percent';
			document.querySelectorAll( '.codrf-percent-only' ).forEach( function ( row ) {
				row.style.display = on ? '' : 'none';
			} );
		};
		type.addEventListener( 'change', sync );
		sync();
	}
} )();
