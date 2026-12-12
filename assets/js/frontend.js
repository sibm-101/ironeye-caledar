/* Ironeye Booking - front-end booking widget (no dependencies). */
( function () {
	'use strict';

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				var v = attrs[ k ];
				if ( v === null || v === undefined || v === false ) {
					return;
				}
				if ( k === 'text' ) {
					node.textContent = v;
				} else if ( k === 'html' ) {
					node.innerHTML = v; // Only used for server-sanitised HTML.
				} else if ( k.indexOf( 'on' ) === 0 ) {
					node.addEventListener( k.slice( 2 ), v );
				} else {
					node.setAttribute( k, v === true ? '' : v );
				}
			} );
		}
		( children || [] ).forEach( function ( c ) {
			if ( c ) {
				node.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
			}
		} );
		return node;
	}

	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}

	function browserTz() {
		try {
			return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
		} catch ( e ) {
			return 'UTC';
		}
	}

	function tzList( extra ) {
		var list = [];
		try {
			if ( Intl.supportedValuesOf ) {
				list = Intl.supportedValuesOf( 'timeZone' ).slice();
			}
		} catch ( e ) {}
		if ( ! list.length ) {
			list = [ 'Pacific/Honolulu', 'America/Anchorage', 'America/Los_Angeles', 'America/Denver', 'America/Chicago', 'America/New_York', 'America/Sao_Paulo', 'Europe/London', 'Europe/Dublin', 'Europe/Paris', 'Europe/Berlin', 'Africa/Johannesburg', 'Asia/Dubai', 'Asia/Kolkata', 'Asia/Singapore', 'Asia/Tokyo', 'Australia/Perth', 'Australia/Sydney', 'Pacific/Auckland', 'UTC' ];
		}
		extra.forEach( function ( z ) {
			if ( z && list.indexOf( z ) === -1 ) {
				list.push( z );
			}
		} );
		return list.sort();
	}

	function Widget( root ) {
		this.root = root;
		this.cfg = JSON.parse( root.getAttribute( 'data-ieb-config' ) );
		this.tz = browserTz();
		this.loadedAt = Date.now();
		this.cache = {};
		this.selectedDate = null;
		this.selectedSlot = null;
		this.focusDate = null;
		var now = new Date();
		var today = this.dateKey( Math.floor( now.getTime() / 1000 ) );
		this.view = { y: +today.slice( 0, 4 ), m: +today.slice( 5, 7 ) - 1 };
		this.minView = { y: this.view.y, m: this.view.m };
		var max = new Date( now.getTime() + this.cfg.maxAdvanceDays * 86400000 );
		this.maxView = { y: max.getUTCFullYear(), m: max.getUTCMonth() };
		this.build();
		this.load( true );
	}

	Widget.prototype.fmt = function ( ts, opts ) {
		var o = Object.assign( { timeZone: this.tz }, opts );
		try {
			return new Intl.DateTimeFormat( this.cfg.locale, o ).format( new Date( ts * 1000 ) );
		} catch ( e ) {
			return new Intl.DateTimeFormat( undefined, o ).format( new Date( ts * 1000 ) );
		}
	};

	Widget.prototype.dateKey = function ( ts ) {
		var parts = new Intl.DateTimeFormat( 'en-CA', { timeZone: this.tz, year: 'numeric', month: '2-digit', day: '2-digit' } ).formatToParts( new Date( ts * 1000 ) );
		var p = {};
		parts.forEach( function ( x ) {
			p[ x.type ] = x.value;
		} );
		return p.year + '-' + p.month + '-' + p.day;
	};

	Widget.prototype.timeLabel = function ( ts ) {
		return this.fmt( ts, { hour: 'numeric', minute: '2-digit' } );
	};

	Widget.prototype.longDate = function ( ts ) {
		return this.fmt( ts, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' } );
	};

	/* ---------- Layout ---------- */

	Widget.prototype.build = function () {
		var self = this;
		this.root.innerHTML = '';
		this.live = el( 'div', { class: 'ieb-sr-only', 'aria-live': 'polite', role: 'status' } );
		this.header = el( 'div', { class: 'ieb-header' }, [
			el( 'h2', { class: 'ieb-title', text: this.cfg.appointmentName } ),
			el( 'p', { class: 'ieb-meta' }, [
				el( 'span', { class: 'ieb-duration', text: this.cfg.duration + ' min' } ),
				el( 'span', { class: 'ieb-location', html: this.cfg.locationHtml } ),
			] ),
		] );

		// Step 1+2: date + time.
		this.monthLabel = el( 'h3', { class: 'ieb-month', id: this.root.id + '-month', 'aria-live': 'polite' } );
		this.prevBtn = el( 'button', { type: 'button', class: 'ieb-nav', 'aria-label': 'Previous month', onclick: function () {
			self.shiftMonth( -1 );
		} }, [ '‹' ] );
		this.nextBtn = el( 'button', { type: 'button', class: 'ieb-nav', 'aria-label': 'Next month', onclick: function () {
			self.shiftMonth( 1 );
		} }, [ '›' ] );
		this.grid = el( 'div', { class: 'ieb-grid', role: 'grid', 'aria-labelledby': this.root.id + '-month' } );
		this.status = el( 'p', { class: 'ieb-status' } );

		var tzId = this.root.id + '-tz';
		this.tzSelect = el( 'select', { id: tzId, class: 'ieb-tz-select', onchange: function () {
			self.tz = this.value;
			self.selectedSlot = null;
			self.renderMonth();
			self.renderTimes();
		} } );
		tzList( [ this.tz, this.cfg.calendarTz ] ).forEach( function ( z ) {
			self.tzSelect.appendChild( el( 'option', { value: z, text: z.replace( /_/g, ' ' ), selected: z === self.tz } ) );
		} );

		this.timesTitle = el( 'h3', { class: 'ieb-times-title', tabindex: '-1' } );
		this.times = el( 'div', { class: 'ieb-times', role: 'list' } );
		this.timesWrap = el( 'div', { class: 'ieb-times-wrap', hidden: true }, [ this.timesTitle, this.times ] );

		this.pickStep = el( 'div', { class: 'ieb-step ieb-step--pick' }, [
			el( 'div', { class: 'ieb-cal' }, [
				el( 'h3', { class: 'ieb-step-title', text: 'Select a date & time' } ),
				el( 'div', { class: 'ieb-cal-head' }, [ this.prevBtn, this.monthLabel, this.nextBtn ] ),
				this.grid,
				this.status,
				el( 'div', { class: 'ieb-tz' }, [ el( 'label', { for: tzId, text: 'Time zone' } ), this.tzSelect ] ),
			] ),
			this.timesWrap,
		] );

		this.formStep = el( 'div', { class: 'ieb-step ieb-step--form', hidden: true } );
		this.doneStep = el( 'div', { class: 'ieb-step ieb-step--done', hidden: true, tabindex: '-1' } );
		this.alert = el( 'div', { class: 'ieb-alert', role: 'alert', hidden: true } );

		this.root.appendChild( el( 'div', { class: 'ieb-card' }, [ this.header, this.alert, this.pickStep, this.formStep, this.doneStep, this.live ] ) );
		this.renderMonth();
	};

	Widget.prototype.showAlert = function ( msg ) {
		this.alert.textContent = msg || '';
		this.alert.hidden = ! msg;
	};

	Widget.prototype.announce = function ( msg ) {
		this.live.textContent = msg;
	};

	/* ---------- Data ---------- */

	Widget.prototype.monthKey = function () {
		return this.view.y + '-' + pad( this.view.m + 1 );
	};

	Widget.prototype.load = function ( autoAdvance ) {
		var self = this;
		var key = this.monthKey();
		if ( this.cache[ key ] ) {
			this.renderMonth();
			return Promise.resolve();
		}
		var from = Math.floor( Date.UTC( this.view.y, this.view.m, 1 ) / 1000 ) - 86400;
		var to = Math.floor( Date.UTC( this.view.y, this.view.m + 1, 1 ) / 1000 ) + 86400;
		this.loading = true;
		this.renderMonth();
		return fetch( this.cfg.rest + '/slots?from=' + from + '&to=' + to, { credentials: 'same-origin', headers: { Accept: 'application/json' } } )
			.then( function ( r ) {
				return r.json().then( function ( body ) {
					if ( ! r.ok ) {
						throw new Error( body && body.message ? body.message : 'Could not load times.' );
					}
					return body;
				} );
			} )
			.then( function ( body ) {
				self.cache[ key ] = body.slots || [];
				self.loading = false;
				if ( ! self.selectedDate ) {
					self.focusDate = null; // Re-pick the first available date for keyboard focus.
				}
				self.loadError = null;
				var hasAny = self.slotsByDate( true ).count > 0;
				if ( autoAdvance && ! hasAny && self.canShift( 1 ) && ( autoAdvance === true ? 2 : autoAdvance ) > 0 ) {
					self.view = self.nextView( 1 );
					return self.load( autoAdvance === true ? 1 : autoAdvance - 1 );
				}
				self.renderMonth();
			} )
			.catch( function ( err ) {
				self.loading = false;
				self.loadError = err.message;
				self.renderMonth();
			} );
	};

	Widget.prototype.slotsByDate = function ( withCount ) {
		var self = this;
		var map = {};
		var count = 0;
		var prefix = this.monthKey();
		Object.keys( this.cache ).forEach( function ( k ) {
			self.cache[ k ].forEach( function ( ts ) {
				var d = self.dateKey( ts );
				if ( d.slice( 0, 7 ) !== prefix ) {
					return;
				}
				( map[ d ] = map[ d ] || [] );
				if ( map[ d ].indexOf( ts ) === -1 ) {
					map[ d ].push( ts );
					count++;
				}
			} );
		} );
		Object.keys( map ).forEach( function ( d ) {
			map[ d ].sort( function ( a, b ) {
				return a - b;
			} );
		} );
		return withCount ? { map: map, count: count } : map;
	};

	Widget.prototype.nextView = function ( delta ) {
		var m = this.view.m + delta;
		return { y: this.view.y + Math.floor( m / 12 ), m: ( ( m % 12 ) + 12 ) % 12 };
	};

	Widget.prototype.canShift = function ( delta ) {
		var v = this.nextView( delta );
		var n = v.y * 12 + v.m;
		return n >= this.minView.y * 12 + this.minView.m && n <= this.maxView.y * 12 + this.maxView.m;
	};

	Widget.prototype.shiftMonth = function ( delta ) {
		if ( ! this.canShift( delta ) ) {
			return;
		}
		this.view = this.nextView( delta );
		this.focusDate = null;
		this.load( false );
	};

	/* ---------- Month grid (keyboard: arrows, Home/End, PageUp/PageDown) ---------- */

	Widget.prototype.renderMonth = function () {
		var self = this;
		var byDate = this.slotsByDate();
		var first = new Date( Date.UTC( this.view.y, this.view.m, 1 ) );
		var daysInMonth = new Date( Date.UTC( this.view.y, this.view.m + 1, 0 ) ).getUTCDate();
		this.monthLabel.textContent = new Intl.DateTimeFormat( this.cfg.locale, { month: 'long', year: 'numeric', timeZone: 'UTC' } ).format( first );
		this.prevBtn.disabled = ! this.canShift( -1 );
		this.nextBtn.disabled = ! this.canShift( 1 );

		this.grid.innerHTML = '';
		var head = el( 'div', { class: 'ieb-row ieb-row--head', role: 'row' } );
		var ws = this.cfg.weekStart || 0;
		for ( var i = 0; i < 7; i++ ) {
			var wd = ( ws + i ) % 7;
			var sample = new Date( Date.UTC( 2023, 0, 1 + wd ) ); // 2023-01-01 was a Sunday.
			head.appendChild( el( 'div', { class: 'ieb-wd', role: 'columnheader', 'aria-label': new Intl.DateTimeFormat( this.cfg.locale, { weekday: 'long', timeZone: 'UTC' } ).format( sample ) }, [
				new Intl.DateTimeFormat( this.cfg.locale, { weekday: 'short', timeZone: 'UTC' } ).format( sample ),
			] ) );
		}
		this.grid.appendChild( head );

		var available = Object.keys( byDate ).sort();
		if ( ! this.focusDate || this.focusDate.slice( 0, 7 ) !== this.monthKey() ) {
			this.focusDate = this.selectedDate && this.selectedDate.slice( 0, 7 ) === this.monthKey() ? this.selectedDate : ( available[ 0 ] || this.monthKey() + '-01' );
		}

		var offset = ( first.getUTCDay() - ws + 7 ) % 7;
		var row = el( 'div', { class: 'ieb-row', role: 'row' } );
		for ( var b = 0; b < offset; b++ ) {
			row.appendChild( el( 'div', { class: 'ieb-day ieb-day--blank', role: 'gridcell' } ) );
		}
		for ( var d = 1; d <= daysInMonth; d++ ) {
			var key = this.monthKey() + '-' + pad( d );
			var has = !! byDate[ key ];
			var label = new Intl.DateTimeFormat( this.cfg.locale, { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'UTC' } ).format( new Date( Date.UTC( this.view.y, this.view.m, d ) ) );
			var btn = el( 'button', {
				type: 'button',
				class: 'ieb-day' + ( has ? ' ieb-day--available' : '' ) + ( key === this.selectedDate ? ' ieb-day--selected' : '' ),
				'data-date': key,
				'aria-label': label + ( has ? ', available' : ', unavailable' ),
				'aria-pressed': key === this.selectedDate ? 'true' : 'false',
				'aria-disabled': has ? null : 'true',
				tabindex: key === this.focusDate ? '0' : '-1',
				onclick: function () {
					if ( this.getAttribute( 'aria-disabled' ) ) {
						return;
					}
					self.selectDate( this.getAttribute( 'data-date' ) );
				},
				onkeydown: function ( e ) {
					self.gridKey( e, this.getAttribute( 'data-date' ) );
				},
			}, [ String( d ) ] );
			row.appendChild( el( 'div', { role: 'gridcell' }, [ btn ] ) );
			if ( ( offset + d ) % 7 === 0 ) {
				this.grid.appendChild( row );
				row = el( 'div', { class: 'ieb-row', role: 'row' } );
			}
		}
		if ( row.childNodes.length ) {
			this.grid.appendChild( row );
		}

		this.grid.setAttribute( 'aria-busy', this.loading ? 'true' : 'false' );
		if ( this.loading ) {
			this.status.textContent = 'Loading available times…';
		} else if ( this.loadError ) {
			this.status.textContent = this.loadError;
		} else if ( ! available.length ) {
			this.status.textContent = this.canShift( 1 ) ? 'No times available this month. Try the next month.' : 'No times are available right now.';
		} else {
			this.status.textContent = '';
		}
		this.status.className = 'ieb-status' + ( this.loadError ? ' ieb-status--error' : '' );
	};

	Widget.prototype.gridKey = function ( e, date ) {
		var deltas = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
		var d = new Date( date + 'T00:00:00Z' );
		var day = d.getUTCDate();
		var dim = new Date( Date.UTC( this.view.y, this.view.m + 1, 0 ) ).getUTCDate();
		var target = null;
		if ( deltas[ e.key ] !== undefined ) {
			target = day + deltas[ e.key ];
		} else if ( e.key === 'Home' ) {
			target = 1;
		} else if ( e.key === 'End' ) {
			target = dim;
		} else if ( e.key === 'PageUp' || e.key === 'PageDown' ) {
			e.preventDefault();
			this.shiftMonth( e.key === 'PageUp' ? -1 : 1 );
			return;
		} else {
			return;
		}
		e.preventDefault();
		if ( target < 1 || target > dim ) {
			var dir = target < 1 ? -1 : 1;
			if ( this.canShift( dir ) ) {
				this.shiftMonth( dir );
			}
			return;
		}
		this.focusDate = this.monthKey() + '-' + pad( target );
		this.renderMonth();
		var btn = this.grid.querySelector( '[data-date="' + this.focusDate + '"]' );
		if ( btn ) {
			btn.focus();
		}
	};

	Widget.prototype.selectDate = function ( date ) {
		this.selectedDate = date;
		this.focusDate = date;
		this.selectedSlot = null;
		this.renderMonth();
		this.renderTimes();
		this.timesTitle.focus();
	};

	Widget.prototype.renderTimes = function () {
		var self = this;
		var byDate = this.slotsByDate();
		var list = this.selectedDate ? byDate[ this.selectedDate ] || [] : [];
		this.times.innerHTML = '';
		if ( ! this.selectedDate ) {
			this.timesWrap.hidden = true;
			return;
		}
		this.timesWrap.hidden = false;
		var d = new Date( this.selectedDate + 'T12:00:00Z' );
		this.timesTitle.textContent = new Intl.DateTimeFormat( this.cfg.locale, { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'UTC' } ).format( d );
		if ( ! list.length ) {
			this.times.appendChild( el( 'p', { class: 'ieb-status', text: 'No times left on this day. Please choose another date.' } ) );
			return;
		}
		list.forEach( function ( ts ) {
			self.times.appendChild( el( 'div', { role: 'listitem' }, [
				el( 'button', { type: 'button', class: 'ieb-time', onclick: function () {
					self.selectedSlot = ts;
					self.showForm();
				} }, [ self.timeLabel( ts ) ] ),
			] ) );
		} );
		this.announce( list.length + ' times available' );
	};

	/* ---------- Form ---------- */

	Widget.prototype.field = function ( id, label, control, required, hint ) {
		var fid = this.root.id + '-' + id;
		control.id = fid;
		control.setAttribute( 'name', id );
		if ( required ) {
			control.setAttribute( 'aria-required', 'true' );
		}
		var err = el( 'p', { class: 'ieb-error', id: fid + '-err', hidden: true } );
		return el( 'div', { class: 'ieb-field', 'data-field': id }, [
			el( 'label', { for: fid }, [ label, required ? el( 'span', { class: 'ieb-req', 'aria-hidden': 'true', text: ' *' } ) : null ] ),
			hint ? el( 'p', { class: 'ieb-hint', text: hint } ) : null,
			control,
			err,
		] );
	};

	Widget.prototype.groupField = function ( q ) {
		var self = this;
		var gid = this.root.id + '-q_' + q.id;
		var legend = el( 'legend', {}, [ q.label, q.required ? el( 'span', { class: 'ieb-req', 'aria-hidden': 'true', text: ' *' } ) : null ] );
		var err = el( 'p', { class: 'ieb-error', id: gid + '-err', hidden: true } );
		var opts = q.options.map( function ( o, i ) {
			var oid = gid + '-' + i;
			return el( 'div', { class: 'ieb-choice' }, [
				el( 'input', { type: q.type === 'radio' ? 'radio' : 'checkbox', id: oid, name: 'q_' + q.id, value: o } ),
				el( 'label', { for: oid, text: o } ),
			] );
		} );
		void self;
		return el( 'fieldset', { class: 'ieb-field ieb-fieldset', 'data-field': 'q_' + q.id, 'aria-describedby': gid + '-err', 'aria-required': q.required ? 'true' : null }, [ legend ].concat( opts ).concat( [ err ] ) );
	};

	Widget.prototype.showForm = function () {
		var self = this;
		var cfg = this.cfg;
		this.showAlert( '' );
		this.formStep.innerHTML = '';

		var back = el( 'button', { type: 'button', class: 'ieb-back', onclick: function () {
			self.formStep.hidden = true;
			self.pickStep.hidden = false;
			self.renderTimes();
			var b = self.times.querySelector( 'button' );
			( b || self.timesTitle ).focus();
		} }, [ '← Back' ] );

		var summary = el( 'p', { class: 'ieb-summary' }, [
			el( 'strong', { text: this.longDate( this.selectedSlot ) } ),
			el( 'br' ),
			this.timeLabel( this.selectedSlot ) + ' – ' + this.timeLabel( this.selectedSlot + cfg.duration * 60 ) + ' (' + this.tz.replace( /_/g, ' ' ) + ')',
		] );

		var form = el( 'form', { class: 'ieb-form', novalidate: true } );
		form.appendChild( this.field( 'name', 'Name', el( 'input', { type: 'text', autocomplete: 'name', maxlength: '190', required: true } ), true ) );
		form.appendChild( this.field( 'email', 'Email', el( 'input', { type: 'email', autocomplete: 'email', maxlength: '190', required: true } ), true ) );
		form.appendChild( this.field( 'phone', 'Phone number', el( 'input', { type: 'tel', autocomplete: 'tel', maxlength: '30', required: true } ), true ) );

		cfg.questions.forEach( function ( q ) {
			var control;
			if ( q.type === 'radio' || q.type === 'checkbox' ) {
				form.appendChild( self.groupField( q ) );
				return;
			}
			if ( q.type === 'textarea' ) {
				control = el( 'textarea', { rows: '4', maxlength: '5000' } );
			} else if ( q.type === 'select' ) {
				control = el( 'select', {}, [ el( 'option', { value: '', text: 'Please choose…' } ) ].concat( q.options.map( function ( o ) {
					return el( 'option', { value: o, text: o } );
				} ) ) );
			} else {
				control = el( 'input', { type: 'text', maxlength: '500' } );
			}
			if ( q.required ) {
				control.required = true;
			}
			form.appendChild( self.field( 'q_' + q.id, q.label, control, q.required ) );
		} );

		// Honeypot (hidden from people and assistive tech).
		form.appendChild( el( 'div', { class: 'ieb-hp', 'aria-hidden': 'true' }, [
			el( 'label', { for: this.root.id + '-website', text: 'Website' } ),
			el( 'input', { type: 'text', id: this.root.id + '-website', name: 'website', tabindex: '-1', autocomplete: 'off' } ),
		] ) );

		this.submitBtn = el( 'button', { type: 'submit', class: 'ieb-submit' }, [ 'Confirm booking' ] );
		form.appendChild( this.submitBtn );
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			self.submit( form );
		} );
		this.form = form;

		this.formStep.appendChild( back );
		this.formStep.appendChild( el( 'h3', { class: 'ieb-step-title', text: 'Enter your details' } ) );
		this.formStep.appendChild( summary );
		this.formStep.appendChild( form );

		this.pickStep.hidden = true;
		this.formStep.hidden = false;
		form.querySelector( 'input' ).focus();
	};

	Widget.prototype.setErrors = function ( errors ) {
		var first = null;
		this.form.querySelectorAll( '[data-field]' ).forEach( function ( wrap ) {
			var key = wrap.getAttribute( 'data-field' );
			var err = wrap.querySelector( '.ieb-error' );
			var controls = wrap.querySelectorAll( 'input, select, textarea' );
			var msg = errors[ key ];
			err.textContent = msg || '';
			err.hidden = ! msg;
			wrap.classList.toggle( 'ieb-field--invalid', !! msg );
			controls.forEach( function ( c ) {
				if ( msg ) {
					c.setAttribute( 'aria-invalid', 'true' );
					c.setAttribute( 'aria-describedby', err.id );
				} else {
					c.removeAttribute( 'aria-invalid' );
				}
			} );
			if ( msg && ! first ) {
				first = controls[ 0 ];
			}
		} );
		if ( first ) {
			first.focus();
		}
		return ! first;
	};

	Widget.prototype.collect = function ( form ) {
		var cfg = this.cfg;
		var data = {
			name: form.elements.name.value.trim(),
			email: form.elements.email.value.trim(),
			phone: form.elements.phone.value.trim(),
			website: form.elements.website.value,
			answers: {},
		};
		cfg.questions.forEach( function ( q ) {
			if ( q.type === 'checkbox' ) {
				data.answers[ q.id ] = Array.prototype.slice.call( form.querySelectorAll( 'input[name="q_' + q.id + '"]:checked' ) ).map( function ( i ) {
					return i.value;
				} );
			} else if ( q.type === 'radio' ) {
				var c = form.querySelector( 'input[name="q_' + q.id + '"]:checked' );
				data.answers[ q.id ] = c ? c.value : '';
			} else {
				data.answers[ q.id ] = form.elements[ 'q_' + q.id ].value.trim();
			}
		} );
		return data;
	};

	Widget.prototype.validate = function ( data ) {
		var errors = {};
		if ( ! data.name ) {
			errors.name = 'Please enter your name.';
		}
		if ( ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( data.email ) ) {
			errors.email = 'Please enter a valid email address.';
		}
		if ( ! data.phone ) {
			errors.phone = 'Please enter your phone number.';
		} else if ( ! /^[0-9 +().\-]{6,30}$/.test( data.phone ) || data.phone.replace( /\D/g, '' ).length < 6 ) {
			errors.phone = 'Please enter a valid phone number.';
		}
		this.cfg.questions.forEach( function ( q ) {
			var v = data.answers[ q.id ];
			if ( q.required && ( ! v || ( Array.isArray( v ) && ! v.length ) ) ) {
				errors[ 'q_' + q.id ] = 'This question is required.';
			}
		} );
		return errors;
	};

	Widget.prototype.submit = function ( form ) {
		var self = this;
		var data = this.collect( form );
		this.showAlert( '' );
		if ( ! this.setErrors( this.validate( data ) ) ) {
			this.announce( 'Please correct the highlighted fields.' );
			return;
		}
		data.start = this.selectedSlot;
		data.timezone = this.tz;
		data.elapsed = Date.now() - this.loadedAt;

		this.submitBtn.disabled = true;
		this.submitBtn.textContent = 'Booking…';
		this.form.setAttribute( 'aria-busy', 'true' );

		fetch( this.cfg.rest + '/bookings', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			body: JSON.stringify( data ),
		} )
			.then( function ( r ) {
				return r.json().catch( function () {
					return {};
				} ).then( function ( body ) {
					return { status: r.status, ok: r.ok, body: body };
				} );
			} )
			.then( function ( res ) {
				self.submitBtn.disabled = false;
				self.submitBtn.textContent = 'Confirm booking';
				self.form.removeAttribute( 'aria-busy' );
				if ( res.ok && res.body.status === 'confirmed' ) {
					self.showDone( res.body.booking );
					return;
				}
				var msg = res.body && res.body.message ? res.body.message : 'Something went wrong. Please try again.';
				if ( res.status === 422 && res.body.data && res.body.data.fields ) {
					self.setErrors( res.body.data.fields );
					self.showAlert( msg );
					return;
				}
				if ( res.status === 409 ) {
					// The time was taken: refresh and send the visitor back to choose another.
					self.cache = {};
					self.selectedSlot = null;
					self.formStep.hidden = true;
					self.pickStep.hidden = false;
					self.showAlert( msg );
					self.load( false ).then( function () {
						self.renderTimes();
						self.timesTitle.focus();
					} );
					return;
				}
				self.showAlert( msg );
			} )
			.catch( function () {
				self.submitBtn.disabled = false;
				self.submitBtn.textContent = 'Confirm booking';
				self.form.removeAttribute( 'aria-busy' );
				self.showAlert( 'We could not reach the server. Please check your connection and try again.' );
			} );
	};

	/* ---------- Confirmation ---------- */

	Widget.prototype.showDone = function ( b ) {
		var start = Math.floor( new Date( b.start ).getTime() / 1000 );
		var end = Math.floor( new Date( b.end ).getTime() / 1000 );
		this.tz = b.timezone || this.tz;
		this.showAlert( '' );
		this.doneStep.innerHTML = '';
		this.doneStep.appendChild( el( 'div', { class: 'ieb-done-icon', 'aria-hidden': 'true', text: '✓' } ) );
		this.doneStep.appendChild( el( 'h3', { class: 'ieb-done-title', text: b.thanks_headline } ) );
		this.doneStep.appendChild( el( 'div', { class: 'ieb-done-message', html: b.thanks_message } ) );
		this.doneStep.appendChild( el( 'dl', { class: 'ieb-details' }, [
			el( 'dt', { text: 'Appointment' } ), el( 'dd', { text: b.appointment_name } ),
			el( 'dt', { text: 'When' } ), el( 'dd', { text: this.longDate( start ) + ', ' + this.timeLabel( start ) + ' – ' + this.timeLabel( end ) } ),
			el( 'dt', { text: 'Time zone' } ), el( 'dd', { text: this.tz.replace( /_/g, ' ' ) } ),
			el( 'dt', { text: 'Where' } ), el( 'dd', { html: b.location_html } ),
		] ) );
		this.doneStep.appendChild( el( 'div', { class: 'ieb-add' }, [
			el( 'a', { class: 'ieb-button', href: b.google_url, target: '_blank', rel: 'noopener' }, [ 'Add to Google Calendar' ] ),
			el( 'a', { class: 'ieb-button ieb-button--secondary', href: b.ics_url, download: '' }, [ 'Download .ics (Apple, Outlook)' ] ),
		] ) );
		this.pickStep.hidden = true;
		this.formStep.hidden = true;
		this.doneStep.hidden = false;
		this.header.hidden = true;
		this.doneStep.focus();
		this.announce( 'Booking confirmed.' );
	};

	function boot() {
		document.querySelectorAll( '.ieb-booking[data-ieb-config]' ).forEach( function ( node ) {
			if ( ! node.__ieb ) {
				node.__ieb = new Widget( node );
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
