/**
 * The Bulk Edit warning: a new parent for selected pages that have subpages
 * changes the URLs of those subpages too.
 */
import { speak } from '@wordpress/a11y';
import config from '../common/config';
import contract from '../common/contract.json';
import { bulkEditWarning } from '../common/copy';

const BOX = 'hierarchy-guard-bulk-edit';

/**
 * How many selected rows are pages with subpages whose URLs a move changes
 * (their cell's data-urls-change) that the chosen
 * parent moves, from their Hierarchy cells, which hold each row's current
 * parent. Core skips a page chosen as its own
 * parent, so it isn't counted. A page chosen under one of its own subpages
 * is skipped by core too, but the screen doesn't hold the subtree to tell.
 *
 * @param {Document} doc    The list screen.
 * @param {string}   chosen The parent chosen in the form.
 * @return {number} Count.
 */
function parentsSelected( doc, chosen ) {
	let count = 0;
	doc.querySelectorAll(
		`#${ contract.CORE_LIST } input[name="${ contract.CORE_ROW_BOX }"]:checked`
	).forEach( ( box ) => {
		const cell = doc.querySelector(
			`#${ contract.CORE_ROW_ID }${ box.value } .${ contract.CLASS_CELL }`
		);
		if (
			cell &&
			Number( cell.dataset.children || 0 ) > 0 &&
			'1' === cell.dataset.urlsChange &&
			box.value !== chosen &&
			cell.dataset.parent !== chosen
		) {
			count++;
		}
	} );
	return count;
}

/**
 * Shows, updates or hides the warning above the Bulk Edit form's Update
 * button, as the Parent field and the selection stand.
 *
 * @param {Document} doc The list screen.
 */
export function updateBulkWarning( doc = window.document ) {
	const form = doc.getElementById( contract.CORE_BULK_EDIT );
	const parent =
		form &&
		form.querySelector( `select[name="${ contract.CORE_PARENT_FIELD }"]` );
	const bar = form && form.querySelector( `.${ contract.CORE_SAVE_BAR }` );
	if ( ! parent || ! bar ) {
		return;
	}
	const pages =
		'-1' !== parent.value ? parentsSelected( doc, parent.value ) : 0;
	let box = doc.getElementById( BOX );
	if ( ! pages ) {
		if ( box ) {
			box.hidden = true;
			parent.removeAttribute( 'aria-describedby' );
		}
		return;
	}
	if ( ! box ) {
		box = doc.createElement( 'div' );
		box.id = BOX;
		box.className = `notice notice-warning notice-alt inline ${ BOX }`;
		box.hidden = true;
		box.appendChild( doc.createElement( 'p' ) );
		bar.insertBefore( box, bar.firstChild );
	}
	const text = bulkEditWarning( pages, config.served );
	const changed = box.hidden || box.firstChild.textContent !== text;
	box.firstChild.textContent = text;
	box.hidden = false;
	parent.setAttribute( 'aria-describedby', BOX );
	if ( changed ) {
		speak( text, 'polite' );
	}
}

/**
 * Watches the Bulk Edit form's Parent field, and the selection it edits.
 *
 * @param {Document} doc The list screen.
 */
export default function bindBulkEdit( doc = window.document ) {
	doc.addEventListener( 'change', ( event ) => {
		if (
			event.target.matches(
				`#${ contract.CORE_BULK_EDIT } select[name="${ contract.CORE_PARENT_FIELD }"], #${ contract.CORE_LIST } input[name="${ contract.CORE_ROW_BOX }"], .check-column input[id^="cb-select-all-"]`
			)
		) {
			updateBulkWarning( doc );
		}
	} );
	doc.addEventListener( 'click', ( event ) => {
		// Core's own handler on the button takes the page out of the
		// selection and removes its line first, so the button is detached
		// by now and only its own class still matches.
		if ( event.target.closest( '.ntdelbutton' ) ) {
			window.setTimeout( () => updateBulkWarning( doc ), 0 );
		}
	} );
}
