/* Famly CRM enquiry form: hide fields the server will fill in for the parent. */
( function () {
	var form = document.querySelector( '.fcrm-form' );
	if ( ! form ) {
		return;
	}

	function toggle( keys, hidden ) {
		keys.forEach( function ( key ) {
			var el = form.querySelector( '[data-fcrm-field="' + key + '"]' );
			if ( el ) {
				el.hidden = hidden;
			}
		} );
	}

	var payer = form.querySelector( '#fcrm-billpayer-is' );
	if ( payer ) {
		var payerFields = [ 'billpayer_name', 'billpayer_email', 'billpayer_street', 'billpayer_postcode', 'billpayer_city', 'billpayer_phone' ];
		var syncPayer = function () {
			toggle( payerFields, payer.value !== 'other' );
		};
		payer.addEventListener( 'change', syncPayer );
		syncPayer();
	}

	var same = form.querySelector( '#fcrm-parent2-same-address' );
	if ( same ) {
		var syncSame = function () {
			toggle( [ 'parent2_address', 'parent2_postcode', 'parent2_city' ], same.checked );
		};
		same.addEventListener( 'change', syncSame );
		syncSame();
	}

	var firstError = form.querySelector( '.fcrm-field--error input, .fcrm-field--error select, .fcrm-field--error textarea' );
	if ( firstError ) {
		firstError.focus();
	}
} )();

/* Tour time chooser: show one week and one day at a time. */
( function () {
	document.querySelectorAll( '[data-fcrm-picker]' ).forEach( function ( picker ) {
		var weeks = Array.prototype.slice.call( picker.querySelectorAll( '[data-fcrm-week]' ) );
		if ( ! weeks.length ) {
			return;
		}
		var form = picker.closest( 'form' );
		var label = picker.querySelector( '.fcrm-picker__week' );
		var prev = picker.querySelector( '[data-fcrm-prev]' );
		var next = picker.querySelector( '[data-fcrm-next]' );
		var summary = picker.querySelector( '[data-fcrm-summary]' );
		var radios = form ? form.querySelectorAll( 'input[name="fcrm_slot"]' ) : picker.querySelectorAll( 'input[name="fcrm_slot"]' );
		var mustChoose = false;
		var current = 0;

		// Hidden radios cannot show the browser's own "required" message, so that check moves here.
		Array.prototype.forEach.call( radios, function ( radio ) {
			if ( radio.required ) {
				mustChoose = true;
				radio.required = false;
			}
		} );

		function chosen() {
			return Array.prototype.filter.call( radios, function ( radio ) {
				return radio.checked && radio.value !== '0';
			} )[ 0 ];
		}

		function showDay( week, date ) {
			week.querySelectorAll( '[data-fcrm-day]' ).forEach( function ( button ) {
				button.setAttribute( 'aria-pressed', button.getAttribute( 'data-fcrm-day' ) === date ? 'true' : 'false' );
			} );
			week.querySelectorAll( '[data-fcrm-times]' ).forEach( function ( panel ) {
				panel.hidden = panel.getAttribute( 'data-fcrm-times' ) !== date;
			} );
		}

		function showWeek( index, date ) {
			current = Math.max( 0, Math.min( weeks.length - 1, index ) );
			weeks.forEach( function ( week, i ) {
				week.hidden = i !== current;
			} );
			label.textContent = weeks[ current ].getAttribute( 'data-label' );
			prev.disabled = current === 0;
			next.disabled = current === weeks.length - 1;
			var first = weeks[ current ].querySelector( '[data-fcrm-day]:not([disabled])' );
			showDay( weeks[ current ], date || ( first && first.getAttribute( 'data-fcrm-day' ) ) );
		}

		function update() {
			var radio = chosen();
			summary.textContent = radio ? radio.getAttribute( 'data-fcrm-label' ) : summary.getAttribute( 'data-empty' );
			summary.classList.toggle( 'is-chosen', !! radio );
			summary.classList.remove( 'is-missing' );
		}

		picker.addEventListener( 'click', function ( event ) {
			var day = event.target.closest( '[data-fcrm-day]' );
			if ( day && ! day.disabled ) {
				showDay( weeks[ current ], day.getAttribute( 'data-fcrm-day' ) );
			}
		} );
		prev.addEventListener( 'click', function () {
			showWeek( current - 1 );
		} );
		next.addEventListener( 'click', function () {
			showWeek( current + 1 );
		} );
		Array.prototype.forEach.call( radios, function ( radio ) {
			radio.addEventListener( 'change', update );
		} );
		if ( form && mustChoose ) {
			form.addEventListener( 'submit', function ( event ) {
				if ( ! chosen() ) {
					event.preventDefault();
					summary.textContent = summary.getAttribute( 'data-missing' );
					summary.classList.add( 'is-missing' );
					summary.scrollIntoView( { block: 'center' } );
				}
			} );
		}

		// Open on the week and day of a time that is already chosen.
		var start = chosen();
		var startWeek = start ? weeks.indexOf( start.closest( '[data-fcrm-week]' ) ) : 0;
		picker.classList.add( 'fcrm-picker--js' );
		showWeek( Math.max( 0, startWeek ), start ? start.closest( '[data-fcrm-times]' ).getAttribute( 'data-fcrm-times' ) : null );
		update();
	} );
} )();
