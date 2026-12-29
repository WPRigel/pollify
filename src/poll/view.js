/**
 * Poll frontend handler.
 *
 * @package
 */

/* global pollify */
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { sanitize } from 'dompurify';

const Poll = {
	init() {
		const pollWrappers = document.querySelectorAll( '.pollify-poll-form' );

		// Loop through each form and attach submit event listeners.
		pollWrappers.forEach( ( pollWrapper ) => {
			const pollForm = pollWrapper.querySelector( 'form' );
			pollForm?.addEventListener( 'submit', Poll.submit );
		} );
	},

	/**
	 * Check if user has already voted (for anonymous voting).
	 *
	 * @param {string} pollId The poll ID.
	 * @param {string} method The storage method (localStorage, sessionStorage, cookie).
	 * @return {boolean} True if already voted, false otherwise.
	 */
	hasVoted( pollId, method ) {
		const key = `pollify_voted_${ pollId }`;

		switch ( method ) {
			case 'localStorage':
				return localStorage.getItem( key ) !== null;
			case 'sessionStorage':
				return sessionStorage.getItem( key ) !== null;
			case 'cookie':
				return (
					document.cookie
						.split( '; ' )
						.find( ( row ) => row.startsWith( `${ key }=` ) ) !==
					undefined
				);
			default:
				return false;
		}
	},

	/**
	 * Mark user as voted (for anonymous voting).
	 *
	 * @param {string} pollId The poll ID.
	 * @param {string} method The storage method (localStorage, sessionStorage, cookie).
	 */
	markAsVoted( pollId, method ) {
		const key = `pollify_voted_${ pollId }`;
		const value = Date.now().toString();

		switch ( method ) {
			case 'localStorage':
				localStorage.setItem( key, value );
				break;
			case 'sessionStorage':
				sessionStorage.setItem( key, value );
				break;
			case 'cookie':
				// Set cookie with 30 days expiration
				const expirationDays = 30;
				const date = new Date();
				date.setTime(
					date.getTime() + expirationDays * 24 * 60 * 60 * 1000
				);
				const expires = `expires=${ date.toUTCString() }`;
				document.cookie = `${ key }=${ value }; ${ expires }; path=/; SameSite=Strict`;
				break;
		}
	},

	sanitizeHTML( html ) {
		return sanitize( html, { USE_PROFILES: { html: true } } );
	},

	/**
	 * Check that a link target is a normal web address.
	 *
	 * @param {string} url The URL to check.
	 * @return {boolean} True for http and https URLs, false for anything else.
	 */
	isWebUrl( url ) {
		try {
			return [ 'http:', 'https:' ].includes(
				new URL( url, window.location.href ).protocol
			);
		} catch {
			return false;
		}
	},

	showLoginPopup( loginUrl, message ) {
		document.querySelector( '.pollify-login-popup' )?.remove();

		const overlay = document.createElement( 'div' );
		overlay.className = 'pollify-login-popup';
		Object.assign( overlay.style, {
			position: 'fixed',
			inset: '0',
			background: 'rgba(0,0,0,0.5)',
			display: 'flex',
			alignItems: 'center',
			justifyContent: 'center',
			zIndex: '99999',
		} );

		const previouslyFocused = document.activeElement;
		const inner = document.createElement( 'div' );
		inner.setAttribute( 'role', 'dialog' );
		inner.setAttribute( 'aria-modal', 'true' );
		inner.setAttribute( 'aria-label', 'Login required' );
		inner.className = 'pollify-login-popup-inner';
		Object.assign( inner.style, {
			background: '#fff',
			padding: '24px 28px',
			borderRadius: '6px',
			maxWidth: '360px',
			width: '90%',
			position: 'relative',
			textAlign: 'center',
		} );

		const closeBtn = document.createElement( 'button' );
		closeBtn.className = 'pollify-login-popup-close';
		closeBtn.type = 'button';
		closeBtn.setAttribute( 'aria-label', 'Close' );
		closeBtn.textContent = '\u00D7';
		Object.assign( closeBtn.style, {
			position: 'absolute',
			top: '8px',
			right: '12px',
			background: 'none',
			border: 'none',
			fontSize: '20px',
			cursor: 'pointer',
			lineHeight: '1',
		} );

		const p = document.createElement( 'p' );
		p.style.margin = '0';
		p.textContent = message || 'Please log in to vote';

		if ( Poll.isWebUrl( loginUrl ) ) {
			const link = document.createElement( 'a' );
			link.href = loginUrl;
			link.textContent = 'Login';
			p.append( ' ', link );
		}

		inner.appendChild( closeBtn );
		inner.appendChild( p );
		overlay.appendChild( inner );

		const closePopup = () => {
			overlay.remove();
			document.removeEventListener( 'keydown', onKeydown );
			previouslyFocused?.focus?.();
		};
		const onKeydown = ( e ) => {
			if ( e.key === 'Escape' ) {
				closePopup();
			} else if ( e.key === 'Tab' ) {
				const focusable = inner.querySelectorAll( 'button, a[href]' );
				const first = focusable[ 0 ];
				const last = focusable[ focusable.length - 1 ];
				if ( e.shiftKey && document.activeElement === first ) {
					e.preventDefault();
					last.focus();
				} else if ( ! e.shiftKey && document.activeElement === last ) {
					e.preventDefault();
					first.focus();
				}
			}
		};
		document.addEventListener( 'keydown', onKeydown );
		overlay.addEventListener( 'click', ( e ) => {
			if (
				e.target === overlay ||
				e.target.classList.contains( 'pollify-login-popup-close' )
			) {
				closePopup();
			}
		} );

		document.body.appendChild( overlay );
		closeBtn.focus();
	},

	startLoading( element ) {
		const formWrapper = element.closest( '.pollify-poll-form' );
		const html = `<div class="loader-wrapper"><div class="loader"></div></div>`;

		// Add style css opacity to .wp-block-pollify-poll class wrapper.
		formWrapper.style.opacity = '0.5';

		// Insert the loading html into the form.
		formWrapper.insertAdjacentHTML(
			'afterbegin',
			this.sanitizeHTML( html )
		);
	},

	removeLoading( element ) {
		const formWrapper = element.closest( '.pollify-poll-form' );

		// Remove the loading html from the form.
		formWrapper.querySelector( '.loader-wrapper' )?.remove();

		// Remove style css opacity from .wp-block-pollify-poll class wrapper.
		formWrapper.style.opacity = '1';
	},

	addError( element, error ) {
		const formWrapper = element.closest( '.pollify-poll-form' );
		const html = `<div class="errors" role="alert">
			<div class="message">${ error }</div>
			<button type="button" class="close" aria-label="Dismiss error">&#x2715;</button>
		</div>`;

		// Remove the existing errors html from the form.
		formWrapper.querySelector( '.errors' )?.remove();

		// Insert the errors html into the form.
		formWrapper.insertAdjacentHTML(
			'afterbegin',
			this.sanitizeHTML( html )
		);

		// Add event listener to close the error message.
		formWrapper
			.querySelector( '.errors .close' )
			.addEventListener( 'click', () => {
				formWrapper.querySelector( '.errors' ).remove();
			} );
	},

	addResonseMessage( element, message ) {
		const mainWrapper = element.closest( '.pollify-poll-form' );
		const html = `<div class="response-message" role="status" tabindex="-1">${ message }</div>`;

		// Remove the existing response html from the form.
		mainWrapper.querySelector( '.submit-button-wrapper' )?.remove();

		// Insert the response html into the form.
		mainWrapper.insertAdjacentHTML(
			'beforeend',
			this.sanitizeHTML( html )
		);
		mainWrapper.querySelector( '.response-message' )?.focus();
	},

	/**
	 * Submit form handler.
	 *
	 * @param {Object} event The event object.
	 */
	submit( event ) {
		// Handle form submission using formData.
		event.preventDefault();

		const formData = new FormData( event.target );
		const pollId = formData.get( 'poll-client-id' );

		// Poll ID is a UUID string — only check it is non-empty.
		if ( ! pollId || typeof pollId !== 'string' || pollId.trim() === '' ) {
			return;
		}

		// Check if anonymous voting and duplicate prevention are enabled.
		const form = event.target;
		const anonymousVoting =
			form.getAttribute( 'data-anonymous-voting' ) === '1';
		const allowDuplicatePrevention =
			form.getAttribute( 'data-allow-duplicate-prevention' ) === '1';
		const votingMethod =
			form.getAttribute( 'data-voting-method' ) || 'localStorage';
		const requireLogin = form.getAttribute( 'data-require-login' ) === '1';
		const loginUrl = form.getAttribute( 'data-login-url' );

		// If requireLogin is on and user is not logged in (loginUrl set), show popup.
		if ( requireLogin && loginUrl ) {
			Poll.showLoginPopup(
				loginUrl,
				form.getAttribute( 'data-login-message' )
			);
			return;
		}

		// If requireLogin is on, skip client-side duplicate check (server handles it via user_id).
		// If anonymous voting AND duplicate prevention are enabled, check if user has already voted.
		if (
			! requireLogin &&
			anonymousVoting &&
			allowDuplicatePrevention &&
			Poll.hasVoted( pollId, votingMethod )
		) {
			Poll.addError(
				event.target,
				__( 'You have already voted.', 'poll-creator' )
			);
			return;
		}

		// Check if the poll-option is checkbox or radio.
		// Depending on type get the form values.
		let pollOptions = [];

		if ( formData.get( 'poll-option' ) ) {
			pollOptions = formData.getAll( 'poll-option' );
		} else if ( formData.get( 'poll-option[]' ) ) {
			pollOptions = formData.getAll( 'poll-option[]' );
		}

		Poll.startLoading( event.target );

		// Need to send API request to vote. If the page came from a long-lived
		// cache the embedded nonce may be expired — refresh it once and retry.
		const sendVote = ( nonce ) =>
			apiFetch( {
				path: `/pollify/v1/vote/${ pollId }`,
				method: 'POST',
				data: {
					options: pollOptions,
					nonce,
				},
			} );

		sendVote( pollify.nonce )
			.catch( ( error ) => {
				if ( error.code !== 'invalid_nonce' ) {
					throw error;
				}

				return apiFetch( { path: '/pollify/v1/nonce' } ).then(
					( res ) => {
						pollify.nonce = res.nonce;
						return sendVote( res.nonce );
					}
				);
			} )
			.then( ( response ) => {
				const element = event.target;

				Poll.removeLoading( event.target );

				// If anonymous voting AND duplicate prevention are enabled, mark user as voted.
				// Skip when requireLogin is on (server handles duplicate check via user_id).
				if (
					! requireLogin &&
					anonymousVoting &&
					allowDuplicatePrevention
				) {
					Poll.markAsVoted( pollId, votingMethod );
				}

				// Check the the resultTemplate is define and not empty.
				if ( response.resultTemplate ) {
					const wrapper = element.closest( 'form.poll-form' );
					wrapper.innerHTML = Poll.sanitizeHTML(
						response.resultTemplate
					);
					wrapper.setAttribute( 'tabindex', '-1' );
					wrapper.focus();
				} else {
					Poll.addResonseMessage(
						element,
						response.settings.confirmationMessage
					);
				}
			} )
			.catch( ( error ) => {
				// Remove the loading html from the content.
				Poll.removeLoading( event.target );

				// Add error message to the content.
				Poll.addError( event.target, error.message );
			} );
	},
};

document.addEventListener( 'DOMContentLoaded', () => {
	Poll.init();
} );
