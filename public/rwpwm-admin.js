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

	syncType();
	refreshPreview();
	if ( stats ) {
		loadStats().catch( function () {
			stats.textContent = t.error;
		} );
	}
}( window.jQuery ) );
