/**
 * Gutenberg Editor registration for apiclay/data-block.
 *
 * Uses WordPress built-in wp.* globals directly (no build pipeline required).
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! wp.components ) {
		return;
	}

	var registerBlockType = wp.blocks.registerBlockType;
	var el                = wp.element.createElement;
	var Fragment          = wp.element.Fragment;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps     = wp.blockEditor.useBlockProps;
	var PanelBody         = wp.components.PanelBody;
	var SelectControl     = wp.components.SelectControl;
	var TextControl       = wp.components.TextControl;
	var TextareaControl   = wp.components.TextareaControl;
	var RangeControl      = wp.components.RangeControl;
	var Notice            = wp.components.Notice;
	var Button            = wp.components.Button;
	var useState          = wp.element.useState;
	var ServerSideRender  = wp.serverSideRender;
	var __                = wp.i18n ? wp.i18n.__ : function ( text ) { return text; };

	var ComboboxControl   = wp.components.ComboboxControl;
	var useRef            = wp.element.useRef;
	var page              = window.apiclayBlock || {};
	var found             = {};

	// Free calls: search the marketplace, and read the routes of one API.
	function ask( tool, input ) {
		var key = tool + JSON.stringify( input );
		if ( ! found[ key ] ) {
			var body = new FormData();
			body.append( 'action', 'apiclay_tool' );
			body.append( 'nonce', page.nonce );
			body.append( 'tool', tool );
			body.append( 'input', JSON.stringify( input ) );
			found[ key ] = fetch( page.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( res ) { return res.json(); } )
				.then( function ( answer ) {
					if ( ! answer.success ) {
						throw new Error( answer.data && answer.data.message );
					}
					return answer.data;
				} )
				.catch( function ( err ) {
					delete found[ key ];
					throw err;
				} );
		}
		return found[ key ];
	}

	// Search box for administrators. It fills the typed fields below it, which stay.
	function ApiSearch( props ) {
		var apis    = useState( [] );
		var routes  = useState( [] );
		var vendor  = useState( '' );
		var message = useState( '' );
		var timer   = useRef( null );
		var latest  = useRef( 0 );

		function search( words ) {
			words = String( words || '' ).trim().toLowerCase();
			clearTimeout( timer.current );
			if ( words.length < 3 || /apiclay_[a-z0-9]/.test( words ) ) {
				return;
			}
			var mine = ++latest.current;
			timer.current = setTimeout( function () {
				message[ 1 ]( __( 'Searching...', 'apiclay' ) );
				ask( 'search', { q: words } ).then( function ( data ) {
					if ( mine !== latest.current ) {
						return;
					}
					var list = ( data.results || [] ).map( function ( api ) {
						return { value: api.vendor, label: ( api.title || api.vendor ) + ' (' + api.vendor + ') ' + words };
					} );
					apis[ 1 ]( list );
					message[ 1 ]( list.length ? '' : __( 'No API found. Try another word.', 'apiclay' ) );
				} ).catch( function ( err ) { message[ 1 ]( err.message || __( 'The search did not work.', 'apiclay' ) ); } );
			}, 1000 );
		}

		function choose( name ) {
			vendor[ 1 ]( name || '' );
			routes[ 1 ]( [] );
			if ( ! name ) {
				return;
			}
			message[ 1 ]( __( 'Loading the routes...', 'apiclay' ) );
			ask( 'describe', { vendor: name } ).then( function ( api ) {
				var list = ( api.routes || [] ).filter( function ( route ) {
					return route.kind !== 'swagger' && ( route.method === 'GET' || route.method === 'POST' );
				} );
				routes[ 1 ]( list );
				message[ 1 ]( list.length ? '' : __( 'This API has no list of routes. Type the path below.', 'apiclay' ) );
				props.onVendor( name );
			} ).catch( function ( err ) { message[ 1 ]( err.message || __( 'The routes could not be loaded.', 'apiclay' ) ); } );
		}

		return el(
			Fragment,
			null,
			el( ComboboxControl, {
				label: __( 'Search for an API', 'apiclay' ),
				value: vendor[ 0 ],
				options: apis[ 0 ],
				onFilterValueChange: search,
				onChange: choose,
				help: message[ 0 ] || __( 'Type at least 3 letters. Searching is free.', 'apiclay' ),
			} ),
			routes[ 0 ].length
				? el( SelectControl, {
					label: __( 'Route', 'apiclay' ),
					value: '',
					options: [ { label: __( 'Choose a route', 'apiclay' ), value: '' } ].concat( routes[ 0 ].map( function ( route, i ) {
						return { label: route.method + ' ' + ( route.name || route.path ), value: String( i ) };
					} ) ),
					onChange: function ( i ) {
						if ( i !== '' ) {
							props.onRoute( vendor[ 0 ], routes[ 0 ][ Number( i ) ] );
						}
					},
				} )
				: null
		);
	}

	// The inputs of a route with the values of its example.
	function exampleInputs( route ) {
		var example = route.example || {};
		return ( route.method === 'POST' ? example.body : example.query ) || {};
	}

	registerBlockType( 'apiclay/data-block', {
		edit: function ( props ) {
			var attributes    = props.attributes;
			var setAttributes = props.setAttributes;
			var mode          = attributes.mode || 'gateway';
			var blockProps    = useBlockProps( { className: 'apiclay-editor-block' } );
			// The preview is a paid call, so it runs only when the button is pressed, with the settings of that moment.
			var previewState = useState( { run: 0, attributes: null } );
			var shown        = previewState[ 0 ];
			var setShown     = previewState[ 1 ];

			var modeFields = [];

			if ( mode === 'gateway' ) {
				var currentMethod = ( attributes.method || 'GET' ).toUpperCase();
				if ( page.nonce ) {
					modeFields.push( el( ApiSearch, {
						key: 'search',
						onVendor: function ( name ) { setAttributes( { vendor: name } ); },
						onRoute: function ( name, route ) {
							var inputs = exampleInputs( route );
							setAttributes( {
								vendor: name,
								path: String( route.path || '' ).replace( /^\/+/, '' ),
								method: route.method,
								query: route.method === 'GET' ? new URLSearchParams( inputs ).toString() : '',
								body: route.method === 'POST' ? JSON.stringify( inputs ) : '',
							} );
						},
					} ) );
				}
				modeFields.push(
					el( TextControl, {
						key: 'vendor',
						label: __( 'Vendor username', 'apiclay' ),
						value: attributes.vendor || '',
						placeholder: 'weather',
						onChange: function ( val ) { setAttributes( { vendor: val } ); },
					} ),
					el( TextControl, {
						key: 'path',
						label: __( 'Route path', 'apiclay' ),
						value: attributes.path || '',
						placeholder: 'forecast',
						onChange: function ( val ) { setAttributes( { path: val } ); },
					} ),
					el( SelectControl, {
						key: 'method',
						label: __( 'HTTP method', 'apiclay' ),
						value: currentMethod,
						options: [
							{ label: 'GET', value: 'GET' },
							{ label: 'POST', value: 'POST' },
						],
						onChange: function ( val ) {
							var next = { method: val };
							if ( String( val || 'GET' ).toUpperCase() === 'GET' ) {
								next.body = '';
							}
							setAttributes( next );
						},
					} ),
					el( TextControl, {
						key: 'query',
						label: __( 'Query string', 'apiclay' ),
						value: attributes.query || '',
						placeholder: 'city=London&units=metric',
						onChange: function ( val ) { setAttributes( { query: val } ); },
					} )
				);
				if ( currentMethod !== 'GET' ) {
					modeFields.push(
						el( TextareaControl, {
							key: 'body',
							label: __( 'Request body (JSON)', 'apiclay' ),
							value: attributes.body || '',
							placeholder: '{"key":"value"}',
							help: __( 'Optional JSON object sent with non-GET requests.', 'apiclay' ),
							onChange: function ( val ) { setAttributes( { body: val } ); },
						} )
					);
				}
				modeFields.push(
					el( TextControl, {
						key: 'field',
						label: __( 'Dot-path field (optional)', 'apiclay' ),
						value: attributes.field || '',
						placeholder: 'data.temperature',
						onChange: function ( val ) { setAttributes( { field: val } ); },
					} ),
					el( RangeControl, {
						key: 'cacheTtl',
						label: __( 'Cache duration (seconds)', 'apiclay' ),
						value: typeof attributes.cacheTtl === 'number' ? attributes.cacheTtl : 300,
						min: 0,
						max: 86400,
						step: 60,
						onChange: function ( val ) { setAttributes( { cacheTtl: Number( val ) || 0 } ); },
					} )
				);
			} else if ( mode === 'extract' ) {
				modeFields.push(
					el( TextControl, {
						key: 'extractUrl',
						label: __( 'Target webpage URL', 'apiclay' ),
						value: attributes.extractUrl || '',
						placeholder: 'https://example.com/article',
						onChange: function ( val ) { setAttributes( { extractUrl: val } ); },
					} ),
					el( SelectControl, {
						key: 'extractFormat',
						label: __( 'Output format', 'apiclay' ),
						value: attributes.extractFormat || 'markdown',
						options: [
							{ label: __( 'Markdown', 'apiclay' ), value: 'markdown' },
							{ label: __( 'Visible text', 'apiclay' ), value: 'text' },
							{ label: __( 'Semantic tree', 'apiclay' ), value: 'semantic_tree' },
							{ label: __( 'Structured JSON', 'apiclay' ), value: 'json' },
							{ label: __( 'Embedded page JSON', 'apiclay' ), value: 'page_json' },
							{ label: __( 'Captured API JSON (XHR)', 'apiclay' ), value: 'xhr_json' },
							{ label: __( 'Extracted links', 'apiclay' ), value: 'links' },
						],
						onChange: function ( val ) { setAttributes( { extractFormat: val } ); },
					} ),
					el( SelectControl, {
						key: 'extractRender',
						label: __( 'Render mode', 'apiclay' ),
						value: attributes.extractRender || 'auto',
						options: [
							{ label: __( 'Auto (uses a browser only when needed)', 'apiclay' ), value: 'auto' },
							{ label: __( 'Static HTTP (fastest, no browser fee)', 'apiclay' ), value: 'static' },
							{ label: __( 'JavaScript browser', 'apiclay' ), value: 'js' },
						],
						onChange: function ( val ) { setAttributes( { extractRender: val } ); },
					} ),
					el( TextControl, {
						key: 'selector',
						label: __( 'CSS selector (optional)', 'apiclay' ),
						value: attributes.selector || '',
						placeholder: 'main, article',
						onChange: function ( val ) { setAttributes( { selector: val } ); },
					} ),
					el( RangeControl, {
						key: 'cacheTtl',
						label: __( 'Cache duration (seconds)', 'apiclay' ),
						value: typeof attributes.cacheTtl === 'number' ? attributes.cacheTtl : 3600,
						min: 0,
						max: 86400,
						step: 300,
						onChange: function ( val ) { setAttributes( { cacheTtl: Number( val ) || 0 } ); },
					} )
				);
			} else {
				modeFields.push(
					el( Notice, {
						key: 'clientNotice',
						status: 'info',
						isDismissible: false,
					}, __( 'Client App mode runs in the visitor browser using a public app_* ID only. Never paste an apiclay_* API key here.', 'apiclay' ) ),
					page.widgets && page.widgets.length
						? el( SelectControl, {
							key: 'widgetId',
							label: __( 'Saved widget', 'apiclay' ),
							value: attributes.widgetId || '',
							options: [ { label: __( 'None, use the fields below', 'apiclay' ), value: '' } ].concat( page.widgets ),
							help: __( 'Make and change widgets in ApiClay > Widgets.', 'apiclay' ),
							onChange: function ( val ) { setAttributes( { widgetId: val } ); },
						} )
						: null,
					el( TextControl, {
						key: 'appId',
						label: __( 'Public Client App ID (Optional override)', 'apiclay' ),
						value: attributes.appId || '',
						placeholder: 'app_...',
						help: __( 'Leave blank to use the default Client App ID from ApiClay Settings.', 'apiclay' ),
						onChange: function ( val ) { setAttributes( { appId: val } ); },
					} ),
					el( TextControl, {
						key: 'widgetRoute',
						label: __( 'Route (vendor/path)', 'apiclay' ),
						value: attributes.widgetRoute || '',
						placeholder: 'recipeapi/search',
						onChange: function ( val ) { setAttributes( { widgetRoute: val } ); },
					} ),
					el( SelectControl, {
						key: 'clientMethod',
						label: __( 'HTTP method', 'apiclay' ),
						value: ( attributes.method || 'GET' ).toUpperCase(),
						options: [
							{ label: 'GET', value: 'GET' },
							{ label: 'POST', value: 'POST' },
						],
						onChange: function ( val ) { setAttributes( { method: val } ); },
					} ),
					el( TextareaControl, {
						key: 'widgetParams',
						label: __( 'Parameters JSON', 'apiclay' ),
						value: attributes.widgetParams || '{}',
						onChange: function ( val ) { setAttributes( { widgetParams: val } ); },
					} ),
					el( TextControl, {
						key: 'field',
						label: __( 'Dot-Path Field (Optional)', 'apiclay' ),
						value: attributes.field || '',
						placeholder: 'results',
						onChange: function ( val ) { setAttributes( { field: val } ); },
					} ),
					el( TextControl, {
						key: 'widgetTitle',
						label: __( 'Widget Title (Optional)', 'apiclay' ),
						value: attributes.widgetTitle || '',
						onChange: function ( val ) { setAttributes( { widgetTitle: val } ); },
					} )
				);
			}

			var preview;
			if ( mode === 'client_app' ) {
				preview = el(
					'div',
					{ className: 'apiclay-editor-preview' },
					el( 'strong', null, __( 'ApiClay Client App Widget', 'apiclay' ) ),
					el(
						'p',
						null,
						attributes.widgetId
							? __( 'Saved widget: ', 'apiclay' ) + ( ( page.widgets || [] ).filter( function ( w ) { return w.value === attributes.widgetId; } ).map( function ( w ) { return w.label; } )[ 0 ] || __( 'deleted', 'apiclay' ) )
							: attributes.widgetRoute
							? __( 'Route: ', 'apiclay' ) + attributes.widgetRoute
							: __( 'Configure a Client App route (vendor/path) in the block sidebar.', 'apiclay' )
					)
				);
			} else if ( ServerSideRender ) {
				var changed = shown.attributes && JSON.stringify( shown.attributes ) !== JSON.stringify( attributes );
				preview = el(
					'div',
					{ className: 'apiclay-editor-preview' },
					el( 'strong', null, __( 'ApiClay Data Block', 'apiclay' ) ),
					el(
						'p',
						null,
						changed
							? __( 'The settings have changed. Run the preview again to see the new result.', 'apiclay' )
							: __( 'A preview makes a real API call and uses your ApiClay credits.', 'apiclay' )
					),
					el( Button, {
						variant: 'secondary',
						onClick: function () { setShown( { run: shown.run + 1, attributes: attributes } ); },
					}, __( 'Run preview', 'apiclay' ) ),
					shown.attributes
						? el( ServerSideRender, {
							key: 'run-' + shown.run,
							block: 'apiclay/data-block',
							attributes: shown.attributes,
						} )
						: null
				);
			} else {
				preview = el(
					'div',
					{ className: 'apiclay-editor-preview' },
					el( 'strong', null, __( 'ApiClay Data Block', 'apiclay' ) )
				);
			}

			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'ApiClay Configuration', 'apiclay' ), initialOpen: true },
						el( SelectControl, {
							label: __( 'Data source mode', 'apiclay' ),
							value: mode,
							options: [
								{ label: __( 'Server-side API route', 'apiclay' ), value: 'gateway' },
								{ label: __( 'Webpage extraction', 'apiclay' ), value: 'extract' },
								{ label: __( 'Client App widget (browser-safe)', 'apiclay' ), value: 'client_app' },
							],
							onChange: function ( val ) {
								var next = { mode: val };
								if ( val === 'client_app' ) {
									next.method = 'GET';
									next.body   = '';
								} else if ( val === 'gateway' && ( attributes.method || 'GET' ).toUpperCase() === 'GET' ) {
									next.body = '';
								}
								setAttributes( next );
							},
						} ),
						modeFields,
						mode !== 'client_app'
							? el( TextControl, {
								label: __( 'Fallback Text on Error (Optional)', 'apiclay' ),
								value: attributes.fallback || '',
								onChange: function ( val ) { setAttributes( { fallback: val } ); },
							} )
							: null
					)
				),
				el( 'div', blockProps, preview )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
