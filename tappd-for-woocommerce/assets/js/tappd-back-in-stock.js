/**
 * Tappd for WooCommerce: "Notify me" form for sold-out products.
 *
 * Simple products: the form is shown by the server when the product is sold out.
 * Variable products: the form is printed hidden and shown when the shopper picks a sold-out
 * variation (WooCommerce's found_variation event), with that variation's ID.
 * Works without the Tappd Web SDK: the server sends the request to Tappd.
 */
( function () {
	'use strict';

	var cfg = window.tappdWCNotify;
	if ( ! cfg ) {
		return;
	}

	function endpoint( name ) {
		return cfg.ajaxUrl.replace( '%%endpoint%%', name );
	}

	function send( data ) {
		var body = new window.URLSearchParams();
		Object.keys( data ).forEach( function ( k ) {
			body.append( k, data[ k ] );
		} );
		body.append( 'tappd_nonce', cfg.nonce || '' );
		return window.fetch( endpoint( 'tappd_notify_me' ), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} );
	}

	// A page from a full-page cache can carry an expired nonce: on 403, get a fresh one and retry once.
	function post( data ) {
		return send( data ).then( function ( r ) {
			if ( r.status !== 403 ) {
				return r;
			}
			return window
				.fetch( endpoint( 'tappd_nonce' ), { credentials: 'same-origin' } )
				.then( function ( n ) {
					return n.json();
				} )
				.then( function ( res ) {
					if ( res && res.data && res.data.nonce ) {
						cfg.nonce = res.data.nonce;
					}
					return send( data );
				} );
		} );
	}

	function isEmail( value ) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test( value || '' );
	}

	function bind( box ) {
		var form = box.querySelector( '.tappd-notify__form' );
		var message = box.querySelector( '.tappd-notify__message' );
		var button = form && form.querySelector( 'button[type="submit"]' );
		if ( ! form || ! button ) {
			return;
		}
		var label = button.textContent;

		function say( text ) {
			message.textContent = text || '';
		}

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var email = form.elements.email ? form.elements.email.value.trim() : '';
			if ( ! isEmail( email ) ) {
				say( cfg.text.bad_email );
				if ( form.elements.email ) {
					form.elements.email.focus();
				}
				return;
			}
			button.disabled = true;
			button.textContent = cfg.text.sending;
			say( '' );

			var data = {
				product_id: form.elements.product_id.value,
				variation_id: form.elements.variation_id.value,
				email: email,
			};
			var honeypot = form.querySelector( '.tappd-notify__hp input' );
			if ( honeypot && honeypot.value ) {
				data[ honeypot.name ] = honeypot.value;
			}

			post( data )
				.then( function ( r ) {
					return r.json().then( function ( res ) {
						return { status: r.status, res: res };
					} );
				} )
				.then( function ( out ) {
					var res = out.res || {};
					if ( res.success ) {
						say( ( res.data && res.data.message ) || cfg.text.success );
						if ( ! ( res.data && res.data.inStock ) ) {
							form.hidden = true;
						}
						return;
					}
					say( ( res.data && res.data.message ) || cfg.text.error );
				} )
				.catch( function () {
					say( cfg.text.error );
				} )
				.then( function () {
					button.disabled = false;
					button.textContent = label;
				} );
		} );

		if ( box.getAttribute( 'data-mode' ) !== 'variation' || ! window.jQuery ) {
			return;
		}

		// Variable product: follow the variation picker.
		var variationForm = document.querySelector( 'form.variations_form[data-product_id="' + box.getAttribute( 'data-product-id' ) + '"]' ) || document.querySelector( 'form.variations_form' );
		if ( ! variationForm ) {
			return;
		}
		var $vf = window.jQuery( variationForm );
		function show( variation ) {
			var soldOut = !! variation && variation.is_in_stock === false;
			form.elements.variation_id.value = soldOut ? String( variation.variation_id ) : '';
			box.hidden = ! soldOut;
			if ( soldOut ) {
				form.hidden = false;
				say( '' );
			}
		}
		$vf.on( 'found_variation', function ( event, variation ) {
			show( variation );
		} );
		// A default variation may already be chosen before this script ran.
		var chosen = variationForm.querySelector( 'input[name="variation_id"]' );
		if ( chosen && chosen.value ) {
			try {
				var all = JSON.parse( variationForm.getAttribute( 'data-product_variations' ) || '[]' );
				for ( var j = 0; all && j < all.length; j++ ) {
					if ( String( all[ j ].variation_id ) === chosen.value ) {
						show( all[ j ] );
					}
				}
			} catch ( e ) {}
		}
		$vf.on( 'reset_data hide_variation', function () {
			form.elements.variation_id.value = '';
			box.hidden = true;
		} );
	}

	function start() {
		var boxes = document.querySelectorAll( '.tappd-notify' );
		for ( var i = 0; i < boxes.length; i++ ) {
			bind( boxes[ i ] );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
