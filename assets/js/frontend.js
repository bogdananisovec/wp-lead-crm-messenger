( function () {
	'use strict';

	function normalizeMessenger( value ) {
		try {
			value = decodeURIComponent( value || '' );
		} catch ( error ) {}
		value = value.toLowerCase();
		if ( value.indexOf( 'макс' ) !== -1 || /(^|\W)max(\W|$)/.test( value ) ) {
			return 'max';
		}
		if ( value.indexOf( 'телеграм' ) !== -1 || value.indexOf( 'telegram' ) !== -1 || value === 'tg' ) {
			return 'telegram';
		}
		return '';
	}

	function updateSubmitLabel( input ) {
		var form = input.closest( 'form' );
		var channel = normalizeMessenger( input.value );
		var button = form ? form.querySelector( 'button[type="submit"], input[type="submit"]' ) : null;
		if ( ! button || ! channel ) {
			return;
		}
		var label = channel === 'max' ? 'Получить результат в MAX' : 'Получить результат в Telegram';
		if ( button.tagName === 'INPUT' ) {
			button.value = label;
		} else {
			button.textContent = label;
		}
	}

	var metrikaClientId = '';
	var metrikaRequest = null;

	function detectMetrikaCounterId() {
		var config = window.leadCrmMessenger || {};
		if ( /^\d{5,12}$/.test( String( config.metrikaCounterId || '' ) ) ) {
			return String( config.metrikaCounterId );
		}
		if ( ! config.metrikaAutoDetect ) {
			return '';
		}
		var counterId = '';
		document.querySelectorAll( 'script, noscript' ).forEach( function ( node ) {
			if ( counterId ) {
				return;
			}
			var content = ( node.textContent || '' ) + ' ' + ( node.getAttribute( 'src' ) || '' );
			var match = content.match( /ym\(\s*(\d{5,12})\s*,\s*['"]init['"]/ ) || content.match( /mc\.yandex\.[^/]+\/watch\/(\d{5,12})/ );
			if ( match ) {
				counterId = match[ 1 ];
			}
		} );
		return counterId;
	}

	function populateMetrikaFields( value ) {
		if ( ! value ) {
			return;
		}
		document.querySelectorAll( 'form' ).forEach( function ( form ) {
			var input = form.querySelector( 'input[name="metrika_client_id"]' );
			if ( ! input ) {
				input = document.createElement( 'input' );
				input.type = 'hidden';
				input.name = 'metrika_client_id';
				form.appendChild( input );
			}
			input.value = value;
		} );
	}

	function captureMetrikaClientId() {
		var config = window.leadCrmMessenger || {};
		if ( ! config.metrikaEnabled ) {
			return Promise.resolve( '' );
		}
		if ( metrikaClientId ) {
			return Promise.resolve( metrikaClientId );
		}
		if ( metrikaRequest ) {
			return metrikaRequest;
		}
		var counterId = detectMetrikaCounterId();
		if ( ! counterId || typeof window.ym !== 'function' ) {
			return Promise.resolve( '' );
		}
		metrikaRequest = new Promise( function ( resolve ) {
			var settled = false;
			var finish = function ( value ) {
				if ( settled ) {
					return;
				}
				settled = true;
				metrikaClientId = /^[A-Za-z0-9._-]{1,128}$/.test( String( value || '' ) ) ? String( value ) : '';
				populateMetrikaFields( metrikaClientId );
				resolve( metrikaClientId );
			};
			window.setTimeout( function () { finish( '' ); }, 1500 );
			try {
				window.ym( Number( counterId ), 'getClientID', finish );
			} catch ( error ) {
				finish( '' );
			}
		} );
		return metrikaRequest;
	}

	function wakeWorker() {
		var config = window.leadCrmMessenger || {};
		if ( ! config.relayMode || ! config.workerUrl || ! config.siteKey || ! window.fetch ) {
			return;
		}
		fetch( config.workerUrl.replace( /\/$/, '' ) + '/wake', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { site_key: config.siteKey } ),
			keepalive: true,
			mode: 'cors'
		} ).catch( function () {} );
	}

	document.addEventListener( 'change', function ( event ) {
		var input = event.target;
		if ( input instanceof HTMLInputElement && input.type === 'radio' && /messenger/i.test( input.name ) ) {
			updateSubmitLabel( input );
		}
	} );

	document.querySelectorAll( 'input[type="radio"][name*="messenger"]:checked' ).forEach( updateSubmitLabel );
	document.addEventListener( 'submit', function () {
		populateMetrikaFields( metrikaClientId );
		captureMetrikaClientId();
	}, true );
	captureMetrikaClientId();

	document.addEventListener( 'click', function ( event ) {
		var link = event.target.closest( '[data-lead-messenger-link]' );
		if ( ! link ) {
			return;
		}
		var messenger = normalizeMessenger( link.dataset.leadMessengerLink );
		var leadsConfig = window.designIntereraLeads || window.leadCrmMessenger || {};
		var fallbackUrl = link.href;
		if ( ! messenger || ! leadsConfig.ajaxUrl || ! leadsConfig.nonce || link.dataset.leadPending === '1' ) {
			return;
		}
		event.preventDefault();
		link.dataset.leadPending = '1';
		link.setAttribute( 'aria-busy', 'true' );
		captureMetrikaClientId().then( function ( clientId ) {
			var formData = new FormData();
			formData.append( 'action', 'design_interera_submit_lead' );
			formData.append( 'nonce', leadsConfig.nonce );
			formData.append( 'messenger_entry', '1' );
			formData.append( 'messenger', messenger );
			formData.append( 'form_context', 'messenger_link' );
			formData.append( 'source_title', document.title );
			formData.append( 'source_url', window.location.href );
			if ( clientId ) {
				formData.append( 'metrika_client_id', clientId );
			}
			return fetch( leadsConfig.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' } );
		} )
			.then( function ( response ) { return response.json(); } )
			.then( function ( response ) {
				wakeWorker();
				var messengers = response && response.data && response.data.messengers ? response.data.messengers : {};
				var action = messengers[ messenger ] || messengers.telegram || messengers.max || null;
				window.location.href = response && response.success && action && action.url ? action.url : fallbackUrl;
			} )
			.catch( function () { window.location.href = fallbackUrl; } )
			.finally( function () {
				delete link.dataset.leadPending;
				link.removeAttribute( 'aria-busy' );
			} );
	} );

	document.addEventListener( 'designIntereraLeadSubmitted', function ( event ) {
		wakeWorker();
		var detail = event.detail || {};
		var data = detail.response || detail;
		var messengers = data.messengers || {};
		var preferred = data.preferred_messenger || '';
		var config = window.leadCrmMessenger || {};
		var preferredAction = messengers[ preferred ] || messengers.telegram || messengers.max || null;
		if ( ! preferredAction || ! preferredAction.url ) {
			return;
		}
		if ( config.redirectAfterSubmit ) {
			window.location.assign( preferredAction.url );
			return;
		}
		window.requestAnimationFrame( function () {
			var dialog = document.querySelector( '.lead-success-modal--active .lead-success-modal__dialog' );
			if ( ! dialog || dialog.querySelector( '.lead-crm-success-actions' ) ) {
				return;
			}
			var actions = document.createElement( 'div' );
			actions.className = 'lead-crm-success-actions';
			Object.keys( messengers ).forEach( function ( key ) {
				var messenger = messengers[ key ];
				if ( ! messenger || ! messenger.url ) {
					return;
				}
				var actionLink = document.createElement( 'a' );
				actionLink.className = 'lead-crm-success-action lead-crm-success-action--' + key;
				actionLink.href = messenger.url;
				actionLink.target = '_blank';
				actionLink.rel = 'noopener';
				actionLink.textContent = messenger.label || key;
				actions.appendChild( actionLink );
			} );
			dialog.appendChild( actions );
		} );
	} );
}() );
