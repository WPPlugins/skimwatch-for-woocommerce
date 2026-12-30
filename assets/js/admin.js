/* SkimWatch – admin screen helpers (no dependencies). */
( function () {
	'use strict';
	var i18n = window.wphubSkimWatch || {};

	// "Select all" boxes select the rows of their own table.
	document.addEventListener( 'change', function ( e ) {
		var all = e.target.closest( '[data-wphub-sw-all]' );
		if ( ! all ) {
			return;
		}
		var table = all.closest( 'table' );
		table.querySelectorAll( 'tbody input[type="checkbox"]' ).forEach( function ( box ) {
			box.checked = all.checked;
		} );
	} );

	// Approve / reject need a selection and a reason before the form is sent.
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( 'button[name="decision"]' );
		if ( ! button ) {
			return;
		}
		var form = button.form;
		var ids = form.querySelectorAll( 'input[name="ids[]"]' );
		var picked = Array.prototype.some.call( ids, function ( box ) {
			return 'hidden' === box.type || box.checked;
		} );
		if ( ! picked ) {
			e.preventDefault();
			say( button, form.getAttribute( 'data-wphub-sw-pick' ) || i18n.pickScripts || 'Select at least one script first.' );
			return;
		}
		say( button, '' );
		var reason = form.querySelector( '[name="reason"]' );
		if ( 'review' !== button.value && reason && reason.value.trim().length < 3 ) {
			e.preventDefault();
			reason.setCustomValidity( i18n.needReason || 'Write why.' );
			reason.reportValidity();
			reason.addEventListener( 'input', function () {
				reason.setCustomValidity( '' );
			}, { once: true } );
		}
	} );

	// A short message under the decision bar (read out by screen readers).
	function say( button, text ) {
		var bar = button.closest( '.wphub-skimwatch-decide' ) || button.parentNode;
		var note = bar.parentNode.querySelector( '.wphub-skimwatch-hint' );
		if ( ! note ) {
			note = document.createElement( 'p' );
			note.className = 'wphub-skimwatch-hint';
			note.setAttribute( 'role', 'alert' );
			bar.parentNode.insertBefore( note, bar.nextSibling );
		}
		note.textContent = text;
		note.hidden = '' === text;
	}

	// Copy buttons.
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-wphub-sw-copy]' );
		if ( ! button ) {
			return;
		}
		var source = document.getElementById( button.getAttribute( 'data-wphub-sw-copy' ) );
		if ( ! source || ! navigator.clipboard ) {
			return;
		}
		navigator.clipboard.writeText( source.textContent ).then( function () {
			var old = button.textContent;
			button.textContent = i18n.copied || 'Copied';
			window.setTimeout( function () {
				button.textContent = old;
			}, 1500 );
		} );
	} );
}() );
