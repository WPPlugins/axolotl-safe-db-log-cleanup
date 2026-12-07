/* Axolotl Plugin Suite – Safe DB Log Cleanup admin: tabs, switches, safety prompt */
( function () {
	'use strict';

	/* ---------- Tabs (mit Merken via URL-Hash) ---------- */
	function activateTab( name ) {
		if ( ! name ) { return; }
		var found = false;
		document.querySelectorAll( '.axolotl-tab' ).forEach( function ( t ) {
			var active = t.getAttribute( 'data-axolotl-tab' ) === name;
			if ( active ) { found = true; }
			t.classList.toggle( 'is-active', active );
			t.setAttribute( 'aria-selected', active ? 'true' : 'false' );
		} );
		if ( ! found ) { return; }
		document.querySelectorAll( '.axolotl-tabpanel' ).forEach( function ( p ) {
			p.hidden = p.getAttribute( 'data-axolotl-panel' ) !== name;
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var trigger = e.target.closest( '[data-axolotl-tab]' );
		if ( ! trigger ) { return; }
		e.preventDefault();
		var name = trigger.getAttribute( 'data-axolotl-tab' );
		activateTab( name );
		try { history.replaceState( null, '', '#' + name ); } catch ( err ) {}
	} );

	window.addEventListener( 'hashchange', function () {
		var h = ( location.hash || '' ).replace( '#', '' );
		if ( h && document.querySelector( '[data-axolotl-panel="' + h + '"]' ) ) { activateTab( h ); }
	} );

	/* ---------- Optische Schalter (steuern eine versteckte Checkbox) ---------- */
	document.addEventListener( 'click', function ( e ) {
		var sw = e.target.closest( '.axolotl-switch-wrap' );
		if ( ! sw ) { return; }
		// Klick direkt auf die (versteckte) Checkbox nicht doppelt umschalten.
		if ( e.target && e.target.matches( 'input[type="checkbox"]' ) ) { return; }
		var box = sw.querySelector( 'input[type="checkbox"]' );
		var vis = sw.querySelector( '.axolotl-switch' );
		if ( ! box ) { return; }
		box.checked = ! box.checked;
		if ( vis ) { vis.classList.toggle( 'is-on', box.checked ); }
	} );

	/* ---------- Safety prompt before the manual cleanup ---------- */
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( ! form || form.id !== 'axsdlc-run-form' ) { return; }
		var t = window.axsdlcAdmin || {};
		var box = form.querySelector( 'input[name="axsdlc_confirmed_backup"]' );
		var sel = form.querySelector( 'select[name="axsdlc_retention"]' );
		if ( ! box || ! box.checked ) {
			window.alert( t.needBackup || '' );
			e.preventDefault();
			return;
		}
		var label = sel ? sel.options[ sel.selectedIndex ].text : '';
		if ( ! window.confirm( ( t.confirmRun || '' ) + '\n\n' + ( t.retention || '' ) + ' ' + label + '\n\n' + ( t.confirmEnd || '' ) ) ) {
			e.preventDefault();
		}
	} );

	/* ---------- Init: Tab aus Hash wiederherstellen ---------- */
	function init() {
		var hash = ( location.hash || '' ).replace( '#', '' );
		if ( hash && document.querySelector( '[data-axolotl-panel="' + hash + '"]' ) ) {
			activateTab( hash );
		}
	}
	if ( document.readyState !== 'loading' ) { init(); }
	else { document.addEventListener( 'DOMContentLoaded', init ); }
} )();
