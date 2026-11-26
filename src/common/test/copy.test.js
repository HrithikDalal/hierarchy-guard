/**
 * The sentences the scripts show.
 */
import { beforeAll, describe, expect, it, vi } from 'vitest';
import config from '../config';
import {
	bulkEditWarning,
	bulkSentence,
	classicConfirm,
	changedSentence,
	changedStatus,
	copiedSentence,
	countsLine,
	csvLabel,
	deniedSentence,
	dialogTitle,
	formatCount,
	importNotes,
	initialSentence,
	optionNote,
	keptUrl,
	optionDescription,
	optionLabel,
	pairsRedirects,
	pairsText,
	previewError,
	quickEditWarning,
	saveWarning,
	shownImportNotes,
	subpagesLabel,
	trashNote,
	trashSentence,
	treeCappedSentence,
	treeRowLabels,
	treeShownLine,
	treeToggleLabel,
	unresolvedSentence,
	viewAllLabel,
	viewRedirectsLabel,
	viewSubpagesLabel,
} from '../copy';

const team = {
	title: 'Team',
	path: '/studio/team/',
	policy: 'reparent',
	children: 2,
	descendants: { count: 3, capped: false },
	fallback: false,
	to: { id: 7, title: 'Studio' },
	example: { from: '/studio/team/ada/', to: '/studio/ada/' },
	denied: false,
	denied_trash: false,
};

beforeAll( () => {
	// Numbers print the same under any machine locale.
	config.locale = 'en-US';
	// The count cap, as the server prints it by default.
	config.cap = 1000;
} );

describe( 'counts', () => {
	it( 'formats a capped count with a plus', () => {
		expect( formatCount( 1000, true ) ).toBe( '1,000+' );
		expect( formatCount( 3 ) ).toBe( '3' );
	} );

	it( 'labels subpages in the singular and the plural', () => {
		expect( subpagesLabel( 1 ) ).toBe( '1 subpage' );
		expect( subpagesLabel( 1000, true ) ).toBe( '1,000+ subpages' );
		expect( viewAllLabel( 12, false ) ).toBe(
			'View all 12 subpages in the list'
		);
		expect( viewAllLabel( 1, false ) ).toBe(
			'View all 1 subpage in the list'
		);
	} );

	it( 'groups thousands in every locale, as PHP does', () => {
		try {
			config.locale = 'es-ES';
			expect( formatCount( 1000 ) ).toBe( '1.000' );
			// Not a valid BCP 47 tag: the language and region still apply.
			config.locale = 'es-ES-ao90';
			expect( formatCount( 1000 ) ).toBe( '1.000' );
		} finally {
			config.locale = 'en-US';
		}
	} );

	it( 'says how many subpages sit directly below and at every level', () => {
		expect(
			countsLine( {
				children_total: 4,
				children_capped: false,
				descendants: { count: 12, capped: false },
			} )
		).toBe( '4 direct · 12 in total' );
	} );
} );

describe( 'the trash dialog', () => {
	it( 'knows its title when the link is clicked', () => {
		expect( dialogTitle( 1 ) ).toBe( 'Move this page to the Trash?' );
		expect( dialogTitle( 3 ) ).toBe( 'Move 3 pages to the Trash?' );
	} );

	it( 'says something useful before the subpages are checked', () => {
		expect( initialSentence( 'Team', 2, false, 'reparent' ) ).toBe(
			'“Team” has 2 subpages. The subpages move up one level and get new URLs.'
		);
	} );

	it( 'names what each number counts', () => {
		expect( trashSentence( team, 'reparent', 1000 ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll move up under “Studio” and get new URLs.'
		);
		expect( optionLabel( 'trash_children', team ) ).toBe(
			'Trash all 3 subpages too'
		);
	} );

	it( 'leaves out the total when every subpage sits directly below', () => {
		expect(
			trashSentence(
				{
					...team,
					children: 1,
					descendants: { count: 1, capped: false },
				},
				'reparent',
				1000
			)
		).toBe(
			'“Team” has 1 subpage. It’ll move up under “Studio” and get a new URL.'
		);
	} );

	it( 'says when the subpages become top-level pages', () => {
		expect( trashSentence( { ...team, to: null }, 'reparent', 1000 ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll become top-level pages and get new URLs.'
		);
	} );

	it( 'describes trashing the subpages too, and the fallback past the cap', () => {
		expect( trashSentence( team, 'trash_children', 1000 ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They go to the Trash too. Restoring “Team” restores them with their original status.'
		);
		expect(
			trashSentence( { ...team, fallback: true }, 'trash_children', 1000 )
		).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. That’s more than 1,000, so they’ll move up one level instead of going to the Trash.'
		);
	} );

	it( 'shows a capped direct count with a plus', () => {
		expect(
			initialSentence( 'Team', 1000, true, 'reparent' ).startsWith(
				'“Team” has 1,000+ subpages.'
			)
		).toBe( true );
		expect(
			trashSentence(
				{
					...team,
					children: 1000,
					descendants: { count: 1000, capped: true },
				},
				'reparent',
				1000
			)
		).toContain( '“Team” has 1,000+ subpages.' );
	} );

	it( 'shows the URL a kept subpage gets', () => {
		expect( keptUrl( team ) ).toBe( '/studio/team__trashed/ada/' );
		expect(
			keptUrl( {
				...team,
				path: '/studio/team',
				example: { from: '/studio/team/ada', to: '/studio/ada' },
			} )
		).toBe( '/studio/team__trashed/ada' );
		expect(
			keptUrl( { ...team, example: { from: '/elsewhere/ada/' } } )
		).toBe( '' );
		expect( optionDescription( 'keep', team, 1000 ) ).toBe(
			'Their URLs change until you move them, for example <from /> becomes <to />.'
		);
	} );

	it( 'sums a bulk selection, counting pages it did not preview', () => {
		expect(
			bulkSentence(
				{
					pages: [ team, team ],
					total: { count: 19, capped: false },
					more: 0,
				},
				'reparent',
				3,
				1000
			)
		).toBe(
			'3 of the selected pages have subpages, 19 in all. The subpages move up one level and get new URLs.'
		);
		expect(
			bulkSentence(
				{
					pages: [ team, { ...team, fallback: null } ],
					total: { count: 1000, capped: true },
					more: 0,
				},
				'trash_children',
				2,
				1000
			)
		).toBe(
			'2 of the selected pages have subpages, 1,000+ in all. The subpages go to the Trash too. Restoring their parent restores them with their original status. A page with more than 1,000 subpages has them moved up instead.'
		);
		// The cap is filterable, so its noun follows the number.
		expect(
			bulkSentence(
				{
					pages: [ team, { ...team, fallback: null } ],
					total: { count: 1, capped: true },
					more: 0,
				},
				'trash_children',
				2,
				1
			)
		).toContain(
			'A page with more than 1 subpage has them moved up instead.'
		);
	} );

	it( 'labels and describes each option like the settings', () => {
		expect( optionLabel( 'reparent', team ) ).toBe(
			'Move the subpages up under “Studio”'
		);
		expect( optionLabel( 'reparent', null ) ).toBe(
			'Move subpages up one level'
		);
		expect( optionLabel( 'keep', null ) ).toBe(
			'Leave subpages where they are'
		);
		expect( optionDescription( 'reparent', team, 1000 ) ).toBe(
			'Their URLs change, for example <from /> becomes <to />.'
		);
		expect(
			optionDescription(
				'trash_children',
				{ ...team, fallback: true },
				1000
			)
		).toBe( 'Not available: there are more than 1,000.' );
	} );

	it( 'says “it” or “them” for the subpages a restore brings back, as many as there are', () => {
		expect(
			optionDescription(
				'trash_children',
				{
					...team,
					title: 'Solo',
					descendants: { count: 1, capped: false },
				},
				1000
			)
		).toBe( 'Restoring “Solo” restores it with its original status.' );
		expect(
			optionDescription(
				'trash_children',
				{ ...team, descendants: { count: 3, capped: false } },
				1000
			)
		).toBe( 'Restoring “Team” restores them with their original status.' );
		expect( optionDescription( 'trash_children', null, 1000 ) ).toBe(
			'Restoring their parent restores them with their original status.'
		);
	} );

	it( 'names no URL under plain permalinks, where none changes', () => {
		expect( initialSentence( 'Team', 2, false, 'reparent', false ) ).toBe(
			'“Team” has 2 subpages. The subpages move up one level.'
		);
		expect( initialSentence( 'Team', 2, false, 'keep', false ) ).toBe(
			'“Team” has 2 subpages. The subpages stay where they are.'
		);
		expect(
			initialSentence( 'Team', 2, false, 'trash_children', false )
		).toBe(
			'“Team” has 2 subpages. The subpages go to the Trash too. Restoring their parent restores them with their original status.'
		);
		expect( trashSentence( team, 'reparent', 1000, false ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll move up under “Studio”.'
		);
		expect(
			trashSentence( { ...team, to: null }, 'reparent', 1000, false )
		).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll become top-level pages.'
		);
		expect( trashSentence( team, 'keep', 1000, false ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They stay where they are.'
		);
		expect(
			trashSentence(
				{
					...team,
					children: 1,
					descendants: { count: 1, capped: false },
				},
				'keep',
				1000,
				false
			)
		).toBe( '“Team” has 1 subpage. It stays where it is.' );
		expect(
			bulkSentence(
				{
					pages: [ team, team ],
					total: { count: 19, capped: false },
					more: 0,
				},
				'keep',
				3,
				1000,
				false
			)
		).toBe(
			'3 of the selected pages have subpages, 19 in all. The subpages stay where they are.'
		);
		expect( optionNote( 'reparent', team, 1000, false ) ).toBe( '' );
		expect( optionNote( 'keep', null, 1000, false ) ).toBe( '' );
		expect( optionNote( 'trash_children', null, 1000, false ) ).toBe(
			'Restoring their parent restores them with their original status.'
		);
		expect( optionNote( 'keep', null, 1000, true ) ).toBe(
			'Their URLs will contain “__trashed” until you move them.'
		);
	} );

	it( 'names the right that is missing, and what an error leads to', () => {
		expect( deniedSentence( 'reparent' ) ).toBe(
			'You can’t edit some of the subpages. They’ll stay where they are.'
		);
		expect( deniedSentence( 'trash_children' ) ).toBe(
			'You can’t move some of the subpages to the Trash. They’ll stay where they are.'
		);
		expect( previewError( 'keep' ) ).toBe(
			'The subpages couldn’t be checked. If you continue, they’ll stay where they are.'
		);
	} );
} );

describe( 'warnings and outcomes', () => {
	it( 'warns before a save changes subpage URLs', () => {
		expect( saveWarning( 12, false, false ) ).toBe(
			'Saving will change the URLs of this page and of its 12 subpages. After you save, you’ll see the redirects to add.'
		);
		expect( saveWarning( 1, false, true ) ).toBe(
			'Saving will change the URL of this page and of its 1 subpage. The old URLs will redirect to the new ones.'
		);
		expect( quickEditWarning( 5, false ) ).toBe(
			'Saving will change the URLs of this page and of its 5 subpages.'
		);
	} );

	it( 'warns in Bulk Edit with the same next step', () => {
		expect( bulkEditWarning( 2, false ) ).toBe(
			'Saving will change the URLs of the pages it moves, and of the subpages under 2 of them. After you save, you’ll see the redirects to add.'
		);
		expect( bulkEditWarning( 1, true ) ).toBe(
			'Saving will change the URLs of the pages it moves, and of the subpages under 1 of them. The old URLs will redirect to the new ones.'
		);
	} );

	it( 'composes the classic confirmation from the save warning', () => {
		expect( classicConfirm( 12, false, false ) ).toBe(
			'Saving will change the URLs of this page and of its 12 subpages. After you save, you’ll see the redirects to add. Continue?'
		);
		expect( classicConfirm( 1, false, true ) ).toBe(
			'Saving will change the URL of this page and of its 1 subpage. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'says what handles the changed URLs, with a status to match', () => {
		expect( changedSentence( 12, false, true, null ) ).toBe(
			'12 old URLs now redirect to their new pages.'
		);
		expect(
			changedSentence( 12, false, false, { name: 'Redirection' } )
		).toBe( '12 URLs changed. Add their redirects in Redirection.' );
		expect( changedSentence( 2, false, false, { name: '' } ) ).toBe(
			'2 URLs changed. Add their redirects in your redirect plugin.'
		);
		expect( changedSentence( 1, false, false, null ) ).toBe(
			'1 old URL may now show “Page not found”.'
		);
		expect( changedStatus( true, null ) ).toBe( 'success' );
		expect( changedStatus( false, { name: 'Redirection' } ) ).toBe(
			'info'
		);
		expect( changedStatus( false, null ) ).toBe( 'warning' );
		expect( viewRedirectsLabel( 1000, true ) ).toBe(
			'View redirects (1,000+)'
		);
	} );

	it( 'says what trashing the page would do, by policy', () => {
		const data = {
			children_total: 4,
			children_capped: false,
			descendants: { count: 12, capped: false },
			trash_policy: 'reparent',
			trash_to: { title: 'Company' },
		};
		expect( trashNote( data ) ).toBe(
			'Trashing this page moves its 4 subpages under “Company”.'
		);
		expect( trashNote( { ...data, trash_to: null } ) ).toBe(
			'Trashing this page makes its 4 subpages top-level pages.'
		);
		expect( trashNote( { ...data, trash_policy: 'trash_children' } ) ).toBe(
			'Trashing this page moves its 12 subpages to the trash too.'
		);
		expect( trashNote( { ...data, trash_policy: 'keep' } ) ).toBe(
			'Trashing this page leaves its 4 subpages where they are.'
		);
		expect( trashNote( { ...data, children_total: 0 } ) ).toBe( '' );
		expect(
			trashNote( {
				...data,
				children_total: 1000,
				children_capped: true,
				trash_policy: 'keep',
			} )
		).toBe(
			'Trashing this page leaves its 1,000+ subpages where they are.'
		);
	} );

	it( 'explains an old URL without a new one', () => {
		expect(
			unresolvedSentence( { old: '/about/', reason: 'trash' } )
		).toBe( '/about/ is in the Trash, so it has no new URL.' );
		expect(
			unresolvedSentence( { old: '/about/', reason: 'trash' }, true )
		).toBe( '/about/ is in the trash, so it has no new URL.' );
		expect(
			unresolvedSentence( { old: '/about/', reason: 'in_use' } )
		).toBe(
			'/about/ belongs to another page now, so it needs no redirect.'
		);
		expect(
			unresolvedSentence( { old: '/about/', reason: 'unpublished' } )
		).toBe( '/about/ leads to a page that isn’t published.' );
		expect( unresolvedSentence( { old: '/about/', reason: 'none' } ) ).toBe(
			'/about/ has no new URL.'
		);
	} );

	it( 'warns in development of a reason it has no words for', () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		globalThis.SCRIPT_DEBUG = true;
		try {
			expect(
				unresolvedSentence( { old: '/about/', reason: 'none' } )
			).toBe( '/about/ has no new URL.' );
			expect( warn ).not.toHaveBeenCalled();
			expect(
				unresolvedSentence( { old: '/about/', reason: 'cap' } )
			).toBe( '/about/ has no new URL.' );
			expect( warn ).toHaveBeenCalledWith(
				'Hierarchy Guard has no sentence for the reason "cap".'
			);
		} finally {
			delete globalThis.SCRIPT_DEBUG;
			warn.mockRestore();
		}
	} );

	it( 'says what it copied', () => {
		expect( copiedSentence( 3, false ) ).toBe( 'Copied.' );
		expect( copiedSentence( 1000, true ) ).toBe(
			'Copied the first 1,000.'
		);
		expect(
			pairsText( [
				{ old: '/a/', new: '/b/' },
				{ old: '/a/c/', new: '/b/c/' },
			] )
		).toBe( '/a/ /b/\n/a/c/ /b/c/' );
	} );
} );

describe( 'the CSV download', () => {
	it( 'names the redirect plugin only for a file in its own layout', () => {
		expect( csvLabel( { name: 'Redirection', csv: 'redirection' } ) ).toBe(
			'Download CSV for Redirection'
		);
		expect( csvLabel( { name: 'SEOPress PRO', csv: 'generic' } ) ).toBe(
			'Download CSV'
		);
		expect( csvLabel( { name: '', csv: 'yoast' } ) ).toBe( 'Download CSV' );
		expect( csvLabel( null ) ).toBe( 'Download CSV' );
	} );

	it( 'says what to know before importing, the plugin’s own note first', () => {
		expect(
			importNotes( {
				name: 'Rank Math',
				note: 'Rank Math imports a CSV only in its PRO version.',
			} )
		).toEqual( [
			'Rank Math imports a CSV only in its PRO version.',
			'If Rank Math already added any of these redirects itself, skip those rows.',
		] );
		expect( importNotes( { name: '', note: '' } ) ).toEqual( [
			'If your redirect plugin already added any of these redirects itself, skip those rows.',
		] );
		expect( importNotes( null ) ).toEqual( [] );
	} );

	it( 'shows the import notes whenever the CSV button shows, built-in redirects on or off', () => {
		const provider = { name: 'Redirection', note: '' };
		const served = config.served;
		config.served = true;
		expect( shownImportNotes( { total: 3 }, provider ) ).toEqual( [
			'If Redirection already added any of these redirects itself, skip those rows.',
		] );
		config.served = served;
		expect( shownImportNotes( { total: 0 }, provider ) ).toEqual( [] );
	} );
} );

describe( 'what redirects the pairs', () => {
	it( 'reads whether the type is served', () => {
		const redirects = pairsRedirects( {
			served: true,
			provider: null,
		} );
		expect( redirects.serving ).toBe( true );
		expect( changedStatus( redirects.serving, redirects.provider ) ).toBe(
			'success'
		);
		expect(
			changedSentence( 3, false, redirects.serving, redirects.provider )
		).toBe( '3 old URLs now redirect to their new pages.' );
	} );

	it( 'keeps the provider', () => {
		const provider = { name: 'Redirection', csv: 'redirection' };
		expect(
			pairsRedirects( {
				served: false,
				provider,
			} )
		).toEqual( { serving: false, provider } );
		expect( pairsRedirects( { served: true, provider: null } ) ).toEqual( {
			serving: true,
			provider: null,
		} );
	} );
} );

describe( 'the Tree view', () => {
	it( 'labels a toggle by what it does next', () => {
		expect( treeToggleLabel( false, 'About' ) ).toBe(
			'Show the subpages of “About”'
		);
		expect( treeToggleLabel( true, 'About' ) ).toBe(
			'Hide the subpages of “About”'
		);
	} );

	it( 'says how many subpages Show more has shown', () => {
		expect( treeShownLine( 50, 128 ) ).toBe( '50 of 128 subpages shown' );
		expect( treeShownLine( 1, 1 ) ).toBe( '1 of 1 subpage shown' );
		expect( treeShownLine( 950, 1000, true ) ).toBe(
			'950 of 1,000+ subpages shown'
		);
	} );

	it( 'says past the cap that only the oldest are shown', () => {
		expect( treeCappedSentence( 1000 ) ).toBe(
			'Only the 1,000 oldest subpages are shown.'
		);
	} );

	it( 'words a loaded row’s actions as core does', () => {
		const labels = treeRowLabels( 'About' );
		expect( [
			labels.edit,
			labels.editLabel,
			labels.trash,
			labels.trashLabel,
			labels.view,
			labels.viewLabel,
			labels.subpages,
			labels.subpagesLabel,
		] ).toEqual( [
			'Edit',
			'Edit “About”',
			'Trash',
			'Move “About” to the Trash',
			'View',
			'View “About”',
			'View subpages',
			'View subpages of “About”',
		] );
		expect( viewSubpagesLabel( 1, false, 'About' ) ).toBe(
			'View the 1 subpage of “About”'
		);
	} );
} );
