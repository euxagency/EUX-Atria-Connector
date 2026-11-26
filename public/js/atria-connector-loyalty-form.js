/**
 * Submit the loyalty form with AJAX. Without JS, the form posts normally.
 */
( function () {
	'use strict';

	var settings = window.atriaConnectorLoyaltyForm || {};

	if ( ! window.fetch || ! window.FormData ) {
		return;
	}

	// Show error messages above the form, with the WooCommerce notice styles.
	function showErrors( form, messages ) {
		var container = form.previousElementSibling;

		if ( ! container || ! container.classList.contains( 'atria-connector-loyalty__notices' ) ) {
			container           = document.createElement( 'div' );
			container.className = 'atria-connector-loyalty__notices';
			form.parentNode.insertBefore( container, form );
		}

		var items = messages.map( function ( message ) {
			return '<li>' + message + '</li>';
		} );

		container.innerHTML = '<ul class="woocommerce-error" role="alert">' + items.join( '' ) + '</ul>';
		container.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	}

	// Change the button text and disable it while submitting.
	function setSubmitting( button, submitting ) {
		if ( ! button ) {
			return;
		}

		if ( submitting ) {
			button.dataset.label = button.textContent;
			button.textContent   = settings.submitting;
		} else if ( button.dataset.label ) {
			button.textContent = button.dataset.label;
		}

		button.disabled = submitting;
		button.classList.toggle( 'loading', submitting );
	}

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( ! form.classList || ! form.classList.contains( 'atria-connector-loyalty__form' ) ) {
			return;
		}

		event.preventDefault();

		var button = form.querySelector( 'button[type="submit"]' );
		var data   = new FormData( form );

		data.append( 'action', settings.action );
		data.append( settings.submitField, '1' );

		setSubmitting( button, true );

		fetch( settings.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin', // Send the login cookie, so logged-in customers are recognised.
			body: data,
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( response ) {
				var payload = response.data || {};

				if ( ! response.success ) {
					var messages = payload.messages && payload.messages.length ? payload.messages : [ settings.genericError ];
					showErrors( form, messages );
					setSubmitting( button, false );
					return;
				}

				// Replace the whole loyalty block with the thank you message.
				var wrapper = form.closest( '.atria-connector-loyalty' ) || form;
				wrapper.insertAdjacentHTML( 'afterend', payload.html || '' );
				wrapper.remove();
			} )
			.catch( function () {
				showErrors( form, [ settings.genericError ] );
				setSubmitting( button, false );
			} );
	} );
} )();
