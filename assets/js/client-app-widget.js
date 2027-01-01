/**
 * ApiClay Browser-Safe Client App Widget Wrapper for WordPress.
 *
 * Delegates all Client Apps authentication, 7-day Bearer pass storage,
 * 24-hour pre-expiry swap, BroadcastChannel / navigator.locks cross-tab
 * pacing, clock-skew adjustment, timeouts, and retries to the vendored
 * @apiclay/web SDK (`assets/js/vendor/apiclay-web.js`, window.ApiClaySDK).
 *
 * Secret server-side API keys (apiclay_*) and platform routes (apiclay/*) are
 * strictly rejected before any network call. All rendered data uses DOM node
 * creation and textContent only (never innerHTML).
 */
( function ( root, factory ) {
	if ( typeof module === 'object' && module.exports ) {
		var sdk = root.ApiClaySDK || require( './vendor/apiclay-web.js' );
		module.exports = factory( sdk );
	} else {
		var api = factory( root.ApiClaySDK );
		root.ApiClayWidget = api;
		if ( typeof document !== 'undefined' ) {
			if ( document.readyState === 'loading' ) {
				document.addEventListener( 'DOMContentLoaded', function () {
					api.mountAll( document );
				} );
			} else {
				api.mountAll( document );
			}
		}
	}
} )( typeof globalThis !== 'undefined' ? globalThis : this, function ( sdk ) {
	'use strict';

	if ( ! sdk || typeof sdk.ApiClayClient !== 'function' ) {
		throw new Error( 'ApiClaySDK (@apiclay/web) must be loaded before client-app-widget.js' );
	}

	var DEFAULT_BASE_URL = 'https://api.apiclay.com';

	function validateAppId( raw ) {
		if ( typeof raw !== 'string' ) {
			throw new TypeError( 'Client App ID must be a string' );
		}
		var trimmed = raw.trim();
		if ( /^apiclay_/i.test( trimmed ) ) {
			throw new TypeError( 'Secret API keys (apiclay_*) are forbidden in browser widgets; use a public app_* Client App ID' );
		}
		try {
			return sdk.validateAppId( trimmed );
		} catch ( _err ) {
			throw new TypeError( 'Client App ID must match ^app_[A-Za-z0-9_-]{1,60}$' );
		}
	}

	function validateBaseUrl( raw ) {
		return sdk.validateBaseUrl( raw || DEFAULT_BASE_URL, false );
	}

	function validateRoute( raw ) {
		var clean = sdk.validateRoute( raw );
		var segments = clean.split( '/' );
		if ( segments.length < 2 ) {
			throw new TypeError( 'Route must follow vendor/path format' );
		}
		if ( segments[ 0 ].toLowerCase() === 'apiclay' ) {
			throw new TypeError( 'Client Apps can call vendor APIs only; platform routes (apiclay/*) are not allowed' );
		}
		for ( var i = 0; i < segments.length; i++ ) {
			var decoded;
			try {
				decoded = decodeURIComponent( segments[ i ] );
			} catch ( _err ) {
				throw new TypeError( 'Route contains invalid percent-encoding' );
			}
			if ( decoded.indexOf( '__' ) === 0 ) {
				throw new TypeError( 'Route contains reserved __ segments' );
			}
		}
		return clean;
	}

	function validateMethod( raw ) {
		return sdk.validateMethod( raw );
	}

	function extractField( data, fieldPath ) {
		var path = String( fieldPath || '' ).trim();
		if ( ! path ) {
			return data;
		}
		var parts = path.split( '.' );
		var cur   = data;
		for ( var i = 0; i < parts.length; i++ ) {
			var seg = parts[ i ];
			if ( ! seg || seg === '__proto__' || seg === 'constructor' || seg === 'prototype' ) {
				return null;
			}
			if ( cur !== null && typeof cur === 'object' && Object.prototype.hasOwnProperty.call( cur, seg ) ) {
				cur = cur[ seg ];
			} else {
				return null;
			}
		}
		return cur;
	}

	function createBrowserClient( options ) {
		var opts       = options || {};
		var appId      = validateAppId( opts.appId );
		var baseUrl    = validateBaseUrl( opts.baseUrl || DEFAULT_BASE_URL );
		var appVersion = opts.appVersion ? String( opts.appVersion ).slice( 0, 64 ) : '';
		var storage    = opts.storage === null
			? 'memory'
			: ( opts.storage !== undefined ? opts.storage : 'session' );

		var sdkClient = new sdk.ApiClayClient( {
			clockMs: typeof opts.clockMs === 'function' ? opts.clockMs : null,
			random: typeof opts.random === 'function' ? opts.random : null,
		} );

		sdkClient.start( {
			appId: appId,
			baseUrl: baseUrl,
			appVersion: appVersion,
			fetchImpl: typeof opts.fetchImpl === 'function' ? opts.fetchImpl : null,
			storage: storage,
			allowInsecureHttp: false,
			timeoutMs: typeof opts.timeoutMs === 'number' && opts.timeoutMs > 0 ? opts.timeoutMs : 30000,
			maxRetries: typeof opts.maxRetries === 'number' ? opts.maxRetries : 1,
		} );

		async function call( route, params, callOptions ) {
			var cleanRoute = validateRoute( route );
			return sdkClient.call( cleanRoute, params || {}, callOptions || {} );
		}

		function clearPass() {
			return sdkClient._clearStoredPass();
		}

		function stop() {
			sdkClient.stop();
		}

		return {
			call: call,
			clearPass: clearPass,
			stop: stop,
			_sdkClient: sdkClient,
		};
	}

	function renderValueSafe( doc, container, value, template ) {
		while ( container.firstChild ) {
			container.removeChild( container.firstChild );
		}

		if ( value === null || value === undefined ) {
			var emptyEl = doc.createElement( 'span' );
			emptyEl.className = 'apiclay-widget-empty';
			emptyEl.textContent = 'No data available.';
			container.appendChild( emptyEl );
			return;
		}

		if ( template === 'json' || ( template === 'auto' && typeof value === 'object' && ! Array.isArray( value ) ) ) {
			var pre  = doc.createElement( 'pre' );
			var code = doc.createElement( 'code' );
			pre.className = 'apiclay-json';
			code.textContent = JSON.stringify( value, null, 2 );
			pre.appendChild( code );
			container.appendChild( pre );
			return;
		}

		if ( Array.isArray( value ) && ( template === 'list' || template === 'auto' ) ) {
			var ul = doc.createElement( 'ul' );
			ul.className = 'apiclay-widget-list';
			value.forEach( function ( item ) {
				var li = doc.createElement( 'li' );
				if ( item !== null && typeof item === 'object' ) {
					li.textContent = item.title || item.name || item.label || JSON.stringify( item );
				} else {
					li.textContent = String( item );
				}
				ul.appendChild( li );
			} );
			container.appendChild( ul );
			return;
		}

		var div = doc.createElement( 'div' );
		div.className = 'apiclay-widget-text';
		div.textContent = typeof value === 'object' ? JSON.stringify( value, null, 2 ) : String( value );
		container.appendChild( div );
	}

	// Fills "{name}" and "{price.amount}" in the owner's text.
	function fillText( template, value ) {
		return template.replace( /\{\s*([^{}]+?)\s*\}/g, function ( _all, path ) {
			var found = extractField( value, path );
			if ( found === null || found === undefined ) {
				return '';
			}
			return typeof found === 'object' ? JSON.stringify( found ) : String( found );
		} );
	}

	function plainText( value ) {
		if ( Array.isArray( value ) ) {
			return value.map( plainText ).filter( Boolean ).join( ', ' );
		}
		if ( value !== null && typeof value === 'object' ) {
			var name = value.title || value.name || value.label || value.value;
			return name === undefined || name === null ? JSON.stringify( value ) : plainText( name );
		}
		return value === null || value === undefined ? '' : String( value );
	}

	// The two looks of saved widgets that the other looks do not cover: own text, and a table of names and values.
	function renderSavedLook( doc, container, value, look, text ) {
		container.replaceChildren();
		if ( look === 'template' ) {
			( Array.isArray( value ) ? value.slice( 0, 50 ) : [ value ] ).forEach( function ( item ) {
				var p = doc.createElement( 'p' );
				p.className = 'apiclay-widget-text';
				p.textContent = fillText( text, item );
				container.appendChild( p );
			} );
			return;
		}
		var table = doc.createElement( 'table' );
		var body  = doc.createElement( 'tbody' );
		table.className = 'apiclay-widget-table';
		Object.keys( value ).slice( 0, 50 ).forEach( function ( key ) {
			var row  = doc.createElement( 'tr' );
			var name = doc.createElement( 'th' );
			var cell = doc.createElement( 'td' );
			name.setAttribute( 'scope', 'row' );
			name.textContent = key.replace( /_/g, ' ' );
			cell.textContent = plainText( value[ key ] );
			row.appendChild( name );
			row.appendChild( cell );
			body.appendChild( row );
		} );
		table.appendChild( body );
		container.appendChild( table );
	}

	// Some APIs send JSON but label it as plain text. The settings page reads it as data, so the public page must too.
	function readJson( data ) {
		if ( typeof data !== 'string' || ! /^\s*[\[{]/.test( data ) ) {
			return data;
		}
		try {
			return JSON.parse( data );
		} catch ( _err ) {
			return data;
		}
	}

	function isEmpty( value ) {
		return value === null || value === undefined || value === '' || ( typeof value === 'object' && ! Object.keys( value ).length );
	}

	function renderErrorSafe( doc, container, message ) {
		while ( container.firstChild ) {
			container.removeChild( container.firstChild );
		}
		var p = doc.createElement( 'p' );
		p.className = 'apiclay-widget-error';
		p.setAttribute( 'role', 'alert' );
		p.textContent = String( message || 'Error loading data.' );
		container.appendChild( p );
	}

	var clientsByKey = {};

	function getSharedClient( appId, baseUrl, version, fetchImpl, storage ) {
		var key = appId + '@' + baseUrl;
		if ( ! clientsByKey[ key ] ) {
			clientsByKey[ key ] = createBrowserClient( {
				appId: appId,
				baseUrl: baseUrl,
				appVersion: version ? 'wp-' + version : '',
				fetchImpl: fetchImpl,
				storage: storage,
			} );
		}
		return clientsByKey[ key ];
	}

	async function mountWidget( el, options ) {
		var opts      = options || {};
		var doc       = opts.document || el.ownerDocument || globalThis.document;
		var bodyEl    = el.querySelector ? el.querySelector( '.apiclay-widget-body' ) : null;
		var targetEl  = bodyEl || el;
		var appId     = el.getAttribute( 'data-apiclay-app-id' ) || '';
		var baseUrl   = el.getAttribute( 'data-apiclay-base-url' ) || DEFAULT_BASE_URL;
		var route     = el.getAttribute( 'data-apiclay-route' ) || '';
		var method    = el.getAttribute( 'data-apiclay-method' ) || 'GET';
		var field     = el.getAttribute( 'data-apiclay-field' ) || '';
		var template  = el.getAttribute( 'data-apiclay-template' ) || 'auto';
		var version   = el.getAttribute( 'data-apiclay-version' ) || '';
		var rawParams = el.getAttribute( 'data-apiclay-params' ) || '{}';
		var refresh   = Number( el.getAttribute( 'data-apiclay-refresh' ) || '0' );
		var ownText   = el.getAttribute( 'data-apiclay-text' ) || '';
		var emptyText = el.getAttribute( 'data-apiclay-empty' ) || '';
		var errorText = el.getAttribute( 'data-apiclay-error' ) || '';

		var params = {};
		try {
			var parsed = JSON.parse( rawParams );
			if ( parsed && typeof parsed === 'object' && ! Array.isArray( parsed ) ) {
				params = parsed;
			}
		} catch ( _e ) {
			params = {};
		}

		var client;
		try {
			var validAppId   = validateAppId( appId );
			var validBaseUrl = validateBaseUrl( baseUrl );
			client = opts.client || getSharedClient( validAppId, validBaseUrl, version, opts.fetchImpl, opts.storage );
		} catch ( cfgErr ) {
			renderErrorSafe( doc, targetEl, cfgErr.message );
			return { ok: false, error: cfgErr };
		}

		async function loadOnce() {
			try {
				var data  = readJson( await client.call( route, params, { method: method } ) );
				var value = field ? extractField( data, field ) : data;
				if ( emptyText && isEmpty( value ) ) {
					renderSavedLook( doc, targetEl, null, 'template', emptyText );
				} else if ( ( template === 'template' || template === 'kv' ) && ! isEmpty( value ) && ( template === 'template' || typeof value === 'object' ) ) {
					renderSavedLook( doc, targetEl, value, template, ownText );
				} else {
					renderValueSafe( doc, targetEl, value, template );
				}
				return { ok: true, value: value };
			} catch ( err ) {
				var errCode = err && err.code ? String( err.code ).toUpperCase() : '';
				var isOwnerOnly = ( errCode === 'APP_PAUSED' || errCode === 'ACCOUNT_INACTIVE' || errCode === 'INSUFFICIENT_BALANCE' );
				var displayMsg = isOwnerOnly
					? 'Service temporarily unavailable'
					: ( ( err && err.message ) || 'Unable to load ApiClay widget data.' );
				renderErrorSafe( doc, targetEl, errorText || displayMsg );
				return { ok: false, error: err };
			}
		}

		var firstResult = await loadOnce();
		if ( refresh >= 10 && typeof setInterval === 'function' && ! opts.disableInterval ) {
			// Nobody sees a hidden tab, so it makes no calls. It loads once when it is shown again.
			var lastLoad = Date.now();
			var reload   = function () {
				if ( doc.hidden || Date.now() - lastLoad < refresh * 1000 - 500 ) {
					return;
				}
				lastLoad = Date.now();
				loadOnce();
			};
			setInterval( reload, refresh * 1000 );
			if ( typeof doc.addEventListener === 'function' ) {
				doc.addEventListener( 'visibilitychange', reload );
			}
		}
		return firstResult;
	}

	function mountAll( rootEl ) {
		var scope = rootEl || globalThis.document;
		if ( ! scope || typeof scope.querySelectorAll !== 'function' ) {
			return;
		}
		var nodes = scope.querySelectorAll( '.apiclay-widget[data-apiclay-app-id]' );
		for ( var i = 0; i < nodes.length; i++ ) {
			mountWidget( nodes[ i ] );
		}
	}

	function resetSharedClients() {
		Object.keys( clientsByKey ).forEach( function ( key ) {
			if ( clientsByKey[ key ] && typeof clientsByKey[ key ].stop === 'function' ) {
				clientsByKey[ key ].stop();
			}
		} );
		clientsByKey = {};
	}

	return {
		SDK_VERSION: sdk.SDK_VERSION || '',
		validateAppId: validateAppId,
		validateBaseUrl: validateBaseUrl,
		validateRoute: validateRoute,
		validateMethod: validateMethod,
		extractField: extractField,
		createBrowserClient: createBrowserClient,
		mountWidget: mountWidget,
		mountAll: mountAll,
		resetSharedClients: resetSharedClients,
	};
} );
