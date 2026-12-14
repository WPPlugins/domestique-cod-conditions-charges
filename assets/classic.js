/* COD Conditions & Charges: recalculate the classic checkout when the payment method changes to or from COD
 * (adds/removes the COD fee). WooCommerce shows its own loading overlay during the update. */
jQuery( function ( $ ) {
	var last = $( 'input[name="payment_method"]:checked' ).val() || null;
	$( document.body ).on( 'change', 'input[name="payment_method"]', function () {
		var current = $( this ).val();
		var previous = last;
		last = current;
		if ( 'cod' === current || 'cod' === previous || null === previous ) {
			$( document.body ).trigger( 'update_checkout' );
		}
	} );
} );
