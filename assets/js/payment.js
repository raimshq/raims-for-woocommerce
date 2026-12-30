( function ( messages ) {
	'use strict';

	const liveStatuses = [ 'pending', 'ready', 'awaiting_confirmation' ];

	function attach( panel ) {
		const title = panel.querySelector( '[data-raims-title]' );
		const statusMessage = panel.querySelector( '[data-raims-message]' );
		const details = panel.querySelector( '[data-raims-details]' );
		const retry = panel.querySelector( '[data-raims-retry]' );
		const imageContainer = panel.querySelector( '[data-raims-image]' );
		const qrImage = imageContainer.querySelector( 'img' );
		const copyContainer = panel.querySelector( '[data-raims-copy]' );
		const copyButton = copyContainer.querySelector( 'button' );
		const codeDetails = copyContainer.querySelector( '[data-raims-code]' );
		const copyCode = codeDetails.querySelector( 'textarea' );
		const manualFeedback = codeDetails.querySelector( '[data-raims-copy-manual]' );
		const copyFeedback = panel.querySelector( '[data-raims-copy-feedback]' );
		const expiryContainer = panel.querySelector( '[data-raims-expiry]' );
		const expiryTime = expiryContainer.querySelector( 'time' );
		const reconcileUntil = Number( panel.dataset.reconcileUntil ) * 1000;
		let pageLifecycle = new AbortController();
		let expiryTimer;
		let copyResetTimer;
		let copying = false;

		const headers = { 'X-WP-Nonce': panel.dataset.nonce };
		if ( panel.dataset.orderKey ) {
			headers[ 'X-Raims-Order-Key' ] = panel.dataset.orderKey;
		}

		codeDetails.addEventListener( 'toggle', () => {
			if ( ! codeDetails.open ) {
				manualFeedback.textContent = '';
			}
		} );

		function resetCopyConfirmation() {
			window.clearTimeout( copyResetTimer );
			copyFeedback.textContent = '';
			copyButton.removeAttribute( 'aria-disabled' );
		}

		copyButton.hidden = false;
		copyButton.addEventListener( 'click', async () => {
			const code = copyCode.value;
			if ( ! code || copying || copyButton.getAttribute( 'aria-disabled' ) === 'true' ) {
				return;
			}

			const { signal } = pageLifecycle;
			copying = true;
			copyFeedback.textContent = '';
			manualFeedback.textContent = '';
			try {
				await navigator.clipboard.writeText( code );
				if ( ! signal.aborted && copyCode.value === code ) {
					copyButton.setAttribute( 'aria-disabled', 'true' );
					copyFeedback.textContent = messages.copied;
					copyResetTimer = window.setTimeout( resetCopyConfirmation, 3000 );
				}
			} catch {
				if ( ! signal.aborted && copyCode.value === code ) {
					codeDetails.open = true;
					copyCode.focus();
					copyCode.select();
					manualFeedback.textContent = messages.copy_fallback;
				}
			} finally {
				copying = false;
			}
		} );

		function render( payment ) {
			const ready = payment.status === 'ready';
			const copy = ready && typeof payment.copy_paste === 'string' ? payment.copy_paste : '';
			const qr = ready && typeof payment.qr_code_base64 === 'string' ? payment.qr_code_base64 : '';
			const hasImage = qr.length <= 500000 && /^iVBORw0KGgo[A-Za-z0-9+/]*={0,2}$/.test( qr );
			const expiry = ready ? new Date( Number( payment.expires_at ) * 1000 ) : null;
			const hasExpiry = expiry !== null && expiry.getTime() > 0;
			if ( hasExpiry && expiry.getTime() <= Date.now() ) {
				render( { status: 'expired' } );
				return;
			}

			if ( panel.dataset.status !== payment.status ) {
				panel.dataset.status = payment.status;
				title.textContent = ready ? messages.ready_title : messages.title;
				statusMessage.textContent = messages[ payment.status ];
			}
			if ( retry ) {
				retry.hidden = payment.status !== 'quota_exhausted';
			}
			if ( copyCode.value !== copy ) {
				copyCode.value = copy;
				copyCode.defaultValue = copy;
				resetCopyConfirmation();
				manualFeedback.textContent = '';
			}
			if ( ! copy ) {
				codeDetails.open = false;
			}
			if ( hasImage ) {
				const source = 'data:image/png;base64,' + qr;
				if ( qrImage.getAttribute( 'src' ) !== source ) {
					qrImage.src = source;
				}
			} else {
				qrImage.removeAttribute( 'src' );
			}
			if ( hasExpiry && Date.parse( expiryTime.dateTime ) !== expiry.getTime() ) {
				expiryTime.dateTime = expiry.toISOString();
				expiryTime.textContent = window.wp.date.dateI18n( messages.expiry_format, expiry );
			}
			if ( ! hasExpiry ) {
				expiryTime.removeAttribute( 'datetime' );
				expiryTime.textContent = '';
			}

			imageContainer.hidden = ! hasImage;
			copyContainer.hidden = ! copy;
			expiryContainer.hidden = ! hasExpiry;
			details.hidden = ! ready;
			scheduleExpiry();
		}

		let timer;
		function scheduleExpiry() {
			window.clearTimeout( expiryTimer );
			const deadline = Date.parse( expiryTime.dateTime );
			if ( panel.dataset.status !== 'ready' || ! Number.isFinite( deadline ) ) {
				return;
			}

			const remaining = deadline - Date.now();
			if ( remaining <= 0 ) {
				render( { status: 'expired' } );
				return;
			}
			expiryTimer = window.setTimeout( scheduleExpiry, Math.min( remaining, 0x7fffffff ) );
		}

		async function update() {
			const { signal } = pageLifecycle;
			const status = panel.dataset.status;
			const reconcilingExpired = status === 'expired' && Date.now() < reconcileUntil;
			if ( ! liveStatuses.includes( status ) && ! reconcilingExpired ) {
				return;
			}

			if ( ! document.hidden ) {
				try {
					const response = await fetch( panel.dataset.endpoint, { headers, credentials: 'same-origin', cache: 'no-store', signal } );
					if ( signal.aborted ) {
						return;
					}
					if ( [ 401, 403, 404 ].includes( response.status ) ) {
						render( { status: 'unauthorized' } );
						delete panel.dataset.orderKey;
						return;
					}
					if ( response.ok ) {
						const payment = await response.json();
						if ( ! signal.aborted && [ ...liveStatuses, 'paid', 'refunded', 'failed', 'expired', 'issuance_review', 'financial_review', 'quota_exhausted' ].includes( payment.status ) ) {
							render( payment );
						}
					}
				} catch {
					// Preserve the checkout details through a temporary network failure.
				}
			}
			if ( ! signal.aborted ) {
				timer = window.setTimeout( update, panel.dataset.status === 'expired' ? 60000 : 10000 );
			}
		}

		scheduleExpiry();
		timer = window.setTimeout( update, 5000 );
		window.addEventListener( 'pagehide', () => {
			pageLifecycle.abort();
			resetCopyConfirmation();
			window.clearTimeout( expiryTimer );
			window.clearTimeout( timer );
		} );
		window.addEventListener( 'pageshow', ( event ) => {
			if ( event.persisted ) {
				pageLifecycle = new AbortController();
				scheduleExpiry();
				update();
			}
		} );
	}

	document.querySelectorAll( '.raims-wc-payment' ).forEach( attach );
} )( window.raimsWcPayment );
