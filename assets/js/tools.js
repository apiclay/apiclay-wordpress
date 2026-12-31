/**
 * The tabs of the ApiClay page.
 *
 * Every text goes through textContent, so an answer of an API or a web page can never run as code here.
 * A press on "Read", "Get data" or "Start" uses credits. Everything else is free, and the page says so.
 */
( function () {
	'use strict';

	var page    = window.apiclayTools || {};
	var __      = window.wp.i18n.__;
	var _n      = window.wp.i18n._n;
	var sprintf = window.wp.i18n.sprintf;
	var nextId  = 0;

	/* Small helpers */

	function h( tag, attrs ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( name ) {
			var value = attrs[ name ];
			if ( value === null || value === undefined || value === false ) {
				return;
			}
			if ( name === 'text' ) {
				node.textContent = value;
			} else if ( name.slice( 0, 2 ) === 'on' ) {
				node.addEventListener( name.slice( 2 ), value );
			} else if ( name === 'value' ) {
				node.value = value;
			} else {
				node.setAttribute( name, value === true ? '' : value );
			}
		} );
		Array.prototype.slice.call( arguments, 2 ).flat().forEach( function ( child ) {
			if ( child !== null && child !== undefined && child !== false ) {
				node.append( child );
			}
		} );
		return node;
	}

	async function post( tool, input ) {
		var body = new FormData();
		body.append( 'action', 'apiclay_tool' );
		body.append( 'nonce', page.nonce );
		body.append( 'tool', tool );
		body.append( 'input', JSON.stringify( input || {} ) );
		var answer = null;
		try {
			var res = await fetch( page.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } );
			answer  = await res.json();
		} catch ( _err ) {
			throw new Error( __( 'Your site did not answer. Reload the page and look at the result before you try again.', 'apiclay' ) );
		}
		if ( ! answer || ! answer.success ) {
			var problem  = ( answer && answer.data ) || {};
			var err      = new Error( problem.message || __( 'You were signed out, or the page is too old. Reload it.', 'apiclay' ) );
			err.code     = problem.code || '';
			err.edit     = problem.edit || '';
			throw err;
		}
		return answer.data;
	}

	function statusLine() {
		var node = h( 'p', { class: 'ac-status', role: 'status', 'aria-live': 'polite' } );
		return {
			node: node,
			say: function ( text, kind ) {
				node.className = 'ac-status' + ( kind ? ' ac-' + kind : '' );
				node.replaceChildren( text || '' );
			},
			add: function ( child ) {
				node.append( ' ', child );
			},
		};
	}

	// Runs one job for a button: no second press while it works, and every error as a message.
	async function run( button, status, words, job ) {
		if ( button.getAttribute( 'aria-busy' ) === 'true' ) {
			return;
		}
		button.setAttribute( 'aria-busy', 'true' );
		button.disabled = true;
		status.say( words, 'busy' );
		try {
			var done = await job();
			status.say( typeof done === 'string' ? done : '', 'ok' );
		} catch ( err ) {
			status.say( err.message, 'error' );
			if ( err.code === 'apiclay_route_not_allowed' && err.route ) {
				status.add( allowButton( err.route, status ) );
			}
			if ( err.edit ) {
				status.add( h( 'a', { href: err.edit, target: '_blank', rel: 'noopener', text: __( 'Open it', 'apiclay' ) } ) );
			}
		} finally {
			button.removeAttribute( 'aria-busy' );
			button.disabled = false;
		}
	}

	function allowButton( route, status ) {
		var button = h( 'button', {
			type: 'button',
			class: 'ac-small',
			text: __( 'Add it to the allowed routes', 'apiclay' ),
			onclick: function () {
				run( button, status, __( 'Adding...', 'apiclay' ), async function () {
					await post( 'allow_route', { route: route } );
					return __( 'Added. Press the button again.', 'apiclay' );
				} );
			},
		} );
		return button;
	}

	async function forRoute( route, job ) {
		try {
			return await job();
		} catch ( err ) {
			err.route = route;
			throw err;
		}
	}

	function field( label, input, hint, wide ) {
		if ( ! input.id ) {
			input.id = 'ac-field-' + ( ++nextId );
		}
		if ( hint ) {
			input.setAttribute( 'aria-describedby', input.id + '-hint' );
		}
		return h( 'div', { class: 'ac-field' + ( wide ? ' ac-wide' : '' ) },
			h( 'label', { for: input.id, text: label } ),
			input,
			hint ? h( 'span', { class: 'ac-hint', id: input.id + '-hint', text: hint } ) : null
		);
	}

	function select( options, value, onchange ) {
		return h( 'select', { onchange: onchange }, options.map( function ( option ) {
			return h( 'option', { value: option[ 0 ], text: option[ 1 ], selected: option[ 0 ] === value } );
		} ) );
	}

	function setOptions( node, options, value ) {
		node.replaceChildren.apply( node, options.map( function ( option ) {
			return h( 'option', { value: option[ 0 ], text: option[ 1 ], selected: option[ 0 ] === value } );
		} ) );
	}

	function check( label, on, onchange ) {
		var input = h( 'input', { type: 'checkbox', onchange: onchange } );
		input.checked = Boolean( on );
		return { input: input, node: h( 'label', { class: 'ac-check' }, input, h( 'span', { text: label } ) ) };
	}

	function card( title, words ) {
		return h( 'section', { class: 'ac-card' },
			title ? h( 'h2', { text: title } ) : null,
			words ? h( 'p', { text: words } ) : null,
			Array.prototype.slice.call( arguments, 2 )
		);
	}

	function fold( title, children, open ) {
		return h( 'details', { class: 'ac-fold', open: open }, h( 'summary', { text: title } ), h( 'div', { class: 'ac-fold-body' }, children ) );
	}

	function waiting() {
		return [ 0, 1, 2 ].map( function () {
			return h( 'div', { class: 'ac-loading', 'aria-hidden': 'true' } );
		} );
	}

	// "Delete" needs a second press within a few seconds.
	function twice( label, ask, job, cls ) {
		var timer  = null;
		var button = h( 'button', {
			type: 'button',
			class: 'ac-small ' + ( cls || '' ),
			text: label,
			onclick: function () {
				clearTimeout( timer );
				if ( button.textContent === ask ) {
					button.textContent = label;
					job( button );
					return;
				}
				button.textContent = ask;
				timer = setTimeout( function () { button.textContent = label; }, 6000 );
			},
		} );
		return button;
	}

	function number( value, digits ) {
		return Number( value ).toLocaleString( undefined, { maximumFractionDigits: digits === undefined ? 4 : digits } );
	}

	function when( seconds ) {
		return seconds ? new Date( seconds * 1000 ).toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } ) : __( 'not yet', 'apiclay' );
	}

	function short( value, max ) {
		var text = typeof value === 'string' ? value : JSON.stringify( value );
		text = text === undefined || text === null ? '' : text.replace( /<[^>]*>/g, ' ' ).replace( /\s+/g, ' ' ).trim();
		return text.length > ( max || 90 ) ? text.slice( 0, max || 90 ) + '...' : text;
	}

	async function copy( text, button ) {
		var label = button.textContent;
		try {
			await navigator.clipboard.writeText( text );
			button.textContent = __( 'Copied', 'apiclay' );
		} catch ( _err ) {
			button.textContent = __( 'Copying is blocked', 'apiclay' );
		}
		setTimeout( function () { button.textContent = label; }, 1500 );
	}

	function linksIn( text ) {
		var seen = {};
		return ( text.match( /https?:\/\/[^\s<>"']+/gi ) || [] ).map( function ( link ) {
			return link.replace( /[),.;]+$/, '' );
		} ).filter( function ( link ) {
			var is_new = ! seen[ link ];
			seen[ link ] = true;
			return is_new;
		} );
	}

	/* Reading the answer of an API */

	// "a.0.b" for the plugin's own fields, from "a[0].b" as monitors write it.
	function dots( path ) {
		return path.replace( /\[(\d+)\]/g, '.$1' );
	}

	function valueAt( data, path ) {
		return dots( path ).split( '.' ).filter( function ( key ) { return key !== ''; } ).reduce( function ( value, key ) {
			return value !== null && typeof value === 'object' && Object.prototype.hasOwnProperty.call( value, key ) ? value[ key ] : undefined;
		}, data );
	}

	function join( path, key, inList ) {
		return inList ? path + '[' + key + ']' : ( path ? path + '.' : '' ) + key;
	}

	// Every place in the answer: single values, or with "groups" the lists and records.
	function placesIn( data, groups ) {
		var out = [];
		( function walk( value, path, depth ) {
			var isGroup = value !== null && typeof value === 'object';
			if ( out.length >= 200 || depth > 6 ) {
				return;
			}
			if ( path && isGroup === Boolean( groups ) && value !== null && value !== '' ) {
				out.push( { path: path, value: value } );
			}
			if ( ! isGroup ) {
				return;
			}
			var keys = Object.keys( value );
			( Array.isArray( value ) ? keys.slice( 0, groups ? 1 : 3 ) : keys ).forEach( function ( key ) {
				if ( Array.isArray( value ) || /^[A-Za-z0-9_-]+$/.test( key ) ) {
					walk( value[ key ], join( path, key, Array.isArray( value ) ), depth + 1 );
				}
			} );
		} )( data, '', 0 );
		return out;
	}

	function placeOptions( data, groups ) {
		return placesIn( data, groups ).map( function ( place ) {
			var what = Array.isArray( place.value )
				/* translators: %d: number of items. */
				? sprintf( _n( 'list of %d', 'list of %d', place.value.length, 'apiclay' ), place.value.length )
				: short( place.value, 50 );
			return [ place.path, place.path + ' (' + what + ')' ];
		} );
	}

	function parsed( value ) {
		if ( typeof value !== 'string' ) {
			return value;
		}
		try {
			return JSON.parse( value );
		} catch ( _err ) {
			return value;
		}
	}

	/* Search box for an API, with one field for each input of the chosen route */

	function describeApi( vendor ) {
		return post( 'describe', { vendor: vendor } );
	}

	function addPicker( input, onPick ) {
		window.ApiClayPicker.attach( {
			input: input,
			search: function ( words ) { return post( 'search', { q: words } ); },
			describe: describeApi,
			onPick: onPick,
		} );
	}

	function routeForm( options ) {
		var opts   = options || {};
		var search = h( 'input', { type: 'text', placeholder: __( 'weather, recipes, exchange rates...', 'apiclay' ) } );
		var method = select( [ [ 'GET', 'GET' ], [ 'POST', 'POST' ] ], 'GET' );
		var inputs = h( 'div', { class: 'ac-fields ac-wide ac-inputs' } );
		var node   = h( 'div', { class: 'ac-fields ac-wide' } );
		var label  = field( __( 'Search for an API', 'apiclay' ), search, null, true );
		node.append(
			label,
			field( __( 'Method', 'apiclay' ), method, __( 'Set when you choose a route.', 'apiclay' ) ),
			inputs
		);

		function show( choice ) {
			var example = choice.example || {};
			var given   = Object.assign( {}, choice.method === 'POST' ? null : choice.inputs, choice.inputs, choice.body || {} );
			var sample  = Object.assign( {}, example.query, typeof example.body === 'object' ? example.body : null );
			var fields  = choice.fields && choice.fields.length ? choice.fields.slice() : Object.keys( given ).map( function ( name ) {
				return { name: name, type: typeof given[ name ] };
			} );
			method.value = choice.method === 'POST' ? 'POST' : 'GET';
			inputs.replaceChildren();
			fields.forEach( function ( one ) {
				var input;
				if ( Array.isArray( one.options ) && one.options.length && ! ( one.max_picks > 1 ) ) {
					input = select( [ [ '', __( 'Choose', 'apiclay' ) ] ].concat( one.options.map( function ( v ) { return [ v, v ]; } ) ), '' );
				} else {
					input = h( 'input', { type: 'text' } );
				}
				var value = given[ one.name ];
				if ( value !== undefined ) {
					input.value = typeof value === 'string' ? value : JSON.stringify( value );
				}
				input.dataset.name = one.name;
				input.dataset.type = one.type || '';
				input.required     = Boolean( one.required );
				var hint = [ one.description || '' ];
				if ( one.options && one.max_picks > 1 ) {
					hint.push( one.options.join( ', ' ) );
				}
				if ( input.tagName === 'INPUT' && short( sample[ one.name ] ) ) {
					/* translators: %s: example value. */
					hint.push( sprintf( __( 'Example: %s', 'apiclay' ), short( sample[ one.name ], 60 ) ) );
				}
				/* translators: %s: name of an input. */
				var row = field( one.required ? one.name : sprintf( __( '%s (optional)', 'apiclay' ), one.name ), input, hint.filter( Boolean ).join( ' ' ) );
				if ( opts.extend ) {
					opts.extend( row, input, one );
				}
				inputs.append( row );
			} );
			if ( opts.onRoute ) {
				opts.onRoute( choice );
			}
		}

		// The search box looks for its label, so it is attached after the label exists.
		addPicker( search, show );

		return {
			node: node,
			inputs: inputs,
			show: function ( route, how, params ) {
				search.value = route;
				var slash = route.indexOf( '/' );
				show( { vendor: route.slice( 0, slash ), path: route.slice( slash + 1 ), method: how, fields: [], inputs: params || {}, body: null } );
			},
			route: function () { return search.value.trim().replace( /^\/+|\/+$/g, '' ); },
			// The call that the form asks for. Throws a message when something is missing.
			read: function ( keepPlaces ) {
				var route = search.value.trim().replace( /^\/+|\/+$/g, '' );
				if ( route.indexOf( '/' ) <= 0 || /\s/.test( route ) ) {
					search.focus();
					throw new Error( __( 'Search for an API and choose a route first.', 'apiclay' ) );
				}
				var params = {};
				Array.prototype.forEach.call( inputs.querySelectorAll( '[data-name]' ), function ( input ) {
					var name = input.dataset.name;
					if ( input.value === '' ) {
						if ( input.required && ! input.dataset.from ) {
							input.focus();
							/* translators: %s: name of an input. */
							throw new Error( sprintf( __( 'Fill in "%s".', 'apiclay' ), name ) );
						}
						return;
					}
					var value = input.value;
					if ( method.value === 'POST' && ! /^(string)?$/.test( input.dataset.type ) ) {
						value = parsed( value );
					}
					if ( ! keepPlaces && route.indexOf( '{' + name + '}' ) >= 0 ) {
						route = route.replace( '{' + name + '}', encodeURIComponent( value ) );
						return;
					}
					params[ name ] = value;
				} );
				if ( ! keepPlaces && /[{}]/.test( route ) ) {
					throw new Error( __( 'Fill in the inputs that are part of the address.', 'apiclay' ) );
				}
				return { route: route, method: method.value, params: params };
			},
		};
	}

	async function callApi( call ) {
		var answer = await forRoute( call.route, function () { return post( 'call', call ); } );
		return parsed( answer.data );
	}

	/* How a page is read, with the prices of ApiClay */

	var pricesPromise = null;
	function prices() {
		if ( ! pricesPromise ) {
			pricesPromise = post( 'prices' ).catch( function ( err ) {
				pricesPromise = null;
				throw err;
			} );
		}
		return pricesPromise;
	}

	function howFields() {
		var render  = select( [
			[ 'auto', __( 'Automatic', 'apiclay' ) ],
			[ 'static', __( 'Without a browser (cheapest)', 'apiclay' ) ],
			[ 'js', __( 'With a real browser', 'apiclay' ) ],
		], 'auto', cost );
		var proxy   = select( [ [ '', __( 'As in the Settings tab', 'apiclay' ) ] ], '', countries );
		var country = select( [ [ '', __( 'Any country', 'apiclay' ) ] ], '', cost );
		var words   = h( 'p', { class: 'ac-hint ac-wide' } );
		var list    = null;

		function types() {
			var seen = {};
			return ( list.options || [] ).filter( function ( o ) {
				var is_new = ! seen[ o.type ];
				seen[ o.type ] = true;
				return is_new;
			} );
		}
		function countries() {
			var fits = list && proxy.value && proxy.value !== 'own' ? ( list.options || [] ).filter( function ( o ) { return o.type === proxy.value && o.country; } ) : [];
			setOptions( country, [ [ '', __( 'Any country', 'apiclay' ) ] ].concat( fits.map( function ( o ) {
				return [ o.country, o.country + ' (' + number( o.price_per_gb ) + ')' ];
			} ) ), '' );
			cost();
		}
		function cost() {
			if ( ! list ) {
				return;
			}
			var parts = [
				/* translators: %s: number of credits. */
				sprintf( __( 'Each page costs from %s credits.', 'apiclay' ), number( list.min_cost_per_request || 0 ) ),
			];
			if ( render.value !== 'static' ) {
				/* translators: %s: number of credits. */
				parts.push( sprintf( render.value === 'js' ? __( 'The browser adds %s credits.', 'apiclay' ) : __( 'If a browser is needed, it adds %s credits.', 'apiclay' ), number( list.browser_render_fee || 0 ) ) );
			}
			var option = ( list.options || [] ).filter( function ( o ) { return o.type === proxy.value && ( o.country || '' ) === country.value; } )[ 0 ] ||
				( list.options || [] ).filter( function ( o ) { return o.type === proxy.value; } )[ 0 ];
			if ( option ) {
				/* translators: 1: number of credits, 2: number of megabytes. */
				parts.push( sprintf( __( 'Proxy data costs %1$s credits per GB, and one page can use at most %2$s MB.', 'apiclay' ), number( option.price_per_gb ), number( page.capBytes / 1000000, 1 ) ) );
			}
			parts.push( __( 'A failed page costs nothing.', 'apiclay' ) );
			words.textContent = parts.join( ' ' );
		}
		prices().then( function ( data ) {
			list = data;
			setOptions( proxy, [ [ '', __( 'As in the Settings tab', 'apiclay' ) ] ].concat(
				types().map( function ( o ) { return [ o.type, 'ApiClay ' + o.type ]; } ),
				page.ownProxy ? [ [ 'own', __( 'Your own proxy', 'apiclay' ) ] ] : []
			), '' );
			cost();
		} ).catch( function () {
			words.textContent = __( 'The prices could not be loaded.', 'apiclay' );
		} );

		return {
			node: fold( __( 'How to read the page, and what it costs', 'apiclay' ), h( 'div', { class: 'ac-fields' },
				field( __( 'Browser', 'apiclay' ), render, __( 'Some pages show their text only in a browser.', 'apiclay' ) ),
				field( __( 'Proxy', 'apiclay' ), proxy ),
				field( __( 'Proxy country', 'apiclay' ), country ),
				words
			) ),
			read: function () {
				return {
					render: render.value,
					own_proxy: proxy.value === 'own',
					proxy_type: proxy.value === 'own' ? '' : proxy.value,
					country: country.value,
				};
			},
		};
	}

	/* Price rule */

	function ruleFields( withRate, words ) {
		var percent = h( 'input', { type: 'text', inputmode: 'decimal', placeholder: '0' } );
		var amount  = h( 'input', { type: 'text', inputmode: 'decimal', placeholder: '0' } );
		var rate    = h( 'input', { type: 'text', inputmode: 'decimal', placeholder: '1' } );
		var ending  = select( [ [ '', __( 'As calculated', 'apiclay' ) ], [ '0.99', '.99' ], [ '0.95', '.95' ], [ '0.00', '.00' ] ], '' );
		return {
			node: h( 'div', { class: 'ac-fields ac-wide' },
				words ? h( 'p', { class: 'ac-hint ac-wide', text: words } ) : null,
				field( __( 'Add percent', 'apiclay' ), percent, __( '10 makes it 10% higher, -10 makes it 10% lower.', 'apiclay' ) ),
				/* translators: %s: currency. */
				field( sprintf( __( 'Add an amount (%s)', 'apiclay' ), page.currency || '' ), amount ),
				withRate ? field( __( 'Exchange rate', 'apiclay' ), rate, __( 'Only for prices in another currency.', 'apiclay' ) ) : null,
				page.decimals >= 2 ? field( __( 'Price ending', 'apiclay' ), ending ) : null
			),
			read: function () {
				return { percent: percent.value, amount: amount.value, rate: rate.value, ending: ending.value };
			},
		};
	}

	/* Choose a product by name */

	function productField( withOptions, label ) {
		var words  = h( 'input', { type: 'search', placeholder: __( 'Name or SKU', 'apiclay' ) } );
		var chosen = select( [ [ '', __( 'Type at least 2 letters', 'apiclay' ) ] ], '' );
		var timer  = null;
		var turn   = 0;
		words.addEventListener( 'input', function () {
			clearTimeout( timer );
			var mine = ++turn;
			var text = words.value.trim();
			if ( text.length < 2 ) {
				return;
			}
			timer = setTimeout( async function () {
				try {
					var found = ( await post( 'product_find', { q: text, options: withOptions } ) ).products;
					if ( mine === turn ) {
						setOptions( chosen, found.length ? found.map( function ( p ) {
							return [ String( p.id ), p.title + ( p.price ? ' - ' + p.price : '' ) ];
						} ) : [ [ '', __( 'No product found', 'apiclay' ) ] ], found.length ? String( found[ 0 ].id ) : '' );
					}
				} catch ( err ) {
					setOptions( chosen, [ [ '', err.message ] ], '' );
				}
			}, 400 );
		} );
		words.addEventListener( 'keydown', function ( ev ) {
			if ( ev.key === 'Enter' ) {
				ev.preventDefault();
			}
		} );
		return {
			node: h( 'div', { class: 'ac-fields ac-wide' }, field( label || __( 'Find a product', 'apiclay' ), words ), field( __( 'Product', 'apiclay' ), chosen ) ),
			value: function () { return chosen.value; },
		};
	}

	function connectFirst() {
		return card( __( 'Connect ApiClay first', 'apiclay' ), __( 'These tools need your ApiClay API key.', 'apiclay' ),
			h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Enter the key in Settings', 'apiclay' ), onclick: function () { openTab( 'settings', true ); } } )
		);
	}

	/* Home */

	function homeTab( panel ) {
		if ( ! page.connected ) {
			panel.append( h( 'section', { class: 'ac-card ac-sky' },
				h( 'h2', { text: __( 'Connect your ApiClay account', 'apiclay' ) } ),
				h( 'ol', null,
					h( 'li', null, h( 'a', { href: 'https://apiclay.com/dashboard/keys', target: '_blank', rel: 'noopener', text: __( 'Open your API keys on ApiClay', 'apiclay' ) } ), ' ', __( 'and copy a key. New accounts can be made there too.', 'apiclay' ) ),
					h( 'li', { text: __( 'Paste it in the Settings tab and press Save.', 'apiclay' ) } ),
					h( 'li', { text: __( 'Press Test Connection. It is free.', 'apiclay' ) } )
				),
				h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Enter the key', 'apiclay' ), onclick: function () { openTab( 'settings', true ); } } )
			) );
		}
		var choices = [
			[ 'widgets', 'screenoptions', 'sky', __( 'Show live data on a page', 'apiclay' ), __( 'Weather, prices, scores or news in a box that stays up to date.', 'apiclay' ) ],
			[ 'websites', 'admin-site-alt3', 'sand', __( 'Read web pages', 'apiclay' ), __( 'Turn links into clean text and save them as drafts.', 'apiclay' ) ],
			[ 'content', 'media-document', 'mint', __( 'Make posts from an API', 'apiclay' ), __( 'News, recipes or events: choose the items, check them, save drafts.', 'apiclay' ) ],
			page.store ? [ 'store', 'cart', 'clay', __( 'Work on your products', 'apiclay' ), __( 'Add products from links, change many prices, fill in missing details.', 'apiclay' ) ] : null,
			[ 'monitors', 'bell', page.store ? 'sky' : 'clay', __( 'Watch for changes', 'apiclay' ), page.store ? __( 'Get an email or update a product when a price or another value changes.', 'apiclay' ) : __( 'Get an email when a price or another value changes.', 'apiclay' ) ],
		].filter( Boolean );
		panel.append(
			h( 'h2', { class: 'ac-group', text: __( 'What do you want to do?', 'apiclay' ) } ),
			h( 'div', { class: 'ac-choices' }, choices.map( function ( one ) {
				return h( 'section', { class: 'ac-card ac-choice ac-' + one[ 2 ] },
					h( 'span', { class: 'ac-badge dashicons dashicons-' + one[ 1 ], 'aria-hidden': 'true' } ),
					h( 'h3', { text: one[ 3 ] } ),
					h( 'p', { text: one[ 4 ] } ),
					h( 'button', { type: 'button', text: __( 'Start', 'apiclay' ), 'aria-label': one[ 3 ], onclick: function () { openTab( one[ 0 ], true ); } } )
				);
			} ) ),
			h( 'h2', { class: 'ac-group', text: __( 'Help', 'apiclay' ) } ),
			fold( __( 'How do I find an API?', 'apiclay' ), [
				h( 'p', { text: __( 'Type what you need in any search box here, for example "weather". Choose the API, then one of its routes. You can also copy the cURL command from an API\'s page on ApiClay and paste it.', 'apiclay' ) } ),
				h( 'a', { href: 'https://apiclay.com/discover', target: '_blank', rel: 'noopener', text: __( 'See all APIs on ApiClay', 'apiclay' ) } ),
			] ),
			fold( __( 'What does it cost?', 'apiclay' ), h( 'p', { text: __( 'Every API shows its price in credits for one call. Searching, saving and lists are free. Buttons such as "Get data" or "Read" make a call. A widget makes a call for each visitor who sees it, and again each time it refreshes. Failed calls cost nothing.', 'apiclay' ) } ) ),
			fold( __( 'Is my API key safe?', 'apiclay' ), h( 'p', { text: __( 'The key stays on your server and is never sent to a browser. Widgets use a public App ID that works only for the routes you chose.', 'apiclay' ) } ) )
		);
	}

	function loadStats() {
		var box = document.getElementById( 'ac-stats' );
		if ( ! box || ! page.connected ) {
			return;
		}
		post( 'status' ).then( function ( data ) {
			var stats = [
				[ __( 'Credits left', 'apiclay' ), data.balance, 2 ],
				[ __( 'Used in 30 days', 'apiclay' ), data.used, 2 ],
				[ __( 'Active monitors', 'apiclay' ), data.monitors, 0 ],
			].filter( function ( one ) { return one[ 1 ] !== null; } );
			box.replaceChildren.apply( box, stats.map( function ( one ) {
				return h( 'div', null, h( 'dt', { text: one[ 0 ] } ), h( 'dd', { text: number( one[ 1 ], one[ 2 ] ) } ) );
			} ) );
			box.hidden = ! stats.length;
		} ).catch( function ( err ) {
			box.replaceChildren( h( 'div', null, h( 'dt', { text: err.message } ) ) );
			box.hidden = false;
		} );
	}

	/* Widgets */

	function widgetsTab( panel ) {
		var list    = h( 'ul', { class: 'ac-list' } );
		var status  = statusLine();
		var form    = statusLine();
		var editing = '';
		var sample;
		var name    = h( 'input', { type: 'text', maxlength: '80', placeholder: __( 'Weather in the sidebar', 'apiclay' ) } );
		var title   = h( 'input', { type: 'text', maxlength: '200' } );
		var api     = routeForm( { onRoute: function () { sample = undefined; draw(); } } );
		var which   = select( [ [ '', __( 'The whole answer', 'apiclay' ) ] ], '', draw );
		var mode    = select( [
			[ 'template', __( 'My own text', 'apiclay' ) ],
			[ 'list', __( 'A list', 'apiclay' ) ],
			[ 'kv', __( 'A table of names and values', 'apiclay' ) ],
		], 'template', draw );
		var text    = h( 'textarea', { rows: '3', maxlength: '1000', placeholder: __( 'Now {temperature} degrees in {city}', 'apiclay' ), oninput: function () { preview(); } } );
		var textRow = field( __( 'Text to show', 'apiclay' ), text, __( 'Names in { } are replaced by the data. After "Get data" you can press them below.', 'apiclay' ), true );
		var chips   = h( 'div', { class: 'ac-buttons ac-wide' } );
		var refresh = select( [
			[ '0', __( 'Only when the page opens', 'apiclay' ) ], [ '15', __( 'Every 15 seconds', 'apiclay' ) ], [ '60', __( 'Every minute', 'apiclay' ) ],
			[ '300', __( 'Every 5 minutes', 'apiclay' ) ], [ '3600', __( 'Every hour', 'apiclay' ) ], [ '86400', __( 'Every day', 'apiclay' ) ],
		], '0' );
		var loading = h( 'input', { type: 'text', maxlength: '200', placeholder: __( 'Loading…', 'apiclay' ) } );
		var empty   = h( 'input', { type: 'text', maxlength: '200', placeholder: __( 'No data available.', 'apiclay' ) } );
		var error   = h( 'input', { type: 'text', maxlength: '200', placeholder: __( 'The message of the API', 'apiclay' ) } );
		var shown   = h( 'div', { class: 'ac-preview ac-wide', hidden: true } );
		var heading = h( 'h2', { text: __( 'New widget', 'apiclay' ) } );
		var save    = h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Save widget', 'apiclay' ) } );
		var get     = h( 'button', { type: 'button', text: __( 'Get data (uses credits)', 'apiclay' ) } );
		var stop    = h( 'button', { type: 'button', hidden: true, text: __( 'Cancel', 'apiclay' ), onclick: function () { reset(); } } );

		function chosenData() {
			return sample === undefined ? undefined : which.value ? valueAt( sample, which.value ) : sample;
		}

		function draw() {
			textRow.hidden = mode.value !== 'template';
			chips.replaceChildren();
			var data = chosenData();
			var item = Array.isArray( data ) ? data[ 0 ] : data;
			if ( mode.value === 'template' && item && typeof item === 'object' ) {
				placesIn( item ).slice( 0, 40 ).forEach( function ( place ) {
					chips.append( h( 'button', {
						type: 'button',
						class: 'ac-chip',
						title: short( place.value ),
						text: dots( place.path ),
						onclick: function () {
							text.setRangeText( '{' + dots( place.path ) + '}', text.selectionStart, text.selectionEnd, 'end' );
							text.focus();
							preview();
						},
					} ) );
				} );
			}
			preview();
		}

		// The same script as on the public page draws the preview, with the data that was already paid for.
		function preview() {
			var data = chosenData();
			shown.hidden = data === undefined;
			if ( data === undefined ) {
				return;
			}
			var items = Array.isArray( data ) ? data.slice( 0, 50 ) : [ data ];
			shown.replaceChildren( h( 'span', { class: 'ac-hint', text: __( 'Preview', 'apiclay' ) } ) );
			if ( title.value ) {
				shown.append( h( 'h3', { text: title.value } ) );
			}
			if ( mode.value === 'template' ) {
				items.forEach( function ( item ) {
					shown.append( h( 'p', { text: text.value.replace( /\{\s*([^{}]+?)\s*\}/g, function ( _all, path ) {
						var value = valueAt( item, path );
						return value === undefined || value === null ? '' : typeof value === 'object' ? JSON.stringify( value ) : String( value );
					} ) } ) );
				} );
			} else if ( mode.value === 'list' && Array.isArray( data ) ) {
				shown.append( h( 'ul', null, items.map( function ( item ) {
					return h( 'li', { text: item && typeof item === 'object' ? item.title || item.name || item.label || JSON.stringify( item ) : String( item ) } );
				} ) ) );
			} else if ( data && typeof data === 'object' ) {
				shown.append( h( 'table', null, h( 'tbody', null, Object.keys( data ).slice( 0, 50 ).map( function ( key ) {
					return h( 'tr', null, h( 'th', { scope: 'row', text: key.replace( /_/g, ' ' ) } ), h( 'td', { text: short( data[ key ], 300 ) } ) );
				} ) ) ) );
			} else {
				shown.append( h( 'p', { text: String( data ) } ) );
			}
		}

		function reset( widget, id ) {
			editing = id || '';
			sample  = undefined;
			var w   = widget || { name: '', title: '', field: '', mode: 'template', template: '', refresh: 0, loading: '', empty: '', error: '' };
			name.value     = w.name;
			title.value    = w.title;
			mode.value     = w.mode;
			text.value     = w.template;
			loading.value  = w.loading;
			empty.value    = w.empty;
			error.value    = w.error;
			if ( ! Array.prototype.some.call( refresh.options, function ( o ) { return o.value === String( w.refresh ); } ) ) {
				/* translators: %d: number of seconds. */
				refresh.append( h( 'option', { value: String( w.refresh ), text: sprintf( __( 'Every %d seconds', 'apiclay' ), w.refresh ) } ) );
			}
			refresh.value = String( w.refresh );
			setOptions( which, [ [ '', __( 'The whole answer', 'apiclay' ) ] ].concat( w.field ? [ [ w.field, w.field ] ] : [] ), w.field );
			if ( widget ) {
				api.show( w.route, w.method, Array.isArray( w.params ) ? {} : w.params );
			}
			heading.textContent = widget ? __( 'Change widget', 'apiclay' ) : __( 'New widget', 'apiclay' );
			stop.hidden = ! widget;
			form.say( '' );
			draw();
			if ( widget ) {
				heading.scrollIntoView( { block: 'center' } );
				name.focus();
			}
		}

		get.addEventListener( 'click', function () {
			run( get, form, __( 'Getting the data...', 'apiclay' ), async function () {
				sample = await callApi( api.read() );
				var old = which.value;
				var options = placeOptions( sample, true ).map( function ( o ) { return [ dots( o[ 0 ] ), o[ 1 ] ]; } );
				setOptions( which, [ [ '', __( 'The whole answer', 'apiclay' ) ] ].concat( options ), old );
				draw();
				loadStats();
				return __( 'Here is the data. Choose what to show.', 'apiclay' );
			} );
		} );
		save.addEventListener( 'click', function () {
			run( save, form, __( 'Saving. A new App ID can take some seconds...', 'apiclay' ), async function () {
				var call  = api.read();
				var saved = await post( 'widget_save', {
					id: editing, name: name.value, title: title.value, route: call.route, method: call.method, params: call.params,
					field: which.value, mode: mode.value, template: text.value, refresh: refresh.value,
					loading: loading.value, empty: empty.value, error: error.value,
				} );
				reset();
				await load();
				/* translators: %s: shortcode. */
				var words = sprintf( __( 'Saved. Add the "ApiClay Data" block to a page and choose it, or paste %s.', 'apiclay' ), '[apiclay_widget id="' + saved.id + '"]' );
				return saved.new_app ? words + ' ' + __( 'The old App ID was of another account, so your site has a new one.', 'apiclay' ) : words;
			} );
		} );

		async function load() {
			list.replaceChildren.apply( list, waiting() );
			try {
				var data = await post( 'widget_list' );
				var ids  = Object.keys( data.widgets );
				list.replaceChildren.apply( list, ids.map( function ( id ) {
					var w    = data.widgets[ id ];
					var code = '[apiclay_widget id="' + id + '"]';
					return h( 'li', null,
						h( 'div', { class: 'ac-item' }, h( 'strong', { text: w.name } ), h( 'code', { text: code } ), h( 'span', { class: 'ac-muted', text: w.method + ' ' + w.route } ) ),
						h( 'div', { class: 'ac-buttons' },
							h( 'button', { type: 'button', class: 'ac-small', text: __( 'Copy shortcode', 'apiclay' ), onclick: function ( ev ) { copy( code, ev.currentTarget ); } } ),
							h( 'button', { type: 'button', class: 'ac-small', text: __( 'Change', 'apiclay' ), onclick: function () { reset( w, id ); } } ),
							twice( __( 'Delete', 'apiclay' ), __( 'Pages that use it show nothing. Delete?', 'apiclay' ), function ( button ) {
								run( button, status, __( 'Deleting...', 'apiclay' ), async function () {
									await post( 'widget_delete', { id: id } );
									await load();
								} );
							}, 'ac-danger' )
						)
					);
				} ) );
				if ( ! ids.length ) {
					list.append( h( 'li', { class: 'ac-empty', text: __( 'No widgets yet. Make the first one below.', 'apiclay' ) } ) );
				}
			} catch ( err ) {
				list.replaceChildren();
				status.say( err.message, 'error' );
			}
		}

		var maker = h( 'section', { class: 'ac-card' }, heading,
			h( 'div', { class: 'ac-fields' },
				field( __( 'Name, only for you', 'apiclay' ), name ),
				field( __( 'Title on the page (optional)', 'apiclay' ), title ),
				api.node,
				h( 'div', { class: 'ac-buttons ac-wide' }, get ),
				field( __( 'Which data?', 'apiclay' ), which ),
				field( __( 'Show it as', 'apiclay' ), mode ),
				textRow, chips,
				field( __( 'Refresh', 'apiclay' ), refresh, __( 'Each refresh is a paid call for every open page. A hidden browser tab does not refresh.', 'apiclay' ) ),
				h( 'div', { class: 'ac-wide' }, fold( __( 'Your own words while loading, without data, or after an error', 'apiclay' ), h( 'div', { class: 'ac-fields' },
					field( __( 'While loading', 'apiclay' ), loading ), field( __( 'Without data', 'apiclay' ), empty ), field( __( 'After an error', 'apiclay' ), error )
				) ) ),
				shown
			),
			h( 'div', { class: 'ac-buttons' }, save, stop ),
			form.node
		);
		title.addEventListener( 'input', preview );
		panel.append( card( __( 'Your widgets', 'apiclay' ), __( 'Visitors call the API from their own browser with a public App ID. Your API key is not used there.', 'apiclay' ), list, status.node ), maker );
		draw();
		load();
	}

	/* A list of links that are read one after another */

	function linkRunner( button, stop, status, work ) {
		var stopped = false;
		stop.hidden = true;
		stop.addEventListener( 'click', function () {
			stopped = true;
			stop.disabled = true;
		} );
		return function ( links ) {
			return run( button, status, __( 'Starting...', 'apiclay' ), async function () {
				stopped       = false;
				stop.hidden   = false;
				stop.disabled = false;
				var good = 0;
				var i    = 0;
				try {
					for ( ; i < links.length && ! stopped; i++ ) {
						/* translators: 1: present number, 2: total. */
						status.say( sprintf( __( 'Reading %1$d of %2$d. A page can take up to two minutes.', 'apiclay' ), i + 1, links.length ), 'busy' );
						good += await work( links[ i ] ) ? 1 : 0;
					}
				} finally {
					stop.hidden = true;
				}
				loadStats();
				/* translators: 1: pages that were read, 2: all pages. */
				return sprintf( __( '%1$d of %2$d pages read.', 'apiclay' ), good, links.length ) + ( stopped ? ' ' + __( 'Stopped.', 'apiclay' ) : '' );
			} );
		};
	}

	function hostOf( link ) {
		try { return new URL( link ).hostname; } catch ( _err ) { return link; }
	}

	/* Read websites */

	function websitesTab( panel ) {
		var links    = h( 'textarea', { rows: '4', placeholder: 'https://example.com/article' } );
		var format   = select( [
			[ 'markdown', __( 'Clean text with headings (best for posts)', 'apiclay' ) ], [ 'text', __( 'Plain text', 'apiclay' ) ],
			[ 'links', __( 'All links of the page', 'apiclay' ) ], [ 'json', __( 'Structured data', 'apiclay' ) ],
			[ 'page_json', __( 'Data hidden in the page', 'apiclay' ) ], [ 'xhr_json', __( 'Data that the page loads itself', 'apiclay' ) ],
			[ 'semantic_tree', __( 'Outline of the page', 'apiclay' ) ],
		], 'markdown' );
		var selector = h( 'input', { type: 'text', placeholder: 'article, main' } );
		var how      = howFields();
		var type     = select( page.postTypes, 'post' );
		var results  = h( 'div', { class: 'ac-results' } );
		var status   = statusLine();
		var done     = statusLine();
		var read     = h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Read (uses credits)', 'apiclay' ) } );
		var stop     = h( 'button', { type: 'button', text: __( 'Stop', 'apiclay' ) } );
		var copyAll  = h( 'button', { type: 'button', text: __( 'Copy all', 'apiclay' ) } );
		var saveAll  = h( 'button', { type: 'button', text: __( 'Save all as drafts', 'apiclay' ) } );
		var again    = h( 'button', { type: 'button', text: __( 'Try the failed ones again', 'apiclay' ) } );
		var bar      = h( 'div', { class: 'ac-buttons', hidden: true }, saveAll, copyAll, again );
		var rows     = {};
		var used     = 'markdown';

		function plain( row ) {
			return typeof row.data === 'string' ? row.data : JSON.stringify( row.data, null, 2 );
		}

		function titleOf( row ) {
			var found = typeof row.data === 'string' ? /^\s{0,3}#\s+(.+)$/m.exec( row.data ) : null;
			return found ? found[ 1 ].replace( /[*_`]|\[([^\]]*)\]\([^)]*\)/g, '$1' ).trim() : hostOf( row.link );
		}

		async function saveDraft( row, second ) {
			var input = { title: row.title.value, post_type: type.value, source_url: row.link, allow_second: second };
			if ( row.format === 'markdown' && typeof row.data === 'string' ) {
				input.markdown = row.data;
			} else {
				input.parts = [ { heading: '', value: row.data } ];
			}
			var saved = await post( 'save_draft', input );
			row.saved = true;
			row.say.say( __( 'Saved as a draft.', 'apiclay' ) + ' ' + saved.warning, 'ok' );
			row.say.add( h( 'a', { href: saved.edit, target: '_blank', rel: 'noopener', text: __( 'Open it', 'apiclay' ) } ) );
		}

		function show( row ) {
			row.say   = statusLine();
			row.title = h( 'input', { type: 'text', value: titleOf( row ) } );
			var text  = plain( row );
			var tools = [];
			var save  = h( 'button', { type: 'button', class: 'ac-small', text: __( 'Save as draft', 'apiclay' ), onclick: async function () {
				save.disabled = true;
				row.say.say( __( 'Saving...', 'apiclay' ), 'busy' );
				try {
					await saveDraft( row, save.dataset.second === '1' );
				} catch ( err ) {
					row.say.say( err.message, 'error' );
					if ( err.edit ) {
						row.say.add( h( 'a', { href: err.edit, target: '_blank', rel: 'noopener', text: __( 'Open it', 'apiclay' ) } ) );
						save.dataset.second = '1';
						save.textContent = __( 'Save a second draft', 'apiclay' );
					}
				}
				save.disabled = false;
			} } );
			tools.push( save, h( 'button', { type: 'button', class: 'ac-small', text: __( 'Copy', 'apiclay' ), onclick: function ( ev ) { copy( text, ev.currentTarget ); } } ) );
			if ( page.store ) {
				tools.push( h( 'button', { type: 'button', class: 'ac-small', text: __( 'Create a product from this page', 'apiclay' ), onclick: function () {
					openTab( 'store', true );
					document.dispatchEvent( new CustomEvent( 'apiclay:product-link', { detail: row.link } ) );
				} } ) );
			}
			var more = null;
			if ( page.store && row.format === 'markdown' && typeof row.data === 'string' ) {
				var product = productField( false );
				var replace = twice( __( 'Replace its description', 'apiclay' ), __( 'The old text is lost. Replace?', 'apiclay' ), function ( button ) {
					run( button, row.say, __( 'Saving...', 'apiclay' ), async function () {
						if ( ! product.value() ) {
							throw new Error( __( 'Choose a product.', 'apiclay' ) );
						}
						var saved = await post( 'product_text', { product_id: product.value(), markdown: row.data } );
						/* translators: %s: product. */
						return sprintf( __( 'The description of "%s" is replaced.', 'apiclay' ), saved.title );
					} );
				} );
				more = fold( __( 'Use this text as a product description', 'apiclay' ), [ product.node, replace ] );
			}
			row.node.replaceChildren(
				h( 'summary', null, h( 'span', { class: 'ac-pill ac-good', text: __( 'Read', 'apiclay' ) } ), ' ', row.link ),
				h( 'div', { class: 'ac-fold-body' },
					/* translators: %s: title of a post. */
					row.known ? h( 'p', { class: 'ac-warn', text: sprintf( __( 'This link was saved before as "%s".', 'apiclay' ), row.known.title ) } ) : null,
					field( __( 'Title', 'apiclay' ), row.title ),
					h( 'pre', { tabindex: '0', text: text.slice( 0, 20000 ) + ( text.length > 20000 ? '\n...' : '' ) } ),
					h( 'div', { class: 'ac-buttons' }, tools ), row.say.node, more
				)
			);
		}

		var go = linkRunner( read, stop, status, async function ( link ) {
			var row = rows[ link ];
			row.failed = false;
			try {
				var answer = await forRoute( 'apiclay/extract', function () {
					return post( 'read_page', { url: link, format: used, selector: selector.value, how: how.read() } );
				} );
				row.data   = answer.data;
				row.format = used;
				if ( ! row.data || ( typeof row.data === 'object' && ! Object.keys( row.data ).length ) ) {
					throw new Error( __( 'The page was read, but nothing was found. Try "With a real browser", or empty the "Part of the page" box.', 'apiclay' ) );
				}
				show( row );
				row.node.open = Object.keys( rows ).length === 1;
				return true;
			} catch ( err ) {
				row.data   = undefined;
				row.failed = true;
				row.node.replaceChildren( h( 'summary', null, h( 'span', { class: 'ac-pill ac-bad', text: __( 'Not read', 'apiclay' ) } ), ' ', link ), h( 'div', { class: 'ac-fold-body' }, h( 'p', { class: 'ac-warn', text: err.message } ) ) );
				row.node.open = true;
				if ( err.code === 'apiclay_route_not_allowed' ) {
					row.node.lastChild.append( allowButton( err.route, status ) );
				}
				return false;
			}
		} );

		async function start( chosen ) {
			bar.hidden = true;
			await go( chosen );
			var all = Object.keys( rows ).map( function ( link ) { return rows[ link ]; } );
			again.hidden   = ! all.some( function ( row ) { return row.failed; } );
			copyAll.hidden = saveAll.hidden = ! all.some( function ( row ) { return row.data !== undefined; } );
			bar.hidden     = again.hidden && saveAll.hidden;
		}

		read.addEventListener( 'click', async function () {
			var chosen = linksIn( links.value );
			if ( ! chosen.length ) {
				status.say( __( 'Paste at least one link that starts with https://.', 'apiclay' ), 'error' );
				links.focus();
				return;
			}
			var known = {};
			try {
				known = ( await post( 'known_links', { links: chosen } ) ).known;
			} catch ( _err ) { /* Saving checks it again. */ }
			used = format.value;
			rows = {};
			results.replaceChildren();
			done.say( '' );
			chosen.forEach( function ( link ) {
				rows[ link ] = { link: link, known: known[ link ], node: h( 'details', { class: 'ac-fold' }, h( 'summary', { text: link } ) ) };
				results.append( rows[ link ].node );
			} );
			start( chosen );
		} );
		again.addEventListener( 'click', function () {
			start( Object.keys( rows ).filter( function ( link ) { return rows[ link ].failed; } ) );
		} );
		copyAll.addEventListener( 'click', function () {
			copy( Object.keys( rows ).filter( function ( link ) { return rows[ link ].data !== undefined; } ).map( function ( link ) {
				return link + '\n\n' + plain( rows[ link ] );
			} ).join( '\n\n---\n\n' ), copyAll );
		} );
		saveAll.addEventListener( 'click', function () {
			run( saveAll, done, __( 'Saving...', 'apiclay' ), async function () {
				var good = 0;
				var left = 0;
				for ( var link of Object.keys( rows ) ) {
					var row = rows[ link ];
					if ( row.data === undefined || row.saved ) {
						continue;
					}
					try {
						await saveDraft( row, false );
						good++;
					} catch ( err ) {
						left++;
						row.node.open = true;
						row.say.say( err.message, 'error' );
					}
				}
				/* translators: %d: number of drafts. */
				var words = sprintf( _n( '%d draft saved.', '%d drafts saved.', good, 'apiclay' ), good );
				/* translators: %d: number of pages. */
				return left ? words + ' ' + sprintf( __( '%d not saved, see above.', 'apiclay' ), left ) : words;
			} );
		} );

		panel.append( card( __( 'Read web pages', 'apiclay' ), __( 'Paste one or more links. Each page is read once and shown here. Nothing is saved until you press Save. Use only texts and pictures that you may use.', 'apiclay' ),
			h( 'div', { class: 'ac-fields' },
				field( __( 'Links', 'apiclay' ), links, __( 'One on each line.', 'apiclay' ), true ),
				field( __( 'What do you want?', 'apiclay' ), format ),
				field( __( 'Part of the page (optional)', 'apiclay' ), selector, __( 'A CSS selector. Empty reads the whole page.', 'apiclay' ) ),
				field( __( 'Save as', 'apiclay' ), type ),
				h( 'div', { class: 'ac-wide' }, how.node )
			),
			h( 'div', { class: 'ac-buttons' }, read, stop ), status.node, results, bar, done.node
		) );
	}

	/* Content from an API */

	function guess( places, patterns, fits ) {
		for ( var i = 0; i < patterns.length; i++ ) {
			for ( var j = 0; j < places.length; j++ ) {
				if ( patterns[ i ].test( places[ j ].path.replace( /\[\d+\]/g, '' ).split( '.' ).pop() ) && fits( places[ j ].value ) ) {
					return places[ j ].path;
				}
			}
		}
		return '';
	}
	function isLink( value ) { return typeof value === 'string' && /^https?:\/\//i.test( value ); }
	function isText( value ) { return ( typeof value === 'string' && value !== '' && ! isLink( value ) ) || typeof value === 'number'; }

	// How much a record looks like an article or a product: a title, then a link and a picture.
	function likely( item ) {
		var keys = Object.keys( item );
		function has( words ) { return keys.some( function ( key ) { return words.test( key ); } ); }
		return ( has( /title|headline|^name$/i ) ? 2 : 0 ) + ( has( /url|link/i ) ? 1 : 0 ) + ( has( /image|photo|thumb|picture/i ) ? 1 : 0 );
	}

	function isPicture( value ) { return isLink( value ) && /\.(jpe?g|png|webp|gif|avif)|image|img|photo|cdn/i.test( value ); }

	function contentTab( panel ) {
		var api     = routeForm();
		var status  = statusLine();
		var results = h( 'div', { class: 'ac-results' } );
		var get     = h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Get data (uses credits)', 'apiclay' ) } );

		get.addEventListener( 'click', function () {
			run( get, status, __( 'Getting the data...', 'apiclay' ), async function () {
				var data  = await callApi( api.read() );
				var lists = placesIn( data, true ).filter( function ( place ) {
					return Array.isArray( place.value ) && place.value[ 0 ] && typeof place.value[ 0 ] === 'object';
				} ).sort( function ( a, b ) { return likely( b.value[ 0 ] ) - likely( a.value[ 0 ] ) || b.value.length - a.value.length; } );
				if ( Array.isArray( data ) && data[ 0 ] && typeof data[ 0 ] === 'object' ) {
					lists.unshift( { path: '', value: data } );
				} else if ( data && typeof data === 'object' ) {
					lists.push( { path: '', value: [ data ] } );
				}
				if ( ! lists.length ) {
					throw new Error( __( 'This answer has no items to make posts from.', 'apiclay' ) );
				}
				show( lists );
				loadStats();
				return __( 'Check the fields, tick the items, then save.', 'apiclay' );
			} );
		} );

		function show( lists ) {
			var box    = h( 'div' );
			var choose = select( lists.map( function ( one, i ) {
				/* translators: 1: name of the list, 2: number of items. */
				return [ String( i ), sprintf( __( '%1$s (%2$d items)', 'apiclay' ), one.path || __( 'The whole answer', 'apiclay' ), one.value.length ) ];
			} ), '0', function () { draw( lists[ Number( choose.value ) ].value ); } );
			results.replaceChildren( lists.length > 1 ? field( __( 'Which list?', 'apiclay' ), choose ) : '', box );
			draw( lists[ 0 ].value );

			function draw( allItems ) {
				var items   = allItems.filter( function ( item ) { return item && typeof item === 'object'; } ).slice( 0, 100 );
				var places  = [];
				var seen    = {};
				items.slice( 0, 5 ).forEach( function ( item ) {
					placesIn( item ).concat( placesIn( item, true ) ).forEach( function ( place ) {
						if ( ! seen[ place.path ] ) {
							seen[ place.path ] = true;
							places.push( place );
						}
					} );
				} );
				var none    = [ [ '', __( 'None', 'apiclay' ) ] ];
				var options = places.map( function ( place ) { return [ place.path, place.path + ' (' + short( place.value, 40 ) + ')' ]; } );
				var title   = select( none.concat( options ), guess( places, [ /^(title|headline|name)$/i, /title|name|headline/i ], isText ), rows );
				var picture = select( none.concat( options ), guess( places, [ /^(image|image_?url|thumbnail|photo|picture|poster)$/i, /image|photo|thumb|picture/i, /^(url|src)$/i ], isPicture ), rows );
				var link    = select( none.concat( options ), guess( places, [ /^(url|link|permalink|source_?url)$/i, /url|link/i ], function ( v ) { return isLink( v ) && ! isPicture( v ); } ), rows );
				var price   = select( none.concat( options ), guess( places, [ /^price$/i, /price|amount/i ], isText ), rows );
				var type    = select( page.postTypes.concat( page.store ? [ [ 'product', __( 'Product', 'apiclay' ) ] ] : [] ), 'post', kind );
				var withPic = check( __( 'Also save the picture. I may use these pictures.', 'apiclay' ), false );
				var priceRow = field( __( 'Price', 'apiclay' ), price );
				var texts   = [];
				var picked  = 0;
				var words   = h( 'fieldset', { class: 'ac-ticks ac-wide' }, h( 'legend', { text: __( 'Text of the draft', 'apiclay' ) } ) );
				var body    = guess( places, [ /^(content|body|description|summary|instructions|text|abstract)$/i, /(content|description|summary|text)$/i ], isText );
				places.filter( function ( place ) { return ! /\[\d+\]/.test( place.path ) && ! isLink( place.value ); } ).slice( 0, 40 ).forEach( function ( place ) {
					var one = check( place.path, place.path === body || ( ! body && place.path !== title.value && isText( place.value ) && picked++ < 5 ), rows );
					texts.push( { path: place.path, input: one.input } );
					words.append( one.node );
				} );
				var list    = h( 'ul', { class: 'ac-list' } );
				var ticks   = [];
				var say     = statusLine();
				var save    = h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Save the ticked items as drafts', 'apiclay' ) } );

				function kind() { priceRow.hidden = type.value !== 'product'; }
				function textOf( item ) {
					return texts.filter( function ( t ) { return t.input.checked; } ).map( function ( t ) {
						return { heading: t.path.split( '.' ).pop(), value: valueAt( item, t.path ) };
					} ).filter( function ( part ) { return part.value !== undefined && part.value !== null && part.value !== ''; } );
				}
				function rows() {
					var old = ticks.map( function ( t ) { return t.box.checked; } );
					ticks = [];
					list.replaceChildren.apply( list, items.map( function ( item, i ) {
						var name = title.value ? short( valueAt( item, title.value ), 300 ) : '';
						var one  = h( 'input', { type: 'checkbox', 'aria-label': name || String( i + 1 ) } );
						var said = statusLine();
						one.checked = old.length ? old[ i ] : i < 10;
						ticks.push( { box: one, item: item, name: name, say: said } );
						return h( 'li', { class: 'ac-row' }, one, h( 'div', { class: 'ac-item' },
							h( 'strong', { text: name || __( '(no title)', 'apiclay' ) } ),
							h( 'span', { class: 'ac-muted', text: textOf( item ).map( function ( part ) { return short( part.value, 160 ); } ).join( ' · ' ) } ),
							said.node
						) );
					} ) );
				}

				save.addEventListener( 'click', function () {
					run( save, say, __( 'Saving...', 'apiclay' ), async function () {
						var chosen = ticks.filter( function ( t ) { return t.box.checked; } );
						var good   = 0;
						if ( ! chosen.length ) {
							throw new Error( __( 'Tick at least one item.', 'apiclay' ) );
						}
						for ( var t of chosen ) {
							var input = { title: t.name, parts: textOf( t.item ), source_url: isLink( valueAt( t.item, link.value ) ) ? valueAt( t.item, link.value ) : '' };
							var image = withPic.input.checked && picture.value ? valueAt( t.item, picture.value ) : '';
							image = image && typeof image === 'object' ? image.url || image.src || '' : image;
							try {
								var saved;
								if ( type.value === 'product' ) {
									input.images     = image ? [ image ] : [];
									input.price_text = price.value ? valueAt( t.item, price.value ) : '';
									saved = await post( 'product_create', input );
								} else {
									input.post_type = type.value;
									input.image     = image || '';
									saved = await post( 'save_draft', input );
								}
								good++;
								t.box.checked = false;
								t.say.say( __( 'Saved as a draft.', 'apiclay' ) + ' ' + saved.warning, 'ok' );
								t.say.add( h( 'a', { href: saved.edit, target: '_blank', rel: 'noopener', text: __( 'Open it', 'apiclay' ) } ) );
							} catch ( err ) {
								t.say.say( err.message, 'error' );
							}
							/* translators: 1: saved, 2: chosen. */
							say.say( sprintf( __( '%1$d of %2$d saved...', 'apiclay' ), good, chosen.length ), 'busy' );
						}
						/* translators: 1: saved, 2: chosen. */
						return sprintf( __( '%1$d of %2$d saved as drafts. Check them before you publish.', 'apiclay' ), good, chosen.length );
					} );
				} );

				box.replaceChildren(
					h( 'div', { class: 'ac-fields' },
						field( __( 'Save as', 'apiclay' ), type ), field( __( 'Title', 'apiclay' ), title ), field( __( 'Picture', 'apiclay' ), picture ),
						field( __( 'Link to the source', 'apiclay' ), link ), priceRow, words, h( 'div', { class: 'ac-wide' }, withPic.node )
					),
					h( 'div', { class: 'ac-buttons' },
						h( 'button', { type: 'button', class: 'ac-small', text: __( 'Tick all', 'apiclay' ), onclick: function () { ticks.forEach( function ( t ) { t.box.checked = true; } ); } } ),
						h( 'button', { type: 'button', class: 'ac-small', text: __( 'Tick none', 'apiclay' ), onclick: function () { ticks.forEach( function ( t ) { t.box.checked = false; } ); } } )
					),
					list, save, say.node
				);
				kind();
				rows();
			}
		}

		panel.append( card( __( 'Make drafts from an API', 'apiclay' ), __( 'Choose an API with news, recipes, events or anything else. You see the items first and choose what to save. Nothing is published.', 'apiclay' ),
			h( 'div', { class: 'ac-fields' }, api.node ), get, status.node, results
		) );
	}

	/* WooCommerce */

	function whichProducts( withImported, withSkus ) {
		var skus  = h( 'textarea', { rows: '3', placeholder: 'ABC-1' } );
		var many  = field( __( 'SKUs', 'apiclay' ), skus, __( 'One on each line.', 'apiclay' ), true );
		var value = select( [], '' );
		var row   = field( __( 'Name', 'apiclay' ), value );
		var which = select( [
			[ 'all', __( 'All products', 'apiclay' ) ], [ 'category', __( 'One category', 'apiclay' ) ], [ 'tag', __( 'One tag', 'apiclay' ) ],
			page.terms.brand.length ? [ 'brand', __( 'One brand', 'apiclay' ) ] : null,
			withImported ? [ 'imported', __( 'Products added from links', 'apiclay' ) ] : null,
			withSkus ? [ 'skus', __( 'Only these SKUs', 'apiclay' ) ] : null,
		].filter( Boolean ), 'all', change );
		function change() {
			// Each one is [ number, name ], because two categories can have the same name.
			var names  = page.terms[ which.value ];
			row.hidden  = ! names;
			many.hidden = which.value !== 'skus';
			setOptions( value, names && names.length ? names : [ [ '', __( 'None in your store', 'apiclay' ) ] ], names && names.length ? names[ 0 ][ 0 ] : '' );
		}
		change();
		return {
			nodes: [ field( __( 'Which products?', 'apiclay' ), which ), row ].concat( withSkus ? [ many ] : [] ),
			read: function () {
				var choice = { which: which.value, value: row.hidden ? '' : value.value };
				if ( which.value === 'skus' ) {
					choice.skus = skus.value.split( '\n' ).map( function ( sku ) { return sku.trim(); } ).filter( function ( sku, i, all ) { return sku && all.indexOf( sku ) === i; } );
				}
				return choice;
			},
		};
	}

	function productsFromLinks() {
		var links   = h( 'textarea', { rows: '3', placeholder: 'https://example.com/product' } );
		var rule    = ruleFields( true, __( 'Your price, from the price on the page. Leave empty for the same price.', 'apiclay' ) );
		var how     = howFields();
		var status  = statusLine();
		var say     = statusLine();
		var list    = h( 'ul', { class: 'ac-list' } );
		var read    = h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Read products (uses credits)', 'apiclay' ) } );
		var stop    = h( 'button', { type: 'button', text: __( 'Stop', 'apiclay' ) } );
		var save    = h( 'button', { type: 'button', class: 'ac-primary', hidden: true, text: __( 'Save the ticked products as drafts', 'apiclay' ) } );
		var withPic = check( __( 'Also save the pictures. I may use these pictures.', 'apiclay' ), false );
		var withText = check( __( 'Also save the description. I may use this text.', 'apiclay' ), true );
		var second  = {};
		var rows    = [];

		var go = linkRunner( read, stop, status, async function ( link ) {
			var node = h( 'li', { class: 'ac-row' } );
			list.append( node );
			try {
				var got = await forRoute( 'apiclay/extract', function () {
					return post( 'product_read', { url: link, price_rule: rule.read(), how: how.read() } );
				} );
				var p     = got.product;
				var row   = { product: p, box: h( 'input', { type: 'checkbox', 'aria-label': p.title } ), say: statusLine(), second: Boolean( second[ link ] ) };
				var notes = [];
				row.box.checked = true;
				row.title = h( 'input', { type: 'text', value: p.title } );
				row.price = h( 'input', { type: 'text', inputmode: 'decimal', value: got.new_price_text } );
				if ( p.price === null ) {
					notes.push( __( 'No clear price on the page.', 'apiclay' ) );
				} else {
					/* translators: 1: price, 2: currency. */
					notes.push( sprintf( __( 'Price on the page: %1$s %2$s.', 'apiclay' ), number( p.price ), p.currency ) );
				}
				if ( got.needs_rate ) {
					/* translators: 1: currency of the page, 2: currency of the store. */
					notes.push( sprintf( __( 'It is in %1$s and your store uses %2$s. Enter an exchange rate and read again, or type your price.', 'apiclay' ), p.currency, got.store_currency ) );
				}
				if ( got.too_low ) {
					notes.push( __( 'Your rule makes this price 0 or less.', 'apiclay' ) );
				}
				if ( p.has_options ) {
					notes.push( __( 'It has sizes or colours. It is saved as one simple product.', 'apiclay' ) );
				}
				/* translators: %d: number of pictures. */
				notes.push( sprintf( _n( '%d picture.', '%d pictures.', p.images.length, 'apiclay' ), p.images.length ) );
				node.append( row.box, h( 'div', { class: 'ac-item' },
					h( 'div', { class: 'ac-fields ac-wide' }, field( __( 'Title', 'apiclay' ), row.title ), field( sprintf( '%s (%s)', __( 'Price', 'apiclay' ), got.store_currency ), row.price ) ),
					h( 'span', { class: 'ac-muted', text: notes.join( ' ' ) } ), h( 'span', { class: 'ac-muted', text: short( p.description, 200 ) } ), row.say.node
				) );
				rows.push( row );
				save.hidden = false;
				return true;
			} catch ( err ) {
				node.append( h( 'span', { class: 'ac-pill ac-bad', text: '!' } ), h( 'div', { class: 'ac-item' }, h( 'strong', { text: link } ), h( 'span', { class: 'ac-warn', text: err.message } ), err.code === 'apiclay_route_not_allowed' ? allowButton( err.route, status ) : null ) );
				return false;
			}
		} );

		read.addEventListener( 'click', async function () {
			var chosen = linksIn( links.value );
			if ( ! chosen.length ) {
				status.say( __( 'Paste at least one link that starts with https://.', 'apiclay' ), 'error' );
				return;
			}
			rows   = [];
			second = {};
			list.replaceChildren();
			save.hidden = true;
			say.say( '' );
			// A link that is in the store already is not read again, so it costs nothing.
			try {
				var known = ( await post( 'known_links', { links: chosen, product: true } ) ).known;
				chosen = chosen.filter( function ( link ) {
					if ( known[ link ] ) {
						/* translators: %s: product. */
						list.append( h( 'li', null, h( 'div', { class: 'ac-item' }, h( 'strong', { text: link } ), h( 'span', { class: 'ac-muted' }, sprintf( __( 'Already in your store as "%s", so it was not read.', 'apiclay' ), known[ link ].title ), ' ', h( 'a', { href: known[ link ].edit, target: '_blank', rel: 'noopener', text: __( 'Open it', 'apiclay' ) } ) ) ),
							h( 'button', { type: 'button', class: 'ac-small', text: __( 'Add a second one (uses credits)', 'apiclay' ), onclick: function ( ev ) {
								if ( read.disabled ) {
									return;
								}
								ev.currentTarget.closest( 'li' ).remove();
								second[ link ] = true;
								go( [ link ] );
							} } ) ) );
					}
					return ! known[ link ];
				} );
			} catch ( err ) {
				status.say( err.message, 'error' );
				return;
			}
			if ( chosen.length ) {
				go( chosen );
			} else {
				status.say( __( 'All of these are in your store already.', 'apiclay' ), 'ok' );
			}
		} );
		save.addEventListener( 'click', function () {
			run( save, say, __( 'Saving...', 'apiclay' ), async function () {
				var chosen = rows.filter( function ( row ) { return row.box.checked; } );
				var good   = 0;
				if ( ! chosen.length ) {
					throw new Error( __( 'Tick at least one product.', 'apiclay' ) );
				}
				for ( var row of chosen ) {
					try {
						var saved = await post( 'product_create', {
							title: row.title.value, price: row.price.value, description: withText.input.checked ? row.product.description : '', allow_second: row.second, sku: row.product.sku, brand: row.product.brand,
							images: withPic.input.checked ? row.product.images : [], source_url: row.product.url,
						} );
						good++;
						row.box.checked = false;
						row.say.say( __( 'Saved as a draft.', 'apiclay' ) + ' ' + saved.warning, 'ok' );
						row.say.add( h( 'a', { href: saved.edit, target: '_blank', rel: 'noopener', text: __( 'Open it', 'apiclay' ) } ) );
					} catch ( err ) {
						row.say.say( err.message, 'error' );
					}
				}
				/* translators: 1: saved, 2: chosen. */
				return sprintf( __( '%1$d of %2$d saved as drafts. Check them before you publish.', 'apiclay' ), good, chosen.length );
			} );
		} );
		document.addEventListener( 'apiclay:product-link', function ( ev ) {
			links.value = ev.detail;
			links.focus();
			links.scrollIntoView( { block: 'center' } );
		} );

		return card( __( 'Add products from links', 'apiclay' ), __( 'Paste links to product pages. Title, price, text, brand and pictures are read. You check them, then they are saved as drafts.', 'apiclay' ),
			h( 'div', { class: 'ac-fields' }, field( __( 'Links', 'apiclay' ), links, __( 'One on each line.', 'apiclay' ), true ), rule.node, h( 'div', { class: 'ac-wide' }, withText.node, withPic.node, how.node ) ),
			h( 'div', { class: 'ac-buttons' }, read, stop ), status.node, list, save, say.node
		);
	}

	function changePrices() {
		var from    = select( [ [ '', __( 'The price in your store now', 'apiclay' ) ], [ 'source', __( 'The price on the page it was added from (uses credits)', 'apiclay' ) ] ], '', change );
		var which   = whichProducts( true );
		var rule    = ruleFields( true );
		var how     = howFields();
		var status  = statusLine();
		var say     = statusLine();
		var list    = h( 'ul', { class: 'ac-list' } );
		var show    = h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Show the new prices', 'apiclay' ) } );
		var stop    = h( 'button', { type: 'button', text: __( 'Stop', 'apiclay' ) } );
		var next    = h( 'button', { type: 'button', hidden: true, text: __( 'Show the next products', 'apiclay' ) } );
		var save    = h( 'button', { type: 'button', class: 'ac-primary', hidden: true, text: __( 'Save the ticked prices', 'apiclay' ) } );
		var undo    = twice( __( 'Put the old prices back', 'apiclay' ), __( 'Undo the last price change?', 'apiclay' ), undoAll );
		var rows    = [];
		var nextAt  = 0;
		// One number for everything saved from one list, so a second try keeps the first old prices.
		var saveId  = '';
		undo.hidden = ! page.undo;

		function change() {
			which.nodes[ 0 ].hidden = from.value === 'source';
			which.nodes[ 1 ].hidden = from.value === 'source' || ! page.terms[ which.read().which ];
			how.node.hidden = from.value !== 'source';
		}
		function unlikely( old, fresh ) {
			return Number( old ) > 0 && ( Number( fresh ) < Number( old ) / 2 || Number( fresh ) > Number( old ) * 2 );
		}

		function addRow( item, fresh, freshText, note ) {
			var row   = { id: item.id, box: h( 'input', { type: 'checkbox', 'aria-label': item.title } ), price: h( 'input', { type: 'text', inputmode: 'decimal', 'aria-label': __( 'New price', 'apiclay' ), value: freshText } ), say: h( 'span', { class: 'ac-muted' } ) };
			var notes = note ? [ note ] : [];
			var far   = fresh && unlikely( item.price, fresh );
			row.box.checked = Boolean( fresh ) && ! far && Number( fresh ) !== Number( item.price );
			if ( far ) {
				notes.push( __( 'Less than half or more than double, so it is not ticked. Tick it if it is right.', 'apiclay' ) );
			}
			if ( item.sale ) {
				/* translators: %s: sale price. */
				notes.push( sprintf( __( 'On sale for %s. The sale price stays.', 'apiclay' ), item.sale_text ) );
				if ( fresh && Number( fresh ) <= Number( item.sale ) ) {
					notes.push( __( 'The new price is not above the sale price, so the sale ends.', 'apiclay' ) );
				}
			}
			var part = fresh && Number( item.price ) ? ( Number( fresh ) / Number( item.price ) - 1 ) * 100 : null;
			row.say.textContent = notes.join( ' ' );
			list.append( h( 'li', { class: 'ac-row ac-price-row' }, row.box,
				h( 'div', { class: 'ac-item' }, h( 'strong', { text: item.title } ), row.say ),
				h( 'span', { class: 'ac-old', text: item.price_text || __( 'no price', 'apiclay' ) } ),
				h( 'span', { class: 'ac-muted', text: part === null ? '' : ( part > 0 ? '+' : '' ) + number( part, 1 ) + '%' } ),
				row.price
			) );
			rows.push( row );
			save.hidden = false;
		}

		var stopped = false;
		stop.hidden = true;
		stop.addEventListener( 'click', function () { stopped = true; stop.disabled = true; } );

		function load( button, start ) {
			run( button, status, __( 'Loading your products...', 'apiclay' ), async function () {
				var choice = which.read();
				rows    = [];
				if ( start === 1 || ! saveId ) {
					saveId = 'r' + Date.now().toString( 36 );
				}
				stopped = false;
				list.replaceChildren();
				save.hidden = next.hidden = true;
				say.say( '' );
				nextAt = start;
				// Products from the same link share one paid read.
				var pages = {};
				do {
					var part = await post( 'price_list', { which: choice.which, value: choice.value, price_rule: rule.read(), from_source: from.value === 'source', page: nextAt } );
					if ( from.value === 'source' ) {
						stop.hidden   = false;
						stop.disabled = false;
						for ( var item of part.items ) {
							if ( stopped ) {
								break;
							}
							/* translators: %s: product. */
							status.say( sprintf( __( 'Reading the page of %s...', 'apiclay' ), item.title ), 'busy' );
							try {
								pages[ item.source ] = pages[ item.source ] || post( 'product_read', { url: item.source, price_rule: rule.read(), how: how.read() } );
								var got = await pages[ item.source ];
								addRow( item, got.new_price, got.new_price_text, got.needs_rate ? __( 'Another currency. Enter an exchange rate.', 'apiclay' ) : got.new_price ? '' : __( 'No clear price on the page.', 'apiclay' ) );
							} catch ( err ) {
								addRow( item, '', '', err.message );
							}
						}
					} else {
						part.items.forEach( function ( one ) { addRow( one, one.new, one.new_text ); } );
					}
					nextAt = part.next_page;
				} while ( nextAt && rows.length < 400 && ! stopped );
				stop.hidden = true;
				next.hidden = ! nextAt;
				if ( ! rows.length ) {
					return __( 'No products found.', 'apiclay' );
				}
				/* translators: %d: number of prices. */
				return sprintf( _n( '%d price. Nothing is saved yet.', '%d prices. Nothing is saved yet.', rows.length, 'apiclay' ), rows.length );
			} ).finally( function () { stop.hidden = true; } );
		}
		show.addEventListener( 'click', function () { load( show, 1 ); } );
		next.addEventListener( 'click', function () { load( next, nextAt ); } );

		save.addEventListener( 'click', function () {
			run( save, say, __( 'Saving...', 'apiclay' ), async function () {
				status.say( '' );
				var chosen = rows.filter( function ( row ) { return row.box.checked; } );
				var good   = 0;
				if ( ! chosen.length ) {
					throw new Error( __( 'Tick at least one price.', 'apiclay' ) );
				}
				for ( var i = 0; i < chosen.length; i += 25 ) {
					var part = chosen.slice( i, i + 25 );
					var done = await post( 'price_save', { run: saveId, items: part.map( function ( row ) { return { id: row.id, price: row.price.value }; } ) } );
					undo.hidden = false;
					good += done.saved.length;
					part.forEach( function ( row ) {
						var bad = done.failed.filter( function ( f ) { return f.id === row.id; } )[ 0 ];
						row.box.checked     = Boolean( bad );
						row.say.textContent = bad ? bad.message : __( 'Saved.', 'apiclay' );
						row.say.className   = bad ? 'ac-warn' : 'ac-made';
					} );
					/* translators: 1: saved, 2: chosen. */
					say.say( sprintf( __( '%1$d of %2$d saved...', 'apiclay' ), good, chosen.length ), 'busy' );
				}
				/* translators: 1: saved, 2: chosen. */
				return sprintf( __( '%1$d of %2$d prices saved.', 'apiclay' ), good, chosen.length );
			} );
		} );

		function undoAll( button ) {
			run( button, say, __( 'Putting the old prices back...', 'apiclay' ), async function () {
				var back    = 0;
				var skipped = [];
				var part;
				do {
					part    = await post( 'price_undo' );
					back   += part.back;
					skipped = skipped.concat( part.skipped );
				} while ( part.left );
				undo.hidden = true;
				list.replaceChildren();
				save.hidden = true;
				/* translators: %d: number of prices. */
				return sprintf( _n( '%d old price is back.', '%d old prices are back.', back, 'apiclay' ), back ) + ' ' + skipped.slice( 0, 10 ).join( ' ' );
			} );
		}

		change();
		return card( __( 'Change prices', 'apiclay' ), __( 'You see every old and new price before anything is saved, and you can put the old prices back.', 'apiclay' ),
			h( 'div', { class: 'ac-fields' }, field( __( 'Start from', 'apiclay' ), from, null, true ), which.nodes, rule.node, h( 'div', { class: 'ac-wide' }, how.node ) ),
			h( 'div', { class: 'ac-buttons' }, show, stop ), status.node, list, h( 'div', { class: 'ac-buttons' }, save, next, undo ), say.node
		);
	}

	// Each input of an API takes a fixed text or a detail of the product.
	function fromProduct( row, input, one ) {
		var from = select( [
			[ 'text', __( 'The same text for all', 'apiclay' ) ],
			[ 'name', __( 'Product name', 'apiclay' ) ], [ 'sku', 'SKU' ], [ 'barcode', __( 'Barcode (GTIN, EAN, UPC)', 'apiclay' ) ], [ 'brand', __( 'Brand', 'apiclay' ) ],
			[ 'price', __( 'Price', 'apiclay' ) ], [ 'link', __( 'Link it was added from', 'apiclay' ) ], [ 'id', __( 'Product number', 'apiclay' ) ],
		], 'text', function () {
			input.dataset.from = from.value === 'text' ? '' : from.value;
			input.hidden       = from.value !== 'text';
		} );
		from.setAttribute( 'aria-label', one.name );
		if ( /^(q|query|name|title|product|keyword|search|term)$/i.test( one.name ) ) {
			from.value = 'name';
		} else if ( /barcode|upc|ean|gtin/i.test( one.name ) ) {
			from.value = 'barcode';
		} else if ( /^sku$/i.test( one.name ) ) {
			from.value = 'sku';
		}
		from.dispatchEvent( new Event( 'change' ) );
		input.before( from );
	}

	function inputsOf( api, call ) {
		return Array.prototype.map.call( api.inputs.querySelectorAll( '[data-name]' ), function ( input ) {
			return { name: input.dataset.name, from: input.dataset.from || 'text', value: input.dataset.from ? '' : ( call.params[ input.dataset.name ] === undefined ? '' : call.params[ input.dataset.name ] ) };
		} );
	}

	function fillProducts() {
		var which   = whichProducts( true );
		var api     = routeForm( { extend: fromProduct } );
		var status  = statusLine();
		var say     = statusLine();
		var saves   = h( 'div', { class: 'ac-wide' } );
		var picks   = [];
		var paths   = [];
		var rule    = ruleFields( true, __( 'For the price: how to turn the found price into yours.', 'apiclay' ) );
		var limit   = h( 'input', { type: 'text', inputmode: 'decimal', value: '1' } );
		var table   = h( 'div', { class: 'ac-results' } );
		var look    = h( 'button', { type: 'button', text: __( 'Show what will be sent (free)', 'apiclay' ) } );
		var probe   = h( 'button', { type: 'button', text: __( 'Try the first product (uses credits)', 'apiclay' ) } );
		var jobs    = h( 'ul', { class: 'ac-list' } );
		var targets = [
			[ 'detail', __( 'Product detail (attribute)', 'apiclay' ) ], [ 'description', __( 'Description', 'apiclay' ) ], [ 'short_description', __( 'Short description', 'apiclay' ) ],
			[ 'price', __( 'Price', 'apiclay' ) ], [ 'category', __( 'Category (added)', 'apiclay' ) ], [ 'tag', __( 'Tags (added)', 'apiclay' ) ], [ 'meta', __( 'Custom field', 'apiclay' ) ],
		];

		function addSave() {
			var one = { target: select( targets, 'detail', change ), key: h( 'input', { type: 'text', maxlength: '100', placeholder: __( 'Calories', 'apiclay' ) } ), path: h( 'input', { type: 'text', placeholder: 'items[0].name' } ), list: h( 'datalist', { id: 'ac-paths-' + ( ++nextId ) } ) };
			var keyRow = field( __( 'Its name', 'apiclay' ), one.key );
			one.path.setAttribute( 'list', one.list.id );
			function change() {
				keyRow.hidden    = one.target.value !== 'detail' && one.target.value !== 'meta';
				rule.node.hidden = ! picks.some( function ( p ) { return p.target.value === 'price'; } );
			}
			one.node = h( 'div', { class: 'ac-fields ac-save' }, field( __( 'Value from the answer', 'apiclay' ), one.path, __( 'Try the first product, then choose from the list. Empty means the whole answer.', 'apiclay' ) ), field( __( 'Save it as', 'apiclay' ), one.target ), keyRow, one.list,
				h( 'button', { type: 'button', class: 'ac-small', text: __( 'Remove', 'apiclay' ), onclick: function () {
					if ( picks.length > 1 ) {
						picks.splice( picks.indexOf( one ), 1 );
						one.node.remove();
						change();
					}
				} } ) );
			picks.push( one );
			saves.append( one.node );
			fillPaths();
			change();
		}
		function fillPaths() {
			picks.forEach( function ( one ) {
				one.list.replaceChildren.apply( one.list, paths.map( function ( p ) { return h( 'option', { value: p[ 0 ], label: p[ 1 ] } ); } ) );
			} );
		}

		function read() {
			var call   = api.read( true );
			var inputs = inputsOf( api, call );
			var choice = which.read();
			return {
				which: choice.which, value: choice.value, route: call.route, method: call.method, inputs: inputs, price_rule: rule.read(), max_credits: limit.value,
				saves: picks.map( function ( one ) { return { path: one.path.value, target: one.target.value, key: one.key.value }; } ),
			};
		}

		async function rowsFor( input ) {
			var got = await post( 'fill_preview', input );
			table.replaceChildren( h( 'table', { class: 'ac-table' },
				h( 'thead', null, h( 'tr', null, got.names.map( function ( n ) { return h( 'th', { scope: 'col', text: n } ); } ) ) ),
				h( 'tbody', null, got.rows.map( function ( row ) { return h( 'tr', null, got.names.map( function ( n ) { return h( 'td', { text: short( row[ n ], 80 ) } ); } ) ); } ) )
			) );
			return got;
		}
		function countText( got ) {
			/* translators: %d: number of products. */
			var words = sprintf( _n( '%d product will be sent.', '%d products will be sent.', got.total, 'apiclay' ), got.total );
			/* translators: %d: number of products. */
			return got.skipped ? words + ' ' + sprintf( _n( '%d is left out, because it has no such detail.', '%d are left out, because they have no such detail.', got.skipped, 'apiclay' ), got.skipped ) : words;
		}

		look.addEventListener( 'click', function () {
			run( look, status, __( 'Looking at your products...', 'apiclay' ), async function () { return countText( await rowsFor( read() ) ); } );
		} );
		probe.addEventListener( 'click', function () {
			run( probe, status, __( 'Asking the API about one product...', 'apiclay' ), async function () {
				var input  = read();
				var got    = await rowsFor( input );
				var params = Object.assign( {}, got.rows[ 0 ] );
				var route  = input.route;
				delete params.wc_product_id;
				Object.keys( params ).forEach( function ( name ) {
					if ( route.indexOf( '{' + name + '}' ) >= 0 ) {
						route = route.replace( '{' + name + '}', encodeURIComponent( params[ name ] ) );
						delete params[ name ];
					}
				} );
				var data = await callApi( { route: route, method: input.method, params: params } );
				paths = placeOptions( data ).concat( placeOptions( data, true ) );
				fillPaths();
				table.append( fold( __( 'The answer', 'apiclay' ), h( 'pre', { tabindex: '0', text: JSON.stringify( data, null, 2 ).slice( 0, 20000 ) } ), true ) );
				loadStats();
				return __( 'Now choose the values to save below.', 'apiclay' );
			} );
		} );

		var start = twice( __( 'Start (uses credits)', 'apiclay' ), __( 'Start and use credits up to the limit?', 'apiclay' ), function ( button ) {
			run( button, say, __( 'Starting...', 'apiclay' ), async function () {
				var input = read();
				var made  = await forRoute( input.route, function () { return post( 'fill_start', input ); } );
				load();
				/* translators: %d: number of products. */
				return sprintf( _n( 'Started for %d product. The results are not saved on your products until you say so.', 'Started for %d products. The results are not saved on your products until you say so.', made.rows, 'apiclay' ), made.rows );
			} );
		}, 'ac-primary' );
		start.classList.remove( 'ac-small' );

		var poll = null;
		async function load() {
			clearTimeout( poll );
			var data;
			try {
				data = await post( 'fill_jobs' );
			} catch ( err ) {
				say.say( err.message, 'error' );
				return;
			}
			var working = false;
			var open    = {};
			Array.prototype.forEach.call( jobs.querySelectorAll( '[data-job]' ), function ( node ) { open[ node.dataset.job ] = node.querySelector( '.ac-job-box' ); } );
			jobs.replaceChildren.apply( jobs, data.jobs.map( function ( job ) {
				var info   = job.info || {};
				var state  = String( info.status || '' ).toLowerCase();
				var ready  = Number( ( info.counts || {} ).done || 0 );
				var said   = statusLine();
				var box    = open[ job.id ] || h( 'div', { class: 'ac-job-box' } );
				var act    = function ( label, what ) {
					var button = h( 'button', { type: 'button', class: 'ac-small', text: label, onclick: function () {
						run( button, said, __( 'Working...', 'apiclay' ), async function () { await post( 'fill_do', { id: job.id, act: what } ); await load(); } );
					} } );
					return button;
				};
				var over = /^(done|failed|cancelled)$/.test( state );
				working  = working || ( ! over && state !== 'paused' && ! job.error );
				/* translators: 1: number of products, 2: date. */
				var words = [ sprintf( __( '%1$d products, started %2$s', 'apiclay' ), job.rows, when( job.created ) ) ];
				if ( ready ) {
					/* translators: 1: ready, 2: total. */
					words.push( sprintf( __( '%1$d of %2$d ready', 'apiclay' ), ready, job.rows ) );
				}
				if ( info.spent_credits !== undefined ) {
					/* translators: %s: number of credits. */
					words.push( sprintf( __( '%s credits used', 'apiclay' ), number( info.spent_credits ) ) );
				}
				if ( job.written ) {
					/* translators: %d: number of rows. */
					words.push( sprintf( __( 'saved up to product %d', 'apiclay' ), job.written ) );
				}
				return h( 'li', { 'data-job': job.id },
					h( 'div', { class: 'ac-item' }, h( 'strong', { text: job.name } ), h( 'span', { class: 'ac-pill' + ( over ? ' ac-good' : '' ), text: state || __( 'unknown', 'apiclay' ) } ), h( 'span', { class: 'ac-muted', text: job.error || words.concat( info.status_reason || [] ).join( ' · ' ) } ) ),
					h( 'div', { class: 'ac-buttons' },
						h( 'button', { type: 'button', class: 'ac-small', text: __( 'Check the results', 'apiclay' ), onclick: function ( ev ) { results( job, box, ev.currentTarget, said ); } } ),
						! over && state !== 'paused' ? act( __( 'Pause', 'apiclay' ), 'pause' ) : null,
						state === 'paused' || state === 'failed' ? act( __( 'Continue', 'apiclay' ), 'resume' ) : null,
						! over ? twice( __( 'Cancel', 'apiclay' ), __( 'Cancel this job?', 'apiclay' ), function ( button ) {
							run( button, said, __( 'Working...', 'apiclay' ), async function () { await post( 'fill_do', { id: job.id, act: 'cancel' } ); await load(); } );
						}, 'ac-danger' ) : act( __( 'Remove from this list', 'apiclay' ), 'forget' )
					),
					said.node, box
				);
			} ) );
			if ( ! data.jobs.length ) {
				jobs.append( h( 'li', { class: 'ac-empty', text: __( 'No jobs yet.', 'apiclay' ) } ) );
			}
			if ( working ) {
				poll = setTimeout( function again() {
					if ( document.hidden || jobs.closest( '.ac-panel' ).hidden ) {
						poll = setTimeout( again, 10000 );
					} else {
						load();
					}
				}, 10000 );
			}
		}

		function results( job, box, button, said ) {
			run( button, said, __( 'Reading the results...', 'apiclay' ), async function () {
				var got  = await post( 'fill_results', { id: job.id } );
				var jump = check( __( 'Also save prices that are less than half or more than double.', 'apiclay' ), false );
				var note = statusLine();
				var save = twice( __( 'Save all results on the products', 'apiclay' ), __( 'Change these products now?', 'apiclay' ), function ( press ) {
					run( press, note, __( 'Saving...', 'apiclay' ), async function () {
						var saved = 0;
						var at    = 0;
						do {
							var part = await post( 'fill_results', { id: job.id, offset: at, write: true, any_jump: jump.input.checked } );
							saved += part.saved;
							at     = part.next;
							/* translators: 1: checked, 2: total. */
							note.say( sprintf( __( '%1$d of %2$d products checked...', 'apiclay' ), at || part.total, part.total ), 'busy' );
						} while ( at );
						/* translators: %d: number of products. */
						return sprintf( _n( '%d product changed. An empty answer never replaced anything.', '%d products changed. An empty answer never replaced anything.', saved, 'apiclay' ), saved );
					} );
				}, 'ac-primary' );
				box.replaceChildren(
					h( 'p', { class: 'ac-hint', text: __( 'The first products, as they would be saved. Nothing is changed yet.', 'apiclay' ) } ),
					h( 'ul', { class: 'ac-list' }, got.items.map( function ( item ) {
						return h( 'li', null, h( 'div', { class: 'ac-item' }, h( 'strong', { text: item.title } ), h( 'span', { class: 'ac-muted', text: item.note } ), item.changes.map( function ( c ) {
							return h( 'span', { class: c.note ? 'ac-warn' : 'ac-muted', text: c.label + ': ' + ( c.note || ( ( c.old ? short( c.old, 80 ) : __( 'empty', 'apiclay' ) ) + ' → ' + short( c.new, 120 ) ) ) } );
						} ) ) );
					} ) ),
					jump.node, save, note.node
				);
			} );
		}

		addSave();
		load();
		return card( __( 'Fill in many products', 'apiclay' ), __( 'ApiClay asks an API about each product: nutrition facts, translations, market prices. You check the results, then save them.', 'apiclay' ),
			h( 'div', { class: 'ac-fields' }, which.nodes, api.node ), h( 'div', { class: 'ac-buttons' }, look, probe ), status.node, table,
			h( 'h3', { text: __( 'What to save on the product', 'apiclay' ) } ), saves,
			h( 'button', { type: 'button', class: 'ac-small', text: __( 'Add another value', 'apiclay' ), onclick: addSave } ), rule.node,
			h( 'div', { class: 'ac-fields' }, field( __( 'Most credits this job may use', 'apiclay' ), limit, __( 'The job stops when it reaches this.', 'apiclay' ) ) ),
			start, say.node, h( 'h3', { text: __( 'Your jobs', 'apiclay' ) } ), jobs
		);
	}

	/* Update existing products */

	// A name of a field can hold spaces and dots, as in the head of a table, so a place is kept as a list of keys.
	function valueOf( data, keys ) {
		return keys.reduce( function ( value, key ) {
			return value !== null && typeof value === 'object' && Object.prototype.hasOwnProperty.call( value, key ) ? value[ key ] : undefined;
		}, data );
	}

	function placeName( keys ) {
		return keys.reduce( function ( path, key ) { return join( path, key, typeof key === 'number' ); }, '' ) || __( 'the whole answer', 'apiclay' );
	}

	function walkAnswer( data, inList, visit ) {
		var left = 2000;
		( function walk( value, keys ) {
			if ( --left < 0 || keys.length > 6 ) {
				return;
			}
			visit( value, keys );
			if ( value === null || typeof value !== 'object' ) {
				return;
			}
			var list = Array.isArray( value );
			( list ? value.slice( 0, inList ).map( function ( _one, i ) { return i; } ) : Object.keys( value ) ).forEach( function ( key ) {
				walk( value[ key ], keys.concat( [ key ] ) );
			} );
		} )( data, [] );
	}

	// Lists of records in an answer, the longest first.
	function listsIn( data ) {
		var out = [];
		walkAnswer( data, 10, function ( value, keys ) {
			if ( Array.isArray( value ) && value.some( function ( one ) { return one !== null && typeof one === 'object' && ! Array.isArray( one ); } ) ) {
				out.push( { keys: keys, count: value.length } );
			}
		} );
		return out.sort( function ( a, b ) { return b.count - a.count; } ).slice( 0, 30 ).map( function ( one ) {
			/* translators: %d: number of items. */
			return [ JSON.stringify( one.keys ), placeName( one.keys ) + ' (' + sprintf( _n( 'list of %d', 'list of %d', one.count, 'apiclay' ), one.count ) + ')' ];
		} );
	}

	// Fields of the first items, because one item can lack a field that another has.
	function fieldsIn( items ) {
		var seen = {};
		var out  = [];
		items.slice( 0, 20 ).forEach( function ( item ) {
			walkAnswer( item, 3, function ( value, keys ) {
				var id = JSON.stringify( keys );
				if ( seen[ id ] || out.length >= 300 || isBlank( value ) || ( ! keys.length && typeof value === 'object' ) ) {
					return;
				}
				seen[ id ] = true;
				out.push( [ id, placeName( keys ) + ' (' + short( value, 50 ) + ')' ] );
			} );
		} );
		return out;
	}

	function isBlank( value ) {
		return value === undefined || value === null || ( typeof value === 'string' && ! value.trim() ) || ( typeof value === 'object' && ! Object.keys( value ).length );
	}

	// Currency that is written next to a price, or around it.
	function currencyAt( data, keys ) {
		for ( var i = keys.length - 1; i >= 0; i-- ) {
			var around = valueOf( data, keys.slice( 0, i ) );
			var name   = around && typeof around === 'object' && ! Array.isArray( around ) ? Object.keys( around ).filter( function ( key ) {
				return /^(price[_-]?)?currency([_-]?code)?$/i.test( key ) && typeof around[ key ] === 'string' && /^[a-z]{3}$/i.test( around[ key ].trim() );
			} )[ 0 ] : null;
			if ( name ) {
				return around[ name ].trim().toUpperCase();
			}
		}
		return '';
	}

	function codeKey( code ) {
		return typeof code === 'string' || typeof code === 'number' ? String( code ).trim().toLowerCase() : '';
	}

	// Parts of a list for one request each: some items, and not too much text.
	function batches( items, most ) {
		var out  = [];
		var size = 0;
		items.forEach( function ( item ) {
			var length = JSON.stringify( item ).length;
			if ( ! out.length || out[ out.length - 1 ].length >= most || size + length > 400000 ) {
				out.push( [] );
				size = 0;
			}
			out[ out.length - 1 ].push( item );
			size += length;
		} );
		return out;
	}

	// Names and CSS selectors of values on a page.
	function selectorFields( firstName ) {
		var rows = [];
		var box  = h( 'div', { class: 'ac-wide' } );
		function add( name ) {
			var one = { name: h( 'input', { type: 'text', maxlength: '40', value: typeof name === 'string' ? name : '', placeholder: 'cost' } ), css: h( 'input', { type: 'text', placeholder: '.price' } ) };
			one.node = h( 'div', { class: 'ac-fields ac-save' }, field( __( 'Name of the value', 'apiclay' ), one.name ), field( __( 'CSS selector', 'apiclay' ), one.css, __( 'To read an attribute, add @ and its name, such as meta.price@content.', 'apiclay' ) ),
				h( 'button', { type: 'button', class: 'ac-small', text: __( 'Remove', 'apiclay' ), onclick: function () {
					rows.splice( rows.indexOf( one ), 1 );
					one.node.remove();
				} } ) );
			rows.push( one );
			box.append( one.node );
		}
		if ( firstName ) {
			add( firstName );
		}
		return {
			node: h( 'div', { class: 'ac-wide' }, box, h( 'button', { type: 'button', class: 'ac-small', text: __( 'Add a value with a CSS selector', 'apiclay' ), onclick: add } ) ),
			read: function () {
				var seen = {};
				return rows.filter( function ( one ) { return one.name.value.trim() || one.css.value.trim(); } ).map( function ( one ) {
					var name = one.name.value.trim().replace( /[^A-Za-z0-9_]+/g, '_' ).replace( /^(?=\d)/, '_' );
					var css  = one.css.value.trim();
					var attr = /\s*@([A-Za-z_:][A-Za-z0-9_:.-]*)$/.exec( css );
					css      = attr ? css.slice( 0, attr.index ) : css;
					if ( ! name || ! css ) {
						throw new Error( __( 'Each value needs a name and a CSS selector.', 'apiclay' ) );
					}
					if ( seen[ name ] ) {
						/* translators: %s: name of a value. */
						throw new Error( sprintf( __( 'Two values have the name "%s".', 'apiclay' ), name ) );
					}
					seen[ name ] = true;
					return { name: name, css: css, attr: attr ? attr[ 1 ] : '' };
				} );
			},
		};
	}

	function updateProducts() {
		var can      = page.update || {};
		var which    = whichProducts( true, true );
		var from     = select( [
			[ 'list_api', __( 'One API answer with many products', 'apiclay' ) ],
			[ 'list_page', __( 'One web page with many products', 'apiclay' ) ],
			[ 'each_page', __( 'A web page for each product', 'apiclay' ) ],
			[ 'each_api', __( 'An API call for each product', 'apiclay' ) ],
		], 'list_api', change );
		var listApi  = routeForm();
		var eachApi  = routeForm( { extend: fromProduct } );
		var listUrl  = h( 'input', { type: 'url', placeholder: 'https://example.com/price-list' } );
		var find     = select( [ [ 'auto', __( 'Tables, lists and data in the page, found by themselves', 'apiclay' ) ], [ 'css', __( 'CSS selectors that I type', 'apiclay' ) ] ], 'auto', change );
		var rowCss   = h( 'input', { type: 'text', placeholder: '.product' } );
		var listCss  = selectorFields( 'sku' );
		var eachCss  = selectorFields( '' );
		var linkFrom = select( [
			[ 'saved', __( 'The link that each product was added from', 'apiclay' ) ],
			[ 'lines', __( 'Lines that I paste: SKU, link', 'apiclay' ) ],
			[ 'pattern', __( 'One link with the SKU in it', 'apiclay' ) ],
		], 'saved', change );
		var lines    = h( 'textarea', { rows: '4', placeholder: 'ABC-1, https://example.com/abc-1' } );
		var pattern  = h( 'input', { type: 'text', placeholder: 'https://example.com/p/{sku}' } );
		var options  = check( __( 'Also each size and colour. Needed for their own prices, stock and SKUs. Each one is read separately.', 'apiclay' ), false );
		var how      = howFields();
		var status   = statusLine();
		var note     = statusLine();
		var say      = statusLine();
		var answer   = h( 'div', { class: 'ac-results' } );
		var first    = h( 'button', { type: 'button', class: 'ac-primary' } );
		var rest     = h( 'button', { type: 'button', hidden: true } );
		var stopRead = stopper();
		var stopSave = stopper();
		var listRow  = h( 'div', { class: 'ac-fields ac-wide' } );
		var listAt   = select( [], '', function () { fillPlaces(); } );
		var codeAt   = select( [], '' );
		var codeIs   = select( [ [ 'sku', 'SKU' ] ].concat( can.barcode ? [ [ 'barcode', __( 'Barcode (GTIN, EAN, UPC)', 'apiclay' ) ] ] : [] ), 'sku' );
		var saves    = h( 'div', { class: 'ac-wide' } );
		var show     = h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Show old and new values (free)', 'apiclay' ) } );
		var mapping  = h( 'div', { hidden: true } );
		var left     = h( 'div' );
		var list     = h( 'ul', { class: 'ac-list' } );
		var pager    = h( 'div', { class: 'ac-buttons', hidden: true } );
		var save     = h( 'button', { type: 'button', class: 'ac-primary', hidden: true, text: __( 'Save the ticked products', 'apiclay' ) } );
		var undo     = twice( __( 'Put the old values back', 'apiclay' ), __( 'Undo the last update?', 'apiclay' ), undoAll );
		var forget   = twice( __( 'Forget the answers', 'apiclay' ), __( 'Reading them again uses credits. Forget?', 'apiclay' ), function () {
			kept  = Object.create( null );
			todo  = null;
			ready = null;
			answer.replaceChildren();
			mapping.hidden = rest.hidden = forget.hidden = true;
			clearTable();
			status.say( __( 'The answers are gone. Nothing in your store was changed.', 'apiclay' ), 'ok' );
		} );
		var money    = [ 'price', 'sale_price', 'cost' ];
		var whole    = [ 'title', 'description', 'short_description', 'category', 'tag', 'brand', 'detail' ];
		var targets  = [
			[ '', __( 'Choose', 'apiclay' ) ],
			[ 'price', __( 'Regular price', 'apiclay' ) ], [ 'sale_price', __( 'Sale price', 'apiclay' ) ],
			[ 'cost', can.cost ? __( 'Buy price (cost of goods)', 'apiclay' ) : __( 'Buy price: first turn on "Cost of Goods Sold" in WooCommerce > Settings > Advanced > Features', 'apiclay' ) ],
			[ 'stock', __( 'Stock quantity (turns on stock counting)', 'apiclay' ) ],
			[ 'title', __( 'Title', 'apiclay' ) ], [ 'description', __( 'Description', 'apiclay' ) ], [ 'short_description', __( 'Short description', 'apiclay' ) ],
			[ 'category', __( 'Category (added)', 'apiclay' ) ], [ 'tag', __( 'Tags (added)', 'apiclay' ) ],
			can.brand ? [ 'brand', __( 'Brand (replaced)', 'apiclay' ) ] : null,
			[ 'sku', 'SKU' ], can.barcode ? [ 'barcode', __( 'Barcode (GTIN, EAN, UPC)', 'apiclay' ) ] : null,
			[ 'weight', __( 'Weight', 'apiclay' ) ], [ 'length', __( 'Length', 'apiclay' ) ], [ 'width', __( 'Width', 'apiclay' ) ], [ 'height', __( 'Height', 'apiclay' ) ],
			[ 'detail', __( 'Product detail (attribute)', 'apiclay' ) ], [ 'meta', __( 'Custom field', 'apiclay' ) ],
		].filter( Boolean );
		// Answers stay here until the page closes, so nothing is paid for twice.
		var kept     = Object.create( null );
		var waitFor  = Object.create( null );
		var failed   = Object.create( null );
		var todo     = null;
		var ready    = null;
		var picks    = [];
		var places   = [];
		var rows     = [];
		var at       = 0;
		// One number for everything saved from one table, so a second try keeps the first old values.
		var saveId   = '';
		// The update whose old values are kept, and the one for which the button was pressed a first time.
		var keptRun  = '';
		var sure     = '';
		undo.hidden = ! can.undo;
		forget.hidden = true;

		function stopper() {
			var stopped = false;
			var button  = h( 'button', { type: 'button', hidden: true, text: __( 'Stop', 'apiclay' ), onclick: function () { stopped = true; button.disabled = true; } } );
			return {
				node: button,
				start: function () { stopped = false; button.hidden = button.disabled = false; },
				end: function () { button.hidden = true; },
				on: function () { return stopped; },
			};
		}

		// One job at a time in this card.
		function work( button, line, stop, words, job ) {
			var others = [ first, rest, show, save, undo, forget ].filter( function ( one ) { return one !== button; } );
			others.forEach( function ( one ) { one.disabled = true; } );
			stop.start();
			return run( button, line, words, job ).finally( function () {
				stop.end();
				others.forEach( function ( one ) { one.disabled = false; } );
			} );
		}

		function clearTable() {
			rows = [];
			left.replaceChildren();
			list.replaceChildren();
			pager.hidden = save.hidden = true;
			note.say( '' );
			say.say( '' );
		}

		var parts = {
			listApi: h( 'div', { class: 'ac-fields ac-wide' }, listApi.node ),
			eachApi: h( 'div', { class: 'ac-fields ac-wide' }, eachApi.node ),
			listUrl: field( __( 'Link of the page', 'apiclay' ), listUrl, null, true ),
			find: field( __( 'How to find the products on it', 'apiclay' ), find, null, true ),
			listCss: h( 'div', { class: 'ac-fields ac-wide' }, field( __( 'CSS selector of one product on the page', 'apiclay' ), rowCss, __( 'It must fit every product. The selectors below look inside it. At most 1000 products are read.', 'apiclay' ), true ), listCss.node ),
			linkFrom: field( __( 'Which link?', 'apiclay' ), linkFrom, null, true ),
			lines: field( __( 'SKU and link', 'apiclay' ), lines, __( 'One product on each line.', 'apiclay' ), true ),
			pattern: field( __( 'Link', 'apiclay' ), pattern, __( 'Write {sku} where the SKU belongs.', 'apiclay' ), true ),
			eachCss: h( 'div', { class: 'ac-fields ac-wide' }, h( 'p', { class: 'ac-hint ac-wide', text: __( 'Title, description, price, brand and SKU are found by themselves. For other values, add a CSS selector.', 'apiclay' ) } ), eachCss.node ),
			options: h( 'div', { class: 'ac-wide' }, options.node ),
			how: h( 'div', { class: 'ac-wide' }, how.node ),
		};

		function change() {
			var is = from.value;
			parts.listApi.hidden  = is !== 'list_api';
			parts.eachApi.hidden  = is !== 'each_api';
			parts.listUrl.hidden  = parts.find.hidden = is !== 'list_page';
			parts.listCss.hidden  = is !== 'list_page' || find.value !== 'css';
			parts.linkFrom.hidden = parts.eachCss.hidden = is !== 'each_page';
			parts.lines.hidden    = is !== 'each_page' || linkFrom.value !== 'lines';
			parts.pattern.hidden  = is !== 'each_page' || linkFrom.value !== 'pattern';
			parts.options.hidden  = is !== 'each_api' && parts.pattern.hidden;
			parts.how.hidden      = is !== 'list_page' && is !== 'each_page';
			first.textContent     = is.slice( 0, 4 ) === 'list' ? __( 'Get data (uses credits)', 'apiclay' ) : __( 'Try the first product (uses credits)', 'apiclay' );
			rest.hidden           = true;
			mapping.hidden        = true;
			clearTable();
		}

		// Everything that decides what is read. Throws a message when something is missing.
		function setup() {
			var is  = from.value;
			var out = { from: is, which: which.read() };
			if ( out.which.which === 'skus' && ! out.which.skus.length ) {
				throw new Error( __( 'Paste at least one SKU.', 'apiclay' ) );
			}
			if ( is === 'list_api' ) {
				out.call = listApi.read();
			} else if ( is === 'list_page' ) {
				out.page = { url: webLink( listUrl.value ), how: how.read() };
				if ( find.value === 'css' ) {
					out.page.rows   = rowCss.value.trim();
					out.page.fields = listCss.read();
				}
			} else if ( is === 'each_page' ) {
				out.page    = { how: how.read(), fields: eachCss.read() };
				out.link    = linkFrom.value;
				out.lines   = out.link === 'lines' ? lines.value : '';
				out.pattern = out.link === 'pattern' ? pattern.value.trim() : '';
				out.options = out.link === 'pattern' && options.input.checked;
				if ( out.link === 'pattern' && ( out.pattern.indexOf( '{sku}' ) < 0 || ! /^https?:\/\//i.test( out.pattern ) ) ) {
					throw new Error( __( 'The link must start with https:// and have {sku} in it.', 'apiclay' ) );
				}
			} else {
				out.call    = eachApi.read( true );
				out.inputs  = inputsOf( eachApi, out.call );
				out.options = options.input.checked;
				if ( ! out.inputs.some( function ( one ) { return one.from !== 'text'; } ) ) {
					throw new Error( __( 'At least one input must take its value from the product, such as its SKU.', 'apiclay' ) );
				}
			}
			return out;
		}

		function webLink( text ) {
			var link = linksIn( text )[ 0 ];
			if ( ! link ) {
				throw new Error( __( 'Paste a link that starts with https://.', 'apiclay' ) );
			}
			return link;
		}

		// An answer that is here is used again. Two products with the same link share one paid read.
		function ask( key, job ) {
			if ( kept[ key ] ) {
				return Promise.resolve( kept[ key ].data );
			}
			if ( ! waitFor[ key ] ) {
				waitFor[ key ] = job().then( function ( data ) {
					kept[ key ]   = { data: data };
					forget.hidden = false;
					delete failed[ key ];
					return data;
				} ).finally( function () { delete waitFor[ key ]; } );
			}
			return waitFor[ key ];
		}

		function readPage( input ) {
			return forRoute( 'apiclay/extract', async function () { return ( await post( 'update_page', input ) ).data; } );
		}

		// Products in the store with these codes: code => list of matches.
		async function findCodes( codes, by, choice, line ) {
			var out  = Object.create( null );
			var more = choice.which === 'skus' ? { which: 'all' } : { which: choice.which, value: choice.value };
			for ( var i = 0; i < codes.length; i += 200 ) {
				if ( stopRead.on() ) {
					throw new Error( __( 'Stopped.', 'apiclay' ) );
				}
				/* translators: 1: present number, 2: total. */
				line.say( sprintf( __( 'Looking for %1$d of %2$d codes in your store...', 'apiclay' ), Math.min( i + 200, codes.length ), codes.length ), 'busy' );
				( await post( 'update_find', Object.assign( { codes: codes.slice( i, i + 200 ), by: by }, more ) ) ).found.forEach( function ( one ) {
					var key    = codeKey( one.code );
					out[ key ] = ( out[ key ] || [] ).concat( [ one ] );
				} );
			}
			return out;
		}

		// The product of a code, or nothing with the reason in the lists for the person.
		function matchOf( found, code, allowed, notes ) {
			var hits = found[ codeKey( code ) ] || [];
			if ( ! hits.length ) {
				notes.missing.push( code );
			} else if ( hits.length > 1 ) {
				notes.twiceInStore.push( code );
			} else if ( ! hits[ 0 ].chosen || ( allowed && ! allowed[ codeKey( hits[ 0 ].sku ) ] ) ) {
				notes.other.push( code );
			} else {
				return hits[ 0 ];
			}
			return null;
		}

		function newNotes() {
			return { missing: [], twiceInStore: [], twiceInAnswer: [], other: [], notInAnswer: [], noCode: [], noDetail: [], conflict: [], empty: [], failed: [], bad: [] };
		}

		function showNotes( notes ) {
			var titles = {
				missing: __( 'Not in your store', 'apiclay' ),
				twiceInStore: __( 'On more than one product in your store', 'apiclay' ),
				twiceInAnswer: __( 'More than once in the new data, with different values', 'apiclay' ),
				other: __( 'In your store, but not among the products you chose', 'apiclay' ),
				notInAnswer: __( 'Your SKUs that are not in the new data', 'apiclay' ),
				noCode: __( 'Without a SKU or barcode', 'apiclay' ),
				noDetail: __( 'Left out, because the product lacks the link, SKU or detail that is needed', 'apiclay' ),
				conflict: __( 'Sizes or colours of one product with different values', 'apiclay' ),
				empty: __( 'No value in the new data', 'apiclay' ),
				failed: __( 'Could not be read', 'apiclay' ),
				bad: __( 'Lines that could not be read', 'apiclay' ),
			};
			left.replaceChildren.apply( left, Object.keys( titles ).filter( function ( key ) { return notes[ key ].length; } ).map( function ( key ) {
				var total = notes[ key ].total || notes[ key ].length;
				var shown = notes[ key ].slice( 0, 200 );
				return fold( titles[ key ] + ' (' + number( total, 0 ) + ')', [
					h( 'ul', null, shown.map( function ( text ) { return h( 'li', { text: text } ); } ) ),
					/* translators: %d: number of products. */
					total > shown.length ? h( 'p', { class: 'ac-hint', text: sprintf( _n( 'And %d more.', 'And %d more.', total - shown.length, 'apiclay' ), total - shown.length ) } ) : null,
				] );
			} ) );
		}

		function skuSet( choice ) {
			var out = null;
			if ( choice.which === 'skus' ) {
				out = Object.create( null );
				choice.skus.forEach( function ( sku ) { out[ codeKey( sku ) ] = sku; } );
			}
			return out;
		}

		// All chosen products with the details that the links or calls need. Free.
		async function listProducts( set, needs, notes ) {
			var out  = [];
			var seen = {};
			async function add( input ) {
				if ( stopRead.on() ) {
					throw new Error( __( 'Stopped.', 'apiclay' ) );
				}
				/* translators: %d: number of products. */
				status.say( sprintf( _n( 'Looking at your products. %d so far.', 'Looking at your products. %d so far.', out.length, 'apiclay' ), out.length ), 'busy' );
				var part = await post( 'update_list', Object.assign( { needs: needs, options: Boolean( set.options ) }, input ) );
				part.items.forEach( function ( item ) {
					if ( ! seen[ item.id ] ) {
						seen[ item.id ] = true;
						out.push( item );
					}
				} );
				return part.next_page;
			}
			if ( set.which.which === 'skus' ) {
				var found = await findCodes( set.which.skus, 'sku', set.which, status );
				var ids   = set.which.skus.map( function ( sku ) { return matchOf( found, sku, null, notes ); } ).filter( Boolean ).map( function ( hit ) { return hit.id; } );
				for ( var i = 0; i < ids.length; i += 50 ) {
					await add( { ids: ids.slice( i, i + 50 ) } );
				}
			} else {
				var next = 1;
				do {
					next = await add( { which: set.which.which, value: set.which.value, page: next } );
				} while ( next );
			}
			return out;
		}

		// What has to be read, one entry for each product.
		async function makeTodo( set ) {
			var notes = newNotes();
			var out   = [];
			function add( item, title, tool, input ) {
				out.push( { id: item.id, parent: item.parent, title: title, tool: tool, input: input, key: JSON.stringify( [ tool, input ] ) } );
			}
			function addPage( item, title, link ) {
				add( item, title, 'page', { url: link, how: set.page.how, fields: set.page.fields } );
			}
			if ( set.link === 'lines' ) {
				var links = Object.create( null );
				set.lines.split( '\n' ).filter( function ( text ) { return text.trim(); } ).forEach( function ( text ) {
					var cut = /^\s*(.+?)\s*[,;\t]\s*"?(https?:\/\/[^\s"]+)"?\s*$/i.exec( text );
					if ( ! cut ) {
						notes.bad.push( text.trim() );
						return;
					}
					var code = cut[ 1 ].replace( /^"(.*)"$/, '$1' );
					var key  = codeKey( code );
					links[ key ] = links[ key ] || { code: code, link: cut[ 2 ] };
					links[ key ].twice = links[ key ].twice || links[ key ].link !== cut[ 2 ];
				} );
				var keys    = Object.keys( links );
				var found   = await findCodes( keys.map( function ( key ) { return links[ key ].code; } ), 'sku', set.which, status );
				var allowed = skuSet( set.which );
				keys.forEach( function ( key ) {
					if ( links[ key ].twice ) {
						notes.twiceInAnswer.push( links[ key ].code );
						return;
					}
					var hit = matchOf( found, links[ key ].code, allowed, notes );
					if ( hit ) {
						addPage( hit, links[ key ].code, links[ key ].link );
					}
				} );
			} else if ( set.from === 'each_page' ) {
				var need = set.link === 'pattern' ? 'sku' : 'link';
				( await listProducts( set, [ need ], notes ) ).forEach( function ( item ) {
					if ( ! item.has[ need ] ) {
						notes[ need === 'sku' ? 'noCode' : 'noDetail' ].push( item.title );
						return;
					}
					addPage( item, item.title, need === 'link' ? item.has.link : set.pattern.split( '{sku}' ).join( encodeURIComponent( item.has.sku.trim() ) ) );
				} );
			} else {
				var needs = set.inputs.map( function ( one ) { return one.from; } ).filter( function ( one ) { return one !== 'text'; } );
				( await listProducts( set, needs, notes ) ).forEach( function ( item ) {
					if ( needs.some( function ( one ) { return ! item.has[ one ]; } ) ) {
						notes.noDetail.push( item.title );
						return;
					}
					var route  = set.call.route;
					var params = {};
					set.inputs.forEach( function ( one ) {
						var value = one.from === 'text' ? one.value : item.has[ one.from ];
						if ( value === '' ) {
							return;
						}
						if ( route.indexOf( '{' + one.name + '}' ) >= 0 ) {
							route = route.replace( '{' + one.name + '}', function () { return encodeURIComponent( value ); } );
						} else {
							params[ one.name ] = value;
						}
					} );
					add( item, item.title, 'call', { route: route, method: set.call.method, params: params } );
				} );
			}
			return { set: set, key: JSON.stringify( set ), notes: notes, items: out };
		}

		function readOne( one ) {
			return ask( one.key, function () { return one.tool === 'page' ? readPage( one.input ) : callApi( one.input ); } );
		}

		// Reads that are still to pay for. Products with the same link count once.
		function unread() {
			var seen = {};
			return todo.items.filter( function ( one ) {
				var is_new = ! kept[ one.key ] && ! seen[ one.key ];
				seen[ one.key ] = true;
				return is_new;
			} );
		}

		// The lowest price of these reads. It can be more with a proxy or a browser.
		async function costOf( count ) {
			try {
				var each = todo.set.from === 'each_page'
					? ( await prices() ).min_cost_per_request
					: ( await describeApi( todo.set.call.route.split( '/' )[ 0 ] ) ).pricing.credits_per_call;
				return Number( each ) > 0 ? number( each * count ) : '';
			} catch ( _err ) {
				return '';
			}
		}

		async function showRest() {
			var count = unread().length;
			var cost  = count ? await costOf( count ) : '';
			rest.hidden      = ! count;
			rest.textContent = cost
				/* translators: 1: number of answers, 2: number of credits. */
				? sprintf( _n( 'Get %1$d more answer (from %2$s credits)', 'Get %1$d more answers (from %2$s credits)', count, 'apiclay' ), count, cost )
				/* translators: %d: number of answers. */
				: sprintf( _n( 'Get %d more answer (uses credits)', 'Get %d more answers (uses credits)', count, 'apiclay' ), count );
		}

		// What was read so far becomes the data for the lines below.
		function useAnswers( data ) {
			ready = { list: todo === null, data: data };
			answer.replaceChildren( fold( __( 'The answer', 'apiclay' ), h( 'pre', { tabindex: '0', text: ( JSON.stringify( data, null, 2 ) || '' ).slice( 0, 20000 ) } ) ) );
			listRow.hidden = ! ready.list;
			if ( ready.list ) {
				var lists = listsIn( data );
				if ( ! lists.length ) {
					mapping.hidden = true;
					throw new Error( __( 'No list of products was found in this answer.', 'apiclay' ) );
				}
				setOptions( listAt, lists, lists.some( function ( one ) { return one[ 0 ] === listAt.value; } ) ? listAt.value : lists[ 0 ][ 0 ] );
			}
			fillPlaces();
			mapping.hidden = false;
		}

		function itemsNow() {
			if ( ready.list ) {
				return valueOf( ready.data, JSON.parse( listAt.value ) ).filter( function ( one ) { return one !== null && typeof one === 'object'; } );
			}
			return todo.items.filter( function ( one ) { return kept[ one.key ]; } ).map( function ( one ) { return kept[ one.key ].data; } );
		}

		function keepChoice( node, choices, guess ) {
			var has = function ( value ) { return choices.some( function ( one ) { return one[ 0 ] === value; } ); };
			var hit = guess && choices.filter( function ( one ) { return guess.test( String( JSON.parse( one[ 0 ] ).pop() ) ); } )[ 0 ];
			setOptions( node, [ [ '', __( 'Choose', 'apiclay' ) ] ].concat( choices ), node.value && has( node.value ) ? node.value : hit ? hit[ 0 ] : '' );
		}

		function fillPlaces() {
			places = fieldsIn( itemsNow() );
			if ( ready.list ) {
				keepChoice( codeAt, places, /^(sku|item[ _-]?(no|number|code)|article[ _-]?(no|number)?|product[ _-]?code|code)$/i );
			}
			picks.forEach( function ( one ) { keepChoice( one.path, places ); } );
		}

		function addSave() {
			var one    = { path: select( [ [ '', __( 'Choose', 'apiclay' ) ] ], '' ), target: select( targets, '', change ), key: h( 'input', { type: 'text', maxlength: '100', placeholder: __( 'Material', 'apiclay' ) } ), rule: ruleFields( true, __( 'Your price, from the price in the answer. Leave empty for the same price.', 'apiclay' ) ) };
			var keyRow = field( __( 'Its name', 'apiclay' ), one.key );
			if ( ! can.cost ) {
				Array.prototype.forEach.call( one.target.children, function ( option ) { option.disabled = option.value === 'cost'; } );
			}
			function change() {
				keyRow.hidden        = one.target.value !== 'detail' && one.target.value !== 'meta';
				one.rule.node.hidden = money.indexOf( one.target.value ) < 0;
			}
			one.node = h( 'div', { class: 'ac-fields ac-save' }, field( __( 'From the answer', 'apiclay' ), one.path ), field( __( 'Save to', 'apiclay' ), one.target ), keyRow, one.rule.node,
				h( 'button', { type: 'button', class: 'ac-small', text: __( 'Remove', 'apiclay' ), onclick: function () {
					if ( picks.length > 1 ) {
						picks.splice( picks.indexOf( one ), 1 );
						one.node.remove();
					}
				} } ) );
			picks.push( one );
			saves.append( one.node );
			keepChoice( one.path, places );
			change();
		}

		function targetName( line ) {
			return line.key || targets.filter( function ( one ) { return one[ 0 ] === line.target; } )[ 0 ][ 1 ].replace( / \(.*\)$/, '' );
		}

		function readLines() {
			var seen = {};
			var out  = [];
			picks.forEach( function ( one ) {
				if ( ! one.path.value && ! one.target.value ) {
					return;
				}
				var line = { keys: one.path.value ? JSON.parse( one.path.value ) : null, target: one.target.value, key: /^(detail|meta)$/.test( one.target.value ) ? one.key.value.trim() : '', rule: money.indexOf( one.target.value ) < 0 ? {} : one.rule.read() };
				if ( ! line.keys || ! line.target ) {
					throw new Error( __( 'Each line needs a value from the answer and a place to save it to.', 'apiclay' ) );
				}
				if ( /^(detail|meta)$/.test( line.target ) && ! line.key ) {
					one.key.focus();
					throw new Error( __( 'Give the product detail or custom field a name.', 'apiclay' ) );
				}
				var id = line.target + ':' + line.key.toLowerCase();
				if ( seen[ id ] ) {
					/* translators: %s: place to save to. */
					throw new Error( sprintf( __( '"%s" is used in two lines. Use it once.', 'apiclay' ), targetName( line ) ) );
				}
				seen[ id ] = true;
				out.push( line );
			} );
			if ( ! out.length ) {
				throw new Error( __( 'Choose at least one value and where to save it.', 'apiclay' ) );
			}
			return out;
		}

		// The new data of each product: from one list by its codes, or from the answer for each product.
		async function matched( chosen, notes ) {
			if ( ! ready.list ) {
				Object.keys( todo.notes ).forEach( function ( key ) { notes[ key ] = todo.notes[ key ].slice(); } );
				todo.items.forEach( function ( one ) {
					if ( failed[ one.key ] && ! kept[ one.key ] ) {
						notes.failed.push( one.title + ': ' + failed[ one.key ] );
					}
				} );
				return todo.items.filter( function ( one ) { return kept[ one.key ]; } ).map( function ( one ) {
					return { id: one.id, parent: one.parent, title: one.title, data: kept[ one.key ].data };
				} );
			}
			if ( ! codeAt.value ) {
				codeAt.focus();
				throw new Error( __( 'Choose the field of the answer that is the SKU or barcode.', 'apiclay' ) );
			}
			var choice  = which.read();
			var allowed = skuSet( choice );
			if ( allowed && ! choice.skus.length ) {
				throw new Error( __( 'Paste at least one SKU.', 'apiclay' ) );
			}
			var codeKeys = JSON.parse( codeAt.value );
			var around   = currencyAt( ready.data, JSON.parse( listAt.value ).concat( [ 0 ] ) );
			var groups   = Object.create( null );
			itemsNow().forEach( function ( item, i ) {
				var code = valueOf( item, codeKeys );
				var key  = codeKey( code );
				if ( ! key ) {
					/* translators: 1: number of the item, 2: start of the item. */
					notes.noCode.push( sprintf( __( 'Item %1$d of the answer: %2$s', 'apiclay' ), i + 1, short( item, 80 ) ) );
					return;
				}
				var same = JSON.stringify( chosen.map( function ( line ) { var value = valueOf( item, line.keys ); return value === undefined ? null : value; } ) );
				groups[ key ] = groups[ key ] || { code: String( code ).trim(), data: item, same: same };
				groups[ key ].twice = groups[ key ].twice || groups[ key ].same !== same;
			} );
			var keys = Object.keys( groups );
			if ( allowed && codeIs.value === 'sku' ) {
				Object.keys( allowed ).forEach( function ( key ) {
					if ( ! groups[ key ] ) {
						notes.notInAnswer.push( allowed[ key ] );
					}
				} );
				keys = keys.filter( function ( key ) { return allowed[ key ]; } );
			}
			var found = await findCodes( keys.map( function ( key ) { return groups[ key ].code; } ), codeIs.value, choice, note );
			var out   = [];
			keys.forEach( function ( key ) {
				if ( groups[ key ].twice ) {
					notes.twiceInAnswer.push( groups[ key ].code );
					return;
				}
				var hit = matchOf( found, groups[ key ].code, allowed, notes );
				if ( hit ) {
					out.push( { id: hit.id, parent: hit.parent, title: groups[ key ].code, data: groups[ key ].data, currency: around } );
				}
			} );
			if ( ! allowed && codeIs.value === 'sku' ) {
				var none = await post( 'update_no_sku', { which: choice.which, value: choice.value } );
				none.titles.forEach( function ( title ) { notes.noCode.push( title ); } );
				notes.noCode.total = notes.noCode.length + none.total - none.titles.length;
			}
			return out;
		}

		// Values for each product. A title or category from a size or colour goes to the whole product if all of them agree.
		function grouped( entries, chosen, notes ) {
			var out    = {};
			var shared = {};
			function put( id, line, value ) {
				out[ id ] = out[ id ] || { id: id, values: [] };
				out[ id ].values.push( [ line, value.raw, value.currency ] );
			}
			entries.forEach( function ( entry ) {
				chosen.forEach( function ( line, i ) {
					var raw = valueOf( entry.data, line.keys );
					if ( isBlank( raw ) ) {
						notes.empty.push( entry.title + ': ' + targetName( line ) );
						return;
					}
					var value = { raw: raw, title: entry.title, own: ! entry.parent, currency: money.indexOf( line.target ) < 0 ? '' : currencyAt( entry.data, line.keys ) || entry.currency || '' };
					if ( whole.indexOf( line.target ) < 0 ) {
						put( entry.id, i, value );
						return;
					}
					var id = ( entry.parent || entry.id ) + ':' + i;
					shared[ id ] = shared[ id ] || { product: entry.parent || entry.id, line: i, values: [] };
					shared[ id ].values.push( value );
				} );
			} );
			Object.keys( shared ).forEach( function ( id ) {
				var one = shared[ id ];
				// The product's own row counts more than the rows of its sizes and colours.
				var own    = one.values.filter( function ( value ) { return value.own; } );
				var values = own.length ? own : one.values;
				var text   = function ( value ) { return typeof value.raw === 'string' ? value.raw.trim() : JSON.stringify( value.raw ); };
				if ( values.every( function ( value ) { return text( value ) === text( values[ 0 ] ); } ) ) {
					put( one.product, one.line, values[ 0 ] );
				} else {
					notes.conflict.push( targetName( chosen[ one.line ] ) + ': ' + values.map( function ( value ) { return value.title; } ).join( ', ' ) );
				}
			} );
			return Object.keys( out ).map( function ( id ) { return out[ id ]; } );
		}

		function draw() {
			var most = 100;
			var seen = rows.slice( at, at + most );
			list.replaceChildren.apply( list, seen.map( function ( row ) {
				var box = h( 'input', { type: 'checkbox', 'aria-label': row.title, onchange: function () { row.tick = box.checked; } } );
				box.checked  = row.tick;
				box.disabled = ! row.send.length;
				return h( 'li', { class: 'ac-row' }, box, h( 'div', { class: 'ac-item' }, h( 'strong', { text: row.title } ),
					row.changes.map( function ( one ) {
						var name = targetName( row.lines[ one.line ] ) + ': ';
						if ( one.note ) {
							return h( 'span', { class: 'ac-warn', text: name + one.note } );
						}
						if ( one.same ) {
							return h( 'span', { class: 'ac-muted', text: name + short( one.old, 120 ) + ' (' + __( 'no change', 'apiclay' ) + ')' } );
						}
						return h( 'span', { class: 'ac-muted', text: name + ( short( one.old, 120 ) || __( 'empty', 'apiclay' ) ) + ' → ' + short( one.new, 160 ) } );
					} ),
					row.far && ! row.done ? h( 'span', { class: 'ac-warn', text: __( 'Less than half or more than double, so it is not ticked. Tick it if it is right.', 'apiclay' ) } ) : null,
					row.note ? h( 'span', { class: row.done ? 'ac-made' : 'ac-warn', text: row.note } ) : null
				) );
			} ) );
			save.hidden  = ! rows.some( function ( row ) { return row.send.length; } );
			pager.hidden = rows.length < 2;
			pager.replaceChildren.apply( pager, [
				h( 'button', { type: 'button', class: 'ac-small', text: __( 'Untick all', 'apiclay' ), onclick: function () { tickAll( false ); } } ),
				h( 'button', { type: 'button', class: 'ac-small', text: __( 'Tick all without a warning', 'apiclay' ), onclick: function () { tickAll( true ); } } ),
				at > 0 ? h( 'button', { type: 'button', class: 'ac-small', text: __( 'Previous products', 'apiclay' ), onclick: function () { at -= most; draw(); } } ) : null,
				at + most < rows.length ? h( 'button', { type: 'button', class: 'ac-small', text: __( 'Next products', 'apiclay' ), onclick: function () { at += most; draw(); } } ) : null,
				/* translators: 1: first product shown, 2: last product shown, 3: all products. */
				rows.length > most ? h( 'span', { class: 'ac-muted', text: sprintf( __( '%1$d to %2$d of %3$d', 'apiclay' ), at + 1, Math.min( at + most, rows.length ), rows.length ) } ) : null,
			].filter( Boolean ) );
		}

		function tickAll( on ) {
			rows.forEach( function ( row ) { row.tick = on && row.send.length > 0 && ! row.far && ! row.done; } );
			draw();
		}

		first.addEventListener( 'click', function () {
			work( first, status, stopRead, __( 'Starting...', 'apiclay' ), async function () {
				var set   = setup();
				var key   = JSON.stringify( set );
				var again = false;
				clearTable();
				mapping.hidden = rest.hidden = true;
				if ( set.from.slice( 0, 4 ) === 'list' ) {
					todo      = null;
					var input = set.call || set.page;
					var id    = JSON.stringify( [ set.from, input ] );
					again     = Boolean( kept[ id ] );
					status.say( __( 'Getting the data. A page can take up to two minutes.', 'apiclay' ), 'busy' );
					useAnswers( await ask( id, function () {
						if ( set.call ) {
							return callApi( set.call );
						}
						return input.rows !== undefined ? readPage( input ) : forRoute( 'apiclay/extract', async function () {
							return parsed( ( await post( 'read_page', { url: input.url, format: 'page_json', how: input.how } ) ).data );
						} );
					} ) );
				} else {
					if ( ! todo || todo.key !== key ) {
						todo   = null;
						failed = Object.create( null );
						todo   = await makeTodo( set );
					}
					showNotes( todo.notes );
					if ( ! todo.items.length ) {
						throw new Error( __( 'There is nothing to read for these products.', 'apiclay' ) );
					}
					// A dead link of the first product must not stop the others.
					var one = todo.items.filter( function ( item ) { return kept[ item.key ]; } )[ 0 ] || todo.items.filter( function ( item ) { return ! failed[ item.key ]; } )[ 0 ];
					if ( ! one ) {
						failed = Object.create( null );
						one    = todo.items[ 0 ];
					}
					again = Boolean( kept[ one.key ] );
					/* translators: %s: product. */
					status.say( sprintf( __( 'Reading the data of %s. A page can take up to two minutes.', 'apiclay' ), one.title ), 'busy' );
					try {
						useAnswers( await readOne( one ) );
					} catch ( err ) {
						if ( err.code === 'apiclay_route_not_allowed' ) {
							throw err;
						}
						failed[ one.key ] = err.message;
						if ( todo.items.length > 1 ) {
							err.message = one.title + ': ' + err.message + ' ' + __( 'Press again to try the next product.', 'apiclay' );
						}
						throw err;
					}
					await showRest();
				}
				loadStats();
				return ( again ? __( 'This was read before, so it was not charged again.', 'apiclay' ) + ' ' : '' ) + __( 'Now choose what to save below.', 'apiclay' );
			} );
		} );

		rest.addEventListener( 'click', function () {
			work( rest, status, stopRead, __( 'Starting...', 'apiclay' ), async function () {
				if ( ! todo || JSON.stringify( setup() ) !== todo.key ) {
					rest.hidden = true;
					throw new Error( __( 'Your choices above are different now. Try the first product again.', 'apiclay' ) );
				}
				var waiting = unread();
				var total   = waiting.length;
				var good    = 0;
				var bad     = 0;
				var inRow   = 0;
				var fatal   = null;
				clearTable();
				async function worker() {
					while ( waiting.length && ! stopRead.on() && ! fatal && inRow < 5 ) {
						var one = waiting.shift();
						/* translators: 1: answers so far, 2: total. */
						status.say( sprintf( __( '%1$d of %2$d read. A page can take up to two minutes.', 'apiclay' ), good + bad, total ), 'busy' );
						try {
							await readOne( one );
							good++;
							inRow = 0;
						} catch ( err ) {
							failed[ one.key ] = err.message;
							bad++;
							inRow++;
							if ( err.code === 'apiclay_route_not_allowed' ) {
								fatal = err;
							}
						}
					}
				}
				await Promise.all( [ worker(), worker(), worker() ] );
				fillPlaces();
				await showRest();
				loadStats();
				if ( fatal ) {
					throw fatal;
				}
				/* translators: 1: answers, 2: total. */
				var words = [ sprintf( __( '%1$d of %2$d read.', 'apiclay' ), good, total ) ];
				if ( inRow >= 5 ) {
					/* translators: %s: error message. */
					words.push( sprintf( __( 'Stopped, because 5 in a row failed: %s', 'apiclay' ), failed[ Object.keys( failed ).pop() ] ) );
				} else if ( stopRead.on() ) {
					words.push( __( 'Stopped.', 'apiclay' ) );
				}
				if ( bad ) {
					words.push( __( 'Failed ones cost nothing. Press the button again to try them.', 'apiclay' ) );
				}
				return words.join( ' ' );
			} );
		} );

		show.addEventListener( 'click', function () {
			work( show, note, stopRead, __( 'Comparing with your store...', 'apiclay' ), async function () {
				clearTable();
				if ( ready.list !== true && JSON.stringify( setup() ) !== todo.key ) {
					throw new Error( __( 'Your choices above are different now. Try the first product again.', 'apiclay' ) );
				}
				var chosen = readLines();
				var notes  = newNotes();
				var items  = grouped( await matched( chosen, notes ), chosen, notes );
				var parts  = batches( items, 50 );
				var same   = 0;
				var fresh  = [];
				showNotes( notes );
				for ( var i = 0; i < parts.length && ! stopRead.on(); i++ ) {
					/* translators: 1: present number, 2: total. */
					note.say( sprintf( __( 'Comparing %1$d of %2$d products...', 'apiclay' ), Math.min( ( i + 1 ) * 50, items.length ), items.length ), 'busy' );
					var got = await post( 'update_check', { lines: chosen.map( function ( line ) { return { target: line.target, key: line.key, rule: line.rule }; } ), items: parts[ i ] } );
					got.items.forEach( function ( item ) {
						var send = item.changes.filter( function ( one ) { return ! one.note && ! one.same; } );
						if ( ! send.length && ! item.note && ! item.changes.some( function ( one ) { return one.note; } ) ) {
							same++;
							return;
						}
						var far = send.some( function ( one ) { return one.far; } );
						fresh.push( { id: item.id, title: item.title, lines: chosen, changes: item.changes, send: send, far: far, tick: send.length > 0 && ! far, note: item.note, done: false } );
					} );
				}
				rows   = fresh;
				at     = 0;
				saveId = 'u' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 6 );
				draw();
				var words = [];
				if ( stopRead.on() ) {
					words.push( __( 'Stopped. Only the products so far are shown.', 'apiclay' ) );
				}
				/* translators: %d: number of products. */
				words.push( sprintf( _n( '%d product in the table. Nothing is saved yet.', '%d products in the table. Nothing is saved yet.', rows.length, 'apiclay' ), rows.length ) );
				if ( same ) {
					/* translators: %d: number of products. */
					words.push( sprintf( _n( '%d has these values already.', '%d have these values already.', same, 'apiclay' ), same ) );
				}
				return words.join( ' ' );
			} );
		} );

		save.addEventListener( 'click', function () {
			work( save, say, stopSave, __( 'Saving...', 'apiclay' ), async function () {
				var chosen = rows.filter( function ( row ) { return row.tick; } );
				var good   = 0;
				var byId   = {};
				if ( ! chosen.length ) {
					throw new Error( __( 'Tick at least one product.', 'apiclay' ) );
				}
				// Only one update can be put back, so this is said before the one before is forgotten.
				if ( ! undo.hidden && keptRun !== saveId && sure !== saveId ) {
					sure = saveId;
					throw new Error( __( 'The old values of your last update are still kept. After saving they cannot be put back any more. Press the button again to go on.', 'apiclay' ) );
				}
				keptRun = saveId;
				chosen.forEach( function ( row ) { byId[ row.id ] = row; } );
				var parts = batches( chosen.map( function ( row ) {
					return { id: row.id, values: row.send.map( function ( one ) { return { target: row.lines[ one.line ].target, key: row.lines[ one.line ].key, value: one.exact }; } ) };
				} ), 25 );
				try {
					for ( var i = 0; i < parts.length && ! stopSave.on(); i++ ) {
						undo.hidden = false;
						( await post( 'update_save', { run: saveId, items: parts[ i ] } ) ).items.forEach( function ( item ) {
							var row  = byId[ item.id ];
							row.done = item.saved > 0 && ! item.problems.length;
							row.tick = ! item.saved;
							row.note = ( item.saved ? __( 'Saved.', 'apiclay' ) + ' ' : '' ) + item.problems.join( ' ' );
							good    += item.saved ? 1 : 0;
						} );
						/* translators: 1: saved, 2: chosen. */
						say.say( sprintf( __( '%1$d of %2$d saved...', 'apiclay' ), good, chosen.length ), 'busy' );
					}
				} finally {
					draw();
				}
				/* translators: 1: saved, 2: chosen. */
				return sprintf( __( '%1$d of %2$d products saved.', 'apiclay' ), good, chosen.length ) + ( stopSave.on() ? ' ' + __( 'Stopped.', 'apiclay' ) : '' );
			} );
		} );

		function undoAll( button ) {
			work( button, say, stopSave, __( 'Putting the old values back...', 'apiclay' ), async function () {
				var back    = 0;
				var skipped = [];
				var before  = Infinity;
				var part;
				do {
					part    = await post( 'update_undo' );
					back   += part.back;
					skipped = skipped.concat( part.skipped.filter( function ( text ) { return skipped.indexOf( text ) < 0; } ) );
					if ( part.left >= before ) {
						break;
					}
					before = part.left;
					/* translators: 1: products with the old values, 2: products to do. */
					say.say( sprintf( __( '%1$d products have their old values again, %2$d to do...', 'apiclay' ), back, part.left ), 'busy' );
				} while ( part.left && ! stopSave.on() );
				undo.hidden = ! part.left;
				clearTable();
				if ( skipped.length ) {
					left.replaceChildren( fold( __( 'Left as they are', 'apiclay' ) + ' (' + number( skipped.length, 0 ) + ')', h( 'ul', null, skipped.slice( 0, 200 ).map( function ( text ) { return h( 'li', { text: text } ); } ) ), true ) );
				}
				/* translators: %d: number of products. */
				return sprintf( _n( '%d product has its old values again.', '%d products have their old values again.', back, 'apiclay' ), back ) + ( part.left ? ' ' + __( 'Stopped. Press the button again for the others.', 'apiclay' ) : '' );
			} );
		}

		listRow.append( field( __( 'Which list has the products?', 'apiclay' ), listAt, null, true ), field( __( 'Field with the SKU or barcode', 'apiclay' ), codeAt ), field( __( 'It is the', 'apiclay' ), codeIs, __( 'It is compared with your products and with each size and colour. Capital letters do not matter.', 'apiclay' ) ) );
		mapping.append( listRow, h( 'h3', { text: __( 'What to save', 'apiclay' ) } ),
			h( 'p', { class: 'ac-hint', text: __( 'Only the places you choose here are changed. An empty value never replaces anything.', 'apiclay' ) } ),
			saves, h( 'button', { type: 'button', class: 'ac-small', text: __( 'Add another value', 'apiclay' ), onclick: addSave } ), h( 'div', { class: 'ac-buttons' }, show ) );
		addSave();
		change();
		return card( __( 'Update existing products', 'apiclay' ), __( 'Bring new prices, stock, texts or other details to products you already have, from an API or from web pages. You see the old and new values before anything is saved, and you can put the old values back.', 'apiclay' ),
			h( 'div', { class: 'ac-fields' }, which.nodes, field( __( 'Where is the new data?', 'apiclay' ), from, null, true ), Object.keys( parts ).map( function ( key ) { return parts[ key ]; } ) ),
			h( 'div', { class: 'ac-buttons' }, first, rest, stopRead.node, forget ), status.node, answer, mapping, note.node, left, list, pager,
			h( 'div', { class: 'ac-buttons' }, save, stopSave.node, undo ), say.node
		);
	}

	function storeTab( panel ) {
		panel.append( productsFromLinks(), changePrices(), updateProducts(), fillProducts() );
	}

	/* Monitors */

	function monitorsTab( panel ) {
		var intervals = { 300: __( 'Every 5 minutes', 'apiclay' ), 900: __( 'Every 15 minutes', 'apiclay' ), 3600: __( 'Every hour', 'apiclay' ), 21600: __( 'Every 6 hours', 'apiclay' ), 86400: __( 'Every day', 'apiclay' ), 604800: __( 'Every week', 'apiclay' ) };
		var actions   = { email: __( 'Send me an email', 'apiclay' ), note: __( 'Only note it here', 'apiclay' ), price: __( 'Change the price of a product', 'apiclay' ), detail: __( 'Change a detail of a product', 'apiclay' ) };
		var name      = h( 'input', { type: 'text', maxlength: '80', placeholder: __( 'Gold price', 'apiclay' ) } );
		var api       = routeForm();
		var paths     = h( 'datalist', { id: 'ac-monitor-paths' } );
		var path      = h( 'input', { type: 'text', list: 'ac-monitor-paths', placeholder: 'price.amount' } );
		var interval  = select( Object.keys( intervals ).map( function ( k ) { return [ k, intervals[ k ] ]; } ), '86400' );
		var action    = select( [ 'email', 'note' ].concat( page.store ? [ 'price', 'detail' ] : [] ).map( function ( k ) { return [ k, actions[ k ] ]; } ), 'email', change );
		var product   = page.store ? productField( true ) : null;
		var key       = h( 'input', { type: 'text', maxlength: '100', placeholder: __( 'Stock at the supplier', 'apiclay' ) } );
		var keyRow    = field( __( 'Name of the detail', 'apiclay' ), key );
		var rule      = ruleFields( true, __( 'Your price, from the found price. A new price below half or above double is never saved by itself.', 'apiclay' ) );
		var form      = statusLine();
		var status    = statusLine();
		var list      = h( 'ul', { class: 'ac-list' } );
		var notes     = h( 'ul', { class: 'ac-list' } );
		var probe     = h( 'button', { type: 'button', text: __( 'Get data to choose the value (uses credits)', 'apiclay' ) } );
		var save      = h( 'button', { type: 'button', class: 'ac-primary', text: __( 'Start watching', 'apiclay' ) } );
		var answer    = h( 'div' );

		function change() {
			if ( product ) {
				product.node.hidden = action.value !== 'price' && action.value !== 'detail';
			}
			keyRow.hidden    = action.value !== 'detail';
			rule.node.hidden = action.value !== 'price';
		}
		probe.addEventListener( 'click', function () {
			run( probe, form, __( 'Getting the data...', 'apiclay' ), async function () {
				var data    = await callApi( api.read() );
				var options = placeOptions( data );
				paths.replaceChildren.apply( paths, options.map( function ( o ) { return h( 'option', { value: o[ 0 ], label: o[ 1 ] } ); } ) );
				answer.replaceChildren( h( 'div', { class: 'ac-buttons' }, options.slice( 0, 40 ).map( function ( o ) {
					return h( 'button', { type: 'button', class: 'ac-chip', text: o[ 1 ], onclick: function () { path.value = o[ 0 ]; path.focus(); } } );
				} ) ) );
				loadStats();
				return __( 'Press the value to watch.', 'apiclay' );
			} );
		} );
		save.addEventListener( 'click', function () {
			run( save, form, __( 'Saving...', 'apiclay' ), async function () {
				var call = api.read();
				await forRoute( call.route, function () {
					return post( 'monitor_create', {
						name: name.value, route: call.route, method: call.method, params: call.params, interval: interval.value, path: path.value.trim(),
						action: action.value, product_id: product ? product.value() : '', key: key.value, price_rule: rule.read(),
					} );
				} );
				name.value = path.value = '';
				answer.replaceChildren();
				load();
				loadStats();
				return __( 'Started. The first check only remembers the value. You hear from it when the value changes.', 'apiclay' );
			} );
		} );

		async function load() {
			list.replaceChildren.apply( list, waiting() );
			try {
				var data = await post( 'monitor_list' );
				list.replaceChildren.apply( list, data.monitors.map( function ( m ) {
					var said = statusLine();
					var box  = h( 'div' );
					var act  = function ( label, what, words ) {
						var button = h( 'button', { type: 'button', class: 'ac-small', text: label, onclick: function () {
							run( button, said, __( 'Working...', 'apiclay' ), async function () {
								await post( 'monitor_do', { id: m.id, act: what } );
								await load();
								status.say( words || '', 'ok' );
							} );
						} } );
						return button;
					};
					var messages = h( 'button', { type: 'button', class: 'ac-small', text: __( 'Messages', 'apiclay' ), onclick: function () {
						run( messages, said, __( 'Loading...', 'apiclay' ), async function () {
							var got = ( await post( 'monitor_do', { id: m.id, act: 'messages' } ) ).messages;
							box.replaceChildren( h( 'ul', null, got.slice( 0, 20 ).map( function ( one ) {
								return h( 'li', { text: when( one.sent_at ) + ': ' + ( one.ok ? __( 'received', 'apiclay' ) : ( one.error || __( 'not received', 'apiclay' ) ) ) } );
							} ) ) );
							return got.length ? '' : __( 'No messages yet. One is sent when the answer changes.', 'apiclay' );
						} );
					} } );
					var does = m.here ? actions[ m.action ] + ( m.product ? ': ' + m.product : '' ) : __( 'Made elsewhere, so this site does nothing with it.', 'apiclay' );
					return h( 'li', null,
						h( 'div', { class: 'ac-item' }, h( 'strong', { text: m.name } ), h( 'span', { class: 'ac-pill' + ( m.active ? ' ac-good' : '' ), text: m.active ? __( 'Active', 'apiclay' ) : __( 'Paused', 'apiclay' ) } ),
							h( 'span', { class: 'ac-muted', text: [ m.route, intervals[ m.interval ] || m.interval + ' s', does ].join( ' · ' ) } ),
							/* translators: 1: date, 2: date. */
							h( 'span', { class: 'ac-muted', text: sprintf( __( 'Checked: %1$s. Changed: %2$s.', 'apiclay' ), when( m.checked ), when( m.changed ) ) } ),
							m.paused ? h( 'span', { class: 'ac-warn', text: __( 'Paused when the plugin was switched off. Press Continue to start it again.', 'apiclay' ) } ) : null,
							m.error ? h( 'span', { class: 'ac-warn', text: m.error } ) : null
						),
						h( 'div', { class: 'ac-buttons' },
							act( __( 'Check now (uses credits)', 'apiclay' ), 'run', __( 'Checked.', 'apiclay' ) ),
							m.active ? act( __( 'Pause', 'apiclay' ), 'pause' ) : act( __( 'Continue', 'apiclay' ), 'resume' ), messages,
							twice( __( 'Delete', 'apiclay' ), __( 'Delete for good?', 'apiclay' ), function ( button ) {
								run( button, said, __( 'Deleting...', 'apiclay' ), async function () { await post( 'monitor_do', { id: m.id, act: 'delete' } ); load(); } );
							}, 'ac-danger' )
						), said.node, box
					);
				} ) );
				if ( ! data.monitors.length ) {
					list.append( h( 'li', { class: 'ac-empty', text: __( 'No monitors yet.', 'apiclay' ) } ) );
				}
				notes.replaceChildren.apply( notes, ( data.notes || [] ).map( function ( one ) {
					return h( 'li', null, h( 'div', { class: 'ac-item' }, h( 'strong', { text: one.name } ), h( 'span', { class: 'ac-muted', text: when( one.time ) } ), h( 'span', { class: 'ac-muted', text: one.text } ) ) );
				} ) );
				if ( ! notes.children.length ) {
					notes.append( h( 'li', { class: 'ac-empty', text: __( 'No changes yet.', 'apiclay' ) } ) );
				}
			} catch ( err ) {
				list.replaceChildren();
				status.say( err.message, 'error' );
			}
		}

		panel.append(
			card( __( 'Watch an API', 'apiclay' ), __( 'ApiClay calls the API on a schedule, also when nobody is on your site. Each check costs the same as one call.', 'apiclay' ),
				page.monitorError ? h( 'p', { class: 'ac-warn', text: page.monitorError } ) : null,
				h( 'div', { class: 'ac-fields' }, field( __( 'Name', 'apiclay' ), name, null, true ), api.node, h( 'div', { class: 'ac-buttons ac-wide' }, probe ), h( 'div', { class: 'ac-wide' }, answer ),
					field( __( 'Value to watch', 'apiclay' ), path, __( 'Empty watches the whole answer.', 'apiclay' ) ), paths, field( __( 'How often?', 'apiclay' ), interval ),
					field( __( 'When it changes', 'apiclay' ), action ), keyRow, product ? product.node : null, rule.node ),
				save, form.node
			),
			card( __( 'Your monitors', 'apiclay' ), null, list, status.node ),
			card( __( 'What happened', 'apiclay' ), null, notes )
		);
		save.disabled = Boolean( page.monitorError );
		change();
		load();
	}

	/* Settings: the search box in the two older forms */

	function settingsTab( panel ) {
		// WordPress returns to this address after saving.
		var back = panel.querySelector( 'input[name="_wp_http_referer"]' );
		if ( back ) {
			var url = new URL( back.value, location.origin );
			url.searchParams.set( 'tab', 'settings' );
			url.searchParams.delete( 'settings-updated' );
			back.value = url.pathname + url.search;
		}
		if ( ! page.connected ) {
			return;
		}
		function above( id, words, onPick ) {
			var target = document.getElementById( id );
			var cell   = target && ( target.closest( 'tr' ) || target.closest( 'p' ) || target );
			if ( ! cell ) {
				return;
			}
			var input = h( 'input', { type: 'text', class: 'regular-text', placeholder: __( 'weather, recipes, exchange rates...', 'apiclay' ) } );
			var row   = h( 'div', { class: 'ac-fields ac-old-form' }, field( words, input, null, true ) );
			if ( cell.tagName === 'TR' ) {
				cell.closest( 'table' ).before( row );
			} else {
				cell.before( row );
			}
			addPicker( input, onPick );
		}
		function put( id, value ) {
			var node = document.getElementById( id );
			if ( node ) {
				node.value = value;
				node.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		}
		above( 'apiclay-mcp-call-vendor', __( 'Search for an API to fill in this form', 'apiclay' ), function ( choice ) {
			var example = choice.example || {};
			var query   = Object.keys( choice.inputs ).length ? choice.inputs : example.query || {};
			var body    = choice.body || example.body;
			put( 'apiclay-mcp-call-vendor', choice.vendor );
			put( 'apiclay-mcp-call-path', choice.path );
			put( 'apiclay-mcp-call-method', choice.method );
			put( 'apiclay-mcp-call-query', Object.keys( query ).length ? JSON.stringify( query ) : '' );
			put( 'apiclay-mcp-call-body', choice.method === 'POST' && body ? JSON.stringify( body ) : '' );
		} );
		above( 'apiclay-mcp-app-routes', __( 'Search for an API to add a route', 'apiclay' ), function ( choice ) {
			var area = document.getElementById( 'apiclay-mcp-app-routes' );
			var line = choice.method + ' ' + choice.vendor + '/' + choice.path;
			if ( area.value.split( '\n' ).indexOf( line ) < 0 ) {
				put( 'apiclay-mcp-app-routes', ( area.value.trim() ? area.value.trim() + '\n' : '' ) + line );
			}
		} );
	}

	/* Tabs */

	var builders = { home: homeTab, widgets: widgetsTab, websites: websitesTab, content: contentTab, store: storeTab, monitors: monitorsTab, settings: settingsTab };
	var built    = {};
	var buttons  = Array.prototype.slice.call( document.querySelectorAll( '.ac-tabs [data-tab]' ) );

	function openTab( id, focus ) {
		buttons.forEach( function ( button ) {
			var on    = button.dataset.tab === id;
			var panel = document.getElementById( 'ac-panel-' + button.dataset.tab );
			button.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			button.tabIndex = on ? 0 : -1;
			panel.hidden = ! on;
			if ( ! on ) {
				return;
			}
			// On a phone the row of tabs is wider than the screen.
			button.parentNode.scrollLeft += button.getBoundingClientRect().left - button.parentNode.getBoundingClientRect().left - 60;
			// A tab is filled when it is opened for the first time, so the page makes no needless calls.
			if ( ! built[ id ] ) {
				built[ id ] = true;
				if ( ! page.connected && id !== 'home' && id !== 'settings' ) {
					panel.append( connectFirst() );
				} else {
					builders[ id ]( panel );
				}
			}
			if ( focus ) {
				panel.focus( { preventScroll: true } );
				window.scrollTo( { top: 0 } );
			}
		} );
		var url = new URL( location.href );
		url.searchParams.set( 'tab', id );
		url.searchParams.delete( 'settings-updated' );
		history.replaceState( null, '', url );
	}

	buttons.forEach( function ( button, i ) {
		button.addEventListener( 'click', function () { openTab( button.dataset.tab ); } );
		button.addEventListener( 'keydown', function ( ev ) {
			var rtl  = document.documentElement.dir === 'rtl' ? -1 : 1;
			var move = { ArrowRight: rtl, ArrowLeft: -rtl }[ ev.key ];
			var to   = ev.key === 'Home' ? 0 : ev.key === 'End' ? buttons.length - 1 : move ? ( i + move + buttons.length ) % buttons.length : null;
			if ( to !== null ) {
				ev.preventDefault();
				openTab( buttons[ to ].dataset.tab );
				buttons[ to ].focus();
			}
		} );
	} );

	var first = buttons.filter( function ( button ) { return button.getAttribute( 'aria-selected' ) === 'true'; } )[ 0 ];
	if ( first ) {
		openTab( first.dataset.tab );
		loadStats();
	}
} )();
