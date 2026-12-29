/**
 * ApiClay WordPress Admin scripts:
 * - Test Connection, Clear Cache, Copy helpers
 * - Admin MCP Studio (API search, route inspection, 1-click Client App provisioning,
 *   pause/resume, and billed Client App test calls)
 *
 * All dynamic DOM nodes are built via document.createElement + textContent (zero innerHTML).
 */
( function () {
	'use strict';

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

	document.addEventListener( 'DOMContentLoaded', function () {
		var i18n = ( window.apiclayAdmin && window.apiclayAdmin.i18n ) || {};

		var testBtn    = document.getElementById( 'apiclay-test-connection-btn' );
		var testStatus = document.getElementById( 'apiclay-test-connection-status' );
		var apiKeyEl   = document.getElementById( 'apiclay_api_key' );

		if ( testBtn ) {
			testBtn.addEventListener( 'click', function () {
				testBtn.disabled = true;
				setStatus( testStatus, i18n.testing || 'Testing connection…', false );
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

		var clearBtn    = document.getElementById( 'apiclay-clear-cache-btn' );
		var clearStatus = document.getElementById( 'apiclay-clear-cache-status' );

		if ( clearBtn ) {
			clearBtn.addEventListener( 'click', function () {
				clearBtn.disabled = true;
				setStatus( clearStatus, i18n.clearing || 'Clearing cache…', false );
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

		// ── Admin MCP Studio ────────────────────────────────────────────────
		var searchBtn       = document.getElementById( 'apiclay-mcp-search-btn' );
		var searchQueryEl   = document.getElementById( 'apiclay-mcp-search-query' );
		var searchStatusEl  = document.getElementById( 'apiclay-mcp-search-status' );
		var searchResultsEl = document.getElementById( 'apiclay-mcp-search-results' );
		var describeOutEl   = document.getElementById( 'apiclay-mcp-describe-output' );

		function inspectVendor( vendor ) {
			setStatus( searchStatusEl, i18n.working || 'Inspecting API…', false );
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
						var method = String( rt.method || 'GET' ).toUpperCase();
						var rpath  = String( rt.path || rt.table || '' );
						var code   = document.createElement( 'code' );
						code.textContent = method + ' ' + vendor + '/' + rpath.replace( /^\/+/, '' );
						li.appendChild( code );

						if ( vendor.toLowerCase() !== 'apiclay' ) {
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
				setStatus( searchStatusEl, i18n.working || 'Searching…', false );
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
							li.appendChild( document.createTextNode( ' (' + vendor + ') ' ) );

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

		var createBtn     = document.getElementById( 'apiclay-mcp-create-btn' );
		var listAppsBtn   = document.getElementById( 'apiclay-mcp-list-apps-btn' );
		var appsStatusEl  = document.getElementById( 'apiclay-mcp-apps-status' );
		var appsOutputEl  = document.getElementById( 'apiclay-mcp-apps-output' );
		var appIdSetting  = document.getElementById( 'apiclay_client_app_id' );
		var callAppIdEl   = document.getElementById( 'apiclay-mcp-call-app-id' );

		function loadClientApps() {
			setStatus( appsStatusEl, i18n.working || 'Loading Client Apps…', false );
			postAjax( 'apiclay_mcp_client_apps_list', {} )
				.then( function ( resp ) {
					if ( ! resp || ! resp.success || ! resp.data ) {
						setStatus( appsStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load Client Apps.', true );
						return;
					}
					var apps = Array.isArray( resp.data.apps ) ? resp.data.apps : [];
					setStatus( appsStatusEl, 'Loaded ' + apps.length + ' Client App(s).', false );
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
							postAjax( 'apiclay_mcp_client_app_update', {
								app_id: id,
								paused: app.paused ? 'false' : 'true',
							} ).then( function ( uResp ) {
								if ( uResp && uResp.success ) {
									loadClientApps();
								} else {
									setStatus( appsStatusEl, ( uResp && uResp.data && uResp.data.message ) || 'Update failed.', true );
								}
							} );
						} );
						li.appendChild( document.createTextNode( ' ' ) );
						li.appendChild( toggleBtn );

						list.appendChild( li );
					} );
					appsOutputEl.appendChild( list );
				} )
				.catch( function () {
					setStatus( appsStatusEl, i18n.requestError || 'Request failed.', true );
				} );
		}

		if ( listAppsBtn ) {
			listAppsBtn.addEventListener( 'click', loadClientApps );
		}

		if ( createBtn ) {
			createBtn.addEventListener( 'click', function () {
				var nameEl    = document.getElementById( 'apiclay-mcp-app-name' );
				var routesEl  = document.getElementById( 'apiclay-mcp-app-routes' );
				var originsEl = document.getElementById( 'apiclay-mcp-app-origins' );
				var saveEl    = document.getElementById( 'apiclay-mcp-save-app-id' );

				createBtn.disabled = true;
				setStatus( appsStatusEl, i18n.working || 'Provisioning Client App…', false );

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

		var callBtn       = document.getElementById( 'apiclay-mcp-call-btn' );
		var directCallBtn = document.getElementById( 'apiclay-mcp-direct-call-btn' );
		var callStatusEl  = document.getElementById( 'apiclay-mcp-call-status' );
		var callOutputEl  = document.getElementById( 'apiclay-mcp-call-output' );

		function runMcpCall( actionName, triggerBtn, includeAppId ) {
			var vendorEl = document.getElementById( 'apiclay-mcp-call-vendor' );
			var pathEl   = document.getElementById( 'apiclay-mcp-call-path' );
			var methodEl = document.getElementById( 'apiclay-mcp-call-method' );
			var queryEl  = document.getElementById( 'apiclay-mcp-call-query' );

			triggerBtn.disabled = true;
			setStatus( callStatusEl, i18n.working || 'Running MCP call…', false );
			var fields = {
				vendor: vendorEl ? vendorEl.value.trim() : '',
				path: pathEl ? pathEl.value.trim() : '',
				method: methodEl ? methodEl.value : 'GET',
				query: queryEl ? queryEl.value.trim() : '',
			};
			if ( includeAppId ) {
				fields.app_id = callAppIdEl ? callAppIdEl.value.trim() : '';
			}
			postAjax( actionName, fields )
				.then( function ( resp ) {
					if ( ! resp || ! resp.success ) {
						setStatus( callStatusEl, ( resp && resp.data && resp.data.message ) || 'MCP call failed.', true );
						return;
					}
					setStatus( callStatusEl, 'Call returned HTTP ' + String( ( resp.data && resp.data.status ) || 200 ), false );
					renderJsonBox( callOutputEl, resp.data );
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

		// ── Live Account Balance & Pricing Catalog (/v1/account/status & /v1/pricing/catalog) ──
		var balanceBtn    = document.getElementById( 'apiclay-account-status-btn' );
		var pricingBtn    = document.getElementById( 'apiclay-pricing-catalog-btn' );
		var acctStatusEl  = document.getElementById( 'apiclay-account-pricing-status' );
		var balanceOutEl  = document.getElementById( 'apiclay-account-status-output' );
		var pricingOutEl  = document.getElementById( 'apiclay-pricing-catalog-output' );

		if ( balanceBtn ) {
			balanceBtn.addEventListener( 'click', function () {
				balanceBtn.disabled = true;
				setStatus( acctStatusEl, i18n.working || 'Loading account status…', false );
				var tz = '';
				try {
					tz = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
				} catch ( _e ) {
					tz = '';
				}
				postAjax( 'apiclay_account_status', tz ? { tz: tz } : {} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success || ! resp.data ) {
							setStatus( acctStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load account status.', true );
							return;
						}
						var bal = resp.data.balance !== undefined ? String( resp.data.balance ) : 'N/A';
						setStatus( acctStatusEl, 'Account balance: ' + bal + ' credits', false );
						clearChildren( balanceOutEl );

						var summary = document.createElement( 'p' );
						var strong  = document.createElement( 'strong' );
						strong.textContent = 'Available Balance: ';
						summary.appendChild( strong );
						summary.appendChild( document.createTextNode( bal + ' credits' ) );
						balanceOutEl.appendChild( summary );

						var detailsWrap = document.createElement( 'div' );
						renderJsonBox( detailsWrap, resp.data );
						balanceOutEl.appendChild( detailsWrap );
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
				setStatus( acctStatusEl, i18n.working || 'Loading pricing catalog…', false );
				postAjax( 'apiclay_pricing_catalog', {} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success || ! resp.data ) {
							setStatus( acctStatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load pricing catalog.', true );
							return;
						}
						var options = Array.isArray( resp.data.options ) ? resp.data.options : [];
						setStatus( acctStatusEl, 'Loaded pricing catalog (' + options.length + ' proxy option(s)).', false );
						clearChildren( pricingOutEl );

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
								var li = document.createElement( 'li' );
								var code = document.createElement( 'code' );
								var label = String( opt.type || '' ) + ( opt.country ? ' (' + String( opt.country ) + ')' : ' (any country)' );
								code.textContent = label + ' - ' + String( opt.price_per_gb || 0 ) + ' credits/GB';
								li.appendChild( code );
								list.appendChild( li );
							} );
							pricingOutEl.appendChild( list );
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

		// ── Monitors & Websets MCP Quick Actions ─────────────────────────────
		var monitorsBtn = document.getElementById( 'apiclay-mcp-monitors-btn' );
		var websetsBtn  = document.getElementById( 'apiclay-mcp-websets-btn' );
		var v2StatusEl  = document.getElementById( 'apiclay-mcp-v2-status' );
		var v2OutputEl  = document.getElementById( 'apiclay-mcp-v2-output' );

		if ( monitorsBtn ) {
			monitorsBtn.addEventListener( 'click', function () {
				monitorsBtn.disabled = true;
				setStatus( v2StatusEl, i18n.working || 'Loading monitors…', false );
				postAjax( 'apiclay_mcp_monitor_list', {} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success ) {
							setStatus( v2StatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load monitors.', true );
							return;
						}
						setStatus( v2StatusEl, 'Loaded monitors from /v1/mcp.', false );
						renderJsonBox( v2OutputEl, resp.data );
					} )
					.catch( function () {
						setStatus( v2StatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						monitorsBtn.disabled = false;
					} );
			} );
		}

		if ( websetsBtn ) {
			websetsBtn.addEventListener( 'click', function () {
				websetsBtn.disabled = true;
				setStatus( v2StatusEl, i18n.working || 'Loading websets…', false );
				postAjax( 'apiclay_mcp_webset_status', {} )
					.then( function ( resp ) {
						if ( ! resp || ! resp.success ) {
							setStatus( v2StatusEl, ( resp && resp.data && resp.data.message ) || 'Failed to load websets.', true );
							return;
						}
						setStatus( v2StatusEl, 'Loaded websets from /v1/mcp.', false );
						renderJsonBox( v2OutputEl, resp.data );
					} )
					.catch( function () {
						setStatus( v2StatusEl, i18n.requestError || 'Request failed.', true );
					} )
					.finally( function () {
						websetsBtn.disabled = false;
					} );
			} );
		}
	} );
} )();
