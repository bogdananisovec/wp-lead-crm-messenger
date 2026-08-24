( function () {
	'use strict';

	function wakeWorker() {
		var config = window.leadCrmAdmin || {};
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

	function detectCounterId( html ) {
		var match = String( html || '' ).match( /ym\(\s*(\d{5,12})\s*,\s*['"]init['"]/ ) || String( html || '' ).match( /mc\.yandex\.[^/]+\/watch\/(\d{5,12})/ );
		return match ? match[ 1 ] : '';
	}

	function metrikaStatus( message, isError ) {
		var status = document.querySelector( '[data-lead-crm-metrika-status]' );
		if ( status ) {
			status.textContent = message;
			status.style.color = isError ? '#b32d2e' : '#008a20';
		}
	}

	function checkMetrika( button ) {
		var config = window.leadCrmAdmin || {};
		var field = document.getElementById( 'lead-crm-metrika-counter' );
		if ( ! field || ! config.workerUrl || ! config.registrationToken || ! window.fetch ) {
			metrikaStatus( 'Не заполнены настройки Worker.', true );
			return;
		}
		button.disabled = true;
		metrikaStatus( 'Ищу счётчик…', false );
		var counterPromise = /^\d{5,12}$/.test( field.value.trim() )
			? Promise.resolve( field.value.trim() )
			: fetch( config.siteUrl.replace( /\/$/, '' ) + '/', { credentials: 'same-origin' } )
				.then( function ( response ) { return response.text(); } )
				.then( detectCounterId );

		counterPromise.then( function ( counterId ) {
			if ( ! counterId ) {
				throw new Error( 'Счётчик в коде сайта не найден.' );
			}
			field.value = counterId;
			metrikaStatus( 'Проверяю доступ и цели…', false );
			return fetch( config.workerUrl.replace( /\/$/, '' ) + '/metrika/check', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					registration_token: config.registrationToken,
					counter_id: counterId,
					goals: config.metrikaGoals || {}
				} ),
				mode: 'cors'
			} );
		} ).then( function ( response ) {
			return response.json().then( function ( data ) {
				if ( ! response.ok || ! data.ok ) {
					throw new Error( data.error || ( 'HTTP ' + response.status ) );
				}
				return data;
			} );
		} ).then( function ( data ) {
			metrikaStatus( 'Подключено: ' + ( data.counter_name || ( 'счётчик ' + data.counter_id ) ) + '. Сохраните настройки.', false );
		} ).catch( function ( error ) {
			metrikaStatus( 'Ошибка: ' + error.message, true );
		} ).finally( function () {
			button.disabled = false;
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var metrikaButton = event.target.closest( '[data-lead-crm-metrika-check]' );
		if ( metrikaButton ) {
			event.preventDefault();
			checkMetrika( metrikaButton );
			return;
		}
		var button = event.target.closest( '[data-lead-crm-copy]' );
		if ( ! button ) {
			return;
		}
		var field = document.querySelector( button.getAttribute( 'data-lead-crm-copy' ) );
		if ( ! field ) {
			return;
		}
		field.select();
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( field.value ).catch( function () {} );
		} else {
			document.execCommand( 'copy' );
		}
		button.textContent = 'Скопировано';
	} );

	if ( document.body.classList.contains( 'post-type-design_lead' ) || document.body.classList.contains( 'post-php' ) ) {
		wakeWorker();
	}
}() );
