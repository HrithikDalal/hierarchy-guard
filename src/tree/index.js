/**
 * The Tree view's script: the tree grid on core's table, "Collapse all", and
 * "Back to the tree" beside a search's heading. A trash from a loaded row goes
 * through the list screen's own trash dialog.
 */
import { fetchHierarchy } from '../common/api';
import config from '../common/config';
import contract from '../common/contract.json';
import { createTree } from './tree';

/**
 * One page of a page's subpages, 50 at a time, without the editor panel's fields.
 *
 * @param {number} id   Page ID.
 * @param {number} page Page of its subpages, from 1.
 * @return {Promise<Object>} The page's subpages.
 */
const fetchChildren = ( id, page ) =>
	fetchHierarchy( id, page, contract.TREE_PER_PAGE, true );

/**
 * Sets up the Tree view, if the screen is one.
 *
 * @param {Document}                                      doc     The document.
 * @param {(id: number, page: number) => Promise<Object>} loadKin Loads one page of a page's subpages.
 * @return {Object|null} The tree's actions, or null.
 */
export default function bindTree(
	doc = window.document,
	loadKin = fetchChildren
) {
	// A search in the Tree view: "Back to the tree" goes beside core's "Search results for".
	const back = doc.querySelector( `.${ contract.CLASS_BACK }` );
	const subtitle = doc.querySelector(
		`.${ contract.CORE_WRAP } .${ contract.CORE_SUBTITLE }`
	);
	if ( back && subtitle ) {
		const separator = doc.createElement( 'span' );
		separator.setAttribute( 'aria-hidden', 'true' );
		separator.textContent = ' · ';
		subtitle.append( separator, ...back.childNodes );
		back.remove();
	}

	const data = doc.querySelector( `.${ contract.CLASS_TREE }` );
	const body = doc.getElementById( contract.CORE_LIST );
	if ( ! data || ! body ) {
		return null;
	}
	const tree = createTree( {
		body,
		data: data.dataset,
		cap: config.cap,
		fetchChildren: loadKin,
	} );
	if ( ! tree ) {
		return null;
	}

	const collapse = doc.querySelector( `a.${ contract.CLASS_COLLAPSE }` );
	if ( collapse ) {
		const button = doc.createElement( 'button' );
		button.type = 'button';
		button.className = `button-link ${ contract.CLASS_COLLAPSE }`;
		button.textContent = collapse.textContent;
		button.addEventListener( 'click', () => tree.collapseAll() );
		collapse.replaceWith( button );
	}
	return tree;
}
