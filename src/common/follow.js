/**
 * What follows a link: a click, or a middle-click, which opens the link in
 * a new tab with an auxclick and no click. Another button, as the right one
 * that opens a menu, follows nothing. And what a form's submit leads to.
 * An event another handler already stopped leads nowhere, so nothing is
 * asked about it.
 */

/**
 * Calls the handler for every event that may follow a link on the page,
 * unless another handler already stopped it.
 *
 * @param {Document}               doc     The document.
 * @param {(event: Event) => void} handler Gets the click or the middle-click.
 */
export function onFollow( doc, handler ) {
	doc.addEventListener( 'click', ( event ) => {
		if ( ! event.defaultPrevented ) {
			handler( event );
		}
	} );
	doc.addEventListener( 'auxclick', ( event ) => {
		if ( 1 === event.button && ! event.defaultPrevented ) {
			handler( event );
		}
	} );
}

/**
 * Calls the handler for every submit that reaches the target, unless
 * another handler already stopped it.
 *
 * @param {EventTarget}            target  The form, or the document.
 * @param {(event: Event) => void} handler Gets the submit.
 */
export function onSubmit( target, handler ) {
	target.addEventListener( 'submit', ( event ) => {
		if ( ! event.defaultPrevented ) {
			handler( event );
		}
	} );
}
