/**
 * ApiClay WordPress Admin scripts:
 * - Test Connection, Clear Cache, Copy helpers
 * - Dynamic proxy controls on Settings and Publisher Bridge
 * - Live Account Balance and Pricing Catalog panels
 * - Admin MCP Studio (API search, route inspection, 1-click Client App provisioning,
 *   pause/resume, billed API test calls, and Monitors/Websets inspection)
 *
 * All dynamic DOM nodes are built via document.createElement + textContent (zero innerHTML).
 */
( function () {
	'use strict';

	// User payload keys that must never have nested *_at values transformed.
	var USER_DATA_KEYS = {
		body: true,
		target: true,
		trigger_route: true,
		input: true,
		inputs: true,
		result: true,
		output_json: true,
		last_sample: true,
		extract: true,
		browser_actions: true,
		variable_defaults: true,
	};

	function formatIsoTimestamp( value ) {
		if ( typeof value !== 'number' || ! isFinite( value ) || value <= 0 ) {
			return '';
		}
		var ms = value < 1e12 ? value * 1000 : value;
		try {
			return new Date( ms ).toISOString();
		} catch ( _e ) {
			return String( value );
		}
	}

	function withFormattedDates( value ) {
		if ( Array.isArray( value ) ) {
			return value.map( withFormattedDates );
		}
		if ( ! value || typeof value !== 'object' ) {
			return value;
		}
		var out = {};
		Object.keys( value ).forEach( function ( key ) {
			var v = value[ key ];
			if ( USER_DATA_KEYS[ key ] ) {
				out[ key ] = v;
			} else if ( typeof v === 'number' && /_at$/.test( key ) ) {
				out[ key ] = formatIsoTimestamp( v ) || v;
			} else {
				out[ key ] = withFormattedDates( v );
			}
		} );
		return out;
	}

	function formatDisplayDate( value ) {
		if ( typeof value === 'number' && isFinite( value ) && value > 0 ) {
			var iso = formatIsoTimestamp( value );
			if ( iso ) {
				try {
					return new Date( iso ).toLocaleString();
				} catch ( _e ) {
					return iso;
				}
			}
		}
		if ( typeof value === 'string' && value.trim() ) {
			var parsed = Date.parse( value );
			if ( ! isNaN( parsed ) ) {
				try {
					return new Date( parsed ).toLocaleString();
				} catch ( _e ) {
					return value;
				}
			}
			return value;
		}
		return '';
	}

	function setStatus( el, message, isError ) {
		if ( ! el ) {
			return;
		}
		el.textContent = String( message || '' );
		el.classList.remove( 'apiclay-status-ok', 'apiclay-status-err' );
		el.classList.add( isError ? 'apiclay-status-err' : 'apiclay-status-ok' );
	}

	function clearChildren( el ) {
		if ( ! el ) {
			return;
		}
		while ( el.firstChild ) {
			el.removeChild( el.firstChild );
		}
	}

	function postAjax( action, extraFields ) {
		var body = new URLSearchParams();
		body.set( 'action', action );
		body.set( 'nonce', ( window.apiclayAdmin && window.apiclayAdmin.nonce ) || '' );
		if ( extraFields ) {
			Object.keys( extraFields ).forEach( function ( key ) {
				if ( extraFields[ key ] !== undefined && extraFields[ key ] !== null ) {
					body.set( key, String( extraFields[ key ] ) );
				}
			} );
		}
		return fetch( ( window.apiclayAdmin && window.apiclayAdmin.ajaxUrl ) || '', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
			},
			body: body.toString(),
		} ).then( function ( res ) {
			return res.json();
		} );
	}

	function appendRouteToTextarea( method, vendor, routePath ) {
		var ta = document.getElementById( 'apiclay-mcp-app-routes' );
		if ( ! ta ) {
			return;
		}
		var cleanPath = String( routePath || '' ).replace( /^\/+/, '' );
		var entry     = String( method || 'GET' ).toUpperCase() + ' ' + vendor + '/' + cleanPath;
		var existing  = ta.value
			.split( /\r?\n/ )
			.map( function ( line ) { return line.trim(); } )
			.filter( Boolean );
		if ( existing.indexOf( entry ) === -1 ) {
			existing.push( entry );
			ta.value = existing.join( '\n' );
		}
	}

	function renderJsonBox( container, data ) {
		clearChildren( container );
		var pre  = document.createElement( 'pre' );
		var code = document.createElement( 'code' );
		pre.className = 'apiclay-code-block';
		code.textContent = JSON.stringify( data, null, 2 );
		pre.appendChild( code );
		container.appendChild( pre );
	}

	function appendRawDetails( container, label, data ) {
		var details = document.createElement( 'details' );
		details.className = 'apiclay-raw-details';
		var summary = document.createElement( 'summary' );
		summary.textContent = label || 'View raw JSON details';
		details.appendChild( summary );
		var pre  = document.createElement( 'pre' );
		var code = document.createElement( 'code' );
		pre.className = 'apiclay-code-block';
		code.textContent = JSON.stringify( data, null, 2 );
		pre.appendChild( code );
		details.appendChild( pre );
		container.appendChild( details );
	}

	function appendSummaryRow( container, label, value ) {
		var p      = document.createElement( 'p' );
		var strong = document.createElement( 'strong' );
		strong.textContent = label + ': ';
		p.appendChild( strong );
		p.appendChild( document.createTextNode( String( value ) ) );
		container.appendChild( p );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var i18n = ( window.apiclayAdmin && window.apiclayAdmin.i18n ) || {};

		// The page that shows a new Publisher token once is the answer to a form.
		// Reloading it must not send the form again and replace the token.
		if ( document.getElementById( 'apiclay-new-publisher-token' ) ) {
			window.history.replaceState( null, '', window.location.href );
		}

		// Dynamic toggle for Settings webpage extraction proxy mode.
		var extractProxyModeEl = document.getElementById( 'apiclay_extract_proxy_mode' );
		if ( extractProxyModeEl ) {
			var syncExtractProxyRows = function () {
				var isCustom = extractProxyModeEl.value === 'custom';
				document.querySelectorAll( '.apiclay-extract-proxy-pool-row' ).forEach( function ( row ) {
					row.classList.toggle( 'apiclay-hidden', isCustom );
				} );
				document.querySelectorAll( '.apiclay-extract-proxy-custom-row' ).forEach( function ( row ) {
					row.classList.toggle( 'apiclay-hidden', ! isCustom );
				} );
			};
			extractProxyModeEl.addEventListener( 'change', syncExtractProxyRows );
			syncExtractProxyRows();
		}

		// Dynamic toggle for Publisher Bridge route proxy policy.
		var pubProxyVisEl     = document.getElementById( 'apiclay_listing_proxy_visibility' );
		var pubProxyApiClayEl = document.getElementById( 'apiclay-publisher-proxy-apiclay' );
		var pubProxyPrivateEl = document.getElementById( 'apiclay-publisher-proxy-private' );
		if ( pubProxyVisEl ) {
			var syncPublisherProxyFields = function () {
				var val = pubProxyVisEl.value;
				if ( pubProxyApiClayEl ) {
					pubProxyApiClayEl.classList.toggle( 'apiclay-hidden', val !== 'apiclay' );
				}
				if ( pubProxyPrivateEl ) {
					pubProxyPrivateEl.classList.toggle( 'apiclay-hidden', val !== 'private' );
				}
			};
			pubProxyVisEl.addEventListener( 'change', syncPublisherProxyFields );
			syncPublisherProxyFields();
		}

		// Load live proxy pools into Publisher Bridge datalist on demand.
		var pubLoadPoolsBtn    = document.getElementById( 'apiclay-publisher-load-pools-btn' );
		var pubPoolsStatusEl   = document.getElementById( 'apiclay-publisher-pools-status' );
		var pubPoolsDatalistEl = document.getElementById( 'apiclay-publisher-proxy-pools' );
		if ( pubLoadPoolsBtn ) {
			pubLoadPoolsBtn.addEventListener( 'click', function () {
				pubLoadPoolsBtn.disabled = true;
				setStatus( pubPoolsStatusEl, i18n.working || 'Loading live proxy pools...', false );
				postAjax( 'apiclay_pricing_catalog', {} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success || ! resp.data ) {
							setStatus( pubPoolsStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load proxy pools.', true );
							return;
						}
						if ( resp.data.available === false ) {
							setStatus( pubPoolsStatusEl, resp.data.message || 'Proxy pricing catalog is currently unavailable.', true );
							return;
						}
						var options = Array.isArray( resp.data.options ) ? resp.data.options : [];
						var seen    = {};
						var types   = [];
						options.forEach( function ( opt ) {
							var t = opt && typeof opt.type === 'string' ? opt.type.trim() : '';
							if ( t && ! seen[ t ] ) {
								seen[ t ] = true;
								types.push( t );
							}
						} );
						if ( pubPoolsDatalistEl && types.length ) {
							clearChildren( pubPoolsDatalistEl );
							types.forEach( function ( poolType ) {
								var optEl = document.createElement( 'option' );
								optEl.value = poolType;
								pubPoolsDatalistEl.appendChild( optEl );
							} );
						}
						setStatus( pubPoolsStatusEl, 'Loaded ' + types.length + ' live pool type(s): ' + types.join( ', ' ), false );
					} )
					.catch( function () {
						setStatus( pubPoolsStatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						pubLoadPoolsBtn.disabled = false;
					} );
			} );
		}

		// Test Connection button.
		var testBtn    = document.getElementById( 'apiclay-test-connection-btn' );
		var testStatus = document.getElementById( 'apiclay-test-connection-status' );
		var apiKeyEl   = document.getElementById( 'apiclay_api_key' );

		if ( testBtn ) {
			testBtn.addEventListener( 'click', function () {
				testBtn.disabled = true;
				setStatus( testStatus, i18n.testing || 'Testing connection...', false );
				var fields = {};
				if ( apiKeyEl && apiKeyEl.value.trim() ) {
					fields.api_key = apiKeyEl.value.trim();
				}
				postAjax( 'apiclay_test_connection', fields )
					.then( function ( resp ) {
						if ( resp && resp.success ) {
							setStatus( testStatus, ( resp.data && resp.data.message ) || 'Connected!', false );
						} else {
							setStatus( testStatus, ( resp && resp.data && resp.data.message ) || i18n.requestError || 'Connection failed.', true );
						}
					} )
					.catch( function () {
						setStatus( testStatus, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						testBtn.disabled = false;
					} );
			} );
		}

		// Clear Cache button.
		var clearBtn    = document.getElementById( 'apiclay-clear-cache-btn' );
		var clearStatus = document.getElementById( 'apiclay-clear-cache-status' );

		if ( clearBtn ) {
			clearBtn.addEventListener( 'click', function () {
				clearBtn.disabled = true;
				setStatus( clearStatus, i18n.clearing || 'Clearing cache...', false );
				postAjax( 'apiclay_clear_cache' )
					.then( function ( resp ) {
						if ( resp && resp.success ) {
							setStatus( clearStatus, ( resp.data && resp.data.message ) || 'Cache cleared.', false );
						} else {
							setStatus( clearStatus, ( resp && resp.data && resp.data.message ) || i18n.requestError || 'Failed to clear cache.', true );
						}
					} )
					.catch( function () {
						setStatus( clearStatus, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						clearBtn.disabled = false;
					} );
			} );
		}

		// Copy buttons.
		var copyBtns = document.querySelectorAll( '.apiclay-copy-btn[data-copy-target]' );
		copyBtns.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var targetId = btn.getAttribute( 'data-copy-target' );
				var targetEl = targetId ? document.getElementById( targetId ) : null;
				if ( ! targetEl ) {
					return;
				}
				var text = targetEl.textContent || '';
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( text ).then( function () {
						var prev = btn.textContent;
						btn.textContent = i18n.copied || 'Copied!';
						setTimeout( function () {
							btn.textContent = prev;
						}, 1800 );
					} );
				}
			} );
		} );

		// Admin MCP Studio: Search & Describe APIs.
		var searchBtn       = document.getElementById( 'apiclay-mcp-search-btn' );
		var searchQueryEl   = document.getElementById( 'apiclay-mcp-search-query' );
		var searchStatusEl  = document.getElementById( 'apiclay-mcp-search-status' );
		var searchResultsEl = document.getElementById( 'apiclay-mcp-search-results' );
		var describeOutEl   = document.getElementById( 'apiclay-mcp-describe-output' );

		function inspectVendor( vendor ) {
			setStatus( searchStatusEl, i18n.working || 'Inspecting API...', false );
			postAjax( 'apiclay_mcp_describe', { vendor: vendor } )
				.then( function ( resp ) {
					if ( ! resp || ! resp.success || ! resp.data ) {
						setStatus( searchStatusEl, ( resp && resp.data && resp.data.message ) || 'Describe failed.', true );
						return;
					}
					setStatus( searchStatusEl, 'Loaded routes for ' + vendor, false );
					clearChildren( describeOutEl );

					var heading = document.createElement( 'h4' );
					heading.textContent = ( resp.data.title || vendor ) + ' (' + vendor + ')';
					describeOutEl.appendChild( heading );

					if ( resp.data.pricing && typeof resp.data.pricing === 'object' ) {
						var pricingParts = [];
						if ( resp.data.pricing.credits_per_call !== undefined ) {
							pricingParts.push( 'Price: ' + String( resp.data.pricing.credits_per_call ) + ' credits/call' );
						}
						if ( resp.data.pricing.trial_requests > 0 ) {
							pricingParts.push( 'Free trial calls: ' + String( resp.data.pricing.trial_requests ) );
						}
						if ( pricingParts.length ) {
							var pricingP = document.createElement( 'p' );
							pricingP.className = 'description';
							pricingP.textContent = pricingParts.join( ' | ' );
							describeOutEl.appendChild( pricingP );
						}
					}

					var routes = Array.isArray( resp.data.routes ) ? resp.data.routes : [];
					if ( ! routes.length ) {
						var emptyP = document.createElement( 'p' );
						emptyP.textContent = 'No public routes returned.';
						describeOutEl.appendChild( emptyP );
						return;
					}

					var list = document.createElement( 'ul' );
					list.className = 'apiclay-mcp-list';
					routes.forEach( function ( rt ) {
						var li     = document.createElement( 'li' );
						var method = String( ( rt && rt.method ) || 'GET' ).toUpperCase();
						var rpath  = ( rt && typeof rt.path === 'string' ) ? rt.path : '';
						var code   = document.createElement( 'code' );
						code.textContent = method + ' ' + vendor + '/' + rpath.replace( /^\/+/, '' );
						li.appendChild( code );

						if ( rt && typeof rt.name === 'string' && rt.name.trim() ) {
							li.appendChild( document.createTextNode( ' ' + rt.name.trim() ) );
						}

						if ( vendor.toLowerCase() !== 'apiclay' && rpath ) {
							var addBtn = document.createElement( 'button' );
							addBtn.type = 'button';
							addBtn.className = 'button button-small';
							addBtn.textContent = 'Add to App';
							addBtn.addEventListener( 'click', function () {
								appendRouteToTextarea( method, vendor, rpath );
							} );
							li.appendChild( document.createTextNode( ' ' ) );
							li.appendChild( addBtn );
						}

						if ( rt && typeof rt.proxy_note === 'string' && rt.proxy_note.trim() ) {
							var proxyNote = document.createElement( 'div' );
							proxyNote.className = 'apiclay-route-note';
							proxyNote.textContent = 'Proxy: ' + rt.proxy_note.trim();
							li.appendChild( proxyNote );
						}

						if ( rt && typeof rt.browser_note === 'string' && rt.browser_note.trim() ) {
							var browserNote = document.createElement( 'div' );
							browserNote.className = 'apiclay-route-note';
							browserNote.textContent = 'Browser: ' + rt.browser_note.trim();
							li.appendChild( browserNote );
						}

						list.appendChild( li );
					} );
					describeOutEl.appendChild( list );
				} )
				.catch( function () {
					setStatus( searchStatusEl, i18n.requestError || 'Request failed.', true );
				} );
		}

		if ( searchBtn ) {
			searchBtn.addEventListener( 'click', function () {
				searchBtn.disabled = true;
				setStatus( searchStatusEl, i18n.working || 'Searching...', false );
				postAjax( 'apiclay_mcp_search', {
					query: searchQueryEl ? searchQueryEl.value.trim() : '',
					limit: 10,
				} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success || ! resp.data ) {
							setStatus( searchStatusEl, ( resp && resp.data && resp.data.message ) || 'Search failed.', true );
							return;
						}
						var results = Array.isArray( resp.data.results ) ? resp.data.results : [];
						setStatus( searchStatusEl, 'Found ' + results.length + ' API(s).', false );
						clearChildren( searchResultsEl );
						clearChildren( describeOutEl );

						if ( ! results.length ) {
							return;
						}
						var list = document.createElement( 'ul' );
						list.className = 'apiclay-mcp-list';
						results.forEach( function ( item ) {
							var li     = document.createElement( 'li' );
							var vendor = String( item.vendor || '' );
							var strong = document.createElement( 'strong' );
							strong.textContent = item.title || vendor;
							li.appendChild( strong );
							var metaText = ' (' + vendor + ')';
							if ( item.category ) {
								metaText += ' [' + String( item.category ) + ']';
							}
							li.appendChild( document.createTextNode( metaText + ' ' ) );

							var btn = document.createElement( 'button' );
							btn.type = 'button';
							btn.className = 'button button-small';
							btn.textContent = 'Inspect Routes';
							btn.addEventListener( 'click', function () {
								inspectVendor( vendor );
							} );
							li.appendChild( btn );
							list.appendChild( li );
						} );
						searchResultsEl.appendChild( list );
					} )
					.catch( function () {
						setStatus( searchStatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						searchBtn.disabled = false;
					} );
			} );
		}

		// Client Apps provisioning & listing.
		var createBtn     = document.getElementById( 'apiclay-mcp-create-btn' );
		var listAppsBtn   = document.getElementById( 'apiclay-mcp-list-apps-btn' );
		var appsStatusEl  = document.getElementById( 'apiclay-mcp-apps-status' );
		var appsOutputEl  = document.getElementById( 'apiclay-mcp-apps-output' );
		var appIdSetting  = document.getElementById( 'apiclay_client_app_id' );
		var callAppIdEl   = document.getElementById( 'apiclay-mcp-call-app-id' );

		var loadedClientApps = [];
		var seenAppCursors   = {};

		function renderClientAppsList( apps, nextCursor ) {
			clearChildren( appsOutputEl );

			if ( ! apps.length ) {
				var p = document.createElement( 'p' );
				p.textContent = 'No Client Apps found yet.';
				appsOutputEl.appendChild( p );
				return;
			}

			var list = document.createElement( 'ul' );
			list.className = 'apiclay-mcp-list';
			apps.forEach( function ( app ) {
				var li = document.createElement( 'li' );
				var id = String( app.app_id || '' );
				var label = document.createElement( 'strong' );
				label.textContent = ( app.name || id ) + ' ';
				li.appendChild( label );

				var code = document.createElement( 'code' );
				code.textContent = id;
				li.appendChild( code );

				var badge = document.createElement( 'span' );
				badge.className = app.paused ? 'apiclay-badge' : 'apiclay-badge apiclay-badge-ok';
				badge.textContent = app.paused ? 'Paused' : 'Active';
				li.appendChild( document.createTextNode( ' ' ) );
				li.appendChild( badge );

				var useBtn = document.createElement( 'button' );
				useBtn.type = 'button';
				useBtn.className = 'button button-small';
				useBtn.textContent = 'Use in Settings';
				useBtn.addEventListener( 'click', function () {
					if ( appIdSetting ) {
						appIdSetting.value = id;
					}
					if ( callAppIdEl ) {
						callAppIdEl.value = id;
					}
					setStatus( appsStatusEl, 'Filled ' + id + ' into Settings (click Save ApiClay Settings to persist).', false );
				} );
				li.appendChild( document.createTextNode( ' ' ) );
				li.appendChild( useBtn );

				var toggleBtn = document.createElement( 'button' );
				toggleBtn.type = 'button';
				toggleBtn.className = 'button button-small';
				toggleBtn.textContent = app.paused ? 'Resume' : 'Pause';
				toggleBtn.addEventListener( 'click', function () {
					toggleBtn.disabled = true;
					postAjax( 'apiclay_mcp_client_app_update', {
						app_id: id,
						paused: app.paused ? 'false' : 'true',
					} )
						.then( function ( uResp ) {
							if ( uResp && uResp.success ) {
								loadClientApps( '', false );
							} else {
								toggleBtn.disabled = false;
								setStatus( appsStatusEl, ( uResp && uResp.data && uResp.data.message ) || 'Update failed.', true );
							}
						} )
						.catch( function () {
							toggleBtn.disabled = false;
							setStatus( appsStatusEl, i18n.requestError || 'Request failed.', true );
						} );
				} );
				li.appendChild( document.createTextNode( ' ' ) );
				li.appendChild( toggleBtn );

				list.appendChild( li );
			} );
			appsOutputEl.appendChild( list );

			if ( nextCursor && ! seenAppCursors[ nextCursor ] ) {
				var moreBtn = document.createElement( 'button' );
				moreBtn.type = 'button';
				moreBtn.className = 'button';
				moreBtn.textContent = 'Load More Client Apps';
				moreBtn.addEventListener( 'click', function () {
					moreBtn.disabled = true;
					loadClientApps( nextCursor, true );
				} );
				appsOutputEl.appendChild( moreBtn );
			}
		}

		function loadClientApps( cursor, append ) {
			var cursorStr = ( typeof cursor === 'string' ) ? cursor.trim() : '';
			var isAppend  = Boolean( append && cursorStr );

			if ( isAppend ) {
				if ( seenAppCursors[ cursorStr ] ) {
					return;
				}
				seenAppCursors[ cursorStr ] = true;
			} else {
				loadedClientApps = [];
				seenAppCursors   = {};
			}

			if ( listAppsBtn ) {
				listAppsBtn.disabled = true;
			}
			setStatus( appsStatusEl, i18n.working || 'Loading Client Apps...', false );
			postAjax( 'apiclay_mcp_client_apps_list', isAppend ? { cursor: cursorStr } : {} )
				.then( function ( resp ) {
					if ( ! resp || ! resp.success || ! resp.data ) {
						setStatus( appsStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load Client Apps.', true );
						return;
					}
					var pageApps   = Array.isArray( resp.data.apps ) ? resp.data.apps : [];
					var nextCursor = ( typeof resp.data.next_cursor === 'string' && resp.data.next_cursor.trim() )
						? resp.data.next_cursor.trim()
						: '';

					if ( isAppend ) {
						loadedClientApps = loadedClientApps.concat( pageApps );
					} else {
						loadedClientApps = pageApps.slice();
					}

					setStatus( appsStatusEl, 'Loaded ' + loadedClientApps.length + ' Client App(s).', false );
					renderClientAppsList( loadedClientApps, nextCursor );
				} )
				.catch( function () {
					setStatus( appsStatusEl, i18n.requestError || 'Request failed.', true );
				} )
				.finally( function () {
					if ( listAppsBtn ) {
						listAppsBtn.disabled = false;
					}
				} );
		}

		if ( listAppsBtn ) {
			listAppsBtn.addEventListener( 'click', function () {
				loadClientApps( '', false );
			} );
		}

		if ( createBtn ) {
			createBtn.addEventListener( 'click', function () {
				var nameEl    = document.getElementById( 'apiclay-mcp-app-name' );
				var routesEl  = document.getElementById( 'apiclay-mcp-app-routes' );
				var originsEl = document.getElementById( 'apiclay-mcp-app-origins' );
				var saveEl    = document.getElementById( 'apiclay-mcp-save-app-id' );

				createBtn.disabled = true;
				setStatus( appsStatusEl, i18n.working || 'Provisioning Client App...', false );

				postAjax( 'apiclay_mcp_client_app_create', {
					name: nameEl ? nameEl.value.trim() : '',
					platform: 'web',
					routes: routesEl ? routesEl.value : '',
					web_origins: originsEl ? originsEl.value : '',
					save_app_id: saveEl && saveEl.checked ? '1' : '',
				} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success || ! resp.data ) {
							setStatus( appsStatusEl, ( resp && resp.data && resp.data.message ) || 'Provisioning failed.', true );
							return;
						}
						var newAppId = String( resp.data.app_id || '' );
						if ( newAppId && appIdSetting ) {
							appIdSetting.value = newAppId;
						}
						if ( newAppId && callAppIdEl ) {
							callAppIdEl.value = newAppId;
						}
						var firstRoute = ( Array.isArray( resp.data.calls ) && resp.data.calls[ 0 ] && resp.data.calls[ 0 ].call )
							? resp.data.calls[ 0 ].call
							: 'vendor/path';

						setStatus(
							appsStatusEl,
							'Created Client App ' + newAppId + ( resp.data.saved_to_settings ? ' and saved to WordPress Settings.' : '.' ),
							false
						);
						clearChildren( appsOutputEl );

						var shortcodePre  = document.createElement( 'pre' );
						var shortcodeCode = document.createElement( 'code' );
						shortcodePre.className = 'apiclay-code-block';
						shortcodeCode.textContent = '[apiclay_widget app_id="' + newAppId + '" route="' + firstRoute + '"]';
						shortcodePre.appendChild( shortcodeCode );
						appsOutputEl.appendChild( shortcodePre );
					} )
					.catch( function () {
						setStatus( appsStatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						createBtn.disabled = false;
					} );
			} );
		}

		// Test-Call API or Client App with Request Body support.
		var callBtn       = document.getElementById( 'apiclay-mcp-call-btn' );
		var directCallBtn = document.getElementById( 'apiclay-mcp-direct-call-btn' );
		var callStatusEl  = document.getElementById( 'apiclay-mcp-call-status' );
		var callOutputEl  = document.getElementById( 'apiclay-mcp-call-output' );
		var callMethodEl  = document.getElementById( 'apiclay-mcp-call-method' );
		var callBodyRowEl = document.getElementById( 'apiclay-mcp-call-body-row' );
		var callBodyEl    = document.getElementById( 'apiclay-mcp-call-body' );

		if ( callMethodEl && callBodyRowEl ) {
			var syncCallBodyRow = function () {
				var m      = String( callMethodEl.value || 'GET' ).toUpperCase();
				var hidden = ( m === 'GET' || m === 'HEAD' );
				callBodyRowEl.classList.toggle( 'apiclay-hidden', hidden );
				if ( hidden && callBodyEl ) {
					callBodyEl.value = '';
				}
			};
			callMethodEl.addEventListener( 'change', syncCallBodyRow );
			syncCallBodyRow();
		}

		function runMcpCall( actionName, triggerBtn, includeAppId ) {
			var vendorEl     = document.getElementById( 'apiclay-mcp-call-vendor' );
			var pathEl       = document.getElementById( 'apiclay-mcp-call-path' );
			var queryEl      = document.getElementById( 'apiclay-mcp-call-query' );
			var method       = callMethodEl ? String( callMethodEl.value || 'GET' ).toUpperCase() : 'GET';
			var isBodyHidden = Boolean( callBodyRowEl && callBodyRowEl.classList.contains( 'apiclay-hidden' ) );
			var bodyText     = ( callBodyEl && ! isBodyHidden ) ? callBodyEl.value.trim() : '';

			if ( ( method === 'GET' || method === 'HEAD' ) && bodyText !== '' ) {
				setStatus(
					callStatusEl,
					'A request body cannot be sent with ' + method + '. Choose another HTTP method or clear the request body.',
					true
				);
				return;
			}

			triggerBtn.disabled = true;
			setStatus( callStatusEl, i18n.working || 'Running API call...', false );
			var fields = {
				vendor: vendorEl ? vendorEl.value.trim() : '',
				path: pathEl ? pathEl.value.trim() : '',
				method: method,
				query: queryEl ? queryEl.value.trim() : '',
			};
			if ( bodyText !== '' ) {
				fields.body = bodyText;
			}
			if ( includeAppId ) {
				fields.app_id = callAppIdEl ? callAppIdEl.value.trim() : '';
			}
			postAjax( actionName, fields )
				.then( function ( resp ) {
					if ( ! resp || ! resp.success ) {
						setStatus( callStatusEl, ( resp && resp.data && resp.data.message ) || 'API call failed.', true );
						return;
					}
					setStatus( callStatusEl, 'Call returned HTTP ' + String( ( resp.data && resp.data.status ) || 200 ), false );
					var displayData = withFormattedDates( resp.data );
					if (
						displayData &&
						typeof displayData === 'object' &&
						displayData.body_encoding === 'base64' &&
						typeof displayData.body === 'string'
					) {
						var byteCount   = displayData.body_bytes || displayData.body.length;
						var contentType = displayData.content_type || 'application/octet-stream';
						displayData     = Object.assign( {}, displayData, {
							body: '[binary base64 payload omitted: ' + String( byteCount ) + ' bytes (' + String( contentType ) + ')]',
						} );
					}
					renderJsonBox( callOutputEl, displayData );
				} )
				.catch( function () {
					setStatus( callStatusEl, i18n.requestError || 'Request failed.', true );
				} )
				.finally( function () {
					triggerBtn.disabled = false;
				} );
		}

		if ( callBtn ) {
			callBtn.addEventListener( 'click', function () {
				runMcpCall( 'apiclay_mcp_client_app_call', callBtn, true );
			} );
		}

		if ( directCallBtn ) {
			directCallBtn.addEventListener( 'click', function () {
				runMcpCall( 'apiclay_mcp_call', directCallBtn, false );
			} );
		}

		// Live Account Balance & Pricing Catalog.
		var balanceBtn        = document.getElementById( 'apiclay-account-status-btn' );
		var pricingBtn        = document.getElementById( 'apiclay-pricing-catalog-btn' );
		var acctStatusEl      = document.getElementById( 'apiclay-account-pricing-status' );
		var balanceOutEl      = document.getElementById( 'apiclay-account-status-output' );
		var pricingOutEl      = document.getElementById( 'apiclay-pricing-catalog-output' );
		var accountDaysEl     = document.getElementById( 'apiclay-account-days' );
		var accountStartEl    = document.getElementById( 'apiclay-account-start-date' );
		var pricingCountryEl  = document.getElementById( 'apiclay-pricing-country' );

		if ( balanceBtn ) {
			balanceBtn.addEventListener( 'click', function () {
				balanceBtn.disabled = true;
				setStatus( acctStatusEl, i18n.working || 'Loading account status...', false );
				var tz = '';
				try {
					tz = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
				} catch ( _e ) {
					tz = '';
				}
				var fields = {};
				if ( tz ) {
					fields.tz = tz;
				}
				if ( accountDaysEl && accountDaysEl.value.trim() ) {
					fields.days = accountDaysEl.value.trim();
				}
				if ( accountStartEl && accountStartEl.value.trim() ) {
					fields.start_date = accountStartEl.value.trim();
				}
				postAjax( 'apiclay_account_status', fields )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success || ! resp.data ) {
							setStatus( acctStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load account status.', true );
							return;
						}
						var formatted = withFormattedDates( resp.data );
						var bal       = formatted.balance !== undefined ? String( formatted.balance ) : 'N/A';
						setStatus( acctStatusEl, 'Account balance: ' + bal + ' credits', false );
						clearChildren( balanceOutEl );

						var summaryBox = document.createElement( 'div' );
						summaryBox.className = 'apiclay-summary-box';
						appendSummaryRow( summaryBox, 'Available balance', bal + ' credits' );
						if ( formatted.timezone ) {
							appendSummaryRow( summaryBox, 'Time zone', formatted.timezone );
						}
						if ( Array.isArray( formatted.days ) ) {
							// The totals in the answer always cover 30 days, so the daily rows are added up instead.
							var sumDays = function ( name ) {
								return formatted.days.reduce( function ( sum, day ) {
									return sum + ( Number( day[ name ] ) || 0 );
								}, 0 );
							};
							var span    = formatted.days.length + '-day ';
							var refunds = sumDays( 'refund' );
							appendSummaryRow( summaryBox, span + 'net spend', Number( ( sumDays( 'debit' ) - refunds ).toFixed( 6 ) ) + ' credits' );
							appendSummaryRow( summaryBox, span + 'credits added', Number( sumDays( 'added' ).toFixed( 6 ) ) + ' credits' );
							appendSummaryRow( summaryBox, span + 'refunds', Number( refunds.toFixed( 6 ) ) + ' credits' );
						}
						balanceOutEl.appendChild( summaryBox );
						appendRawDetails( balanceOutEl, 'View full account summary JSON', formatted );
					} )
					.catch( function () {
						setStatus( acctStatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						balanceBtn.disabled = false;
					} );
			} );
		}

		if ( pricingBtn ) {
			pricingBtn.addEventListener( 'click', function () {
				pricingBtn.disabled = true;
				setStatus( acctStatusEl, i18n.working || 'Loading pricing catalog...', false );
				var fields  = {};
				var country = pricingCountryEl ? pricingCountryEl.value.trim().toUpperCase() : '';
				if ( country ) {
					fields.country = country;
				}
				postAjax( 'apiclay_pricing_catalog', fields )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success || ! resp.data ) {
							setStatus( acctStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load pricing catalog.', true );
							return;
						}
						clearChildren( pricingOutEl );

						if ( resp.data.available === false ) {
							var unavailMsg = resp.data.message || 'Pricing catalog is currently unavailable.';
							setStatus( acctStatusEl, unavailMsg, true );
							var warnP = document.createElement( 'p' );
							warnP.className = 'apiclay-status-err';
							warnP.textContent = unavailMsg;
							pricingOutEl.appendChild( warnP );
							return;
						}

						var options = Array.isArray( resp.data.options ) ? resp.data.options : [];
						setStatus(
							acctStatusEl,
							'Loaded pricing catalog (' + options.length + ' proxy option(s)' + ( country ? ' for ' + country : '' ) + ').',
							false
						);

						var metaP = document.createElement( 'p' );
						metaP.textContent =
							'Min cost/request: ' + String( resp.data.min_cost_per_request || 0 ) +
							' credits | Browser render fee: ' + String( resp.data.browser_render_fee || 0 ) +
							' credits | CAPTCHA fee: ' + String( resp.data.captcha_fee || 0 ) + ' credits';
						pricingOutEl.appendChild( metaP );

						if ( options.length ) {
							var list = document.createElement( 'ul' );
							list.className = 'apiclay-mcp-list';
							options.forEach( function ( opt ) {
								var li    = document.createElement( 'li' );
								var code  = document.createElement( 'code' );
								var label = String( opt.type || '' ) + ( opt.country ? ' (' + String( opt.country ) + ')' : ' (any country)' );
								code.textContent = label + ' - ' + String( opt.price_per_gb || 0 ) + ' credits/GB';
								li.appendChild( code );
								list.appendChild( li );
							} );
							pricingOutEl.appendChild( list );
						} else if ( country ) {
							var noneP = document.createElement( 'p' );
							noneP.textContent = 'No proxy pricing options found for country ' + country + '.';
							pricingOutEl.appendChild( noneP );
						}
					} )
					.catch( function () {
						setStatus( acctStatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						pricingBtn.disabled = false;
					} );
			} );
		}

		// Monitors & Websets quick actions.
		var monitorsBtn        = document.getElementById( 'apiclay-mcp-monitors-btn' );
		var websetsBtn         = document.getElementById( 'apiclay-mcp-websets-btn' );
		var automationStatusEl = document.getElementById( 'apiclay-mcp-automation-status' );
		var automationOutputEl = document.getElementById( 'apiclay-mcp-automation-output' );

		if ( monitorsBtn ) {
			monitorsBtn.addEventListener( 'click', function () {
				monitorsBtn.disabled = true;
				setStatus( automationStatusEl, i18n.working || 'Loading monitors...', false );
				postAjax( 'apiclay_mcp_monitor_list', {} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success ) {
							setStatus( automationStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load monitors.', true );
							return;
						}
						var rawPayload = ( resp.data && resp.data.body && typeof resp.data.body === 'object' )
							? resp.data.body
							: resp.data;
						var formatted  = withFormattedDates( rawPayload );
						var monitors   = ( formatted && Array.isArray( formatted.monitors ) ) ? formatted.monitors : [];
						setStatus( automationStatusEl, 'Loaded ' + monitors.length + ' monitor(s).', false );
						clearChildren( automationOutputEl );

						if ( monitors.length ) {
							var list = document.createElement( 'ul' );
							list.className = 'apiclay-mcp-list';
							monitors.forEach( function ( mon ) {
								var li     = document.createElement( 'li' );
								var strong = document.createElement( 'strong' );
								strong.textContent = ( mon.name || mon.monitor_id || 'Monitor' ) + ' ';
								li.appendChild( strong );

								if ( mon.monitor_id ) {
									var idCode = document.createElement( 'code' );
									idCode.textContent = String( mon.monitor_id );
									li.appendChild( idCode );
									li.appendChild( document.createTextNode( ' ' ) );
								}

								var badge = document.createElement( 'span' );
								badge.className = mon.active ? 'apiclay-badge apiclay-badge-ok' : 'apiclay-badge';
								badge.textContent = mon.active ? 'Active' : 'Paused';
								li.appendChild( badge );

								var meta = [];
								if ( mon.target && mon.target.vendor && mon.target.path ) {
									meta.push( String( mon.target.vendor ) + '/' + String( mon.target.path ).replace( /^\/+/, '' ) );
								}
								if ( mon.state && mon.state.last_change_at ) {
									var changed = formatDisplayDate( mon.state.last_change_at );
									if ( changed ) {
										meta.push( 'Last change: ' + changed );
									}
								}
								if ( meta.length ) {
									var note = document.createElement( 'div' );
									note.className = 'apiclay-route-note';
									note.textContent = meta.join( ' | ' );
									li.appendChild( note );
								}
								list.appendChild( li );
							} );
							automationOutputEl.appendChild( list );
						} else {
							var emptyP = document.createElement( 'p' );
							emptyP.textContent = 'No monitors found yet.';
							automationOutputEl.appendChild( emptyP );
						}

						appendRawDetails( automationOutputEl, 'View monitors JSON', formatted );
					} )
					.catch( function () {
						setStatus( automationStatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						monitorsBtn.disabled = false;
					} );
			} );
		}

		if ( websetsBtn ) {
			websetsBtn.addEventListener( 'click', function () {
				websetsBtn.disabled = true;
				setStatus( automationStatusEl, i18n.working || 'Loading websets...', false );
				postAjax( 'apiclay_mcp_webset_status', {} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success ) {
							setStatus( automationStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load websets.', true );
							return;
						}
						var rawPayload = ( resp.data && resp.data.body && typeof resp.data.body === 'object' )
							? resp.data.body
							: resp.data;
						var formatted  = withFormattedDates( rawPayload );
						var websets    = ( formatted && Array.isArray( formatted.websets ) ) ? formatted.websets : [];
						setStatus( automationStatusEl, 'Loaded ' + websets.length + ' webset(s).', false );
						clearChildren( automationOutputEl );

						if ( websets.length ) {
							var list = document.createElement( 'ul' );
							list.className = 'apiclay-mcp-list';
							websets.forEach( function ( ws ) {
								var li     = document.createElement( 'li' );
								var strong = document.createElement( 'strong' );
								strong.textContent = ( ws.name || ws.webset_id || 'Webset' ) + ' ';
								li.appendChild( strong );

								if ( ws.webset_id ) {
									var idCode = document.createElement( 'code' );
									idCode.textContent = String( ws.webset_id );
									li.appendChild( idCode );
									li.appendChild( document.createTextNode( ' ' ) );
								}

								var statusStr = String( ws.status || 'unknown' );
								var badge     = document.createElement( 'span' );
								badge.className = statusStr === 'done' ? 'apiclay-badge apiclay-badge-ok' : 'apiclay-badge';
								badge.textContent = statusStr;
								li.appendChild( badge );

								var meta = [];
								if ( ws.counts && typeof ws.counts === 'object' ) {
									var total  = ws.counts.total !== undefined ? ws.counts.total : 0;
									var done   = ws.counts.done !== undefined ? ws.counts.done : 0;
									var ok     = ws.counts.ok !== undefined ? ws.counts.ok : 0;
									var failed = ws.counts.failed !== undefined ? ws.counts.failed : 0;
									meta.push( 'Rows: ' + done + '/' + total + ' (' + ok + ' ok, ' + failed + ' failed)' );
								}
								if ( ws.created_at ) {
									var created = formatDisplayDate( ws.created_at );
									if ( created ) {
										meta.push( 'Created: ' + created );
									}
								}
								if ( meta.length ) {
									var note = document.createElement( 'div' );
									note.className = 'apiclay-route-note';
									note.textContent = meta.join( ' | ' );
									li.appendChild( note );
								}
								list.appendChild( li );
							} );
							automationOutputEl.appendChild( list );
						} else {
							var emptyP = document.createElement( 'p' );
							emptyP.textContent = 'No websets found yet.';
							automationOutputEl.appendChild( emptyP );
						}

						appendRawDetails( automationOutputEl, 'View websets JSON', formatted );
					} )
					.catch( function () {
						setStatus( automationStatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						websetsBtn.disabled = false;
					} );
			} );
		}
	} );
} )();
