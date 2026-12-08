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
