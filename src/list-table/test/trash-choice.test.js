// @vitest-environment happy-dom
/**
 * What the trash dialog sends and shows.
 */
import { beforeAll, describe, expect, it } from 'vitest';
import config from '../../common/config';
import {
	choiceField,
	dialogSentence,
	exampleOf,
	linkWithChoice,
	openingPolicy,
	optionView,
	plainTitle,
	rowFacts,
	rowTitle,
	showsDenied,
} from '../trash-choice';

// Each policy's label and description, as the server prints them with pretty permalinks.
const printed = {
	reparent: {
		label: 'Move subpages up one level',
		description: 'Their URLs change.',
	},
	trash_children: {
		label: 'Trash subpages too',
		description:
			'Restoring their parent restores them with their original status.',
	},
	keep: {
		label: 'Leave subpages where they are',
		description: 'Their URLs will contain “__trashed” until you move them.',
	},
};

beforeAll( () => {
	// The count cap, as the server prints it by default.
	config.cap = 1000;
	// A site with pretty permalinks, as the server prints it.
	config.urlsChange = true;
	config.policyCopy = printed;
} );

const page = ( policy, denied = false, deniedTrash = false ) => ( {
	policy,
	denied,
	denied_trash: deniedTrash,
} );

describe( 'the policy the dialog sends', () => {
	it( 'is the one it states, on the row’s Trash link, whatever the page’s own', () => {
		const href =
			'https://example.org/wp-admin/post.php?post=7&action=trash&_wpnonce=abc';
		expect( linkWithChoice( href, 'keep' ) ).toBe(
			href + '&hierarchy_guard_policy=keep'
		);
		expect(
			linkWithChoice( href + '&hierarchy_guard_policy=keep', 'reparent' )
		).toBe( href + '&hierarchy_guard_policy=reparent' );
	} );

	it( 'is the one it states, in the bulk form', () => {
		const field = choiceField( document, 'trash_children' );
		expect( field.outerHTML ).toBe(
			'<input type="hidden" name="hierarchy_guard_policy" value="trash_children">'
		);
	} );
} );

describe( 'what the dialog reads from a row', () => {
	/**
	 * The list with one row's Hierarchy cell as the server prints it.
	 *
	 * @param {string} attributes The cell's data attributes.
	 * @return {Document} Document.
	 */
	const list = ( attributes ) => {
		document.body.innerHTML = `<table><tbody id="the-list"><tr id="post-7"><td><span class="hierarchy-guard-cell" ${ attributes }></span></td></tr></tbody></table>`;
		return document;
	};

	it( 'is the subpages its cell counts and the page’s own policy', () => {
		expect(
			rowFacts(
				list(
					'data-id="7" data-children="3" data-capped="0" data-urls-change="1" data-policy="keep"'
				),
				7
			)
		).toEqual( { children: 3, capped: false, policy: 'keep' } );
		expect(
			rowFacts(
				list(
					'data-id="7" data-children="1000" data-capped="1" data-urls-change="1" data-policy="trash_children"'
				),
				7
			)
		).toEqual( { children: 1000, capped: true, policy: 'trash_children' } );
	} );

	it( 'is nothing for a row without the cell', () => {
		expect( rowFacts( list( 'data-id="7"' ), 8 ) ).toBe( null );
	} );

	it( 'opens the dialog with the row’s own policy, not the site’s', () => {
		const facts = rowFacts(
			list(
				'data-id="7" data-children="2" data-capped="0" data-urls-change="1" data-policy="keep"'
			),
			7
		);
		expect(
			dialogSentence( {
				preview: null,
				policy: facts.policy,
				selected: 1,
				withChildren: 1,
				title: 'Studio',
				children: facts.children,
			} )
		).toBe(
			'“Studio” has 2 subpages. The subpages stay where they are, and their URLs will contain “__trashed” until you move them.'
		);
	} );
} );

describe( 'the example URLs under an option', () => {
	const shown = {
		example: {
			from: '/studio/team/',
			to: '/team/',
			kept: '/studio__trashed/team/',
		},
	};

	it( 'are where moving up takes a subpage, or where it stays under the trashed page, as the server builds them', () => {
		expect( exampleOf( 'reparent', shown ) ).toEqual( {
			from: '/studio/team/',
			to: '/team/',
		} );
		expect( exampleOf( 'keep', shown ) ).toEqual( {
			from: '/studio/team/',
			to: '/studio__trashed/team/',
		} );
	} );
} );

describe( 'an option in the dialog', () => {
	const studio = {
		title: 'Studio',
		children: 2,
		descendants: { count: 5, capped: false },
		fallback: false,
		to: null,
		example: null,
	};

	it( 'is described only when it has words, and points to them only then', () => {
		expect( optionView( 'trash_children', studio, 1000 ) ).toEqual( {
			id: 'hierarchy-guard-policy-trash_children',
			label: 'Trash all 5 subpages too',
			description:
				'Restoring “Studio” restores them with their original status.',
			describedBy: 'hierarchy-guard-policy-trash_children-description',
			unavailable: false,
		} );
		try {
			config.policyCopy = {
				...config.policyCopy,
				keep: {
					label: 'Leave subpages where they are',
					description: '',
				},
			};
			expect( optionView( 'keep', studio, 1000 ) ).toEqual( {
				id: 'hierarchy-guard-policy-keep',
				label: 'Leave subpages where they are',
				description: '',
				describedBy: undefined,
				unavailable: false,
			} );
		} finally {
			config.policyCopy = printed;
		}
	} );

	it( 'can’t be chosen when trashing the subpages too would move them up instead', () => {
		expect(
			optionView( 'trash_children', { ...studio, fallback: true }, 1000 )
				.unavailable
		).toBe( true );
		expect(
			optionView( 'trash_children', null, 1000 ).unavailable,
			'For several pages, each page falls back on its own.'
		).toBe( false );
		expect(
			optionView( 'reparent', { ...studio, fallback: true }, 1000 )
				.unavailable
		).toBe( false );
	} );
} );

describe( 'the policy the dialog opens with', () => {
	const result = ( pages, more = 0 ) => ( {
		policy: 'reparent',
		more,
		pages,
	} );

	it( 'is the page’s own for one page', () => {
		expect( openingPolicy( result( [ page( 'keep' ) ] ), 1 ) ).toBe(
			'keep'
		);
	} );

	it( 'is the policy every previewed page shares', () => {
		const pages = [ page( 'keep' ), page( 'keep' ) ];
		expect( openingPolicy( result( pages ), 2 ) ).toBe( 'keep' );
		expect(
			openingPolicy( result( [ page( 'keep' ) ] ), 3 ),
			'One parent among pages without subpages.'
		).toBe( 'keep' );
	} );

	it( 'is the site default for mixed policies, or when the server previewed only some parents', () => {
		expect(
			openingPolicy(
				result( [ page( 'keep' ), page( 'trash_children' ) ] ),
				2
			)
		).toBe( 'reparent' );
		expect(
			openingPolicy(
				result( [ page( 'keep' ), page( 'keep' ) ], 10 ),
				60
			)
		).toBe( 'reparent' );
	} );
} );

describe( 'the dialog’s sentence', () => {
	const preview = {
		policy: 'reparent',
		more: 0,
		total: { count: 5, capped: false },
		pages: [
			{
				id: 4,
				title: 'Studio',
				children: 2,
				descendants: { count: 5, capped: false },
				policy: 'reparent',
			},
		],
	};

	it( 'describes the previewed page', () => {
		expect(
			dialogSentence( {
				preview,
				policy: 'reparent',
				selected: 1,
				withChildren: 1,
				title: 'Studio',
				children: 2,
			} )
		).toBe(
			'“Studio” has 2 subpages directly under it, 5 in all. They’ll become top-level pages and get new URLs.'
		);
	} );

	it( 'names no URL when the server says none changes', () => {
		config.urlsChange = false;
		const args = {
			preview,
			policy: 'reparent',
			selected: 1,
			withChildren: 1,
			title: 'Studio',
			children: 2,
		};
		expect( dialogSentence( args ) ).toBe(
			'“Studio” has 2 subpages directly under it, 5 in all. They’ll become top-level pages.'
		);
		expect(
			dialogSentence( {
				...args,
				preview: { ...preview, more: 2 },
				selected: 3,
				withChildren: 3,
			} )
		).toBe(
			'3 of the selected pages have subpages, 5+ in all. The subpages move up one level.'
		);
		expect( dialogSentence( { ...args, preview: null } ) ).toBe(
			'“Studio” has 2 subpages. The subpages move up one level.'
		);
		config.urlsChange = true;
	} );

	it( 'counts the parents the server left out of the preview', () => {
		expect(
			dialogSentence( {
				preview: { ...preview, more: 2 },
				policy: 'reparent',
				selected: 3,
				withChildren: 3,
				title: '',
				children: 0,
			} ),
			'Two parents were past the preview’s limit.'
		).toBe(
			'3 of the selected pages have subpages, 5+ in all. The subpages move up one level and get new URLs.'
		);
		expect(
			dialogSentence( {
				preview,
				policy: 'reparent',
				selected: 3,
				withChildren: 3,
				title: '',
				children: 0,
			} ),
			'The server previewed every parent: what it counted is all.'
		).toBe(
			'3 of the selected pages have subpages, 5 in all. The subpages move up one level and get new URLs.'
		);
	} );

	it( 'falls back to the row before the preview, and to nothing for a bulk selection', () => {
		const before = {
			preview: null,
			policy: 'reparent',
			withChildren: 1,
			title: 'Studio',
			children: 2,
		};
		expect( dialogSentence( { ...before, selected: 1 } ) ).toContain(
			'Studio'
		);
		expect( dialogSentence( { ...before, selected: 2 } ) ).toBe( '' );
	} );
} );

describe( 'the note about subpages the user can’t edit', () => {
	it( 'follows the rights the policy needs', () => {
		const preview = { pages: [ page( 'reparent', true, false ) ] };
		expect( showsDenied( preview, 'reparent' ) ).toBe( true );
		expect( showsDenied( preview, 'trash_children' ) ).toBe( false );
	} );

	it( 'is not shown when the subpages stay where they are', () => {
		const preview = { pages: [ page( 'keep', true, true ) ] };
		expect( showsDenied( preview, 'keep' ) ).toBe( false );
		expect( showsDenied( null, 'reparent' ) ).toBe( false );
	} );
} );

describe( 'a row title', () => {
	it( 'drops only the dashes WordPress 6.6 puts before a subpage’s title', () => {
		expect( plainTitle( '— — Team' ) ).toBe( 'Team' );
		expect( plainTitle( ' About — us ' ) ).toBe( 'About — us' );
		expect(
			plainTitle( '—Team' ),
			'Core’s pad is a dash and a space.'
		).toBe( '—Team' );
	} );

	it( 'keeps a title that is only a dash', () => {
		expect( plainTitle( '—' ) ).toBe( '—' );
		expect( plainTitle( '— —' ) ).toBe( '—' );
	} );

	it( 'reads the raw title core prints for Quick Edit first', () => {
		const doc = ( nodes ) => ( {
			querySelector: ( selector ) => {
				if ( undefined === nodes[ selector ] ) {
					return null;
				}
				return selector.startsWith( '#inline_' )
					? raw( [ nodes[ selector ] ] )
					: { textContent: nodes[ selector ] };
			},
		} );
		expect(
			rowTitle(
				doc( {
					'#inline_7 .post_title': '— Intro',
					'#post-7 .row-title': '— — — Intro',
				} ),
				7
			)
		).toBe( '— Intro' );
		expect(
			rowTitle( doc( { '#post-7 .row-title': '— Team' } ), 7 ),
			'Without the Quick Edit data, the link’s text without the pad.'
		).toBe( 'Team' );
		expect( rowTitle( doc( {} ), 7 ) ).toBe( '' );
	} );

	it( 'counts the row’s subpages before the preview arrives, with a plus past the cap', () => {
		expect(
			dialogSentence( {
				preview: null,
				policy: 'reparent',
				selected: 1,
				withChildren: 1,
				title: 'Team',
				children: 1000,
				capped: true,
			} )
		).toBe(
			'“Team” has 1,000+ subpages. The subpages move up one level and get new URLs.'
		);
	} );

	it( 'says a row past the cap moves its subpages up instead, before the preview arrives', () => {
		expect(
			dialogSentence( {
				preview: null,
				policy: 'trash_children',
				selected: 1,
				withChildren: 1,
				title: 'Team',
				children: 1000,
				capped: true,
			} )
		).toBe(
			'“Team” has 1,000+ subpages. That’s more than 1,000, so they’ll move up one level instead of going to the Trash.'
		);
	} );

	it( 'names a page titled 0 “(no title)” before and after the preview arrives, as core’s list does', () => {
		const doc = {
			querySelector: ( selector ) =>
				'#inline_7 .post_title' === selector ? raw( [ '0' ] ) : null,
		};
		const title = rowTitle( doc, 7 );
		expect( title ).toBe( '(no title)' );
		// A title stored as &#48; is not empty to core: its row and the preview both read "0".
		expect(
			rowTitle(
				{
					querySelector: ( selector ) =>
						'#inline_7 .post_title' === selector
							? raw( [ '&#48;' ] )
							: null,
				},
				7
			)
		).toBe( '0' );

		const before = dialogSentence( {
			preview: null,
			policy: 'reparent',
			selected: 1,
			withChildren: 1,
			title,
			children: 2,
		} );
		const after = dialogSentence( {
			preview: {
				more: 0,
				total: { count: 2, capped: false },
				pages: [
					{
						id: 7,
						title: '(no title)',
						children: 2,
						descendants: { count: 2, capped: false },
						policy: 'reparent',
					},
				],
			},
			policy: 'reparent',
			selected: 1,
			withChildren: 1,
			title,
			children: 2,
		} );
		expect( before ).toMatch( /^“\(no title\)” has 2 subpages/ );
		expect( after ).toMatch( /^“\(no title\)” has 2 subpages/ );
	} );

	it( 'says an untitled page has no title, whatever the link adds', () => {
		const doc = {
			querySelector: ( selector ) =>
				( {
					'#inline_7 .post_title': raw( [] ),
					// WordPress 7.1 adds the excerpt of an untitled page to its link.
					'#post-7 .row-title': {
						textContent:
							'(no title) Body words of the untitled page.',
					},
				} )[ selector ] || null,
		};
		expect( rowTitle( doc, 7 ) ).toBe( '(no title)' );
	} );

	it( 'reads the raw title as text, with its emoji', () => {
		// The raw title is printed escaped, so a stored entity shows as text.
		const doc = ( parts ) => ( {
			querySelector: ( selector ) =>
				'#inline_7 .post_title' === selector ? raw( parts ) : null,
		} );
		expect( rowTitle( doc( [ 'Tom &amp; Jerry' ] ), 7 ) ).toBe(
			'Tom & Jerry'
		);
		expect(
			rowTitle( doc( [ 'Price&times2 &amp;times;' ] ), 7 ),
			'Only a complete reference is decoded, as core and the preview read the title.'
		).toBe( 'Price&times2 &times;' );
		expect(
			rowTitle( doc( [ { alt: '🇩🇪' }, ' Germany' ] ), 7 ),
			'An emoji wp-emoji turned into an image reads as its alt.'
		).toBe( '🇩🇪 Germany' );
	} );

	it( 'decodes only the references PHP decodes in the title', () => {
		const title = ( text ) =>
			rowTitle(
				{
					querySelector: ( selector ) =>
						'#inline_7 .post_title' === selector
							? raw( [ text ] )
							: null,
				},
				7
			);
		expect
			.soft( title( '&timesheet;' ), 'No such name.' )
			.toBe( '&timesheet;' );
		expect
			.soft( title( '&copyright; &notit;' ) )
			.toBe( '&copyright; &notit;' );
		expect
			.soft(
				title( '&check; &apos;q&apos; &AMP;' ),
				'Names HTML 4.01 has not, or not in that case: PHP leaves them.'
			)
			.toBe( '&check; &apos;q&apos; &AMP;' );
		expect
			.soft(
				title( '&#128; &#0; &#xD800;' ),
				'Code points PHP does not decode.'
			)
			.toBe( '&#128; &#0; &#xD800;' );
		expect
			.soft( title( '&eacute; &#233; &#xE9; &Eacute;' ) )
			.toBe( 'é é é É' );
		expect.soft( title( '&#39;&#x27;&quot;' ) ).toBe( `''"` );
		expect
			.soft(
				title( '&lang;x&rang;' ),
				'As PHP reads HTML 4.01, not as HTML5 does.'
			)
			.toBe( '〈x〉' );
		expect.soft( title( 'Tom &amp;amp; Jerry' ) ).toBe( 'Tom &amp; Jerry' );
	} );
} );

/**
 * A stand-in for the raw title node: text, and emoji images as `{ alt }`.
 *
 * @param {Array<string|Object>} parts The node's text and images.
 * @return {Object} Node.
 */
function raw( parts ) {
	const node = {
		parts: [ ...parts ],
		get textContent() {
			return this.parts
				.map( ( part ) => ( 'string' === typeof part ? part : '' ) )
				.join( '' );
		},
		cloneNode() {
			return raw( this.parts );
		},
		querySelectorAll( selector ) {
			return 'img' === selector
				? this.parts
						.filter( ( part ) => 'string' !== typeof part )
						.map( ( img ) => ( {
							alt: img.alt,
							replaceWith: ( text ) => {
								this.parts[ this.parts.indexOf( img ) ] = text;
							},
						} ) )
				: [];
		},
	};
	return node;
}
