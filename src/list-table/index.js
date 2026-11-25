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
import { rowTitle } from './trash-choice';
import contract from '../common/contract.json';
import '../common/modal.scss';
import './list-table.scss';

/**
 * A row's Hierarchy cell, or null.
 *
 * @param {number} id Post ID.
 * @return {HTMLElement|null} Cell.
 */
const cellOf = ( id ) =>
	window.document.querySelector(
		`#${ contract.CORE_ROW_ID }${ id } .${ contract.CLASS_CELL }`
	);

/**
 * A row's live child count, from the Hierarchy column's cell, at most the cap.
 *
 * @param {number} id Post ID.
 * @return {number} Count.
 */
function childCount( id ) {
	const cell = cellOf( id );
	return cell ? Number( cell.dataset.children || 0 ) : 0;
}

/**
 * Whether a row has more children than the cap, from its Hierarchy cell.
 *
 * @param {number} id Post ID.
 * @return {boolean} Whether capped.
 */
function childrenCapped( id ) {
	const cell = cellOf( id );
	return !! cell && '1' === cell.dataset.capped;
}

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
		const children = id ? childCount( id ) : 0;
		if ( ! children ) {
			return;
		}
		event.preventDefault();
		open( ( close ) => (
			<TrashDialog
				ids={ [ id ] }
				selected={ 1 }
				withChildren={ 1 }
				title={ rowTitle( window.document, id ) }
				children={ children }
				capped={ childrenCapped( id ) }
				onCancel={ close }
				onConfirm={ ( policy ) => {
					const url = new window.URL( link.href );
					if ( policy ) {
						url.searchParams.set( contract.PARAM_POLICY, policy );
					}
					window.location.href = url.toString();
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
		const parents = selected.filter( ( id ) => childCount( id ) > 0 );
		if ( ! parents.length ) {
			return;
		}
		event.preventDefault();
		open( ( close ) => (
			<TrashDialog
				ids={ parents }
				selected={ selected.length }
				withChildren={ parents.length }
				title={
					1 === selected.length
						? rowTitle( window.document, selected[ 0 ] )
						: ''
				}
				children={
					1 === selected.length ? childCount( selected[ 0 ] ) : 0
				}
				capped={
					1 === selected.length && childrenCapped( selected[ 0 ] )
				}
				onCancel={ close }
				onConfirm={ ( policy ) => {
					if ( policy ) {
						const input = window.document.createElement( 'input' );
						input.type = 'hidden';
						input.name = contract.PARAM_POLICY;
						input.value = policy;
						form.appendChild( input );
					}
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
