/**
 * The action a submit of a list table's form runs, read from the form as
 * its server reads the request. Whatever submits the form runs it: Apply,
 * Enter in the search box or the page number, which submits through the
 * form's first button, or a script's submit with no button. Only Filter
 * runs none.
 */
import contract from './contract.json';

/**
 * The action the submit runs: the first of the selectors the server reads
 * that holds one, or '' for none.
 *
 * @param {Object}                form      The form submitted.
 * @param {Object|null|undefined} submitter The button that submitted it, if any.
 * @param {string[]}              selectors The names of the selectors the server reads, in its order.
 * @return {string} Action, or ''.
 */
export function submitAction( form, submitter, selectors ) {
	if ( submitter && contract.CORE_FILTER === submitter.name ) {
		return '';
	}
	for ( const name of selectors ) {
		const select = form.querySelector( `select[name="${ name }"]` );
		const value = select ? String( select.value ) : '';
		if ( '' !== value && '-1' !== value ) {
			return value;
		}
	}
	return '';
}
