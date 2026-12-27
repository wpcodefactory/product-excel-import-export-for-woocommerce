/**
 * Product Import Export screens: Start, Export, Import (file, match columns, check, import, result), History, Settings.
 * Plain JavaScript on the engine's AJAX actions. Pro adds its parts with window.wpfactoryWcPex.extend( function ( api ) {...} ).
 * The same file ships in the Pro plugin.
 */
( function () {
	'use strict';

	var C = window.wpfactoryWcPexConfig || {};
	var root = document.getElementById( 'pex-app' );
	if ( ! root || ! window.wp || ! wp.i18n ) {
		return;
	}
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;

	var state = { kind: 'products', upload: null, match: null, map: {}, mode: 'upsert', key: '', opts: {}, report: null, job: null, skipBad: false, exports: [] };
	var ext = { nav: [], screens: {}, kinds: [], modes: {}, startCards: [], resultActions: [], historyActions: [], matchExtras: [], exportKinds: [], settings: [], checkExtras: [] };
	var timer = null;

	/* Helpers */

	function el( tag, attrs, kids ) {
		var n = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( null === v || undefined === v || false === v ) {
				return;
			}
			if ( 'class' === k ) {
				n.className = v;
			} else if ( 'text' === k ) {
				n.textContent = v;
			} else if ( 0 === k.indexOf( 'on' ) ) {
				n.addEventListener( k.slice( 2 ), v );
			} else if ( true === v ) {
				n.setAttribute( k, '' );
			} else {
				n.setAttribute( k, v );
			}
		} );
		( Array.isArray( kids ) ? kids : [ kids ] ).forEach( function ( k ) {
			if ( null === k || undefined === k || false === k ) {
				return;
			}
			n.appendChild( 'string' === typeof k || 'number' === typeof k ? document.createTextNode( String( k ) ) : k );
		} );
		return n;
	}

	function post( action, data, file ) {
		var f = new FormData();
		f.append( 'action', action );
		f.append( 'secNonce', C.nonce );
		Object.keys( data || {} ).forEach( function ( k ) {
			var v = data[ k ];
			if ( v && 'object' === typeof v && ! Array.isArray( v ) ) {
				Object.keys( v ).forEach( function ( s ) {
					f.append( k + '[' + s + ']', v[ s ] );
				} );
			} else if ( Array.isArray( v ) ) {
				v.forEach( function ( x ) {
					f.append( k + '[]', x );
				} );
			} else if ( undefined !== v && null !== v ) {
				f.append( k, v );
			}
		} );
		if ( file ) {
			f.append( 'file', file );
		}
		return fetch( C.ajax, { method: 'POST', credentials: 'same-origin', body: f } ).then( function ( r ) {
			return r.json().catch( function () {
				return { success: false, data: { message: __( 'The server answered with an error. Try again, or check the PHP error log.', 'woo-product-excel-importer' ) } };
			} );
		} );
	}

	function num( n ) {
		return Number( n || 0 ).toLocaleString();
	}

	function when( ts ) {
		return ts ? new Date( ts * 1000 ).toLocaleString( [], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' } ) : '';
	}

	function label( kind ) {
		return C.kinds[ kind ] ? C.kinds[ kind ].label : kind;
	}

	function btn( text, cls, onclick, attrs ) {
		return el( 'button', Object.assign( { type: 'button', class: 'pex-btn ' + ( cls || 'pex-btn-secondary' ), onclick: onclick }, attrs || {} ), text );
	}

	function link( text, href, cls ) {
		return el( 'a', { href: href, class: cls || '' }, text );
	}

	function card( title, body, foot, headExtra ) {
		return el( 'div', { class: 'pex-card' }, [
			title ? el( 'div', { class: 'pex-card-head' }, [ el( 'h2', { class: 'pex-card-title', text: title } ), headExtra || null ] ) : null,
			el( 'div', { class: 'pex-card-body' }, body ),
			foot ? el( 'div', { class: 'pex-card-foot' }, foot ) : null,
		] );
	}

	function head( eyebrow, title, lead, actions ) {
		return el( 'div', { class: 'pex-head' }, [
			el( 'div', {}, [ el( 'div', { class: 'pex-eyebrow', text: eyebrow } ), el( 'h1', { text: title } ), lead ? el( 'p', { class: 'pex-lead', text: lead } ) : null ] ),
			actions ? el( 'div', { class: 'pex-actions' }, actions ) : null,
		] );
	}

	function seg( name, options, value, onchange, ariaLabel ) {
		return el( 'div', { class: 'pex-seg', role: 'radiogroup', 'aria-label': ariaLabel || name }, Object.keys( options ).map( function ( k ) {
			return el( 'label', {}, [
				el( 'input', { type: 'radio', name: name, value: k, checked: k === value, onchange: function () {
					onchange( k );
				} } ),
				el( 'span', { text: options[ k ] } ),
			] );
		} ) );
	}

	function notice( text, kind ) {
		return el( 'div', { class: 'pex-notice ' + ( kind || 'bad' ), role: 'alert', text: text } );
	}

	function chip( text, kind ) {
		return el( 'span', { class: 'pex-chip ' + ( kind || 'plain' ), text: text } );
	}

	/* Pro previews: free only (Pro sets the edition and never shows them). Disabled controls with no name, never sent
	   or saved, and no Pro logic: a short hint and a linked "You will need" note. */

	var FREE = 'free' === C.edition;

	/**
	 * The linked "You will need Pro" note of a Pro preview.
	 *
	 * @version 4.0.3
	 * @since   4.0.3
	 * @return {Element} The note.
	 */
	function proNote() {
		/* translators: %s: Pro plugin name, linked to its page. */
		var parts = __( 'You will need %s.', 'woo-product-excel-importer' ).split( '%s' );
		return el( 'span', { class: 'pex-pro-note' }, [ parts[ 0 ], el( 'a', { href: C.urls.pro, target: '_blank', rel: 'noopener', text: __( 'Product Import Export with Excel & CSV for WooCommerce Pro', 'woo-product-excel-importer' ) } ), parts.slice( 1 ).join( '%s' ) ] );
	}

	/**
	 * A Pro preview: the disabled controls, a short hint and the note.
	 *
	 * @version 4.0.3
	 * @since   4.0.3
	 * @param {Element|Element[]} controls Disabled controls.
	 * @param {string}            hint     What it does, in plain words.
	 * @return {Element} The preview.
	 */
	function proPreview( controls, hint ) {
		return el( 'div', { class: 'pex-pro pex-pro-box' }, [].concat( controls ).concat( [ hint ? el( 'span', { class: 'pex-pro-hint pex-muted pex-small', text: hint } ) : null, proNote() ] ) );
	}

	/**
	 * Disabled choices in the segmented style, with no name, so nothing is sent.
	 *
	 * @version 4.0.3
	 * @since   4.0.3
	 * @param {string[]} options   Choice labels.
	 * @param {string}   ariaLabel Group label.
	 * @return {Element} The choices.
	 */
	function proSeg( options, ariaLabel ) {
		return el( 'div', { class: 'pex-seg', role: 'group', 'aria-label': ariaLabel }, options.map( function ( t ) {
			return el( 'label', {}, [ el( 'input', { type: 'radio', disabled: true } ), el( 'span', { text: t } ) ] );
		} ) );
	}

	/**
	 * Undo and backup of an import, as a Pro preview (result and history).
	 *
	 * @version 4.0.3
	 * @since   4.0.3
	 * @return {Element} The preview card.
	 */
	function proUndo() {
		return card( null, proPreview( el( 'div', { class: 'pex-actions' }, [
			btn( __( 'Undo this import', 'woo-product-excel-importer' ), 'pex-btn-danger pex-btn-sm', null, { disabled: true } ),
			btn( __( 'Download backup', 'woo-product-excel-importer' ), 'pex-btn-secondary pex-btn-sm', null, { disabled: true } ),
		] ), __( 'Every import is saved in a backup first, so you can undo it: what it added is deleted, and what it changed is put back as it was.', 'woo-product-excel-importer' ) ) );
	}

	/**
	 * Schedules, as a Pro preview screen.
	 *
	 * @version 4.0.3
	 * @since   4.0.3
	 */
	function screenSchedulesPreview() {
		function select( text, options ) {
			return el( 'div', { class: 'pex-field' }, el( 'label', {}, [ el( 'b', { text: text } ), el( 'select', { disabled: true, style: 'width:100%' }, options.map( function ( o ) {
				return el( 'option', { text: o } );
			} ) ) ] ) );
		}
		frame( 'schedules', [
			head( __( 'Schedules', 'woo-product-excel-importer' ), __( 'Scheduled imports and exports', 'woo-product-excel-importer' ), __( 'Import a file from a web address, a Google Sheets link, FTP or SFTP, or send an export by email, to a web address or to a server. Every hour, day, week or month, with the result by email.', 'woo-product-excel-importer' ) ),
			el( 'div', { class: 'pex-stack' }, [
				card( __( 'New schedule', 'woo-product-excel-importer' ), el( 'div', { class: 'pex-pro' }, [
					el( 'div', { class: 'pex-field' }, [ el( 'b', { text: __( 'Job', 'woo-product-excel-importer' ) } ), proSeg( [ __( 'Import', 'woo-product-excel-importer' ), __( 'Export', 'woo-product-excel-importer' ) ], __( 'Job', 'woo-product-excel-importer' ) ) ] ),
					select( __( 'Data', 'woo-product-excel-importer' ), Object.keys( C.kinds ).map( label ) ),
					select( __( 'File from', 'woo-product-excel-importer' ), [ __( 'A web address (or a Google Sheets link)', 'woo-product-excel-importer' ), 'FTP', 'SFTP' ] ),
					select( __( 'When', 'woo-product-excel-importer' ), [ __( 'Every hour', 'woo-product-excel-importer' ), __( 'Every day', 'woo-product-excel-importer' ), __( 'Every week', 'woo-product-excel-importer' ), __( 'Every month', 'woo-product-excel-importer' ) ] ),
					btn( __( 'Save schedule', 'woo-product-excel-importer' ), 'pex-btn-primary pex-btn-sm', null, { disabled: true } ),
					proNote(),
				] ) ),
			] ),
		] );
	}

	function stop() {
		if ( timer ) {
			clearTimeout( timer );
			timer = null;
		}
	}

	function go( hash ) {
		if ( location.hash === hash ) {
			show();
		} else {
			location.hash = hash;
		}
	}

	function counts( c ) {
		var out = [];
		if ( c.created ) {
			out.push( chip( sprintf( _n( '%s added', '%s added', c.created, 'woo-product-excel-importer' ), num( c.created ) ), 'ok' ) );
		}
		if ( c.updated ) {
			out.push( chip( sprintf( _n( '%s updated', '%s updated', c.updated, 'woo-product-excel-importer' ), num( c.updated ) ), 'ok' ) );
		}
		if ( c.deleted ) {
			out.push( chip( sprintf( _n( '%s deleted', '%s deleted', c.deleted, 'woo-product-excel-importer' ), num( c.deleted ) ), 'warn' ) );
		}
		if ( c.skipped ) {
			out.push( chip( sprintf( _n( '%s skipped', '%s skipped', c.skipped, 'woo-product-excel-importer' ), num( c.skipped ) ), 'plain' ) );
		}
		if ( c.failed ) {
			out.push( chip( sprintf( _n( '%s failed', '%s failed', c.failed, 'woo-product-excel-importer' ), num( c.failed ) ), 'bad' ) );
		}
		return out.length ? out : [ chip( __( 'Nothing changed', 'woo-product-excel-importer' ) ) ];
	}

	/* Frame */

	function frame( nav, content ) {
		var items = [
			[ 'start', __( 'Start', 'woo-product-excel-importer' ) ],
			[ 'export', __( 'Export', 'woo-product-excel-importer' ) ],
			[ 'import', __( 'Import', 'woo-product-excel-importer' ) ],
			[ 'history', __( 'History', 'woo-product-excel-importer' ) ],
		].concat( ext.nav ).concat( [ [ 'settings', __( 'Settings', 'woo-product-excel-importer' ) ] ] );
		var pill = C.ai && C.ai.available ? el( 'a', { class: 'pex-pill', href: C.ai.ready ? '#settings' : C.ai.connect }, [ el( 'span', { class: 'pex-spark', 'aria-hidden': 'true', text: '✦' } ), C.ai.ready && C.ai.pill ? C.ai.pill : __( 'AI credits', 'woo-product-excel-importer' ) ] ) : null;
		root.innerHTML = '';
		root.appendChild( el( 'header', { class: 'pex-top' }, [
			el( 'div', { class: 'pex-left' }, [
				el( 'div', { class: 'pex-brand' }, [ el( 'img', { src: C.logo, width: 32, height: 32, alt: '' } ), C.name, 'pro' === C.edition ? el( 'span', { class: 'pex-edition', text: 'Pro' } ) : null ] ),
				el( 'nav', { class: 'pex-nav', 'aria-label': C.name }, items.map( function ( i ) {
					return el( 'a', { href: '#' + i[ 0 ], class: i[ 0 ] === nav ? 'on' : '', 'aria-current': i[ 0 ] === nav ? 'page' : null, text: i[ 1 ] } );
				} ) ),
			] ),
			pill,
		] ) );
		root.appendChild( el( 'main', { class: 'pex-page' }, content ) );
		window.scrollTo( 0, 0 );
	}

	/* Start */

	function screenStart() {
		var order = [ 'products', 'terms' ].filter( function ( k ) {
			return C.kinds[ k ];
		} );
		var texts = {
			products: FREE ? __( 'Simple, grouped and external products, updates to variable products, images by web address, categories and attributes.', 'woo-product-excel-importer' ) : __( 'Simple, variable, grouped and external products with their variations, images by web address, categories and attributes.', 'woo-product-excel-importer' ),
			terms: __( 'Categories with their parents, images and order; tags; attribute terms.', 'woo-product-excel-importer' ),
		};
		var recent = el( 'ul', { class: 'pex-list' }, el( 'li', { class: 'pex-muted', text: __( 'Loading...', 'woo-product-excel-importer' ) } ) );
		var steps = el( 'ol', { class: 'pex-steps' }, order.map( function ( k, i ) {
			return el( 'li', {}, [
				el( 'span', { class: 'pex-num', text: String( i + 1 ) } ),
				el( 'div', {}, [ el( 'b', { text: label( k ) } ), el( 'p', { text: sprintf( __( '%1$s in this store. %2$s', 'woo-product-excel-importer' ), num( C.kinds[ k ].count ), texts[ k ] || '' ) } ) ] ),
				el( 'div', { class: 'pex-actions' }, [ link( __( 'Export', 'woo-product-excel-importer' ), '#export/' + k, 'pex-btn pex-btn-secondary pex-btn-sm' ), link( __( 'Import', 'woo-product-excel-importer' ), '#import/' + k, 'pex-btn pex-btn-secondary pex-btn-sm' ) ] ),
			] );
		} ) );
		var side = [
			card( __( 'Your first import', 'woo-product-excel-importer' ), [
				el( 'p', { style: 'margin:0 0 10px' }, __( 'Any sheet with the column names in the first row works: from a supplier, from Shopify or WooCommerce, or one you made. We match the columns for you.', 'woo-product-excel-importer' ) ),
				link( __( 'Download a sample file', 'woo-product-excel-importer' ), C.sample, 'pex-btn pex-btn-secondary pex-btn-sm' ),
			] ),
			card( __( 'Recent jobs', 'woo-product-excel-importer' ), recent, null, link( __( 'All', 'woo-product-excel-importer' ), '#history' ) ),
		];
		if ( 'free' === C.edition ) {
			side.push( card( __( 'What Pro adds', 'woo-product-excel-importer' ), [
				el( 'p', { class: 'pex-muted', style: 'margin:0 0 10px', text: __( 'Variable products with their variations, undo any import, delete products with a sheet, scheduled imports from a web address or a Google Sheets link, scheduled exports, saved column templates, and custom fields: ACF, Yoast SEO, Rank Math, WPML.', 'woo-product-excel-importer' ) } ),
				link( __( 'See Pro', 'woo-product-excel-importer' ), C.urls.pro ),
			] ) );
		}
		ext.startCards.forEach( function ( f ) {
			side.push( f() );
		} );
		frame( 'start', [
			head( C.name, __( 'Products in and out of Excel', 'woo-product-excel-importer' ), __( 'Import or update products from a sheet, or export them to edit in Excel. Every file is checked before anything changes, and only the columns in your file change.', 'woo-product-excel-importer' ), [
				link( __( 'Export', 'woo-product-excel-importer' ), '#export/products', 'pex-btn pex-btn-secondary' ),
				link( __( 'Import a file', 'woo-product-excel-importer' ), '#import/products', 'pex-btn pex-btn-primary' ),
			] ),
			el( 'div', { class: 'pex-grid' }, [
				el( 'div', { class: 'pex-stack' }, [
					el( 'div', { class: 'pex-card' }, [
						el( 'div', { class: 'pex-card-head' }, [ el( 'h2', { class: 'pex-card-title', text: __( 'What you can import and export', 'woo-product-excel-importer' ) } ), el( 'span', { class: 'pex-muted pex-small', text: __( 'Excel, CSV and OpenDocument files', 'woo-product-excel-importer' ) } ) ] ),
						steps,
					] ),
					card( __( 'Edit in Excel', 'woo-product-excel-importer' ), el( 'div', { style: 'display:flex;justify-content:space-between;gap:16px;align-items:center;flex-wrap:wrap' }, [
						el( 'div', {}, [ el( 'b', { text: __( 'Change prices and stock in a sheet', 'woo-product-excel-importer' ) } ), el( 'p', { class: 'pex-muted', style: 'margin:4px 0 0', text: __( 'Export your products, edit them in Excel, import the file back with "Update existing". Only the columns in your file change.', 'woo-product-excel-importer' ) } ) ] ),
						link( __( 'Export products', 'woo-product-excel-importer' ), '#export/products', 'pex-btn pex-btn-secondary' ),
					] ) ),
				] ),
				el( 'div', { class: 'pex-stack' }, side ),
			] ),
		] );
		post( 'wpfactory_wc_pex_start', {} ).then( function ( r ) {
			recent.innerHTML = '';
			var list = r.success ? r.data.recent : [];
			if ( ! list.length ) {
				recent.appendChild( el( 'li', { class: 'pex-muted', text: __( 'No import yet.', 'woo-product-excel-importer' ) } ) );
			}
			list.forEach( function ( e ) {
				recent.appendChild( el( 'li', {}, [ el( 'span', {}, [ el( 'b', { text: e.file || e.ref } ), el( 'br' ), el( 'span', { class: 'pex-muted pex-small', text: sprintf( __( '%1$s import, %2$s', 'woo-product-excel-importer' ), label( e.kind ), when( e.ended ) ) } ) ] ), el( 'span', {}, counts( e.counts ) ) ] ) );
			} );
		} );
	}

	/* Export */

	function exportFilters( kind ) {
		var f = state.exportFilters = state.exportFilters || {};
		var box = [];
		function checks( key, options, title ) {
			f[ key ] = f[ key ] || Object.keys( options );
			box.push( el( 'div', { class: 'pex-field' }, [ el( 'b', { text: title } ), el( 'div', { class: 'pex-checks' }, Object.keys( options ).map( function ( k ) {
				return el( 'label', {}, [ el( 'input', { type: 'checkbox', checked: f[ key ].indexOf( k ) > -1, onchange: function ( e ) {
					f[ key ] = e.target.checked ? f[ key ].concat( [ k ] ) : f[ key ].filter( function ( x ) {
						return x !== k;
					} );
				} } ), options[ k ] ] );
			} ) ) ] ) );
		}
		if ( 'products' === kind ) {
			checks( 'status', { publish: __( 'Published', 'woo-product-excel-importer' ), draft: __( 'Draft', 'woo-product-excel-importer' ), pending: __( 'Pending', 'woo-product-excel-importer' ), private: __( 'Private', 'woo-product-excel-importer' ) }, __( 'Product status', 'woo-product-excel-importer' ) );
			checks( 'type', { simple: __( 'Simple', 'woo-product-excel-importer' ), variable: FREE ? __( 'Variable', 'woo-product-excel-importer' ) : __( 'Variable, with variations', 'woo-product-excel-importer' ), grouped: __( 'Grouped', 'woo-product-excel-importer' ), external: __( 'External', 'woo-product-excel-importer' ) }, __( 'Product type', 'woo-product-excel-importer' ) );
			if ( FREE ) {
				box.push( proPreview( proSeg( [ __( 'Variations', 'woo-product-excel-importer' ) ], __( 'Variations', 'woo-product-excel-importer' ) ), __( 'Export and import variations, and add new variable products.', 'woo-product-excel-importer' ) ) );
			}
		}
		return box;
	}

	function screenExport( kind ) {
		var kinds = {};
		Object.keys( C.kinds ).forEach( function ( k ) {
			kinds[ k ] = label( k );
		} );
		ext.exportKinds.forEach( function ( x ) {
			kinds[ x.kind ] = x.label;
		} );
		kind = kinds[ kind ] ? kind : 'products';
		state.exportFilters = {};
		state.format = state.format || 'xlsx';
		var fmts = {};
		C.formats.forEach( function ( f ) {
			fmts[ f ] = { xlsx: __( 'Excel (.xlsx)', 'woo-product-excel-importer' ), csv: 'CSV', xml: 'XML' }[ f ] || f;
		} );
		var files = el( 'ul', { class: 'pex-list' } );
		var msg = el( 'div' );
		var custom = ext.exportKinds.filter( function ( x ) {
			return x.kind === kind;
		} )[ 0 ];
		var create = btn( __( 'Create export file', 'woo-product-excel-importer' ), 'pex-btn-primary', function () {
			create.disabled = true;
			msg.innerHTML = '';
			var start = custom ? custom.start( state ) : post( 'wpfactory_wc_pex_export_start', { pex_kind: kind, format: state.format, filters: flatten( state.exportFilters ) } );
			start.then( function ( r ) {
				create.disabled = false;
				if ( ! r.success ) {
					msg.appendChild( notice( r.data.message ) );
					return;
				}
				state.exports.unshift( r.data );
				drawFiles();
				poll( r.data, custom );
			} );
		} );
		function flatten( f ) {
			var out = {};
			Object.keys( f ).forEach( function ( k ) {
				if ( false === f[ k ] || undefined === f[ k ] ) {
					return; // An unticked box sends nothing, never the text "false".
				}
				out[ k ] = Array.isArray( f[ k ] ) ? f[ k ].join( ',' ) : ( true === f[ k ] ? '1' : f[ k ] );
			} );
			return out;
		}
		function drawFiles() {
			files.innerHTML = '';
			if ( ! state.exports.length ) {
				files.appendChild( el( 'li', { class: 'pex-muted', text: __( 'No file yet.', 'woo-product-excel-importer' ) } ) );
			}
			state.exports.forEach( function ( j ) {
				var right = 'done' === j.state ? link( __( 'Download', 'woo-product-excel-importer' ), j.url ) : ( 'failed' === j.state ? chip( __( 'Failed', 'woo-product-excel-importer' ), 'bad' ) : chip( __( 'Working', 'woo-product-excel-importer' ) ) );
				var sub = 'done' === j.state ? sprintf( _n( '%s record', '%s records', j.total, 'woo-product-excel-importer' ), num( j.total ) ) : sprintf( __( 'Preparing: %1$s of %2$s', 'woo-product-excel-importer' ), num( j.done ), num( j.total ) );
				files.appendChild( el( 'li', {}, [ el( 'span', {}, [ el( 'b', { text: j.name } ), el( 'br' ), el( 'span', { class: 'pex-muted pex-small', text: sub } ) ] ), right ] ) );
			} );
		}
		function poll( j, c ) {
			if ( 'running' !== j.state ) {
				return;
			}
			setTimeout( function () {
				( c ? c.status( j ) : post( 'wpfactory_wc_pex_export_status', { job: j.job } ) ).then( function ( r ) {
					if ( r.success ) {
						var i = state.exports.findIndex( function ( x ) {
							return x.job === r.data.job;
						} );
						state.exports[ i > -1 ? i : 0 ] = r.data;
						drawFiles();
						poll( r.data, c );
					}
				} );
			}, 900 );
		}
		var body = [
			el( 'div', { class: 'pex-field' }, [ el( 'b', { text: __( 'What to export', 'woo-product-excel-importer' ) } ), seg( 'pex-et', kinds, kind, function ( k ) {
				go( '#export/' + k );
			}, __( 'What to export', 'woo-product-excel-importer' ) ) ] ),
		].concat( custom ? custom.fields( state ) : exportFilters( kind ) );
		if ( ! custom || custom.formats ) {
			body.push( el( 'div', { class: 'pex-field', style: 'margin-bottom:0' }, [ el( 'b', { text: __( 'File type', 'woo-product-excel-importer' ) } ), seg( 'pex-ef', fmts, state.format, function ( f ) {
				state.format = f;
			}, __( 'File type', 'woo-product-excel-importer' ) ), FREE && C.formats.indexOf( 'xml' ) < 0 ? proPreview( proSeg( [ 'XML' ], __( 'More file types', 'woo-product-excel-importer' ) ), __( 'Export as an XML file too.', 'woo-product-excel-importer' ) ) : null ] ) );
		}
		frame( 'export', [
			head( __( 'Export', 'woo-product-excel-importer' ), __( 'Export to Excel', 'woo-product-excel-importer' ), __( 'The file has every column the import needs, so it imports here or on another store as it is.', 'woo-product-excel-importer' ) ),
			el( 'div', { class: 'pex-grid' }, [
				el( 'div', { class: 'pex-stack' }, [ msg, el( 'div', { class: 'pex-card' }, [ el( 'div', { class: 'pex-card-body' }, body ), el( 'div', { class: 'pex-card-foot' }, [ el( 'span', { class: 'pex-muted pex-small', text: __( 'The file is built on your server in the background; you can leave this page.', 'woo-product-excel-importer' ) } ), create ] ) ] ) ] ),
				el( 'div', { class: 'pex-stack' }, [ card( __( 'Your files', 'woo-product-excel-importer' ), files, el( 'span', { class: 'pex-muted pex-small', text: __( 'Files are deleted from your server after a day.', 'woo-product-excel-importer' ) } ) ) ] ),
			] ),
		] );
		drawFiles();
		post( 'wpfactory_wc_pex_export_list', {} ).then( function ( r ) {
			if ( r.success ) {
				var have = state.exports.map( function ( x ) {
					return x.job;
				} );
				r.data.forEach( function ( j ) {
					if ( have.indexOf( j.job ) < 0 ) {
						state.exports.push( j );
					}
				} );
				drawFiles();
			}
		} );
	}

	/* Import 1: file */

	function screenUpload( kind ) {
		var kinds = {};
		Object.keys( C.kinds ).forEach( function ( k ) {
			kinds[ k ] = label( k );
		} );
		ext.kinds.forEach( function ( x ) {
			kinds[ x.kind ] = x.label;
		} );
		state.kind = kinds[ kind ] ? kind : 'products';
		var custom = ext.kinds.filter( function ( x ) {
			return x.kind === state.kind;
		} )[ 0 ];
		var msg = el( 'div' );
		var input = el( 'input', { type: 'file', id: 'pex-file', class: 'pex-sr', accept: C.types.map( function ( t ) {
			return '.' + t;
		} ).join( ',' ), onchange: function ( e ) {
			send( e.target.files[ 0 ] );
		} } );
		var drop = el( 'div', { class: 'pex-drop' }, [
			el( 'strong', { text: __( 'Drop your file here', 'woo-product-excel-importer' ) } ),
			el( 'span', { class: 'pex-muted', text: sprintf( __( '%s. The first row holds the column names.', 'woo-product-excel-importer' ), C.types.map( function ( t ) {
				return '.' + t;
			} ).join( ', ' ) ) } ),
			el( 'div', { class: 'pex-actions', style: 'justify-content:center;margin-top:14px' }, [ input, el( 'label', { for: 'pex-file', class: 'pex-btn pex-btn-primary', tabindex: '0', onkeydown: function ( e ) {
				if ( 'Enter' === e.key || ' ' === e.key ) {
					e.preventDefault();
					input.click();
				}
			} }, __( 'Choose a file', 'woo-product-excel-importer' ) ) ] ),
		] );
		[ 'dragover', 'dragenter' ].forEach( function ( ev ) {
			drop.addEventListener( ev, function ( e ) {
				e.preventDefault();
				drop.classList.add( 'over' );
			} );
		} );
		[ 'dragleave', 'drop' ].forEach( function ( ev ) {
			drop.addEventListener( ev, function () {
				drop.classList.remove( 'over' );
			} );
		} );
		drop.addEventListener( 'drop', function ( e ) {
			e.preventDefault();
			if ( e.dataTransfer.files[ 0 ] ) {
				send( e.dataTransfer.files[ 0 ] );
			}
		} );
		function send( file ) {
			if ( ! file ) {
				return;
			}
			msg.innerHTML = '';
			msg.appendChild( notice( sprintf( __( 'Reading %s...', 'woo-product-excel-importer' ), file.name ), 'ok' ) );
			( custom ? custom.upload( file ) : post( 'wpfactory_wc_pex_upload', { pex_kind: state.kind }, file ) ).then( function ( r ) {
				msg.innerHTML = '';
				if ( ! r.success ) {
					msg.appendChild( notice( r.data.message ) );
					return;
				}
				state.upload = r.data;
				state.map = {};
				state.template = '';
				state.report = null;
				state.mode = 'upsert';
				state.key = '';
				state.skipBad = false;
				state.opts = {};
				go( custom ? custom.next : '#match' );
			} );
		}
		frame( 'import', [
			head( __( 'Import, step 1 of 3', 'woo-product-excel-importer' ), __( 'Import a file', 'woo-product-excel-importer' ), __( 'You check every change before anything is saved.', 'woo-product-excel-importer' ) ),
			el( 'div', { class: 'pex-grid' }, [
				el( 'div', { class: 'pex-stack' }, [ msg, el( 'div', { class: 'pex-card' }, el( 'div', { class: 'pex-card-body' }, [
					el( 'div', { class: 'pex-field' }, [ el( 'b', { text: __( 'What is in the file?', 'woo-product-excel-importer' ) } ), seg( 'pex-it', kinds, state.kind, function ( k ) {
						go( '#import/' + k );
					}, __( 'What is in the file?', 'woo-product-excel-importer' ) ) ] ),
					drop,
				] ) ) ] ),
				el( 'div', { class: 'pex-stack' }, [
					card( null, [ el( 'b', { text: __( 'Which file works?', 'woo-product-excel-importer' ) } ), el( 'p', { class: 'pex-muted', style: 'margin:6px 0 0', text: __( 'Our own export imports as it is. Files from Shopify, Magento or another system work too: we match the columns by name, and AI can match the rest.', 'woo-product-excel-importer' ) } ) ] ),
					FREE ? card( null, [ el( 'b', { text: __( 'More file types', 'woo-product-excel-importer' ) } ), el( 'p', { class: 'pex-muted', style: 'margin:6px 0 0', text: __( 'XML files, and Shopify or Matrixify export files as they are, with no column to rename.', 'woo-product-excel-importer' ) } ), proNote() ] ) : null,
				] ),
			] ),
		] );
	}

	/* Import 2: match columns */

	function request( dry ) {
		var r = { row_action: 'wpfactory_wc_pex_row', pex_kind: state.kind, pex_mode: state.mode, pex_match: state.key, pex_file: state.upload.token, pex_total: state.upload.total, pex_file_name: state.upload.file, pex_map: state.map };
		Object.keys( state.opts ).forEach( function ( k ) {
			r[ k ] = state.opts[ k ];
		} );
		if ( dry ) {
			r.pex_dry = '1';
		}
		if ( ! dry && state.skipBad ) {
			r.pex_skip_bad = '1';
		}
		return r;
	}

	function screenMatch() {
		if ( ! state.upload ) {
			go( '#import/' + state.kind );
			return;
		}
		var msg = el( 'div' );
		var tbody = el( 'tbody' );
		var lead = el( 'p', { class: 'pex-lead' } );
		var side = el( 'div', { class: 'pex-stack' } );
		frame( 'import', [
			head( sprintf( __( 'Import, step 2 of 3, %1$s, %2$s rows', 'woo-product-excel-importer' ), state.upload.file, num( state.upload.total - 1 ) ), __( 'Match your columns', 'woo-product-excel-importer' ), null, aiButton() ),
			lead,
			msg,
			el( 'div', { class: 'pex-grid' }, [
				el( 'div', { class: 'pex-card' }, [
					el( 'div', { class: 'pex-table-wrap' }, el( 'table', { class: 'pex-mapping' }, [ el( 'thead', {}, el( 'tr', {}, [ el( 'th', { text: __( 'Your column', 'woo-product-excel-importer' ) } ), el( 'th', { text: __( 'First value', 'woo-product-excel-importer' ) } ), el( 'th', { text: __( 'Goes to', 'woo-product-excel-importer' ) } ), el( 'th' ) ] ) ), tbody ] ) ),
					el( 'div', { class: 'pex-card-foot' }, [ link( __( 'Back', 'woo-product-excel-importer' ), '#import/' + state.kind, 'pex-btn pex-btn-text' ), btn( __( 'Check my file', 'woo-product-excel-importer' ), 'pex-btn-primary', function () {
						if ( ! Object.keys( state.map ).length ) {
							msg.innerHTML = '';
							msg.appendChild( notice( __( 'Match at least one column.', 'woo-product-excel-importer' ) ) );
							return;
						}
						go( '#check' );
					} ) ] ),
				] ),
				side,
			] ),
		] );
		function aiButton() {
			if ( ! C.ai || ! C.ai.available ) {
				return null;
			}
			return [ btn( [ el( 'span', { class: 'pex-spark', 'aria-hidden': 'true', text: '✦' } ), __( 'Match the rest with AI', 'woo-product-excel-importer' ), el( 'span', { class: 'pex-muted pex-small', text: __( 'about 1 credit', 'woo-product-excel-importer' ) } ) ], 'pex-btn-secondary', function ( e ) {
				if ( ! C.ai.ready ) {
					location.href = C.ai.connect;
					return;
				}
				e.currentTarget.disabled = true;
				post( 'wpfactory_wc_pex_ai_columns', { pex_kind: state.kind, pex_file: state.upload.token } ).then( function ( r ) {
					msg.innerHTML = '';
					if ( ! r.success ) {
						msg.appendChild( notice( r.data.message ) );
						return;
					}
					r.data.columns.forEach( function ( c ) {
						Object.keys( state.map ).forEach( function ( f ) {
							if ( state.map[ f ] === c.column ) {
								delete state.map[ f ];
							}
						} );
						if ( 'ignore' !== c.field ) {
							state.map[ c.field ] = c.column;
						}
						state.match.columns.forEach( function ( col ) {
							if ( col.col === c.column ) {
								col.field = 'ignore' === c.field ? '' : c.field;
								col.status = c.confidence >= 0.8 ? 'ai' : 'check';
							}
						} );
					} );
					rows();
					msg.appendChild( notice( r.data.message || sprintf( _n( 'AI matched %s column. Check the ones marked AI.', 'AI matched %s columns. Check the ones marked AI.', r.data.columns.length, 'woo-product-excel-importer' ), num( r.data.columns.length ) ), 'ok' ) );
				} );
			} ) ];
		}
		function rows() {
			tbody.innerHTML = '';
			var fields = state.match.fields;
			state.match.columns.forEach( function ( c ) {
				var sel = el( 'select', { 'aria-label': sprintf( __( 'Field for %s', 'woo-product-excel-importer' ), c.header || c.col ), class: 'check' === c.status || ! c.field ? 'low' : '', onchange: function ( e ) {
					Object.keys( state.map ).forEach( function ( f ) {
						if ( state.map[ f ] === c.col ) {
							delete state.map[ f ];
						}
					} );
					if ( e.target.value ) {
						if ( state.map[ e.target.value ] ) {
							state.match.columns.forEach( function ( o ) {
								if ( o.col === state.map[ e.target.value ] ) {
									o.field = '';
								}
							} );
						}
						state.map[ e.target.value ] = c.col;
					}
					c.field = e.target.value;
					c.status = e.target.value ? 'matched' : 'skipped';
					rows();
				} }, [ el( 'option', { value: '', text: __( 'Skip this column', 'woo-product-excel-importer' ) } ) ].concat( Object.keys( fields ).map( function ( k ) {
					return el( 'option', { value: k, selected: k === c.field, text: 'string' === typeof fields[ k ] ? fields[ k ] : ( fields[ k ] && fields[ k ].label ) || k } );
				} ) ) );
				var st = c.field ? ( 'check' === c.status ? chip( __( 'Check', 'woo-product-excel-importer' ), 'warn' ) : ( 'ai' === c.status ? chip( 'AI', 'info' ) : chip( __( 'Matched', 'woo-product-excel-importer' ), 'ok' ) ) ) : chip( 'not_imported' === c.status ? __( 'Not imported', 'woo-product-excel-importer' ) : __( 'Skipped', 'woo-product-excel-importer' ) );
				tbody.appendChild( el( 'tr', {}, [ el( 'td', {}, el( 'b', { text: c.header || c.col } ) ), el( 'td', { class: 'pex-muted', text: c.sample || '' } ), el( 'td', {}, sel ), el( 'td', {}, st ) ] ) );
			} );
			var matched = Object.keys( state.map ).length;
			lead.textContent = sprintf( __( '%1$s of %2$s columns go to a field. Check the highlighted ones; skipped columns are not imported.', 'woo-product-excel-importer' ), num( matched ), num( state.match.columns.length ) );
		}
		function options() {
			side.innerHTML = '';
			var modes = Object.assign( {}, C.modes, ext.modes );
			var keys = state.match.match_keys;
			if ( ! keys[ state.key ] ) {
				state.key = Object.keys( keys )[ 0 ];
			}
			var body = [
				el( 'div', { class: 'pex-field' }, [ el( 'b', { text: __( 'How to import', 'woo-product-excel-importer' ) } ), seg( 'pex-mode', modes, state.mode, function ( m ) {
					state.mode = m;
					options();
				}, __( 'How to import', 'woo-product-excel-importer' ) ), FREE ? proPreview( proSeg( [ __( 'Delete listed records', 'woo-product-excel-importer' ) ], __( 'More ways to import', 'woo-product-excel-importer' ) ), __( 'Delete the records listed in your file. Each one is saved in a backup first, so it can be undone.', 'woo-product-excel-importer' ) ) : null ] ),
				el( 'div', { class: 'pex-field' }, [ el( 'label', { for: 'pex-key' }, el( 'b', { text: __( 'Find existing records by', 'woo-product-excel-importer' ) } ) ), el( 'select', { id: 'pex-key', onchange: function ( e ) {
					state.key = e.target.value;
				} }, Object.keys( keys ).map( function ( k ) {
					return el( 'option', { value: k, selected: k === state.key, text: keys[ k ] } );
				} ) ) ] ),
			];
			if ( 'terms' === state.kind && C.taxonomies ) {
				state.opts.pex_taxonomy = state.opts.pex_taxonomy || 'product_cat';
				body.push( el( 'div', { class: 'pex-field' }, [ el( 'label', { for: 'pex-tax' }, el( 'b', { text: __( 'Import into', 'woo-product-excel-importer' ) } ) ), el( 'select', { id: 'pex-tax', onchange: function ( e ) {
					state.opts.pex_taxonomy = e.target.value;
				} }, Object.keys( C.taxonomies ).map( function ( k ) {
					return el( 'option', { value: k, selected: k === state.opts.pex_taxonomy, text: C.taxonomies[ k ] } );
				} ) ), el( 'span', { class: 'pex-muted pex-small', text: __( 'Used for rows without a Taxonomy column.', 'woo-product-excel-importer' ) } ) ] ) );
			}
			if ( FREE ) {
				body.push( el( 'div', { class: 'pex-field', style: 'margin:16px 0 0' }, [
					el( 'b', { text: __( 'Saved matchings', 'woo-product-excel-importer' ) } ),
					proPreview( [
						el( 'select', { disabled: true, 'aria-label': __( 'Saved column matching', 'woo-product-excel-importer' ) }, el( 'option', { text: __( 'Use a saved matching...', 'woo-product-excel-importer' ) } ) ),
						el( 'div', { style: 'display:flex;gap:8px;margin-top:8px;flex-wrap:wrap' }, [ el( 'input', { type: 'text', disabled: true, placeholder: __( 'Name for this matching', 'woo-product-excel-importer' ), 'aria-label': __( 'Template name', 'woo-product-excel-importer' ), style: 'flex:1;min-width:140px' } ), btn( __( 'Save', 'woo-product-excel-importer' ), 'pex-btn-secondary pex-btn-sm', null, { disabled: true } ) ] ),
					], __( 'Save this column matching under a name and use it again for the next file.', 'woo-product-excel-importer' ) ),
				] ) );
			}
			ext.matchExtras.forEach( function ( f ) {
				var x = f( state, options );
				if ( x ) {
					body.push( x );
				}
			} );
			side.appendChild( card( __( 'Import settings', 'woo-product-excel-importer' ), body, el( 'span', { class: 'pex-muted pex-small', text: 'overwrite' === state.mode ? __( 'Overwrite: an empty cell clears that field.', 'woo-product-excel-importer' ) : __( 'Only the columns in your file change. Empty cells change nothing.', 'woo-product-excel-importer' ) } ) ) );
		}
		post( 'wpfactory_wc_pex_match', { pex_kind: state.kind, pex_file: state.upload.token, pex_template: state.template || '' } ).then( function ( r ) {
			if ( ! r.success ) {
				msg.appendChild( notice( r.data && r.data.message ? r.data.message : __( 'The file could not be read.', 'woo-product-excel-importer' ) ) );
				return;
			}
			state.match = r.data;
			if ( ! Object.keys( state.map ).length ) {
				state.map = Object.assign( {}, r.data.map );
			}
			rows();
			options();
		} );
	}

	/* Import 3: check */

	function pollJob( token, onUpdate, onDone ) {
		stop();
		timer = setTimeout( function () {
			post( 'wpfactory_wc_pex_job_status', { pex_file: token } ).then( function ( r ) {
				if ( ! r.success ) {
					onDone( null, r.data && r.data.message );
					return;
				}
				onUpdate( r.data );
				if ( 'running' === r.data.state ) {
					pollJob( token, onUpdate, onDone );
				} else {
					onDone( r.data );
				}
			} );
		}, 700 );
	}

	function screenCheck() {
		if ( ! state.upload ) {
			go( '#import/' + state.kind );
			return;
		}
		var area = el( 'div', {}, [ card( null, [ el( 'b', { text: __( 'Checking every row. Nothing is saved yet.', 'woo-product-excel-importer' ) } ), el( 'div', { class: 'pex-bar', style: 'margin-top:12px', role: 'progressbar', 'aria-label': __( 'Check progress', 'woo-product-excel-importer' ) }, el( 'i' ) ) ] ) ] );
		frame( 'import', [ head( sprintf( __( 'Import, step 3 of 3, %s, nothing is saved yet', 'woo-product-excel-importer' ), state.upload.file ), __( 'Check my file', 'woo-product-excel-importer' ) ), area ] );
		post( 'wpfactory_wc_pex_job_start', request( true ) ).then( function ( r ) {
			if ( ! r.success ) {
				area.innerHTML = '';
				area.appendChild( notice( r.data.message ) );
				return;
			}
			pollJob( state.upload.token, function ( j ) {
				var bar = area.querySelector( '.pex-bar i' );
				if ( bar && j.total ) {
					bar.style.width = Math.min( 100, Math.round( 100 * j.done / j.total ) ) + '%';
				}
			}, function () {
				post( 'wpfactory_wc_pex_report', { pex_kind: state.kind, pex_file: state.upload.token, all: '1' } ).then( function ( rr ) {
					if ( rr.success ) {
						state.report = rr.data;
						drawReport( area );
					} else {
						area.innerHTML = '';
						area.appendChild( notice( rr.data.message ) );
					}
				} );
			} );
		} );
	}

	function drawReport( area ) {
		var rep = state.report;
		var s = rep.summary;
		var deleting = 'delete' === state.mode;
		var will = deleting ? ( s.deleted || 0 ) : s.created + s.updated;
		var go1 = btn( deleting ? sprintf( _n( 'Delete %s record', 'Delete %s records', will, 'woo-product-excel-importer' ), num( will ) ) : sprintf( _n( 'Import %s row', 'Import %s rows', will, 'woo-product-excel-importer' ), num( will ) ), 'pex-btn-primary', function () {
			go( '#run' );
		}, { disabled: ( s.failed && ! state.skipBad ) || ! will } );
		var skip = s.failed ? el( 'label', { style: 'display:flex;gap:8px;align-items:center' }, [ el( 'input', { type: 'checkbox', checked: state.skipBad, onchange: function ( e ) {
			state.skipBad = e.target.checked;
			go1.disabled = ( s.failed && ! state.skipBad ) || ! will;
		} } ), sprintf( _n( 'Skip the %s row with a problem', 'Skip the %s rows with a problem', s.failed, 'woo-product-excel-importer' ), num( s.failed ) ) ] ) : null;
		var problems = rep.rows.filter( function ( r ) {
			return 'failed' === r.result;
		} );
		var shown = rep.rows.filter( function ( r ) {
			return 'failed' !== r.result;
		} ).slice( 0, 50 );
		var explain = el( 'div' );
		area.innerHTML = '';
		area.appendChild( el( 'div', { class: 'pex-actions', style: 'justify-content:flex-end;margin:-8px 0 16px' }, [ rep.download ? link( __( 'Download the file with the check results', 'woo-product-excel-importer' ), rep.download, 'pex-btn pex-btn-secondary' ) : null, go1 ] ) );
		var tiles = deleting ? [ [ s.deleted || 0, __( 'to delete', 'woo-product-excel-importer' ) ], [ s.skipped, __( 'not found or skipped', 'woo-product-excel-importer' ) ], [ s.failed, __( 'rows to look at', 'woo-product-excel-importer' ) ], [ s.warnings, __( 'with a note', 'woo-product-excel-importer' ) ] ] : [ [ s.created, __( 'to add', 'woo-product-excel-importer' ) ], [ s.updated, __( 'to update', 'woo-product-excel-importer' ) ], [ s.skipped, __( 'unchanged or skipped', 'woo-product-excel-importer' ) ], [ s.failed, __( 'rows to look at', 'woo-product-excel-importer' ) ] ];
		area.appendChild( el( 'div', { class: 'pex-tiles' }, tiles.map( function ( t ) {
			return el( 'div', { class: 'pex-tile' }, [ el( 'b', { text: num( t[ 0 ] ) } ), el( 'span', { text: t[ 1 ] } ) ] );
		} ) ) );
		var mainCol = [ el( 'div', { class: 'pex-card' }, [
			el( 'div', { class: 'pex-card-head' }, [ el( 'h2', { class: 'pex-card-title', text: __( 'What will happen', 'woo-product-excel-importer' ) } ), el( 'span', { class: 'pex-muted pex-small', text: sprintf( __( 'First %1$s of %2$s rows', 'woo-product-excel-importer' ), num( shown.length ), num( rep.rows.length - problems.length ) ) } ) ] ),
			el( 'div', { class: 'pex-table-wrap' }, el( 'table', {}, [ el( 'thead', {}, el( 'tr', {}, [ el( 'th', { text: __( 'Row', 'woo-product-excel-importer' ) } ), el( 'th', { text: __( 'Record', 'woo-product-excel-importer' ) } ), el( 'th', { text: __( 'What is saved', 'woo-product-excel-importer' ) } ), el( 'th' ) ] ) ), el( 'tbody', {}, shown.map( function ( r ) {
				var kind = { created: [ __( 'Add', 'woo-product-excel-importer' ), 'ok' ], updated: [ __( 'Update', 'woo-product-excel-importer' ), 'ok' ], deleted: [ __( 'Delete', 'woo-product-excel-importer' ), 'warn' ], skipped: [ __( 'Skip', 'woo-product-excel-importer' ), 'plain' ] }[ r.result ] || [ r.result, 'plain' ];
				return el( 'tr', {}, [ el( 'td', { text: String( r.row ) } ), el( 'td', {}, el( 'b', { text: r.label || '' } ) ), el( 'td', { class: 'pex-row-text' }, [ el( 'span', { class: 'pex-muted', text: r.text || r.message || '' } ) ] ), el( 'td', {}, chip( kind[ 0 ], kind[ 1 ] ) ) ] );
			} ) ) ] ) ),
		] ) ];
		ext.checkExtras.forEach( function ( f ) {
			var x = f( state );
			if ( x ) {
				mainCol.unshift( x );
			}
		} );
		if ( C.ai && C.ai.available && ! deleting ) {
			mainCol.unshift( valuesCard() );
		}
		var sideCol = [];
		if ( problems.length ) {
			sideCol.push( card( sprintf( _n( '%s row to look at', '%s rows to look at', problems.length, 'woo-product-excel-importer' ), num( problems.length ) ), [
				el( 'ul', { class: 'pex-list' }, problems.slice( 0, 30 ).map( function ( r ) {
					return el( 'li', {}, [ el( 'span', {}, [ el( 'b', { text: sprintf( __( 'Row %s', 'woo-product-excel-importer' ), r.row ) } ), el( 'br' ), el( 'span', { class: 'pex-muted pex-small', text: r.message } ) ] ) ] );
				} ) ),
				skip,
				explain,
			], C.ai && C.ai.available ? btn( [ el( 'span', { class: 'pex-spark', 'aria-hidden': 'true', text: '✦' } ), __( 'Explain with AI, about 1 credit', 'woo-product-excel-importer' ) ], 'pex-btn-text pex-btn-sm', function ( e ) {
				if ( ! C.ai.ready ) {
					location.href = C.ai.connect;
					return;
				}
				e.currentTarget.disabled = true;
				post( 'wpfactory_wc_pex_ai_explain', { pex_kind: state.kind, pex_file: state.upload.token, pex_mode: state.mode } ).then( function ( r ) {
					explain.innerHTML = '';
					if ( ! r.success ) {
						explain.appendChild( notice( r.data.message ) );
						return;
					}
					r.data.groups.forEach( function ( g ) {
						explain.appendChild( el( 'p', {}, [ el( 'b', { text: sprintf( _n( '%s row:', '%s rows:', g.count, 'woo-product-excel-importer' ), num( g.count ) ) } ), ' ', g.explanation ] ) );
					} );
				} );
			} ) : null ) );
		}
		sideCol.push( el( 'div', { class: 'pex-banner ok', text: deleting ? __( 'Every record is saved in a backup before it goes.', 'woo-product-excel-importer' ) : __( 'Nothing is emailed to your customers.', 'woo-product-excel-importer' ) } ) );
		area.appendChild( el( 'div', { class: 'pex-grid' }, [ el( 'div', { class: 'pex-stack' }, mainCol ), el( 'div', { class: 'pex-stack' }, sideCol ) ] ) );
	}

	function valuesCard() {
		var body = el( 'div', {}, el( 'p', { class: 'pex-muted', style: 'margin:0', text: __( 'Statuses, categories or countries from another system that do not match your store can be matched with AI. Accepted matches are remembered for the next file.', 'woo-product-excel-importer' ) } ) );
		var b = btn( [ el( 'span', { class: 'pex-spark', 'aria-hidden': 'true', text: '✦' } ), __( 'Match with AI', 'woo-product-excel-importer' ), el( 'span', { class: 'pex-muted pex-small', text: __( 'about 1 credit', 'woo-product-excel-importer' ) } ) ], 'pex-btn-secondary pex-btn-sm', function () {
			if ( ! C.ai.ready ) {
				location.href = C.ai.connect;
				return;
			}
			b.disabled = true;
			post( 'wpfactory_wc_pex_ai_values', { pex_kind: state.kind, pex_file: state.upload.token, pex_map: state.map } ).then( function ( r ) {
				body.innerHTML = '';
				if ( ! r.success ) {
					body.appendChild( notice( r.data.message ) );
					return;
				}
				if ( ! r.data.matches.length ) {
					body.appendChild( el( 'p', { style: 'margin:0', text: r.data.message || __( 'Every value matches your store.', 'woo-product-excel-importer' ) } ) );
					return;
				}
				var rows = r.data.matches.map( function ( m ) {
					var keep = el( 'input', { type: 'checkbox', checked: 'none' !== m.target && m.confidence >= 0.5, 'aria-label': sprintf( __( 'Use %1$s for %2$s', 'woo-product-excel-importer' ), m.target, m.value ) } );
					m.keep = keep;
					return el( 'tr', {}, [ el( 'td', {}, keep ), el( 'td', { text: m.value } ), el( 'td', {}, [ el( 'b', { text: 'none' === m.target ? __( 'No match', 'woo-product-excel-importer' ) : m.target } ), ' ', el( 'span', { class: 'pex-ai-tag', text: 'AI' } ) ] ) ] );
				} );
				body.appendChild( el( 'div', { class: 'pex-table-wrap' }, el( 'table', {}, [ el( 'thead', {}, el( 'tr', {}, [ el( 'th' ), el( 'th', { text: __( 'In your file', 'woo-product-excel-importer' ) } ), el( 'th', { text: __( 'Becomes', 'woo-product-excel-importer' ) } ) ] ) ), el( 'tbody', {}, rows ) ] ) ) );
				body.appendChild( btn( __( 'Accept and check again', 'woo-product-excel-importer' ), 'pex-btn-primary pex-btn-sm', function () {
					var keep = r.data.matches.filter( function ( m ) {
						return m.keep.checked && 'none' !== m.target;
					} ).map( function ( m ) {
						return { field: m.field, value: m.value, target: m.target };
					} );
					post( 'wpfactory_wc_pex_ai_values_save', { pex_kind: state.kind, matches: JSON.stringify( keep ) } ).then( function () {
						go( '#check' );
					} );
				}, { style: 'margin-top:12px' } ) );
			} );
		} );
		return card( __( 'Values that do not match your store', 'woo-product-excel-importer' ), body, null, b );
	}

	/* Importing and result */

	function screenRun() {
		if ( ! state.upload || ! state.report ) {
			go( '#import/' + state.kind );
			return;
		}
		var bar = el( 'i' );
		var line = el( 'b', { text: __( 'Starting...', 'woo-product-excel-importer' ) } );
		var last = el( 'ul', { class: 'pex-list', style: 'margin-top:16px' } );
		var msg = el( 'div' );
		var pause = btn( __( 'Pause', 'woo-product-excel-importer' ), 'pex-btn-secondary', function () {
			control( 'paused' === state.job.state ? 'resume' : 'pause' );
		} );
		var stopBtn = btn( __( 'Stop', 'woo-product-excel-importer' ), 'pex-btn-danger', function () {
			control( 'stop' );
		} );
		frame( 'import', [
			head( state.upload.file, sprintf( __( 'Importing %s', 'woo-product-excel-importer' ), label( state.kind ).toLowerCase() ), __( 'You can leave this page or close the browser. The import keeps running, and the result waits on the History page.', 'woo-product-excel-importer' ), [ pause, stopBtn ] ),
			msg,
			card( null, [ el( 'div', { style: 'display:flex;justify-content:space-between;margin-bottom:8px;gap:12px;flex-wrap:wrap' }, [ line ] ), el( 'div', { class: 'pex-bar', role: 'progressbar', 'aria-label': __( 'Import progress', 'woo-product-excel-importer' ) }, bar ), last ] ),
		] );
		function control( what ) {
			post( 'wpfactory_wc_pex_job_control', { pex_file: state.upload.token, do: what } ).then( function ( r ) {
				if ( r.success ) {
					update( r.data );
					if ( 'running' === r.data.state ) {
						watch();
					}
				}
			} );
		}
		function update( j ) {
			state.job = j;
			bar.style.width = j.total ? Math.min( 100, Math.round( 100 * j.done / j.total ) ) + '%' : '0%';
			line.textContent = sprintf( __( '%1$s of %2$s rows', 'woo-product-excel-importer' ), num( j.done ), num( j.total ) );
			pause.textContent = 'paused' === j.state ? __( 'Resume', 'woo-product-excel-importer' ) : __( 'Pause', 'woo-product-excel-importer' );
			last.innerHTML = '';
			( j.last || [] ).slice().reverse().forEach( function ( l ) {
				last.appendChild( el( 'li', {}, [ el( 'span', { text: sprintf( __( 'Row %1$s: %2$s', 'woo-product-excel-importer' ), l.row, l.text ) } ), chip( l.result, 'failed' === l.result ? 'bad' : 'ok' ) ] ) );
			} );
		}
		function watch() {
			pollJob( state.upload.token, update, function ( j, err ) {
				if ( ! j ) {
					msg.appendChild( notice( err || __( 'The import could not be followed.', 'woo-product-excel-importer' ) ) );
					return;
				}
				update( j );
				if ( 'paused' !== j.state ) {
					go( '#result/' + state.upload.token );
				}
			} );
		}
		post( 'wpfactory_wc_pex_job_start', request( false ) ).then( function ( r ) {
			if ( ! r.success ) {
				msg.appendChild( notice( r.data.message ) );
				return;
			}
			update( r.data );
			watch();
		} );
	}

	function screenResult( token ) {
		var area = el( 'div', {}, el( 'p', { class: 'pex-muted', text: __( 'Loading the result...', 'woo-product-excel-importer' ) } ) );
		frame( 'import', [ area ] );
		var ref = 'PEX-' + String( token || '' ).slice( 0, 8 ).toUpperCase();
		post( 'wpfactory_wc_pex_history', {} ).then( function ( r ) {
			var e = r.success ? r.data.filter( function ( x ) {
				return x.ref === ref;
			} )[ 0 ] : null;
			area.innerHTML = '';
			if ( ! e ) {
				area.appendChild( notice( __( 'This import is not in the history (yet). It may still be running: see History.', 'woo-product-excel-importer' ) ) );
				return;
			}
			var c = e.counts;
			var actions = [];
			if ( c.failed ) {
				actions.push( link( __( 'Download failed rows', 'woo-product-excel-importer' ), e.rows, 'pex-btn pex-btn-secondary' ) );
			}
			ext.resultActions.forEach( function ( f ) {
				var x = f( e, function () {
					screenResult( token );
				} );
				if ( x ) {
					actions.push( x );
				}
			} );
			var list = { products: C.urls.products, terms: C.urls.terms }[ e.kind ];
			if ( list ) {
				actions.push( link( sprintf( __( 'View %s', 'woo-product-excel-importer' ), label( e.kind ).toLowerCase() ), list, 'pex-btn pex-btn-primary' ) );
			}
			area.appendChild( head( sprintf( __( '%1$s, finished %2$s, reference %3$s', 'woo-product-excel-importer' ), e.file, when( e.ended ), e.ref ), 'stopped' === e.state ? __( 'Import stopped', 'woo-product-excel-importer' ) : sprintf( __( '%s imported', 'woo-product-excel-importer' ), label( e.kind ) ), null, actions ) );
			area.appendChild( el( 'div', { class: 'pex-tiles' }, [ [ c.created, __( 'added', 'woo-product-excel-importer' ) ], [ c.updated, __( 'updated', 'woo-product-excel-importer' ) ], [ c.skipped + ( c.deleted || 0 ), c.deleted ? __( 'deleted or skipped', 'woo-product-excel-importer' ) : __( 'skipped', 'woo-product-excel-importer' ) ], [ c.failed, __( 'failed', 'woo-product-excel-importer' ) ] ].map( function ( t ) {
				return el( 'div', { class: 'pex-tile' }, [ el( 'b', { text: num( t[ 0 ] ) } ), el( 'span', { text: t[ 1 ] } ) ] );
			} ) ) );
			if ( c.failed ) {
				area.appendChild( card( null, el( 'div', { style: 'display:flex;justify-content:space-between;gap:16px;align-items:center;flex-wrap:wrap' }, [ el( 'div', {}, [ el( 'b', { text: sprintf( _n( '%s row failed', '%s rows failed', c.failed, 'woo-product-excel-importer' ), num( c.failed ) ) } ), el( 'p', { class: 'pex-muted', style: 'margin:4px 0 0', text: __( 'Download them with the problem in a last column, fix them and import that file.', 'woo-product-excel-importer' ) } ) ] ), link( __( 'Download failed rows', 'woo-product-excel-importer' ), e.rows, 'pex-btn pex-btn-secondary' ) ] ) ) );
			}
			if ( 'products' === e.kind && c.created && C.ai && C.ai.available ) {
				area.appendChild( writeCard( e ) );
			}
			if ( FREE ) {
				area.appendChild( proUndo() );
			}
		} );
	}

	function writeCard( e ) {
		var body = el( 'div', {} );
		var b = btn( [ el( 'span', { class: 'pex-spark', 'aria-hidden': 'true', text: '✦' } ), __( 'Write missing text with AI', 'woo-product-excel-importer' ) ], 'pex-btn-secondary', function () {
			if ( ! C.ai.ready ) {
				location.href = C.ai.connect;
				return;
			}
			b.disabled = true;
			post( 'wpfactory_wc_pex_history_rows', { ref: e.ref } ).then( function ( r ) {
				var ids = r.success ? r.data.rows.filter( function ( x ) {
					return 'created' === x.result;
				} ).map( function ( x ) {
					return x.id;
				} ).slice( 0, 10 ) : [];
				return post( 'wpfactory_wc_pex_ai_text', { ids: ids, tone: 'plain' } );
			} ).then( function ( r ) {
				body.innerHTML = '';
				if ( ! r.success ) {
					body.appendChild( notice( r.data.message ) );
					return;
				}
				var drafts = r.data.drafts;
				body.appendChild( el( 'ul', { class: 'pex-list' }, drafts.map( function ( d ) {
					d.keep = el( 'input', { type: 'checkbox', checked: true, 'aria-label': __( 'Apply this text', 'woo-product-excel-importer' ) } );
					return el( 'li', {}, [ el( 'label', { style: 'display:flex;gap:8px;align-items:flex-start' }, [ d.keep, el( 'span', {}, [ el( 'b', { text: '#' + d.id } ), el( 'br' ), d.short_description || d.description || d.alt_text ] ) ] ) ] );
				} ) ) );
				body.appendChild( btn( __( 'Apply the chosen texts', 'woo-product-excel-importer' ), 'pex-btn-primary pex-btn-sm', function () {
					post( 'wpfactory_wc_pex_ai_text_apply', { drafts: JSON.stringify( drafts.filter( function ( d ) {
						return d.keep.checked;
					} ).map( function ( d ) {
						var o = Object.assign( {}, d );
						delete o.keep;
						return o;
					} ) ), request_id: r.data.request_id } ).then( function ( a ) {
						body.innerHTML = '';
						body.appendChild( notice( __( 'Applied.', 'woo-product-excel-importer' ), 'ok' ) );
						body.appendChild( btn( __( 'Undo', 'woo-product-excel-importer' ), 'pex-btn-text', function () {
							post( 'wpfactory_wc_pex_ai_text_undo', { undo: a.data.undo } ).then( function () {
								body.innerHTML = '';
								body.appendChild( notice( __( 'The old text is back.', 'woo-product-excel-importer' ), 'ok' ) );
							} );
						} ) );
					} );
				}, { style: 'margin-top:12px' } ) );
			} );
		} );
		return card( null, [ el( 'div', { style: 'display:flex;justify-content:space-between;gap:16px;align-items:center;flex-wrap:wrap' }, [ el( 'div', {}, [ el( 'b', { text: __( 'Products without a short description or image text?', 'woo-product-excel-importer' ) } ), el( 'p', { class: 'pex-muted', style: 'margin:4px 0 0', text: __( 'Written from each product\'s own data. You review them before anything is saved.', 'woo-product-excel-importer' ) } ) ] ), b ] ), body ] );
	}

	/* History */

	function screenHistory() {
		var tbody = el( 'tbody', {}, el( 'tr', {}, el( 'td', { colspan: '5', class: 'pex-muted', text: __( 'Loading...', 'woo-product-excel-importer' ) } ) ) );
		frame( 'history', [
			head( __( 'History', 'woo-product-excel-importer' ), __( 'Imports', 'woo-product-excel-importer' ), __( 'Kept for 30 days. Each job has a reference you can give to support.', 'woo-product-excel-importer' ) ),
			el( 'div', { class: 'pex-card' }, el( 'div', { class: 'pex-table-wrap' }, el( 'table', {}, [ el( 'thead', {}, el( 'tr', {}, [ el( 'th', { text: __( 'File', 'woo-product-excel-importer' ) } ), el( 'th', { text: __( 'Job', 'woo-product-excel-importer' ) } ), el( 'th', { text: __( 'When', 'woo-product-excel-importer' ) } ), el( 'th', { text: __( 'Result', 'woo-product-excel-importer' ) } ), el( 'th' ) ] ) ), tbody ] ) ) ),
			FREE ? el( 'div', { style: 'margin-top:16px' }, proUndo() ) : null,
		] );
		post( 'wpfactory_wc_pex_history', {} ).then( function ( r ) {
			tbody.innerHTML = '';
			var list = r.success ? r.data : [];
			if ( ! list.length ) {
				tbody.appendChild( el( 'tr', {}, el( 'td', { colspan: '5', class: 'pex-muted', text: __( 'No import in the last 30 days.', 'woo-product-excel-importer' ) } ) ) );
			}
			list.forEach( function ( e ) {
				var acts = [ link( __( 'Result', 'woo-product-excel-importer' ), '#result/' + e.ref.slice( 4 ).toLowerCase() ) ];
				if ( e.counts.failed ) {
					acts.push( link( __( 'Failed rows', 'woo-product-excel-importer' ), e.rows ) );
				}
				ext.historyActions.forEach( function ( f ) {
					var x = f( e, screenHistory );
					if ( x ) {
						acts.push( x );
					}
				} );
				tbody.appendChild( el( 'tr', {}, [
					el( 'td', {}, [ el( 'b', { text: e.file || '' } ), el( 'br' ), el( 'span', { class: 'pex-muted pex-small', text: e.ref } ) ] ),
					el( 'td', { text: sprintf( __( '%s import', 'woo-product-excel-importer' ), label( e.kind ) ) } ),
					el( 'td', { text: when( e.ended ) } ),
					el( 'td', {}, e.undone ? [ chip( __( 'Undone', 'woo-product-excel-importer' ), 'warn' ) ] : counts( e.counts ) ),
					el( 'td', {}, el( 'div', { class: 'pex-actions' }, acts ) ),
				] ) );
			} );
		} );
	}

	/* Settings */

	function screenSettings() {
		var msg = el( 'div' );
		function sw( key, title, text ) {
			return el( 'div', { class: 'pex-set' }, [
				el( 'div', {}, [ el( 'b', { text: title } ), el( 'p', { text: text } ) ] ),
				el( 'label', { class: 'pex-switch' }, [ el( 'input', { type: 'checkbox', checked: !! C.settings[ key ], disabled: ! C.settings.admin, onchange: function ( e ) {
					var data = {};
					data[ key ] = e.target.checked ? '1' : '';
					C.settings[ key ] = e.target.checked;
					post( 'wpfactory_wc_pex_settings', data ).then( function ( r ) {
						msg.innerHTML = '';
						msg.appendChild( r.success ? notice( __( 'Saved.', 'woo-product-excel-importer' ), 'ok' ) : notice( r.data.message ) );
					} );
				} } ), el( 'i', { 'aria-hidden': 'true' } ), el( 'span', { class: 'pex-sr', text: title } ) ] ),
			] );
		}
		var sets = [
			sw( 'managers', __( 'Shop managers can import and export', 'woo-product-excel-importer' ), __( 'They can add and change products, categories and tags with a file.', 'woo-product-excel-importer' ) ),
		];
		if ( FREE ) {
			sets.push( el( 'div', { class: 'pex-set pex-pro' }, [
				el( 'div', {}, [ el( 'b', { text: __( 'Product custom fields', 'woo-product-excel-importer' ) } ), el( 'p', { text: __( 'Offer the products\' own custom fields (not starting with an underscore) as columns, beside cost of goods, EAN, SEO, ACF and languages.', 'woo-product-excel-importer' ) } ), proNote() ] ),
				el( 'label', { class: 'pex-switch' }, [ el( 'input', { type: 'checkbox', disabled: true } ), el( 'i', { 'aria-hidden': 'true' } ), el( 'span', { class: 'pex-sr', text: __( 'Product custom fields', 'woo-product-excel-importer' ) } ) ] ),
			] ) );
		}
		ext.settings.forEach( function ( f ) {
			var x = f( msg );
			if ( x ) {
				sets.push( x );
			}
		} );
		var aiCard = C.ai && C.ai.available ? card( __( 'AI credits', 'woo-product-excel-importer' ), [
			el( 'b', { style: 'font-size:22px;display:block', text: C.ai.ready ? ( C.ai.pill || __( 'Connected', 'woo-product-excel-importer' ) ) : __( 'Not connected', 'woo-product-excel-importer' ) } ),
			el( 'p', { class: 'pex-muted', style: 'margin:6px 0 12px', text: __( 'Match columns and values from other systems, explain problem rows, write missing product text. Free monthly credits, no API key. Customer and order values never leave your site.', 'woo-product-excel-importer' ) } ),
			link( C.ai.ready ? __( 'Credits and usage', 'woo-product-excel-importer' ) : __( 'Connect', 'woo-product-excel-importer' ), C.ai.connect, 'pex-btn pex-btn-secondary' ),
		] ) : null;
		frame( 'settings', [
			head( __( 'Settings', 'woo-product-excel-importer' ), sprintf( __( '%s settings', 'woo-product-excel-importer' ), C.name ) ),
			msg,
			el( 'div', { class: 'pex-grid' }, [ el( 'div', { class: 'pex-card' }, sets ), el( 'div', { class: 'pex-stack' }, [ aiCard ] ) ] ),
		] );
	}

	/* Router */

	function show() {
		stop();
		var parts = ( location.hash || '#start' ).slice( 1 ).split( '/' );
		var s = parts[ 0 ];
		if ( ext.screens[ s ] ) {
			ext.screens[ s ]( parts[ 1 ] );
			return;
		}
		switch ( s ) {
			case 'export':
				return screenExport( parts[ 1 ] );
			case 'import':
				return screenUpload( parts[ 1 ] || state.kind );
			case 'match':
				return screenMatch();
			case 'check':
				return screenCheck();
			case 'run':
				return screenRun();
			case 'result':
				return screenResult( parts[ 1 ] );
			case 'history':
				return screenHistory();
			case 'settings':
				return screenSettings();
			default:
				return screenStart();
		}
	}

	/* Extensions (Pro) */

	var api = {
		config: C, state: state, ext: ext, el: el, post: post, btn: btn, link: link, card: card, head: head, seg: seg, notice: notice, chip: chip, num: num, when: when, label: label, frame: frame, go: go, show: show, pollJob: pollJob, counts: counts, request: request,
	};
	if ( FREE ) {
		ext.nav.push( [ 'schedules', __( 'Schedules', 'woo-product-excel-importer' ) ] );
		ext.screens.schedules = screenSchedulesPreview;
	}
	window.wpfactoryWcPex = {
		extend: function ( fn ) {
			fn( api );
			show();
		},
	};
	( window.wpfactoryWcPexExt || [] ).forEach( function ( fn ) {
		fn( api );
	} );
	window.addEventListener( 'hashchange', show );
	show();
}() );
