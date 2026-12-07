/**
 * What the block editor plugin decides from the editor's state: when it
 * loads the page's hierarchy, and when a save is one whose change it
 * announces.
 */

/**
 * Whether something shows the hierarchy, so it is loaded: the open panel,
 * or the warning before a save of an edited slug or parent, on a saved
 * page of a supported type.
 *
 * @param {boolean} supported Whether the page's type is supported.
 * @param {Object}  edited    The editor's state: postId, opened, urlEdited.
 * @return {boolean} Whether to load it.
 */
export function needsHierarchy( supported, edited ) {
	return (
		supported && !! edited.postId && ( edited.opened || edited.urlEdited )
	);
}

/**
 * One step of watching the saves. A save that is not an autosave and
 * starts with the slug or parent edited is marked; an autosave changes
 * nothing. When the marked save ends, the mark is cleared, and its change
 * is announced if it succeeded.
 *
 * @param {boolean} marked Whether a save with an edited slug or parent is running.
 * @param {Object}  editor The editor's state: saving, autosaving, saved, urlEdited.
 * @return {{marked: boolean, announce: boolean}} The mark now, and whether to announce.
 */
export function saveStep( marked, editor ) {
	if ( editor.saving && ! editor.autosaving ) {
		return { marked: marked || editor.urlEdited, announce: false };
	}
	if ( editor.saving || ! marked ) {
		return { marked, announce: false };
	}
	return { marked: false, announce: editor.saved };
}
