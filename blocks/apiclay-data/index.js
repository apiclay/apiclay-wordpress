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
	var ServerSideRender  = wp.serverSideRender;
	var __                = wp.i18n ? wp.i18n.__ : function ( text ) { return text; };

	registerBlockType( 'apiclay/data-block', {
		edit: function ( props ) {
			var attributes    = props.attributes;
			var setAttributes = props.setAttributes;
			var mode          = attributes.mode || 'gateway';
			var blockProps    = useBlockProps( { className: 'apiclay-editor-block' } );

			var modeFields = [];

			if ( mode === 'gateway' ) {
				var currentMethod = ( attributes.method || 'GET' ).toUpperCase();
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
							{ label: __( 'Auto (static first, promotes to JS browser if needed)', 'apiclay' ), value: 'auto' },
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
						attributes.widgetRoute
							? __( 'Route: ', 'apiclay' ) + attributes.widgetRoute
							: __( 'Configure a Client App route (vendor/path) in the block sidebar.', 'apiclay' )
					)
				);
			} else if ( ServerSideRender ) {
				preview = el( ServerSideRender, {
					block: 'apiclay/data-block',
					attributes: attributes,
				} );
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
