/**
 * The list screen: the trash dialog, the Quick Edit and Bulk Edit warnings, the redirects
 * modal behind the URLs notice, the filter subtitle and the nudge. The Tree
 * view has a bundle of its own.
 */
import domReady from '@wordpress/dom-ready';
import { dismissNudge } from '../common/api';
import { open } from '../common/mount';
import RedirectsModal from '../common/redirects-modal';
import bindBulkEdit from './bulk-edit';
import bindQuickEdit from './quick-edit';
import TrashDialog from './trash-dialog';
import {
	choiceField,
	linkWithChoice,
	rowFacts,
	rowTitle,
} from './trash-choice';
import config from '../common/config';
import contract from '../common/contract.json';
import '../common/modal.scss';
import './list-table.scss';

/**
 * Moves the "Subpages of …" sentence beside the heading, the way core shows
 * search results, and the URLs notice under core's trash notice.
 */
function arrangeHeader() {
	const end = window.document.querySelector( '.wp-header-end' );
	const under = window.document.querySelector( `.${ contract.CLASS_UNDER }` );
	if ( under && end ) {
		under.classList.add( 'subtitle' );
		end.parentNode.insertBefore( under, end );
	}
	const urls = window.document.querySelector( `.${ contract.CLASS_URLS }` );
	const message = window.document.getElementById( 'message' );
	if ( urls && message ) {
		message.after( urls );
	}
}

/**
 * Asks before the row action trashes a page with subpages.
 */
function bindRowTrash() {
	window.document.addEventListener( 'click', ( event ) => {
		const link = event.target.closest(
			`#the-list .${ contract.CORE_ROW_ACTIONS } .${ contract.CORE_TRASH_ACTION } a`
		);
		if ( ! link || event.defaultPrevented ) {
			return;
		}
		const row = link.closest( 'tr' );
		const id = row
			? Number( row.id.replace( contract.CORE_ROW_ID, '' ) )
			: 0;
		const facts = id ? rowFacts( window.document, id ) : null;
		if ( ! facts || ! facts.children ) {
			return;
		}
		event.preventDefault();
		open( ( close ) => (
			<TrashDialog
				ids={ [ id ] }
				selected={ 1 }
				withChildren={ 1 }
				title={ rowTitle( window.document, id ) }
				children={ facts.children }
				capped={ facts.capped }
				policy={ facts.policy }
				onCancel={ close }
				onConfirm={ ( policy ) => {
					window.location.href = linkWithChoice( link.href, policy );
				} }
			/>
		) );
	} );
}

/**
 * Asks before the bulk action trashes pages with subpages.
 */
function bindBulkTrash() {
	const form = window.document.getElementById( 'posts-filter' );
	if ( ! form ) {
		return;
	}
	form.addEventListener( 'submit', ( event ) => {
		// Only the Apply buttons run a bulk action; Filter and Search submit the same form.
		const submitter = event.submitter;
		if (
			! submitter ||
			! [ 'doaction', 'doaction2' ].includes( submitter.id )
		) {
			return;
		}
		const action = form.querySelector( 'select[name="action"]' );
		if ( ! action || 'trash' !== action.value ) {
			return;
		}
		const selected = Array.from(
			form.querySelectorAll(
				`input[name="${ contract.CORE_ROW_BOX }"]:checked`
			)
		).map( ( box ) => Number( box.value ) );
		const parents = selected.filter( ( id ) => {
			const facts = rowFacts( window.document, id );
			return !! facts && facts.children > 0;
		} );
		if ( ! parents.length ) {
			return;
		}
		event.preventDefault();
		// One selected page is stated as its row says; several, by the site's policy until the preview arrives.
		const one =
			1 === selected.length
				? rowFacts( window.document, selected[ 0 ] )
				: null;
		open( ( close ) => (
			<TrashDialog
				ids={ parents }
				selected={ selected.length }
				withChildren={ parents.length }
				title={ one ? rowTitle( window.document, selected[ 0 ] ) : '' }
				children={ one ? one.children : 0 }
				capped={ !! one && one.capped }
				policy={ one ? one.policy : config.policy }
				onCancel={ close }
				onConfirm={ ( policy ) => {
					form.appendChild( choiceField( window.document, policy ) );
					form.submit();
				} }
			/>
		) );
	} );
}

/**
 * Turns the URLs notice's download link into the button that opens the modal.
 */
function bindViewRedirects() {
	window.document
		.querySelectorAll( `a.${ contract.CLASS_VIEW_REDIRECTS }` )
		.forEach( ( link ) => {
			const button = window.document.createElement( 'button' );
			button.type = 'button';
			button.className = `button-link ${ contract.CLASS_VIEW_REDIRECTS }`;
			button.setAttribute( 'aria-haspopup', 'dialog' );
			button.textContent = link.dataset.label || link.textContent;
			const source = { change: link.dataset.change };
			button.addEventListener( 'click', () =>
				open( ( close ) => (
					<RedirectsModal source={ source } onClose={ close } />
				) )
			);
			link.replaceWith( button );
		} );
}

/**
 * Remembers that the nudge was dismissed.
 */
function bindNudge() {
	window.document.addEventListener( 'click', ( event ) => {
		if (
			event.target.closest( `.${ contract.CLASS_NUDGE } .notice-dismiss` )
		) {
			dismissNudge().catch( () => {} );
		}
	} );
}

domReady( () => {
	arrangeHeader();
	bindRowTrash();
	bindBulkTrash();
	bindViewRedirects();
	bindNudge();
	bindQuickEdit();
	bindBulkEdit();
} );
