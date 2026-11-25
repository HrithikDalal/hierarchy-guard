/**
 * What a Delete on the Redirects tab asks first. The questions come from the
 * page: a link's question, and for a bulk Delete the form's, or the one
 * ticked row's, each in the data attribute the contract names.
 */
import contract from '../common/contract.json';

/**
 * The question a click asks, or null: a Delete link carries it.
 *
 * @param {Object|null} target What was clicked.
 * @return {string|null} Question.
 */
export function linkQuestion( target ) {
	const link =
		target && target.closest
			? target.closest( `a[${ contract.DATA_CONFIRM }]` )
			: null;
	return link ? link.getAttribute( contract.DATA_CONFIRM ) : null;
}

/**
 * The action a submit of the table's form runs, read as the server reads it:
 * the top selector's, unless it is empty or -1, then the bottom one's.
 *
 * @param {Object} form The form submitted.
 * @return {string} Action, or ''.
 */
function chosenAction( form ) {
	for ( const name of [ 'action', 'action2' ] ) {
		const select = form.querySelector( `select[name="${ name }"]` );
		const value = select ? String( select.value ) : '';
		if ( '' !== value && '-1' !== value ) {
			return value;
		}
	}
	return '';
}

/**
 * The question a bulk Delete asks, once for the selection, or null. Any
 * submit that deletes asks: Apply, and Enter in the search box or the page
 * number, which submits through the form's first button. Filter runs no
 * action, and neither does a submit with nothing ticked.
 *
 * @param {Object|null}           form      The form submitted.
 * @param {Object|null|undefined} submitter The button that submitted it, if any.
 * @return {string|null} Question.
 */
export function bulkQuestion( form, submitter ) {
	if (
		! form ||
		! form.hasAttribute ||
		! form.hasAttribute( contract.DATA_CONFIRM ) ||
		( submitter && 'filter_action' === submitter.name )
	) {
		return null;
	}
	const checked = form.querySelectorAll(
		`input[name="${ contract.PARAM_REDIRECT }[]"]:checked`
	);
	if (
		contract.ACTION_DELETE !== chosenAction( form ) ||
		0 === checked.length
	) {
		return null;
	}
	return 1 === checked.length
		? checked[ 0 ].getAttribute( contract.DATA_CONFIRM_ONE )
		: form.getAttribute( contract.DATA_CONFIRM );
}

/**
 * Asks a question, and cancels the event when the answer is no.
 *
 * @param {Object}                        event    The click or submit.
 * @param {string|null}                   question What to ask; nothing is asked without one.
 * @param {(question: string) => boolean} ask      Asks and answers true or false.
 * @return {boolean} Whether the event goes on.
 */
export function guard( event, question, ask ) {
	if ( ! question || ask( question ) ) {
		return true;
	}
	event.preventDefault();
	return false;
}

/**
 * Asks before every Delete on the page: a click on a Delete link; a
 * middle-click on one, which opens it in a new tab with an auxclick and no
 * click; and a submit of the table's form. Another button, as the right
 * one that opens a menu, asks nothing.
 *
 * @param {Object}                        doc The document.
 * @param {(question: string) => boolean} ask Asks and answers true or false.
 */
export function listen( doc, ask ) {
	doc.addEventListener( 'click', ( event ) => {
		guard( event, linkQuestion( event.target ), ask );
	} );
	doc.addEventListener( 'auxclick', ( event ) => {
		if ( 1 === event.button ) {
			guard( event, linkQuestion( event.target ), ask );
		}
	} );
	doc.addEventListener( 'submit', ( event ) => {
		guard( event, bulkQuestion( event.target, event.submitter ), ask );
	} );
}
