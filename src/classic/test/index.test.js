// @vitest-environment happy-dom
/**
 * The classic editor's confirmation before a save that changes subpage URLs.
 */
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import config from '../../common/config';

beforeAll( () => {
	// Numbers print the same under any machine locale.
	config.locale = 'en-US';
} );

/**
 * Prints the classic edit screen with the box, starts the script and
 * changes the slug.
 *
 * @param {Object<string,string>} box The box's data attributes.
 * @return {Promise<() => boolean>} Submits the form, saying whether the submit was stopped.
 */
async function screen( box ) {
	const attributes = Object.entries( box )
		.map( ( [ name, value ] ) => `${ name }="${ value }"` )
		.join( ' ' );
	window.document.body.innerHTML = `<form id="post"><input id="post_name" value="about"><select id="parent_id"><option value="0" selected>None</option></select><input id="wp-preview" value=""><div class="hierarchy-guard-box" ${ attributes }></div></form>`;
	const handlers = {};
	window.jQuery = ( selector ) => ( {
		on: ( event, handler ) => {
			handlers[ selector ] = handler;
		},
		val: () => window.document.querySelector( selector )?.value || '',
	} );
	vi.resetModules();
	await import( '../index' );
	window.document.getElementById( 'post_name' ).value = 'about-us';
	return () => {
		let stopped = false;
		if ( handlers[ '#post' ] ) {
			handlers[ '#post' ]( {
				preventDefault: () => {
					stopped = true;
				},
			} );
		}
		return stopped;
	};
}

describe( 'the classic confirmation', () => {
	afterEach( () => {
		delete window.confirm;
		delete window.jQuery;
	} );

	it( 'asks nothing where the server says no URL changes, as under plain permalinks', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '0',
			'data-served': '1',
		} );

		expect( submit() ).toBe( false );
		expect( confirm ).not.toHaveBeenCalled();
	} );

	it( 'says the old URLs will redirect where the server serves the type', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-served': '1',
		} );

		expect( submit() ).toBe( true );
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'says the redirects to add will show where it isn’t served', async () => {
		const confirm = ( window.confirm = vi.fn( () => true ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-served': '0',
		} );

		expect( submit() ).toBe( false );
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. After you save, you’ll see the redirects to add. Continue?'
		);
	} );
} );
