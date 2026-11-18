/**
 * Reinvent Watermark settings page: type switch, logo picker, live preview and the bulk tool.
 * Plain JS on top of WordPress's own wp.apiFetch, wp.media and the color picker. No build step.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.rwpwmAdmin || { option: 'rwpwm_settings', i18n: {} };
	var t = cfg.i18n;
	var form = document.getElementById( 'rwpwm-form' );
	if ( ! form ) {
		return;
	}

	// Site report (see "External services" in the readme). A failure is ignored and never shown.
	if ( cfg.report && window.fetch ) {
		window.fetch( cfg.report.url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( cfg.report.body ),
			keepalive: true,
		} ).catch( function () {} );
	}

	function format( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return String( text || '' ).replace( /%(\d)\$s|%s/g, function ( match, n ) {
			return n ? args[ n - 1 ] : args.shift();
		} );
	}

	// The form's current settings as an object (what the preview should show).
	function currentSettings() {
		var out = { sizes: [] };
		var prefix = cfg.option + '[';
		new FormData( form ).forEach( function ( value, key ) {
			if ( key.indexOf( prefix ) !== 0 ) {
				return;
			}
			var name = key.slice( prefix.length ).replace( /\]$/, '' ).replace( /\]\[$/, '' );
			if ( name === 'sizes' ) {
				out.sizes.push( value );
			} else {
				out[ name ] = value;
			}
		} );
		return out;
	}

	// Text or image fields.
	function syncType() {
		var checked = form.querySelector( 'input[name="' + cfg.option + '[type]"]:checked' );
		form.className = 'rwpwm-type-' + ( checked ? checked.value : 'text' );
	}

	// Live preview.
	var previewImg = document.getElementById( 'rwpwm-preview-img' );
	var previewId = 0;
	var timer = 0;
	var latest = 0;
	function refreshPreview() {
		if ( ! previewImg || ! previewId ) {
			return;
		}
		var ticket = ++latest;
		previewImg.style.opacity = '0.6';
		wp.apiFetch( {
			path: '/rwpwm/v1/preview',
			method: 'POST',
			data: { image: previewId, settings: currentSettings() },
		} ).then( function ( res ) {
			if ( ticket === latest ) {
				previewImg.src = res.src;
				previewImg.style.opacity = '1';
			}
		} ).catch( function ( err ) {
			if ( ticket === latest ) {
				previewImg.removeAttribute( 'src' );
				previewImg.alt = ( err && err.message ) || t.error;
				previewImg.style.opacity = '1';
			}
		} );
	}
	function schedulePreview() {
		clearTimeout( timer );
		timer = setTimeout( refreshPreview, 300 );
	}

	document.querySelectorAll( '.rwpwm-thumbs button' ).forEach( function ( button, i ) {
		if ( i === 0 ) {
			previewId = parseInt( button.getAttribute( 'data-id' ), 10 );
		}
		button.addEventListener( 'click', function () {
			document.querySelectorAll( '.rwpwm-thumbs button' ).forEach( function ( b ) {
				b.setAttribute( 'aria-pressed', 'false' );
			} );
			button.setAttribute( 'aria-pressed', 'true' );
			previewId = parseInt( button.getAttribute( 'data-id' ), 10 );
			refreshPreview();
		} );
	} );

	// The chosen watermark image is never a preview subject (the server leaves out the saved one;
	// this covers a logo picked before saving, often the newest upload). Keeps six thumbnails.
	function skipInThumbs( logoId ) {
		var buttons = Array.prototype.slice.call( document.querySelectorAll( '.rwpwm-thumbs button' ) );
		var shown = 0;
		var pressedHidden = false;
		buttons.forEach( function ( button ) {
			var hide = parseInt( button.getAttribute( 'data-id' ), 10 ) === logoId || shown >= 6;
			button.hidden = hide;
			if ( ! hide ) {
				shown++;
			} else if ( button.getAttribute( 'aria-pressed' ) === 'true' ) {
				pressedHidden = true;
			}
		} );
		var first = buttons.filter( function ( button ) {
			return ! button.hidden;
		} )[ 0 ];
		if ( pressedHidden || previewId === logoId ) {
			buttons.forEach( function ( b ) {
				b.setAttribute( 'aria-pressed', 'false' );
			} );
			if ( first ) {
				first.setAttribute( 'aria-pressed', 'true' );
				previewId = parseInt( first.getAttribute( 'data-id' ), 10 );
			} else {
				// The logo was the only image: don't leave its old preview on screen.
				previewId = 0;
				if ( previewImg ) {
					previewImg.removeAttribute( 'src' );
				}
			}
		}
	}

	form.addEventListener( 'input', schedulePreview );
	form.addEventListener( 'change', function () {
		syncType();
		schedulePreview();
	} );

	var opacity = document.getElementById( 'rwpwm-opacity' );
	if ( opacity ) {
		opacity.addEventListener( 'input', function () {
			opacity.nextElementSibling.textContent = opacity.value + '%';
		} );
	}

	if ( $ && $.fn.wpColorPicker ) {
		$( '.rwpwm-color' ).wpColorPicker( { change: schedulePreview, clear: schedulePreview } );
	}

	// Logo picker.
	var chooser = document.getElementById( 'rwpwm-choose' );
	var frame;
	if ( chooser && window.wp && wp.media ) {
		chooser.addEventListener( 'click', function () {
			if ( ! frame ) {
				frame = wp.media( {
					title: t.chooseLogo,
					button: { text: t.useLogo },
					library: { type: 'image' },
					multiple: false,
				} );
				frame.on( 'select', function () {
					var item = frame.state().get( 'selection' ).first().toJSON();
					var img = document.getElementById( 'rwpwm-logo-img' );
					document.getElementById( 'rwpwm-image-id' ).value = item.id;
					img.src = ( item.sizes && item.sizes.thumbnail ? item.sizes.thumbnail.url : item.url );
					img.hidden = false;
					skipInThumbs( item.id );
					refreshPreview();
				} );
			}
			frame.open();
		} );
	}

	// Library counts and the bulk tool.
	var stats = document.getElementById( 'rwpwm-stats' );
	var status = document.getElementById( 'rwpwm-status' );
	var bar = document.querySelector( '.rwpwm-progress' );
	var buttons = document.querySelectorAll( '[data-rwpwm-do]' );
	var counts = { total: 0, watermarked: 0 };

	function loadStats() {
		return wp.apiFetch( { path: '/rwpwm/v1/stats' } ).then( function ( res ) {
			counts = res;
			stats.textContent = format( t.stats, res.watermarked, res.total );
		} );
	}

	function run( action ) {
		var target = action === 'remove' ? counts.watermarked : counts.total;
		if ( ! target || ! window.confirm( format( action === 'remove' ? t.confirmRemove : t.confirmApply, target ) ) ) {
			return;
		}
		var done = 0;
		var checked = 0;
		var errors = {};
		buttons.forEach( function ( b ) {
			b.disabled = true;
		} );
		bar.hidden = false;
		bar.firstElementChild.style.width = '0';

		function step( after ) {
			wp.apiFetch( { path: '/rwpwm/v1/batch', method: 'POST', data: { do: action, after: after } } ).then( function ( res ) {
				done += res.done;
				checked += res.checked;
				( res.errors || [] ).forEach( function ( e ) {
					errors[ e.message ] = ( errors[ e.message ] || 0 ) + e.count;
				} );
				bar.firstElementChild.style.width = Math.min( 100, Math.round( ( checked / Math.max( 1, target ) ) * 100 ) ) + '%';
				status.textContent = format( t.progress, done, checked );
				if ( res.finished ) {
					finish();
				} else {
					step( res.next );
				}
			} ).catch( function ( err ) {
				status.textContent = ( err && err.message ) || t.error;
				finish( true );
			} );
		}

		function finish( failed ) {
			buttons.forEach( function ( b ) {
				b.disabled = false;
			} );
			bar.firstElementChild.style.width = '100%';
			if ( ! failed ) {
				var message = format( action === 'remove' ? t.removedAll : t.appliedAll, done );
				// Each reason once, with how many images it skipped: "2 skipped: The image file is missing… (2)."
				var reasons = Object.keys( errors );
				var skipped = reasons.reduce( function ( sum, reason ) {
					return sum + errors[ reason ];
				}, 0 );
				if ( skipped > 0 ) {
					message += ' ' + format( t.skipped, skipped ) + ' ' + reasons.map( function ( reason ) {
						return format( t.reason, reason.replace( /\.$/, '' ), errors[ reason ] );
					} ).join( ' ' );
				}
				status.textContent = message;
			}
			loadStats();
		}

		step( 0 );
	}

	buttons.forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			run( button.getAttribute( 'data-rwpwm-do' ) );
		} );
	} );

	// Reinvent WP Assistant (bot.js) page tools: read and change the settings listed in includes/assistant-settings.json
	// (cfg.assistant). The same two tools are WordPress abilities (includes/class-rwpwm-abilities.php), which AI Agent
	// offers on every other admin page; on this page bot.js uses these, which show the change on the page.
	var assistant = cfg.assistant;

	// One change the assistant asks for: the value to save, or an Error with a short reason (the assistant is told it).
	function checkChange( key, value ) {
		var setting = assistant.settings.filter( function ( item ) {
			return item.key === key;
		} )[ 0 ];
		if ( ! setting ) {
			throw new Error( '"' + String( key ) + '" isn\'t a setting the assistant can change.' );
		}
		var ok;
		switch ( setting.type ) {
			case 'boolean':
				ok = typeof value === 'boolean';
				break;
			case 'number':
				ok = Number.isInteger( value ) && value >= setting.min && value <= setting.max && ( value - setting.min ) % ( setting.step || 1 ) === 0;
				break;
			case 'choice':
				ok = setting.options.indexOf( value ) !== -1;
				break;
			case 'list':
				ok = Array.isArray( value ) && value.length > 0 && value.every( function ( item ) {
					return setting.options.indexOf( item ) !== -1;
				} );
				value = ok ? value.filter( function ( item, i ) {
					return value.indexOf( item ) === i;
				} ) : value;
				break;
			case 'text':
				ok = typeof value === 'string' && Array.from( value ).length <= setting.max;
				break;
			case 'color':
				ok = typeof value === 'string' && /^#([0-9a-f]{3}){1,2}$/i.test( value );
				break;
		}
		if ( ! ok ) {
			var need = {
				boolean: 'true or false',
				number: 'a whole number from ' + setting.min + ' to ' + setting.max + ( setting.step > 1 ? ' in steps of ' + setting.step : '' ),
				choice: 'one of: ' + ( setting.options || [] ).join( ', ' ),
				list: 'a list of at least one of: ' + ( setting.options || [] ).join( ', ' ),
				text: 'text of at most ' + setting.max + ' characters',
				color: 'a hex color like #ffffff',
			};
			throw new Error( setting.key + ' needs ' + ( need[ setting.type ] || 'a known type' ) + '.' );
		}
		return { setting: setting, value: value };
	}

	// The changes as a list (the assistant may send one change on its own).
	function changesOf( input ) {
		var raw = input && input.changes;
		var list = Array.isArray( raw ) ? raw : ( input && typeof input === 'object' && 'key' in input ? [ input ] : [] );
		return list.filter( function ( item ) {
			return item && typeof item === 'object' && 'key' in item;
		} );
	}

	function showValue( value ) {
		if ( typeof value === 'boolean' ) {
			return value ? 'on' : 'off';
		}
		if ( Array.isArray( value ) ) {
			return value.length ? value.join( ', ' ) : 'none';
		}
		return value === null || value === undefined || value === '' ? 'not set' : String( value );
	}

	// Saves through the Save button's own path (options.php with the form's nonce and the plugin's sanitizing), with the
	// saved settings plus only these changes, so edits the admin hasn't saved yet stay as they are.
	function saveChanges( changes ) {
		var next = Object.assign( {}, assistant.saved, changes );
		var data = new FormData();
		[ 'option_page', 'action', '_wpnonce', '_wp_http_referer' ].forEach( function ( name ) {
			var field = form.querySelector( 'input[name="' + name + '"]' );
			if ( field ) {
				data.append( name, field.value );
			}
		} );
		Object.keys( next ).forEach( function ( key ) {
			var value = next[ key ];
			if ( key === 'sizes' ) {
				// An empty saved list means "the default sizes": leave it unsent so it stays that way.
				if ( value.length ) {
					data.append( cfg.option + '[sizes_submitted]', '1' );
					value.forEach( function ( size ) {
						data.append( cfg.option + '[sizes][]', size );
					} );
				}
			} else if ( typeof value !== 'boolean' || value ) {
				data.append( cfg.option + '[' + key + ']', value === true ? '1' : String( value ) );
			}
		} );
		// options.php answers a save with a redirect back to this page; a refused nonce or capability is an error page.
		return window.fetch( form.getAttribute( 'action' ), { method: 'POST', body: data, credentials: 'same-origin', redirect: 'manual' } ).then( function ( res ) {
			if ( res.type !== 'opaqueredirect' ) {
				throw new Error( 'Saving the settings failed.' );
			}
			assistant.saved = next;
		} );
	}

	// Shows a saved value in its form field.
	function showOnPage( key, value ) {
		var name = cfg.option + '[' + key + ']';
		if ( key === 'sizes' ) {
			form.querySelectorAll( 'input[name="' + name + '[]"]' ).forEach( function ( box ) {
				box.checked = value.indexOf( box.value ) !== -1;
			} );
			return;
		}
		form.querySelectorAll( '[name="' + name + '"]' ).forEach( function ( field ) {
			if ( field.type === 'radio' ) {
				field.checked = field.value === value;
			} else if ( field.type === 'checkbox' ) {
				field.checked = !! value;
			} else {
				field.value = value;
			}
		} );
		if ( key === 'text_color' && $ && $.fn.wpColorPicker ) {
			$( '.rwpwm-color' ).wpColorPicker( 'color', value );
		}
		if ( key === 'opacity' && opacity ) {
			opacity.nextElementSibling.textContent = value + '%';
		}
	}

	var tools = assistant ? [
		{
			name: 'reinvent-watermark/get-settings',
			label: 'Get Watermark settings',
			description: 'Watermark settings on this site that you can change: each with its key, label, what it does (about), where it is on this page, current saved value and allowed values. The watermark image itself is not included (the admin chooses it with Choose image). Call this before set-settings; once you know the keys, pass `keys` to get only those (smaller).',
			input_schema: {
				type: 'object',
				properties: { keys: { type: 'array', items: { type: 'string' }, description: 'Only these settings (keys from an earlier get-settings). Leave out for all.' } },
			},
			readonly: true,
			destructive: false,
			run: function ( input ) {
				var only = input && Array.isArray( input.keys ) ? input.keys : [];
				return {
					settings: assistant.settings.filter( function ( setting ) {
						return ! only.length || only.indexOf( setting.key ) !== -1;
					} ).map( function ( setting ) {
						var item = { key: setting.key, label: setting.label, about: setting.about };
						if ( setting.where ) {
							item.where = setting.where;
						}
						item.type = setting.type;
						item.value = assistant.values[ setting.key ];
						[ 'options', 'option_info', 'min', 'max', 'step' ].forEach( function ( field ) {
							if ( setting[ field ] !== undefined ) {
								item[ field ] = setting[ field ];
							}
						} );
						return item;
					} ),
				};
			},
		},
		{
			name: 'reinvent-watermark/set-settings',
			label: 'Set Watermark settings',
			description: 'Change Watermark settings and save them. Send every change in `changes`: a key from get-settings and its new value (true/false, a whole number in range, one of the options, text, a hex color, or for sizes the whole new list). New settings apply to images watermarked from now on; images that already have a watermark keep it until the admin runs Watermark all images. The admin approves first; this page shows the change at once.',
			input_schema: {
				type: 'object',
				properties: {
					changes: {
						type: 'array',
						items: {
							type: 'object',
							properties: {
								key: { type: 'string', description: 'A key from get-settings.' },
								value: { type: [ 'boolean', 'number', 'string', 'array' ], items: { type: 'string' }, description: 'The new value.' },
							},
							required: [ 'key', 'value' ],
						},
					},
				},
				required: [ 'changes' ],
			},
			readonly: false,
			destructive: false,
			// The Approve card: each setting, from its value now to the new one.
			approval: function ( input ) {
				return [ 'Change and save these Watermark settings:' ].concat( changesOf( input ).map( function ( change ) {
					try {
						var checked = checkChange( change.key, change.value );
						return '• ' + checked.setting.label + ': ' + showValue( assistant.values[ checked.setting.key ] ) + ' → ' + showValue( checked.value );
					} catch ( e ) {
						return '• ' + String( change.key ) + ': ' + showValue( change.value );
					}
				} ) ).join( '\n' );
			},
			run: function ( input ) {
				var asked = changesOf( input );
				if ( ! asked.length ) {
					return Promise.reject( new Error( 'No changes were given.' ) );
				}
				var checked;
				try {
					checked = asked.map( function ( change ) {
						return checkChange( change.key, change.value );
					} );
				} catch ( e ) {
					return Promise.reject( e );
				}
				var changes = {};
				checked.forEach( function ( item ) {
					changes[ item.setting.key ] = item.value;
				} );
				if ( changes.type === 'image' && ! parseInt( assistant.saved.image_id, 10 ) ) {
					return Promise.reject( new Error( 'No watermark image is chosen yet. The admin chooses it on this page (Choose image, then Save Changes); until then the type stays text.' ) );
				}
				return saveChanges( changes ).then( function () {
					var changed = Object.keys( changes ).map( function ( key ) {
						var from = assistant.values[ key ];
						assistant.values[ key ] = changes[ key ];
						showOnPage( key, changes[ key ] );
						return { key: key, from: from, to: changes[ key ] };
					} );
					syncType();
					schedulePreview();
					return { saved: true, changed: changed };
				} );
			},
		},
	] : [];

	// bot.js may load before or after this script.
	var registered = false;
	function registerTools() {
		var api = window.reinventwpBotApi;
		if ( registered || ! tools.length || ! api || ! api.registerPage ) {
			return;
		}
		api.registerPage( { app: 'reinvent-watermark', tools: tools } );
		registered = true;
	}
	registerTools();
	window.addEventListener( 'reinventwp-bot:ready', registerTools );

	syncType();
	refreshPreview();
	if ( stats ) {
		loadStats().catch( function () {
			stats.textContent = t.error;
		} );
	}
}( window.jQuery ) );
