/**
 * Tappd for WooCommerce: storefront script.
 *
 * Loads the Tappd Web SDK (after consent, if required), identifies logged-in
 * customers, tracks product views, flushes cart events queued by the server,
 * and reports checkout progress for abandoned-checkout recovery.
 */
( function () {
	'use strict';

	var cfg = window.tappdWC;
	if ( ! cfg || ! cfg.appId ) {
		return;
	}

	var tappd = null;
	var started = false;
	var flushing = false;
	var lastCheckoutEmail = null;
	var IDENTIFIED_KEY = 'tappd_wc_identified';

	function log() {
		if ( cfg.debug && window.console ) {
			window.console.log.apply( window.console, [ '[Tappd]' ].concat( [].slice.call( arguments ) ) );
		}
	}

	function getCookie( name ) {
		var match = document.cookie.match( new RegExp( '(?:^|; )' + name.replace( /[.$?*|{}()[\]\\/+^]/g, '\\$&' ) + '=([^;]*)' ) );
		return match ? decodeURIComponent( match[ 1 ] ) : null;
	}

	function setCookie( name, value, days ) {
		var expires = '';
		if ( days ) {
			expires = '; expires=' + new Date( Date.now() + days * 864e5 ).toUTCString();
		} else if ( days === -1 ) {
			expires = '; expires=Thu, 01 Jan 1970 00:00:00 GMT';
		}
		var secure = window.location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = name + '=' + encodeURIComponent( value ) + expires + '; path=/; SameSite=Lax' + secure;
	}

	function storage( key, value ) {
		try {
			if ( value === undefined ) {
				return window.localStorage.getItem( key );
			}
			if ( value === null ) {
				window.localStorage.removeItem( key );
			} else {
				window.localStorage.setItem( key, value );
			}
		} catch ( e ) {}
		return null;
	}

	function endpoint( name ) {
		return cfg.ajaxUrl.replace( '%%endpoint%%', name );
	}

	function send( name, data ) {
		var body = new window.URLSearchParams();
		Object.keys( data || {} ).forEach( function ( k ) {
			body.append( k, data[ k ] );
		} );
		body.append( 'tappd_nonce', cfg.nonce || '' );
		return window.fetch( endpoint( name ), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} );
	}

	// A page from a full-page cache can carry an expired nonce: on 403, get a fresh one and retry once.
	function refreshNonce() {
		return window
			.fetch( endpoint( 'tappd_nonce' ), { credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				if ( res && res.data && res.data.nonce ) {
					cfg.nonce = res.data.nonce;
				}
			} );
	}

	function post( name, data ) {
		return send( name, data )
			.then( function ( r ) {
				if ( r.status !== 403 ) {
					return r;
				}
				return refreshNonce().then( function () {
					return send( name, data );
				} );
			} )
			.then( function ( r ) {
				return r.json();
			} );
	}

	function track( name, props ) {
		if ( ! tappd || ! name ) {
			return;
		}
		try {
			log( 'track', name, props );
			tappd.track( name, props || {} );
		} catch ( e ) {
			log( 'track failed', e );
		}
	}

	function rememberAnonymousId() {
		try {
			var anon = tappd.getAnonymousId && tappd.getAnonymousId();
			if ( anon ) {
				setCookie( cfg.anonCookie, anon, 365 );
			}
		} catch ( e ) {}
	}

	function handleLogout() {
		if ( ! getCookie( cfg.resetCookie ) ) {
			return;
		}
		setCookie( cfg.resetCookie, '', -1 );
		storage( IDENTIFIED_KEY, null );
		try {
			tappd.reset();
		} catch ( e ) {}
	}

	function identify() {
		if ( ! cfg.user || ! cfg.user.external_id ) {
			return;
		}
		var fingerprint = JSON.stringify( cfg.user );
		if ( storage( IDENTIFIED_KEY ) === fingerprint ) {
			return;
		}
		try {
			log( 'identify', cfg.user );
			tappd.identify( cfg.user );
			storage( IDENTIFIED_KEY, fingerprint );
		} catch ( e ) {
			log( 'identify failed', e );
		}
	}

	function flushPending() {
		if ( flushing || ! getCookie( cfg.pendingCookie ) ) {
			return;
		}
		flushing = true;
		post( 'tappd_flush', {} )
			.then( function ( res ) {
				var events = ( res && res.data && res.data.events ) || [];
				events.forEach( function ( ev ) {
					track( ev.name, ev.properties );
				} );
			} )
			.catch( function ( e ) {
				log( 'flush failed', e );
			} )
			.then( function () {
				flushing = false;
			} );
	}

	function isEmail( value ) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test( value || '' );
	}

	function reportCheckout( email ) {
		if ( ! cfg.captureCheckout ) {
			return;
		}
		email = isEmail( email ) ? email.trim().toLowerCase() : '';
		if ( email === lastCheckoutEmail ) {
			return;
		}
		lastCheckoutEmail = email;
		post( 'tappd_checkout', { email: email } )
			.then( function ( res ) {
				var ev = res && res.data && res.data.track;
				if ( ev ) {
					track( ev.name, ev.properties );
				}
			} )
			.catch( function ( e ) {
				log( 'checkout report failed', e );
			} );
	}

	var EMAIL_SELECTOR = '#billing_email, #email, .wc-block-checkout input[type="email"], form.checkout input[type="email"]';

	function currentCheckoutEmail() {
		var input = document.querySelector( EMAIL_SELECTOR );
		return input ? input.value : '';
	}

	function watchCheckout() {
		var timer = null;
		function onEmailEvent( e ) {
			if ( ! e.target || ! e.target.matches || ! e.target.matches( EMAIL_SELECTOR ) ) {
				return;
			}
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				if ( isEmail( e.target.value ) ) {
					reportCheckout( e.target.value );
				}
			}, 600 );
		}
		document.addEventListener( 'change', onEmailEvent, true );
		document.addEventListener( 'focusout', onEmailEvent, true );
		document.addEventListener( 'input', onEmailEvent, true );

		// Block checkout renders late; give it a moment to fill a saved email.
		window.setTimeout( function () {
			reportCheckout( currentCheckoutEmail() );
		}, 1500 );
	}

	function bindCartEvents() {
		if ( window.jQuery ) {
			window.jQuery( document.body ).on( 'added_to_cart removed_from_cart updated_cart_totals wc_cart_emptied', function () {
				window.setTimeout( flushPending, 50 );
			} );
		}
		[ 'wc-blocks_added_to_cart', 'wc-blocks_removed_from_cart' ].forEach( function ( name ) {
			document.body.addEventListener( name, function () {
				window.setTimeout( flushPending, 50 );
			} );
		} );
		// Catch anything else that changed the cart (mini-cart blocks, themes): the cookie check is cheap.
		window.setInterval( flushPending, 2500 );
	}

	function init() {
		var SDK = window.TappdSDK && ( window.TappdSDK.TappdSDK || window.TappdSDK );
		if ( typeof SDK !== 'function' ) {
			log( 'SDK not available' );
			return;
		}

		try {
			tappd = new SDK( {
				appId: cfg.appId,
				apiUrl: cfg.apiUrl,
				debug: !! cfg.debug,
				enableInAppMessages: !! cfg.inAppMessages,
				autoDisplayMessages: !! cfg.inAppMessages,
				enableSignupForms: !! cfg.inAppMessages,
				serviceWorkerPath: cfg.serviceWorkerPath,
				serviceWorkerScope: cfg.serviceWorkerScope,
			} );
		} catch ( e ) {
			log( 'SDK init failed', e );
			return;
		}
		window.tappd = window.tappd || tappd;

		handleLogout();
		rememberAnonymousId();
		identify();

		if ( cfg.product ) {
			track( cfg.productViewedEvent, cfg.product );
		}

		flushPending();
		bindCartEvents();

		if ( cfg.page === 'checkout' ) {
			watchCheckout();
		}

		document.dispatchEvent( new window.CustomEvent( 'tappd:ready', { detail: { tappd: tappd } } ) );
	}

	function start() {
		if ( started ) {
			return;
		}
		started = true;
		var s = document.createElement( 'script' );
		s.src = cfg.sdkUrl;
		s.async = true;
		s.onload = init;
		s.onerror = function () {
			log( 'Could not load ' + cfg.sdkUrl );
		};
		document.head.appendChild( s );
	}

	function hasConsent() {
		return typeof window.wp_has_consent === 'function' && window.wp_has_consent( 'marketing' );
	}

	if ( ! cfg.requireConsent ) {
		start();
	} else if ( hasConsent() ) {
		start();
	} else {
		log( 'Waiting for marketing consent (WP Consent API)' );
		document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
			var changed = ( e && e.detail ) || {};
			if ( changed.marketing === 'allow' ) {
				start();
			}
		} );
	}
} )();
