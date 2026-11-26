/**
 * Loyalty credit option on the block checkout.
 */
( function () {
	'use strict';

	if ( ! window.wp || ! window.wc || ! window.wc.blocksCheckout || ! window.wp.plugins ) {
		return;
	}

	var NAMESPACE = 'atria-connector-loyalty-redeem';

	var el                    = window.wp.element.createElement;
	var useState              = window.wp.element.useState;
	var registerPlugin        = window.wp.plugins.registerPlugin;
	var ExperimentalOrderMeta = window.wc.blocksCheckout.ExperimentalOrderMeta;
	var extensionCartUpdate   = window.wc.blocksCheckout.extensionCartUpdate;

	// Send the choice; the server saves it and returns the recalculated cart.
	function update( redeem ) {
		return extensionCartUpdate( { namespace: NAMESPACE, data: { redeem: redeem } } );
	}

	function LoyaltyCredit( props ) {
		var extensions = props.extensions || ( props.cart && props.cart.extensions ) || {};
		var data       = extensions[ NAMESPACE ];
		var busyState  = useState( false );
		var busy       = busyState[ 0 ];
		var setBusy    = busyState[ 1 ];

		if ( ! data || ! data.available ) {
			return null;
		}

		return el(
			'div',
			{ className: 'atria-connector-loyalty-redeem wc-block-components-totals-wrapper' },
			el(
				'label',
				{ className: 'atria-connector-loyalty-redeem__label' },
				el( 'input', {
					type: 'checkbox',
					className: 'atria-connector-loyalty-redeem__input',
					checked: !! data.selected,
					disabled: busy,
					onChange: function ( event ) {
						setBusy( true );
						update( event.target.checked ).finally( function () {
							setBusy( false );
						} );
					},
				} ),
				' ',
				data.label
			)
		);
	}

	registerPlugin( NAMESPACE, {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( ExperimentalOrderMeta, null, el( LoyaltyCredit ) );
		},
	} );

	// When placing the order fails (e.g. the credit changed since checkout loaded), refresh the cart,
	// so the customer sees the new credit and total before trying again.
	if ( window.wp.data ) {
		var hadError = false;

		window.wp.data.subscribe( function () {
			var checkout = window.wp.data.select( 'wc/store/checkout' );
			var hasError = checkout && checkout.hasError ? checkout.hasError() : false;

			if ( hasError && ! hadError ) {
				var cart = window.wp.data.select( 'wc/store/cart' ).getCartData();
				var data = cart && cart.extensions ? cart.extensions[ NAMESPACE ] : null;

				if ( data && data.selected ) {
					update( true );
				}
			}

			hadError = hasError;
		} );
	}
}() );
