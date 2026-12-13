/**
 * Human Confidence for the page.
 *
 * Asks the site for a new page id and the address of the 51Degrees client
 * script, which carries the page's transaction. The request is made by the
 * page and is never cached, so a cached page never shares a page id. When
 * the client script first completes, the sealed result goes back to the
 * site with the page id, and the site redeems it. A page id redeems once,
 * so later completions send nothing.
 *
 * The client script defines its own global fod. The plugin's fod stays the
 * global one, so the page code below is the only user of the client
 * script's fod.
 */
( function() {
	'use strict';

	const settings = window.fiftyonedegreesHumanConfidence;
	if ( ! settings || ! window.fetch || ! window.URLSearchParams ) {
		return;
	}

	function post( address, body ) {
		return window.fetch( address, {
			method: 'POST',
			body,
			credentials: 'same-origin',
			cache: 'no-store',
		} );
	}

	function send( page, data ) {
		const body = new URLSearchParams();
		body.set(
			'humanconfidence',
			( ( data && data.derived ) || {} ).humanconfidence || ''
		);
		body.set( 'humanconfidencepage', page.page );
		post( settings.redeem, body ).catch( function() {} );
	}

	function load( page ) {
		if ( ! page || ! page.page || ! page.script ) {
			return;
		}
		const siteFod = window.fod;
		const script = document.createElement( 'script' );
		script.src = page.script;
		script.async = true;
		script.onload = function() {
			const pageFod = window.fod;
			window.fod = siteFod;
			if ( ! pageFod || pageFod === siteFod || ! pageFod.complete ) {
				return;
			}
			let sent = false;
			pageFod.complete( function( data ) {
				if ( sent ) {
					return;
				}
				sent = true;
				send( page, data );
			} );
		};
		document.head.appendChild( script );
	}

	post( settings.page )
		.then( function( response ) {
			return response.status === 200 ? response.json() : null;
		} )
		.then( load )
		.catch( function() {} );
}() );
