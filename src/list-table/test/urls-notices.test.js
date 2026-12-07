/**
 * The URLs notices on the list screen once a later change replaces theirs.
 */
// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest';
import { retireUrlsNotices, urlsNotice } from '../urls-notices';

/**
 * A stand-in node that can be removed from its parent's children.
 *
 * @param {string} name   What it is, for the assertions.
 * @param {Object} attrs  Its attributes.
 * @param {Array}  parent Its parent's children.
 * @return {Object} Node.
 */
const node = ( name, attrs, parent ) => {
	const item = {
		name,
		getAttribute: ( key ) => ( key in attrs ? attrs[ key ] : null ),
		get nextElementSibling() {
			return parent[ parent.indexOf( item ) + 1 ] || null;
		},
		remove: () => parent.splice( parent.indexOf( item ), 1 ),
	};
	parent.push( item );
	return item;
};

/**
 * A notice's children: its View redirects link or button, the divider, and
 * the settings link.
 *
 * @param {string} view Tag of the View link: a, or button once converted.
 * @return {Array} Children.
 */
const notice = ( view ) => {
	const children = [];
	node( view, { class: 'hierarchy-guard-view-redirects' }, children );
	node( 'span', { 'aria-hidden': 'true' }, children );
	node( 'a', { href: '/settings' }, children );
	return children;
};

describe( 'the URLs notices a later change replaced', () => {
	it( 'lose the links to their redirects and keep what they say', () => {
		const server = notice( 'button' );
		const earlier = notice( 'button' );
		const doc = {
			querySelectorAll: ( selector ) => {
				expect( selector ).toBe(
					'.hierarchy-guard-urls .hierarchy-guard-view-redirects'
				);
				return [ server[ 0 ], earlier[ 0 ] ];
			},
		};

		retireUrlsNotices( doc );

		expect( server.map( ( item ) => item.name ) ).toEqual( [ 'a' ] );
		expect( earlier.map( ( item ) => item.name ) ).toEqual( [ 'a' ] );
		expect( server[ 0 ].getAttribute( 'href' ) ).toBe( '/settings' );
	} );

	it( 'lose a CSV link not yet turned into a button, and a link with no divider after it', () => {
		const csv = notice( 'a' );
		const alone = [];
		node( 'button', { class: 'hierarchy-guard-view-redirects' }, alone );
		const doc = { querySelectorAll: () => [ csv[ 0 ], alone[ 0 ] ] };

		retireUrlsNotices( doc );

		expect( csv.map( ( item ) => item.name ) ).toEqual( [ 'a' ] );
		expect( alone ).toEqual( [] );
	} );
} );

describe( 'a URLs notice built from the server’s model', () => {
	const setup =
		'/wp-admin/options-general.php?page=hierarchy-guard#hierarchy-guard-redirects';

	it( 'says the server’s sentence and offers what it offers, in its order', () => {
		const onView = vi.fn();
		const box = urlsNotice(
			window.document,
			{
				status: 'warning',
				sentence: '3 old URLs may now show “Page not found”.',
				view: 'View redirects (3)',
				setup,
			},
			onView
		);

		expect( box.className ).toBe(
			'notice notice-warning is-dismissible hierarchy-guard-urls'
		);
		expect( box.innerHTML ).toBe(
			'<p>3 old URLs may now show “Page not found”. <button type="button" class="button-link hierarchy-guard-view-redirects" aria-haspopup="dialog">View redirects (3)</button><span aria-hidden="true"> ·</span> <a href="' +
				setup +
				'">Set up redirects</a></p>'
		);
		box.querySelector( 'button' ).click();
		expect( onView ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'offers nothing the server leaves out', () => {
		const served = urlsNotice(
			window.document,
			{
				status: 'success',
				sentence: '3 old URLs now redirect to their new pages.',
				view: '',
				setup: '',
			},
			vi.fn()
		);
		expect( served.innerHTML ).toBe(
			'<p>3 old URLs now redirect to their new pages.</p>'
		);

		const plugin = urlsNotice(
			window.document,
			{
				status: 'info',
				sentence: '3 URLs changed. Add their redirects in Redirection.',
				view: 'View redirects (3)',
				setup: '',
			},
			vi.fn()
		);
		expect( plugin.querySelector( 'a' ) ).toBe( null );
		expect( plugin.querySelector( 'button' ).textContent ).toBe(
			'View redirects (3)'
		);
	} );

	it( 'has no button when the change isn’t known, and still links set-up, as the server does', () => {
		const box = urlsNotice(
			window.document,
			{
				status: 'warning',
				sentence:
					'This save changed URLs, but their redirects couldn’t be loaded.',
				view: 'View redirects',
				setup,
			},
			null
		);
		expect( box.innerHTML ).toBe(
			'<p>This save changed URLs, but their redirects couldn’t be loaded.<span aria-hidden="true"> ·</span> <a href="' +
				setup +
				'">Set up redirects</a></p>'
		);
	} );
} );
