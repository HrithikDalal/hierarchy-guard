/**
 * The URLs notices on the list screen. Each offers the redirects of one
 * change, and a later change replaces it, so a new notice takes the earlier
 * notices' links to theirs.
 */
import { __ } from '@wordpress/i18n';
import contract from '../common/contract.json';

/**
 * A URLs notice as the list screen prints one (Notices::urls_notice()),
 * built from the server's model of it (Notices::change_notice()): its
 * sentence, then its "View redirects" button when the change is known,
 * then, whenever the model has it, "Set up redirects" set apart with a dot.
 *
 * @param {Document}                                                        doc    The document.
 * @param {{status: string, sentence: string, view: string, setup: string}} notice The notice.
 * @param {(() => void)|null}                                               onView Opens the change's redirects, or null when the change isn't known.
 * @return {HTMLElement} The notice.
 */
export function urlsNotice( doc, notice, onView ) {
	const box = doc.createElement( 'div' );
	box.className = `notice notice-${ notice.status } is-dismissible ${ contract.CLASS_URLS }`;
	const text = doc.createElement( 'p' );
	text.textContent = notice.sentence;
	box.appendChild( text );
	if ( onView && notice.view ) {
		const button = doc.createElement( 'button' );
		button.type = 'button';
		button.className = `button-link ${ contract.CLASS_VIEW_REDIRECTS }`;
		button.setAttribute( 'aria-haspopup', 'dialog' );
		button.textContent = notice.view;
		button.addEventListener( 'click', onView );
		text.append( ' ', button );
	}
	if ( notice.setup ) {
		const divider = doc.createElement( 'span' );
		divider.className = contract.CLASS_DIVIDER;
		divider.setAttribute( 'aria-hidden', 'true' );
		divider.textContent = ' ·';
		const setup = doc.createElement( 'a' );
		setup.href = notice.setup;
		setup.textContent = __( 'Set up redirects', 'hierarchy-guard' );
		text.append( divider, ' ', setup );
	}
	return box;
}

/**
 * Removes the link to its change's redirects from every URLs notice on the
 * screen: the View redirects button, or the CSV download it starts as, and
 * the notice's divider, which sets it apart from Set up redirects. What
 * each notice says stays, and a notice with no such link keeps its divider.
 *
 * @param {Document} doc The document.
 */
export function retireUrlsNotices( doc ) {
	doc.querySelectorAll(
		`.${ contract.CLASS_URLS } .${ contract.CLASS_VIEW_REDIRECTS }`
	).forEach( ( link ) => {
		link.closest( `.${ contract.CLASS_URLS }` )
			.querySelectorAll( `.${ contract.CLASS_DIVIDER }` )
			.forEach( ( divider ) => divider.remove() );
		link.remove();
	} );
}
