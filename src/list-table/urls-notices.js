/**
 * The URLs notices on the list screen. Each offers the redirects of one
 * change, and a later change replaces it, so a new notice takes the earlier
 * notices' links to theirs.
 */
import contract from '../common/contract.json';
import { noticeActions } from '../common/change-notice';

/**
 * A URLs notice as the list screen prints one (Notices::urls_notice()),
 * built from the server's model of it (Notices::change_notice()): its
 * sentence, then the actions noticeActions() gives it, as the block
 * editor's notice offers them: "View redirects" as a button, "Set up
 * redirects" as a link set apart with a dot.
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
	noticeActions( notice, onView ).forEach( ( action ) =>
		text.append(
			...( action.onClick
				? viewButton( doc, action )
				: setupLink( doc, action ) )
		)
	);
	return box;
}

/**
 * A notice's action that opens the change's redirects, as a button.
 *
 * @param {Document}                             doc    The document.
 * @param {{label: string, onClick: () => void}} action The action.
 * @return {Array<string|HTMLElement>} What follows the sentence.
 */
function viewButton( doc, action ) {
	const button = doc.createElement( 'button' );
	button.type = 'button';
	button.className = `button-link ${ contract.CLASS_VIEW_REDIRECTS }`;
	button.setAttribute( 'aria-haspopup', 'dialog' );
	button.textContent = action.label;
	button.addEventListener( 'click', action.onClick );
	return [ ' ', button ];
}

/**
 * A notice's action that leads elsewhere, as a link set apart with a dot.
 *
 * @param {Document}                     doc    The document.
 * @param {{label: string, url: string}} action The action.
 * @return {Array<string|HTMLElement>} What follows the sentence.
 */
function setupLink( doc, action ) {
	const divider = doc.createElement( 'span' );
	divider.className = contract.CLASS_DIVIDER;
	divider.setAttribute( 'aria-hidden', 'true' );
	divider.textContent = ' ·';
	const link = doc.createElement( 'a' );
	link.href = action.url;
	link.textContent = action.label;
	return [ divider, ' ', link ];
}

/**
 * Removes the link to its change's redirects from every URLs notice on the
 * screen: the View redirects button, or the CSV download it starts as.
 * What each notice says stays, with Set up redirects and its divider, so
 * it reads as the server's notice with no such link.
 *
 * @param {Document} doc The document.
 */
export function retireUrlsNotices( doc ) {
	doc.querySelectorAll(
		`.${ contract.CLASS_URLS } .${ contract.CLASS_VIEW_REDIRECTS }`
	).forEach( ( link ) => link.remove() );
}
