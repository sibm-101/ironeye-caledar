/* Ironeye Booking - admin */
( function ( $ ) {
	'use strict';

	var TYPES = ( window.IEB_ADMIN && window.IEB_ADMIN.types ) || {};

	// Copy buttons.
	$( document ).on( 'click', '.ieb-copy-btn', function () {
		var $btn = $( this );
		var input = $btn.siblings( 'input' )[ 0 ];
		input.select();
		var done = function () {
			var old = $btn.text();
			$btn.text( 'Copied!' );
			setTimeout( function () {
				$btn.text( old );
			}, 1500 );
		};
		if ( navigator.clipboard ) {
			navigator.clipboard.writeText( input.value ).then( done, function () {
				document.execCommand( 'copy' );
				done();
			} );
		} else {
			document.execCommand( 'copy' );
			done();
		}
	} );

	// Confirm dangerous links/buttons.
	$( document ).on( 'click', '.ieb-confirm', function ( e ) {
		if ( ! window.confirm( $( this ).data( 'confirm' ) || 'Are you sure?' ) ) {
			e.preventDefault();
		}
	} );

	$( function () {
		$( '.ieb-color' ).wpColorPicker();

		/* ---------- Weekly hours ---------- */
		function reindex( $row ) {
			var day = $row.data( 'day' );
			$row.find( '.ieb-interval' ).each( function ( i ) {
				$( this ).find( 'input' ).eq( 0 ).attr( 'name', 'settings[hours][' + day + '][intervals][' + i + '][start]' );
				$( this ).find( 'input' ).eq( 1 ).attr( 'name', 'settings[hours][' + day + '][intervals][' + i + '][end]' );
			} );
		}
		$( document ).on( 'change', '.ieb-day-toggle', function () {
			$( this ).closest( 'tr' ).toggleClass( 'is-off', ! this.checked );
		} );
		$( document ).on( 'click', '.ieb-add-interval', function () {
			var $row = $( this ).closest( 'tr' );
			var $last = $row.find( '.ieb-interval' ).last();
			var $new = $last.clone();
			var end = $last.find( 'input' ).eq( 1 ).val() || '12:00';
			var h = Math.min( 23, parseInt( end.split( ':' )[ 0 ], 10 ) + 1 );
			$new.find( 'input' ).eq( 0 ).val( ( h < 10 ? '0' : '' ) + h + ':00' );
			$new.find( 'input' ).eq( 1 ).val( ( h + 2 > 23 ? '23:59' : ( h + 2 < 10 ? '0' : '' ) + ( h + 2 ) + ':00' ) );
			$last.after( $new );
			reindex( $row );
			$new.find( 'input' ).eq( 0 ).trigger( 'focus' );
		} );
		/* Copy one day's hours to other days. */
		function closeCopy( $panel ) {
			$panel.prop( 'hidden', true );
			$panel.closest( 'td' ).find( '.ieb-copy-day' ).attr( 'aria-expanded', 'false' );
		}
		$( document ).on( 'click', '.ieb-copy-day', function () {
			var $panel = $( this ).closest( 'td' ).find( '.ieb-copy-panel' );
			var open = $panel.prop( 'hidden' );
			$( '.ieb-copy-panel' ).each( function () {
				closeCopy( $( this ) );
			} );
			if ( open ) {
				$panel.find( 'input' ).prop( 'checked', false );
				$panel.prop( 'hidden', false );
				$( this ).attr( 'aria-expanded', 'true' );
				$panel.find( 'input' ).first().trigger( 'focus' );
			}
		} );
		$( document ).on( 'click', '.ieb-copy-panel [data-pick]', function () {
			var pick = $( this ).data( 'pick' );
			$( this ).closest( '.ieb-copy-panel' ).find( 'input' ).each( function () {
				this.checked = pick === 'all' || ( pick === 'weekdays' && [ 'mon', 'tue', 'wed', 'thu', 'fri' ].indexOf( this.value ) !== -1 );
			} );
		} );
		$( document ).on( 'click', '.ieb-copy-cancel', function () {
			var $panel = $( this ).closest( '.ieb-copy-panel' );
			closeCopy( $panel );
			$panel.closest( 'td' ).find( '.ieb-copy-day' ).trigger( 'focus' );
		} );
		$( document ).on( 'keydown', '.ieb-copy-panel', function ( e ) {
			if ( e.key === 'Escape' ) {
				$( this ).find( '.ieb-copy-cancel' ).trigger( 'click' );
			}
		} );
		$( document ).on( 'click', '.ieb-copy-apply', function () {
			var $panel = $( this ).closest( '.ieb-copy-panel' );
			var $src = $panel.closest( 'tr' );
			var targets = $panel.find( 'input:checked' ).map( function () {
				return this.value;
			} ).get();
			if ( ! targets.length ) {
				window.alert( 'Choose at least one day to copy to.' );
				return;
			}
			var $intervals = $src.find( '.ieb-interval' );
			targets.forEach( function ( day ) {
				var $row = $( '.ieb-day-row[data-day="' + day + '"]' );
				$row.find( '.ieb-interval' ).remove();
				var $anchor = $row.find( '.ieb-add-interval' );
				$intervals.each( function () {
					var $clone = $( this ).clone();
					// Clone doesn't copy typed-in values reliably: copy them explicitly.
					$clone.find( 'input' ).eq( 0 ).val( $( this ).find( 'input' ).eq( 0 ).val() );
					$clone.find( 'input' ).eq( 1 ).val( $( this ).find( 'input' ).eq( 1 ).val() );
					var label = $row.find( 'th label' ).text().trim();
					$clone.find( 'input' ).eq( 0 ).attr( 'aria-label', label + ' start' );
					$clone.find( 'input' ).eq( 1 ).attr( 'aria-label', label + ' end' );
					$anchor.before( $clone );
				} );
				reindex( $row );
				$row.find( '.ieb-day-toggle' ).prop( 'checked', true ).trigger( 'change' );
			} );
			closeCopy( $panel );
			var $btn = $src.find( '.ieb-copy-day' );
			$src.find( '.ieb-copied' ).remove();
			var $msg = $( '<span class="ieb-copied" role="status">' ).text( 'Copied to ' + targets.length + ' day' + ( targets.length > 1 ? 's' : '' ) + ' – remember to save.' );
			$btn.after( $msg ).trigger( 'focus' );
			setTimeout( function () {
				$msg.fadeOut( 400, function () {
					$msg.remove();
				} );
			}, 4000 );
		} );

		$( document ).on( 'click', '.ieb-remove-interval', function () {
			var $row = $( this ).closest( 'tr' );
			if ( $row.find( '.ieb-interval' ).length > 1 ) {
				$( this ).closest( '.ieb-interval' ).remove();
				reindex( $row );
			} else {
				$row.find( '.ieb-day-toggle' ).prop( 'checked', false ).trigger( 'change' );
			}
		} );

		/* ---------- Blackout dates ---------- */
		$( '#ieb-blackout-btn' ).on( 'click', function () {
			var v = $( '#ieb-blackout-date' ).val();
			if ( ! v ) {
				return;
			}
			var $t = $( '#ieb-blackout' );
			var cur = $.trim( $t.val() );
			if ( ( '\n' + cur + '\n' ).indexOf( '\n' + v + '\n' ) === -1 ) {
				$t.val( ( cur ? cur + '\n' : '' ) + v );
			}
			$( '#ieb-blackout-date' ).val( '' );
		} );

		/* ---------- Location ---------- */
		var LOC = {
			zoom: [ 'Zoom meeting link', 'https://zoom.us/j/…', 'Paste your Zoom meeting link. It will be clickable in emails, the thank-you screen and calendar events.' ],
			meet: [ 'Google Meet link', 'https://meet.google.com/…', 'Paste your Google Meet link. It will be clickable in emails, the thank-you screen and calendar events.' ],
			phone: [ 'Call instructions', 'We\'ll call you at the number provided.', 'Shown to the visitor. Leave empty to use “We\'ll call you at the number provided.”' ],
			in_person: [ 'Address', '123 Example Street, City', 'The address of the meeting. Visitors get a map link.' ],
			other: [ 'Meeting details', '', 'Any details the visitor needs.' ],
		};
		function syncLoc() {
			var t = $( 'input[name="settings[location_type]"]:checked' ).val() || 'other';
			var auto = t === 'meet' && $( '#ieb-meet-auto' ).is( ':checked' );
			$( '.ieb-meet-auto-row' ).toggle( t === 'meet' );
			$( '#ieb-loc-label' ).text( auto ? 'Fallback Meet link (optional)' : LOC[ t ][ 0 ] );
			$( '#ieb-loc-details' ).attr( 'placeholder', LOC[ t ][ 1 ] );
			$( '#ieb-loc-help' ).text( auto ? 'Only used if Google cannot create a Meet link for a booking. Leave empty to point the visitor to the link in their calendar invitation.' : LOC[ t ][ 2 ] );
		}
		$( document ).on( 'change', 'input[name="settings[location_type]"], #ieb-meet-auto', syncLoc );
		if ( $( '#ieb-loc-details' ).length ) {
			syncLoc();
		}

		/* ---------- Media pickers ---------- */
		$( document ).on( 'click', '.ieb-media-pick', function ( e ) {
			e.preventDefault();
			var $wrap = $( this ).closest( '.ieb-media' );
			var isVideo = $wrap.data( 'type' ) === 'video';
			var frame = wp.media( {
				title: isVideo ? 'Choose a video' : 'Choose a logo',
				library: { type: isVideo ? 'video' : 'image' },
				multiple: false,
			} );
			frame.on( 'select', function () {
				var a = frame.state().get( 'selection' ).first().toJSON();
				if ( isVideo ) {
					$wrap.find( 'input[type="url"]' ).val( a.url );
				} else {
					$wrap.find( '.ieb-media-id' ).val( a.id );
					var src = a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url;
					$wrap.find( '.ieb-media-preview' ).html( $( '<img>' ).attr( { src: src, alt: '' } ) );
				}
			} );
			frame.open();
		} );
		$( document ).on( 'click', '.ieb-media-clear', function () {
			var $wrap = $( this ).closest( '.ieb-media' );
			$wrap.find( '.ieb-media-id' ).val( '0' );
			$wrap.find( '.ieb-media-preview' ).empty();
		} );

		/* ---------- Questions builder ---------- */
		var $list = $( '#ieb-questions' );
		if ( ! $list.length ) {
			return;
		}
		var questions = [];
		try {
			questions = JSON.parse( $( '#ieb-questions-json' ).val() || '[]' ) || [];
		} catch ( err ) {
			questions = [];
		}
		var uid = 0;

		function newId() {
			return 'q' + Date.now().toString( 36 ) + ( uid++ );
		}

		function render() {
			$list.empty();
			if ( ! questions.length ) {
				$list.append( $( '<p class="description">' ).text( 'No custom questions yet.' ) );
			}
			questions.forEach( function ( q, i ) {
				var n = 'ieb-q-' + i;
				var $card = $( '<div class="ieb-q">' ).attr( 'data-index', i );
				var $head = $( '<div class="ieb-q-head">' );
				$head.append( $( '<strong>' ).text( 'Question ' + ( i + 1 ) ) );
				var $tools = $( '<span class="ieb-q-tools">' );
				$tools.append( $( '<button type="button" class="button button-small ieb-q-up">' ).text( '↑' ).attr( 'aria-label', 'Move question ' + ( i + 1 ) + ' up' ).prop( 'disabled', i === 0 ) );
				$tools.append( $( '<button type="button" class="button button-small ieb-q-down">' ).text( '↓' ).attr( 'aria-label', 'Move question ' + ( i + 1 ) + ' down' ).prop( 'disabled', i === questions.length - 1 ) );
				$tools.append( $( '<button type="button" class="button button-small button-link-delete ieb-q-del">' ).text( 'Delete' ).attr( 'aria-label', 'Delete question ' + ( i + 1 ) ) );
				$head.append( $tools );
				$card.append( $head );

				var $grid = $( '<div class="ieb-q-grid">' );
				$grid.append( $( '<label>' ).attr( 'for', n + '-label' ).text( 'Question' ) );
				$grid.append( $( '<input type="text" class="large-text ieb-q-label">' ).attr( 'id', n + '-label' ).val( q.label ) );
				$grid.append( $( '<label>' ).attr( 'for', n + '-type' ).text( 'Answer type' ) );
				var $type = $( '<select class="ieb-q-type">' ).attr( 'id', n + '-type' );
				Object.keys( TYPES ).forEach( function ( k ) {
					$type.append( $( '<option>' ).val( k ).text( TYPES[ k ] ).prop( 'selected', q.type === k ) );
				} );
				$grid.append( $type );
				var needsOpts = [ 'select', 'radio', 'checkbox' ].indexOf( q.type ) !== -1;
				var $optLabel = $( '<label>' ).attr( 'for', n + '-opts' ).text( 'Answer options (one per line)' );
				var $opts = $( '<textarea rows="4" class="large-text ieb-q-opts">' ).attr( 'id', n + '-opts' ).val( ( q.options || [] ).join( '\n' ) );
				if ( ! needsOpts ) {
					$optLabel.hide();
					$opts.hide();
				}
				$grid.append( $optLabel, $opts );
				$grid.append( $( '<span>' ) );
				$grid.append( $( '<label class="ieb-q-req-label">' ).append( $( '<input type="checkbox" class="ieb-q-req">' ).prop( 'checked', !! q.required ), ' Required' ) );
				$card.append( $grid );
				$list.append( $card );
			} );
			sync();
		}

		function sync() {
			$( '#ieb-questions-json' ).val( JSON.stringify( questions ) );
		}

		$list.on( 'input change', '.ieb-q-label, .ieb-q-opts, .ieb-q-req', function () {
			var i = $( this ).closest( '.ieb-q' ).data( 'index' );
			var $c = $( this ).closest( '.ieb-q' );
			questions[ i ].label = $c.find( '.ieb-q-label' ).val();
			questions[ i ].required = $c.find( '.ieb-q-req' ).is( ':checked' );
			questions[ i ].options = $c.find( '.ieb-q-opts' ).val().split( '\n' ).map( $.trim ).filter( Boolean );
			sync();
		} );
		$list.on( 'change', '.ieb-q-type', function () {
			var i = $( this ).closest( '.ieb-q' ).data( 'index' );
			questions[ i ].type = $( this ).val();
			render();
			$list.find( '.ieb-q' ).eq( i ).find( '.ieb-q-type' ).trigger( 'focus' );
		} );
		$list.on( 'click', '.ieb-q-up, .ieb-q-down', function () {
			var i = $( this ).closest( '.ieb-q' ).data( 'index' );
			var j = $( this ).hasClass( 'ieb-q-up' ) ? i - 1 : i + 1;
			if ( j < 0 || j >= questions.length ) {
				return;
			}
			var tmp = questions[ i ];
			questions[ i ] = questions[ j ];
			questions[ j ] = tmp;
			var cls = $( this ).hasClass( 'ieb-q-up' ) ? '.ieb-q-up' : '.ieb-q-down';
			render();
			var $btn = $list.find( '.ieb-q' ).eq( j ).find( cls );
			( $btn.prop( 'disabled' ) ? $list.find( '.ieb-q' ).eq( j ).find( '.ieb-q-label' ) : $btn ).trigger( 'focus' );
		} );
		$list.on( 'click', '.ieb-q-del', function () {
			var i = $( this ).closest( '.ieb-q' ).data( 'index' );
			if ( ! window.confirm( 'Delete this question?' ) ) {
				return;
			}
			questions.splice( i, 1 );
			render();
		} );
		$( '#ieb-add-question' ).on( 'click', function () {
			questions.push( { id: newId(), label: '', type: 'text', required: false, options: [] } );
			render();
			$list.find( '.ieb-q-label' ).last().trigger( 'focus' );
		} );
		$( '#ieb-calendar-form' ).on( 'submit', function ( e ) {
			sync();
			var bad = questions.some( function ( q ) {
				return [ 'select', 'radio', 'checkbox' ].indexOf( q.type ) !== -1 && ( ! q.options || ! q.options.length ) && $.trim( q.label );
			} );
			if ( bad && ! window.confirm( 'Some dropdown / multiple choice / checkbox questions have no answer options. They will be saved as short-text questions. Continue?' ) ) {
				e.preventDefault();
			}
		} );
		render();
	} );
}( jQuery ) );
