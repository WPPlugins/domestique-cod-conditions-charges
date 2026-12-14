/* COD Conditions & Charges: Checkout block support.
 * 1) Sends the selected payment method to the Store API so the COD fee is added or removed.
 * 2) Shows the "COD unavailable" message in the order summary.
 */
( function () {
	var wp = window.wp;
	var wc = window.wc;
	if ( ! wp || ! wp.data || ! wc || ! wc.blocksCheckout ) {
		return;
	}
	var NS = 'domestique-cod-conditions-charges';
	var last = null;
	var timer = null;
	var data = wc.wcSettings && wc.wcSettings.getSetting ? wc.wcSettings.getSetting( NS + '_data', {} ) : {};

	// While the fee is recalculated, dim the order totals so the customer sees something is happening.
	var style = document.createElement( 'style' );
	style.textContent =
		'.codrf-updating .wc-block-components-totals-wrapper,.codrf-updating .wc-block-components-totals-footer-item{opacity:.45;transition:opacity .15s;pointer-events:none}' +
		'.codrf-updating .wc-block-components-checkout-place-order-button{opacity:.6;pointer-events:none}';
	document.head.appendChild( style );
	var pending = 0;
	function busy( on ) {
		pending += on ? 1 : -1;
		document.body.classList.toggle( 'codrf-updating', pending > 0 );
	}

	// Sending the payment method costs a cart request; only needed when a COD fee is configured,
	// and only when COD is involved (switching between two other methods cannot change the fee).
	data.feeActive !== false && wp.data.subscribe( function () {
		var payment = wp.data.select( 'wc/store/payment' );
		if ( ! payment || ! payment.getActivePaymentMethod ) {
			return;
		}
		var active = payment.getActivePaymentMethod();
		if ( ! active || active === last ) {
			return;
		}
		var previous = last;
		last = active;
		if ( null !== previous && 'cod' !== active && 'cod' !== previous ) {
			return;
		}
		clearTimeout( timer );
		timer = setTimeout( function () {
			busy( true );
			var done = function () {
				busy( false );
			};
			var req = wc.blocksCheckout.extensionCartUpdate( { namespace: NS, data: { payment_method: active } } );
			if ( req && req.then ) {
				req.then( done, done );
			} else {
				done();
			}
		}, 0 );
	} );

	if ( ! wp.plugins || ! wp.element || ! wc.blocksCheckout.ExperimentalOrderMeta ) {
		return;
	}
	var el = wp.element.createElement;

	function Message() {
		var message = wp.data.useSelect( function ( select ) {
			var cart = select( 'wc/store/cart' ).getCartData();
			var ext = cart && cart.extensions ? cart.extensions[ NS ] : null;
			return ext && ext.unavailable_message ? ext.unavailable_message : '';
		}, [] );
		if ( ! message ) {
			return null;
		}
		return el(
			'div',
			{ className: 'wc-block-components-notice-banner is-info codrf-unavailable', role: 'status' },
			el( 'div', { className: 'wc-block-components-notice-banner__content' }, message )
		);
	}

	wp.plugins.registerPlugin( NS, {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( wc.blocksCheckout.ExperimentalOrderMeta, null, el( Message ) );
		},
	} );
} )();
