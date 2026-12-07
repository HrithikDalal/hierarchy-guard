/**
 * The block editor's warning before a save that changes subpage URLs.
 */
import { saveWarning } from '../common/copy';

/**
 * The warning to show before a save, from the server's answers: the page's
 * URL changes with a move (`urls_change`), its slug or parent is edited,
 * and it has subpages; it says whether the type is served.
 *
 * @param {Object|null} data      The page's hierarchy from the REST route, or null before it loads.
 * @param {boolean}     urlEdited Whether the slug or parent differs from the saved one.
 * @return {string} The warning, or '' for none.
 */
export function warningOf( data, urlEdited ) {
	if ( ! data || ! data.urls_change || ! urlEdited ) {
		return '';
	}
	if ( ! data.descendants.count ) {
		return '';
	}
	return saveWarning(
		data.descendants.count,
		data.descendants.capped,
		data.redirects.served
	);
}
