/**
 * What follows a link: a click, or a middle-click, which opens the link in
 * a new tab with an auxclick and no click. Another button, as the right one
 * that opens a menu, follows nothing.
 */

/**
 * Calls the handler for every event that may follow a link on the page.
 *
 * @param {Document}               doc     The document.
 * @param {(event: Event) => void} handler Gets the click or the middle-click.
 */
export function onFollow( doc, handler ) {
	doc.addEventListener( 'click', handler );
	doc.addEventListener( 'auxclick', ( event ) => {
		if ( 1 === event.button ) {
			handler( event );
		}
	} );
}
