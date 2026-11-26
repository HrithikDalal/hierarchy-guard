/**
 * The scripts' sentences that depend on counts, policies or redirect state,
 * kept here so they can be tested.
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import config from './config';
import contract from './contract.json';

/**
 * A number in the user's locale, as PHP's number_format_i18n() writes it:
 * thousands always grouped, even where the locale's own rule leaves 1000
 * alone. A WordPress locale that is not a valid language tag, such as
 * pt-PT-ao90, falls back to its language and region, then to the default.
 *
 * @param {number} count Number.
 * @return {string} Formatted number.
 */
function formatNumber( count ) {
	const locale = config.locale || undefined;
	const tags = locale
		? [ locale, locale.split( '-' ).slice( 0, 2 ).join( '-' ) ]
		: [];
	for ( const tag of tags ) {
		try {
			return new Intl.NumberFormat( tag, { useGrouping: true } ).format(
				count
			);
		} catch {
			// Not a tag Intl accepts: try the next one.
		}
	}
	return new Intl.NumberFormat( undefined, { useGrouping: true } ).format(
		count
	);
}

/**
 * A count for a sentence: 1,000 stays 1,000, a capped count becomes 1,000+.
 *
 * @param {number}  count  Count.
 * @param {boolean} capped Whether more exist.
 * @return {string} Formatted count.
 */
export function formatCount( count, capped = false ) {
	const number = formatNumber( Number( count ) );
	return capped
		? sprintf(
				/* translators: %s: a number that is a lower bound, such as 1,000. */
				__( '%s+', 'hierarchy-guard' ),
				number
			)
		: number;
}

/**
 * "3 subpages".
 *
 * @param {number}  count  Count.
 * @param {boolean} capped Whether more exist.
 * @return {string} Label.
 */
export function subpagesLabel( count, capped = false ) {
	return sprintf(
		/* translators: %s: number of subpages, such as 3 or 1,000+. */
		_n( '%s subpage', '%s subpages', count, 'hierarchy-guard' ),
		formatCount( count, capped )
	);
}

/**
 * "4 direct · 12 in total".
 *
 * @param {Object} data Hierarchy from the REST route.
 * @return {string} Line.
 */
export function countsLine( data ) {
	return sprintf(
		/* translators: 1: number of direct subpages, 2: number of subpages at every level. */
		__( '%1$s direct · %2$s in total', 'hierarchy-guard' ),
		formatCount( data.children_total, data.children_capped ),
		formatCount( data.descendants.count, data.descendants.capped )
	);
}

/**
 * "View all 12 subpages in the list".
 *
 * @param {number}  count  Subpages at every level.
 * @param {boolean} capped Whether more exist.
 * @return {string} Label.
 */
export function viewAllLabel( count, capped ) {
	return sprintf(
		/* translators: %s: number of subpages in all, such as 12 or 1,000+. */
		_n(
			'View all %s subpage in the list',
			'View all %s subpages in the list',
			count,
			'hierarchy-guard'
		),
		formatCount( count, capped )
	);
}

/**
 * The URL a kept subpage gets while its parent is in the trash.
 *
 * @param {Object} page A page from the trash preview.
 * @return {string} URL relative to the home URL, or an empty string.
 */
export function keptUrl( page ) {
	if ( ! page.example || ! page.path ) {
		return '';
	}
	// With or without a trailing slash, as the permalink structure has it.
	const base = page.path.replace( /\/$/, '' );
	return page.example.from.startsWith( base + '/' )
		? base + '__trashed' + page.example.from.slice( base.length )
		: '';
}

/**
 * The dialog's title, known when the Trash link is clicked.
 *
 * @param {number} selected Pages selected.
 * @return {string} Title.
 */
export function dialogTitle( selected ) {
	return 1 === selected
		? __( 'Move this page to the Trash?', 'hierarchy-guard' )
		: sprintf(
				/* translators: %s: number of selected pages. */
				_n(
					'Move %s page to the Trash?',
					'Move %s pages to the Trash?',
					selected,
					'hierarchy-guard'
				),
				formatCount( selected )
			);
}

/**
 * What a policy does, without any page's details. Under plain permalinks no
 * URL changes, so the sentence names none.
 *
 * @param {string}  policy     Policy.
 * @param {boolean} urlsChange Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Sentence.
 */
function genericTail( policy, urlsChange ) {
	if ( ! urlsChange && 'trash_children' !== policy ) {
		return 'keep' === policy
			? __( 'The subpages stay where they are.', 'hierarchy-guard' )
			: __( 'The subpages move up one level.', 'hierarchy-guard' );
	}
	const tails = {
		reparent: __(
			'The subpages move up one level and get new URLs.',
			'hierarchy-guard'
		),
		trash_children:
			__( 'The subpages go to the Trash too.', 'hierarchy-guard' ) +
			' ' +
			/* translators: "Their parent" is the page being trashed; "them" are its subpages. */
			__(
				'Restoring their parent restores them with their original status.',
				'hierarchy-guard'
			),
		keep: __(
			'The subpages stay where they are, and their URLs will contain “__trashed” until you move them.',
			'hierarchy-guard'
		),
	};
	return tails[ policy ] || tails.reparent;
}

/**
 * The sentence shown while the dialog checks the subpages, from the row alone.
 *
 * @param {string}  title      Page title.
 * @param {number}  children   Direct subpages, from the Hierarchy column, at most the cap.
 * @param {boolean} capped     Whether more than the cap exist.
 * @param {string}  policy     Policy.
 * @param {boolean} urlsChange Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Sentence.
 */
export function initialSentence(
	title,
	children,
	capped,
	policy,
	urlsChange = true
) {
	return (
		sprintf(
			/* translators: 1: page title, 2: number of subpages. */
			_n(
				'“%1$s” has %2$s subpage.',
				'“%1$s” has %2$s subpages.',
				children,
				'hierarchy-guard'
			),
			title,
			formatCount( children, capped )
		) +
		' ' +
		genericTail( policy, urlsChange )
	);
}

/**
 * What trashing one page does to its subpages under a policy.
 *
 * @param {Object}  page       A page from the trash preview.
 * @param {string}  policy     Policy.
 * @param {number}  cap        Count cap.
 * @param {boolean} urlsChange Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Sentence.
 */
export function trashSentence( page, policy, cap, urlsChange = true ) {
	const children = page.children;
	const all = page.descendants.count;
	const head =
		all > children
			? sprintf(
					/* translators: 1: page title, 2: number of direct subpages, 3: number of subpages at every level. */
					_n(
						'“%1$s” has %2$s subpage directly under it, %3$s in all.',
						'“%1$s” has %2$s subpages directly under it, %3$s in all.',
						children,
						'hierarchy-guard'
					),
					page.title,
					formatCount( children ),
					formatCount( all, page.descendants.capped )
				)
			: sprintf(
					/* translators: 1: page title, 2: number of subpages. */
					_n(
						'“%1$s” has %2$s subpage.',
						'“%1$s” has %2$s subpages.',
						children,
						'hierarchy-guard'
					),
					page.title,
					formatCount( children, page.descendants.capped )
				);

	// Each sentence is passed as an argument, so the minifier keeps its translator comment beside it.
	const parts = [ head ];
	if ( 'trash_children' === policy && true === page.fallback ) {
		parts.push(
			sprintf(
				/* translators: %s: the most subpages trashed together with a page, such as 1,000; "they" are the page's subpages. */
				__(
					'That’s more than %s, so they’ll move up one level instead of going to the Trash.',
					'hierarchy-guard'
				),
				formatCount( cap )
			)
		);
	} else if ( 'trash_children' === policy ) {
		parts.push(
			/* translators: "It" or "They" are the subpages of the page being trashed. */
			_n(
				'It goes to the Trash too.',
				'They go to the Trash too.',
				all,
				'hierarchy-guard'
			),
			sprintf(
				/* translators: %s: page title; "it" or "them" are its subpages. */
				_n(
					'Restoring “%s” restores it with its original status.',
					'Restoring “%s” restores them with their original status.',
					all,
					'hierarchy-guard'
				),
				page.title
			)
		);
	} else if ( urlsChange ) {
		movedTail( parts, page, policy, children );
	} else {
		plainMovedTail( parts, page, policy, children );
	}
	return parts.join( ' ' );
}

/**
 * Where the subpages go when they stay or move up, and that their URLs change.
 *
 * @param {string[]} parts    Sentences so far; the one is added.
 * @param {Object}   page     A page from the trash preview.
 * @param {string}   policy   Policy: reparent or keep.
 * @param {number}   children Direct subpages.
 */
function movedTail( parts, page, policy, children ) {
	if ( 'keep' === policy ) {
		parts.push(
			/* translators: "It" or "They" are the subpages of the page being trashed. */
			_n(
				'It stays where it is, and its URL changes until you move it.',
				'They stay where they are, and their URLs change until you move them.',
				children,
				'hierarchy-guard'
			)
		);
	} else if ( page.to ) {
		parts.push(
			sprintf(
				/* translators: %s: title of the page the subpages move under; "It" or "They" are the subpages. */
				_n(
					'It’ll move up under “%s” and get a new URL.',
					'They’ll move up under “%s” and get new URLs.',
					children,
					'hierarchy-guard'
				),
				page.to.title
			)
		);
	} else {
		parts.push(
			/* translators: "It" or "They" are the subpages of the page being trashed. */
			_n(
				'It’ll become a top-level page and get a new URL.',
				'They’ll become top-level pages and get new URLs.',
				children,
				'hierarchy-guard'
			)
		);
	}
}

/**
 * Where the subpages go when they stay or move up, under plain permalinks,
 * where no URL changes.
 *
 * @param {string[]} parts    Sentences so far; the one is added.
 * @param {Object}   page     A page from the trash preview.
 * @param {string}   policy   Policy: reparent or keep.
 * @param {number}   children Direct subpages.
 */
function plainMovedTail( parts, page, policy, children ) {
	if ( 'keep' === policy ) {
		parts.push(
			/* translators: "It" or "They" are the subpages of the page being trashed. */
			_n(
				'It stays where it is.',
				'They stay where they are.',
				children,
				'hierarchy-guard'
			)
		);
	} else if ( page.to ) {
		parts.push(
			sprintf(
				/* translators: %s: title of the page the subpages move under; "It" or "They" are the subpages. */
				_n(
					'It’ll move up under “%s”.',
					'They’ll move up under “%s”.',
					children,
					'hierarchy-guard'
				),
				page.to.title
			)
		);
	} else {
		parts.push(
			/* translators: "It" or "They" are the subpages of the page being trashed. */
			_n(
				'It’ll become a top-level page.',
				'They’ll become top-level pages.',
				children,
				'hierarchy-guard'
			)
		);
	}
}

/**
 * What a bulk trash does to the subpages of the selected pages.
 *
 * @param {Object}  preview      Trash preview.
 * @param {string}  policy       Policy.
 * @param {number}  withChildren Selected pages with subpages, counted on the screen.
 * @param {number}  cap          Count cap.
 * @param {boolean} urlsChange   Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Sentence.
 */
export function bulkSentence(
	preview,
	policy,
	withChildren,
	cap,
	urlsChange = true
) {
	const parents = Math.max( withChildren, preview.pages.length );
	let out =
		sprintf(
			/* translators: 1: number of selected pages with subpages, 2: number of subpages at every level, such as 19 or 1,000+. */
			_n(
				'%1$s of the selected pages has subpages, %2$s in all.',
				'%1$s of the selected pages have subpages, %2$s in all.',
				parents,
				'hierarchy-guard'
			),
			formatCount( parents ),
			formatCount(
				preview.total.count,
				preview.total.capped || preview.more > 0
			)
		) +
		' ' +
		genericTail( policy, urlsChange );
	if (
		'trash_children' === policy &&
		preview.pages.some( ( page ) => false !== page.fallback )
	) {
		out +=
			' ' +
			sprintf(
				/* translators: %s: the most subpages trashed together with a page, such as 1,000. */
				_n(
					'A page with more than %s subpage has them moved up instead.',
					'A page with more than %s subpages has them moved up instead.',
					cap,
					'hierarchy-guard'
				),
				formatCount( cap )
			);
	}
	return out;
}

/**
 * The label of a policy option in the trash dialog.
 *
 * @param {string}      policy Policy.
 * @param {Object|null} page   The only page with subpages, or null for several.
 * @return {string} Label.
 */
export function optionLabel( policy, page ) {
	if ( 'trash_children' === policy ) {
		return page
			? sprintf(
					/* translators: %s: number of subpages at every level. */
					_n(
						'Trash its %s subpage too',
						'Trash all %s subpages too',
						page.descendants.count,
						'hierarchy-guard'
					),
					formatCount(
						page.descendants.count,
						page.descendants.capped
					)
				)
			: __( 'Trash subpages too', 'hierarchy-guard' );
	}
	if ( 'keep' === policy ) {
		return __( 'Leave subpages where they are', 'hierarchy-guard' );
	}
	if ( page && page.to ) {
		return sprintf(
			/* translators: %s: title of the page the subpages move under. */
			__( 'Move the subpages up under “%s”', 'hierarchy-guard' ),
			page.to.title
		);
	}
	return page
		? __( 'Make the subpages top-level pages', 'hierarchy-guard' )
		: __( 'Move subpages up one level', 'hierarchy-guard' );
}

/**
 * The description under a policy option. A sentence with URLs in it is a
 * template: <from /> and <to /> mark where the dialog puts the URLs.
 *
 * @param {string}      policy Policy.
 * @param {Object|null} page   The only page with subpages, or null for several.
 * @param {number}      cap    Count cap.
 * @return {string} Description or template.
 */
export function optionDescription( policy, page, cap ) {
	// Each sentence is passed as an argument, as in trashSentence(), so the
	// minifier keeps its translator comment beside it.
	const sentence = [];
	if ( 'trash_children' === policy && page && true === page.fallback ) {
		sentence.push(
			sprintf(
				/* translators: %s: the most subpages trashed together with a page, such as 1,000. */
				__(
					'Not available: there are more than %s.',
					'hierarchy-guard'
				),
				formatCount( cap )
			)
		);
	} else if ( 'trash_children' === policy && ! page ) {
		sentence.push(
			/* translators: "Their parent" is the page being trashed; "them" are its subpages. */
			__(
				'Restoring their parent restores them with their original status.',
				'hierarchy-guard'
			)
		);
	} else if ( 'trash_children' === policy ) {
		sentence.push(
			sprintf(
				/* translators: %s: page title; "it" or "them" are its subpages. */
				_n(
					'Restoring “%s” restores it with its original status.',
					'Restoring “%s” restores them with their original status.',
					page.descendants.count,
					'hierarchy-guard'
				),
				page.title
			)
		);
	} else if ( 'keep' === policy && page && keptUrl( page ) ) {
		sentence.push(
			/* translators: "Their" and "them" are the subpages; <from /> and <to /> are replaced by URLs. */
			__(
				'Their URLs change until you move them, for example <from /> becomes <to />.',
				'hierarchy-guard'
			)
		);
	} else if ( 'keep' === policy ) {
		sentence.push(
			/* translators: "Their" and "them" are the subpages of the page being trashed. */
			__(
				'Their URLs will contain “__trashed” until you move them.',
				'hierarchy-guard'
			)
		);
	} else if ( page && page.example ) {
		sentence.push(
			/* translators: "Their" are the subpages; <from /> and <to /> are replaced by URLs. */
			__(
				'Their URLs change, for example <from /> becomes <to />.',
				'hierarchy-guard'
			)
		);
	} else {
		sentence.push(
			/* translators: "Their" are the subpages of the page being trashed. */
			__( 'Their URLs change.', 'hierarchy-guard' )
		);
	}
	return sentence[ 0 ];
}

/**
 * The description under a policy option, as optionDescription() words it;
 * none for a policy whose description is about URLs while no URL changes,
 * under plain permalinks.
 *
 * @param {string}      policy     Policy.
 * @param {Object|null} page       The only page with subpages, or null for several.
 * @param {number}      cap        Count cap.
 * @param {boolean}     urlsChange Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Description or template, or ''.
 */
export function optionNote( policy, page, cap, urlsChange ) {
	return urlsChange || 'trash_children' === policy
		? optionDescription( policy, page, cap )
		: '';
}

/**
 * The trash dialog's note when some subpages can't be moved or trashed.
 *
 * @param {string} policy Policy.
 * @return {string} Sentence.
 */
export function deniedSentence( policy ) {
	const first =
		'trash_children' === policy
			? __(
					'You can’t move some of the subpages to the Trash.',
					'hierarchy-guard'
				)
			: __( 'You can’t edit some of the subpages.', 'hierarchy-guard' );
	return (
		first +
		' ' +
		/* translators: "They" are the subpages the user can't change. */
		__( 'They’ll stay where they are.', 'hierarchy-guard' )
	);
}

/**
 * What continuing does when the subpages couldn't be checked.
 *
 * @param {string} policy Policy that will apply.
 * @return {string} Sentence.
 */
export function previewError( policy ) {
	const outcomes = {
		/* translators: "they" are the subpages of the page being trashed. */
		reparent: __(
			'If you continue, they’ll move up one level.',
			'hierarchy-guard'
		),
		/* translators: "they" are the subpages of the page being trashed. */
		trash_children: __(
			'If you continue, they’ll go to the Trash too.',
			'hierarchy-guard'
		),
		/* translators: "they" are the subpages of the page being trashed. */
		keep: __(
			'If you continue, they’ll stay where they are.',
			'hierarchy-guard'
		),
	};
	return (
		__( 'The subpages couldn’t be checked.', 'hierarchy-guard' ) +
		' ' +
		( outcomes[ policy ] || outcomes.reparent )
	);
}

/**
 * The editor's warning before a save changes the URLs of a page with subpages.
 *
 * @param {number}  count   Subpages at every level.
 * @param {boolean} capped  Whether more exist.
 * @param {boolean} serving Whether built-in redirects are on.
 * @return {string} Sentence.
 */
export function saveWarning( count, capped, serving ) {
	return quickEditWarning( count, capped ) + ' ' + afterSave( serving );
}

/**
 * What happens to the old URLs once a save that changes them is made.
 *
 * @param {boolean} serving Whether built-in redirects are on.
 * @return {string} Sentence.
 */
export function afterSave( serving ) {
	return serving
		? __( 'The old URLs will redirect to the new ones.', 'hierarchy-guard' )
		: __(
				'After you save, you’ll see the redirects to add.',
				'hierarchy-guard'
			);
}

/**
 * The classic editor's confirmation before a save changes subpage URLs.
 *
 * @param {number}  count   Subpages at every level.
 * @param {boolean} capped  Whether more exist.
 * @param {boolean} serving Whether built-in redirects are on.
 * @return {string} Sentence ending in a question.
 */
export function classicConfirm( count, capped, serving ) {
	return (
		saveWarning( count, capped, serving ) +
		' ' +
		__( 'Continue?', 'hierarchy-guard' )
	);
}

/**
 * The warning when the slug or parent of a page with subpages changes.
 *
 * @param {number}  count  Subpages at every level.
 * @param {boolean} capped Whether more exist.
 * @return {string} Sentence.
 */
export function quickEditWarning( count, capped ) {
	return sprintf(
		/* translators: %s: number of subpages, such as 12 or 1,000+. */
		_n(
			'Saving will change the URL of this page and of its %s subpage.',
			'Saving will change the URLs of this page and of its %s subpages.',
			count,
			'hierarchy-guard'
		),
		formatCount( count, capped )
	);
}

/**
 * The Bulk Edit warning, when a new parent is chosen for selected pages of
 * which some have subpages.
 *
 * @param {number}  pages   Number of the published pages it moves that have subpages.
 * @param {boolean} serving Whether built-in redirects are on.
 * @return {string} Two sentences.
 */
export function bulkEditWarning( pages, serving ) {
	const change = sprintf(
		/* translators: %s: number of the pages it moves that have subpages. */
		_n(
			'Saving will change the URLs of the pages it moves, and of the subpages under %s of them.',
			'Saving will change the URLs of the pages it moves, and of the subpages under %s of them.',
			pages,
			'hierarchy-guard'
		),
		formatCount( pages )
	);
	return change + ' ' + afterSave( serving );
}

/**
 * The notice status for URLs a change moved, by what handles redirects.
 *
 * @param {boolean}     serving  Whether built-in redirects are on.
 * @param {Object|null} provider Detected redirect plugin.
 * @return {string} success, info or warning.
 */
export function changedStatus( serving, provider ) {
	if ( serving ) {
		return 'success';
	}
	return provider ? 'info' : 'warning';
}

/**
 * The sentence after a save changed URLs, by what handles redirects.
 *
 * @param {number}      count    Old URLs that now lead somewhere new.
 * @param {boolean}     capped   Whether more exist.
 * @param {boolean}     serving  Whether built-in redirects are on.
 * @param {Object|null} provider Detected redirect plugin.
 * @return {string} Sentence.
 */
export function changedSentence( count, capped, serving, provider ) {
	const shown = formatCount( count, capped );
	if ( serving ) {
		return sprintf(
			/* translators: %s: number of old URLs, such as 12 or 1,000+. */
			_n(
				'%s old URL now redirects to its new page.',
				'%s old URLs now redirect to their new pages.',
				count,
				'hierarchy-guard'
			),
			shown
		);
	}
	if ( provider ) {
		const changed = sprintf(
			/* translators: %s: number of URLs, such as 12 or 1,000+. */
			_n(
				'%s URL changed.',
				'%s URLs changed.',
				count,
				'hierarchy-guard'
			),
			shown
		);
		// Passed as an argument, as in trashSentence(), for the translator comments.
		const parts = [ changed ];
		if ( provider.name ) {
			parts.push(
				sprintf(
					/* translators: %s: name of the redirect plugin; "its" and "their" are the changed URLs'. */
					_n(
						'Add its redirect in %s.',
						'Add their redirects in %s.',
						count,
						'hierarchy-guard'
					),
					provider.name
				)
			);
		} else {
			parts.push(
				/* translators: "its" and "their" are the changed URLs'. */
				_n(
					'Add its redirect in your redirect plugin.',
					'Add their redirects in your redirect plugin.',
					count,
					'hierarchy-guard'
				)
			);
		}
		return parts.join( ' ' );
	}
	return sprintf(
		/* translators: %s: number of old URLs, such as 12 or 1,000+. */
		_n(
			'%s old URL may now show “Page not found”.',
			'%s old URLs may now show “Page not found”.',
			count,
			'hierarchy-guard'
		),
		shown
	);
}

/**
 * "View redirects (12)".
 *
 * @param {number}  count  Pairs.
 * @param {boolean} capped Whether more exist.
 * @return {string} Label.
 */
export function viewRedirectsLabel( count, capped ) {
	return sprintf(
		/* translators: %s: number of redirects, such as 12 or 1,000+. */
		__( 'View redirects (%s)', 'hierarchy-guard' ),
		formatCount( count, capped )
	);
}

/**
 * The CSV button's label: it names the redirect plugin only when the file is
 * in that plugin's own import layout.
 *
 * @param {(Object|null)} provider The detected redirect plugin: `name` and `csv`, its layout.
 * @return {string} Label.
 */
export function csvLabel( provider ) {
	if ( provider && provider.name && contract.CSV_GENERIC !== provider.csv ) {
		return sprintf(
			/* translators: %s: name of the redirect plugin. */
			__( 'Download CSV for %s', 'hierarchy-guard' ),
			provider.name
		);
	}
	return __( 'Download CSV', 'hierarchy-guard' );
}

/**
 * What to know before importing the CSV into the detected redirect plugin:
 * its own note, then that a plugin which adds a redirect for a changed page
 * on its own already has that row.
 *
 * @param {(Object|null)} provider The detected redirect plugin: `name` and `note`.
 * @return {string[]} Sentences.
 */
export function importNotes( provider ) {
	if ( ! provider ) {
		return [];
	}
	const own = provider.name
		? sprintf(
				/* translators: %s: name of the redirect plugin. */
				__(
					'If %s already added any of these redirects itself, skip those rows.',
					'hierarchy-guard'
				),
				provider.name
			)
		: __(
				'If your redirect plugin already added any of these redirects itself, skip those rows.',
				'hierarchy-guard'
			);
	return provider.note ? [ provider.note, own ] : [ own ];
}

/**
 * The import notes the modal shows under its buttons: whenever the CSV
 * button shows, so whenever the change has redirects, whether or not
 * built-in redirects are on.
 *
 * @param {Object}        data     A page of pairs: `total`.
 * @param {(Object|null)} provider The detected redirect plugin: `name` and `note`.
 * @return {string[]} Sentences.
 */
export function shownImportNotes( data, provider ) {
	return data.total > 0 ? importNotes( provider ) : [];
}

/**
 * What handles the redirects of a page's pairs: whether the server serves
 * the type, and the redirect plugin detected.
 *
 * @param {{served: boolean, provider: (Object|null)}} redirects The page's redirects from the REST route, or the type's.
 * @return {{serving: boolean, provider: (Object|null)}} Redirects for the pairs.
 */
export function pairsRedirects( redirects ) {
	return {
		serving: Boolean( redirects.served ),
		provider: redirects.provider || null,
	};
}

/**
 * What trashing a page would do to its subpages, for the editor panel.
 *
 * @param {Object} data Hierarchy from the REST route.
 * @return {string} Sentence, or an empty string without subpages.
 */
export function trashNote( data ) {
	const children = data.children_total;
	const all = data.descendants.count;
	if ( ! children ) {
		return '';
	}
	if ( 'trash_children' === data.trash_policy ) {
		return sprintf(
			/* translators: %s: number of subpages at every level. */
			_n(
				'Trashing this page moves its %s subpage to the trash too.',
				'Trashing this page moves its %s subpages to the trash too.',
				all,
				'hierarchy-guard'
			),
			formatCount( all, data.descendants.capped )
		);
	}
	if ( 'keep' === data.trash_policy ) {
		return sprintf(
			/* translators: %s: number of direct subpages. */
			_n(
				'Trashing this page leaves its %s subpage where it is.',
				'Trashing this page leaves its %s subpages where they are.',
				children,
				'hierarchy-guard'
			),
			formatCount( children, data.children_capped )
		);
	}
	if ( data.trash_to ) {
		return sprintf(
			/* translators: 1: number of direct subpages, 2: title of the page they would move under. */
			_n(
				'Trashing this page moves its %1$s subpage under “%2$s”.',
				'Trashing this page moves its %1$s subpages under “%2$s”.',
				children,
				'hierarchy-guard'
			),
			formatCount( children, data.children_capped ),
			data.trash_to.title
		);
	}
	return sprintf(
		/* translators: %s: number of direct subpages. */
		_n(
			'Trashing this page makes its %s subpage a top-level page.',
			'Trashing this page makes its %s subpages top-level pages.',
			children,
			'hierarchy-guard'
		),
		formatCount( children, data.children_capped )
	);
}

/**
 * Why an old URL has no new one, by the reason the pairs route gives:
 * Pairs::REASONS. A reason this has no words for falls back to the plainest
 * sentence, with a warning in development.
 *
 * @param {Object}  row   Unresolved row from the pairs route.
 * @param {boolean} lower Whether to say "trash" in lower case, as the block editor does.
 * @return {string} Sentence.
 */
export function unresolvedSentence( row, lower = false ) {
	switch ( row.reason ) {
		case contract.REASON_TRASH:
			return lower
				? sprintf(
						/* translators: %s: an old URL. */
						__(
							'%s is in the trash, so it has no new URL.',
							'hierarchy-guard'
						),
						row.old
					)
				: sprintf(
						/* translators: %s: an old URL. */
						__(
							'%s is in the Trash, so it has no new URL.',
							'hierarchy-guard'
						),
						row.old
					);
		case contract.REASON_IN_USE:
			return sprintf(
				/* translators: %s: an old URL. */
				__(
					'%s belongs to another page now, so it needs no redirect.',
					'hierarchy-guard'
				),
				row.old
			);
		case contract.REASON_UNPUBLISHED:
			return sprintf(
				/* translators: %s: an old URL. */
				__(
					'%s leads to a page that isn’t published.',
					'hierarchy-guard'
				),
				row.old
			);
		case contract.REASON_NONE:
			return noNewUrl( row.old );
	}
	// A development build only: the production build drops this.
	if ( globalThis.SCRIPT_DEBUG ) {
		// eslint-disable-next-line no-console
		console.warn(
			`Hierarchy Guard has no sentence for the reason "${ row.reason }".`
		);
	}
	return noNewUrl( row.old );
}

/**
 * An old URL that leads nowhere.
 *
 * @param {string} old The old URL.
 * @return {string} Sentence.
 */
function noNewUrl( old ) {
	return sprintf(
		/* translators: %s: an old URL. */
		__( '%s has no new URL.', 'hierarchy-guard' ),
		old
	);
}

/**
 * What "Copy as text" says it copied.
 *
 * @param {number}  count  Pairs copied.
 * @param {boolean} capped Whether more exist.
 * @return {string} Sentence.
 */
export function copiedSentence( count, capped ) {
	return capped
		? sprintf(
				/* translators: %s: number of redirects copied, such as 1,000. */
				__( 'Copied the first %s.', 'hierarchy-guard' ),
				formatCount( count )
			)
		: __( 'Copied.', 'hierarchy-guard' );
}

/**
 * Pairs as plain text, one "old new" line each.
 *
 * @param {Array<{old: string, new: string}>} pairs Pairs.
 * @return {string} Text.
 */
export function pairsText( pairs ) {
	return pairs.map( ( pair ) => pair.old + ' ' + pair.new ).join( '\n' );
}

/**
 * The Tree view's toggle: "Show the subpages of “About”", or "Hide …" once open.
 *
 * @param {boolean} open  Whether the row is open.
 * @param {string}  title Page title.
 * @return {string} Label.
 */
export function treeToggleLabel( open, title ) {
	return open
		? sprintf(
				/* translators: %s: page title. */
				__( 'Hide the subpages of “%s”', 'hierarchy-guard' ),
				title
			)
		: sprintf(
				/* translators: %s: page title. */
				__( 'Show the subpages of “%s”', 'hierarchy-guard' ),
				title
			);
}

/**
 * The name of the Tree view's "Show more" button: "Show more subpages of “About”".
 *
 * @param {string} title The opened page's title.
 * @return {string} Label.
 */
export function treeMoreLabel( title ) {
	return sprintf(
		/* translators: %s: page title. */
		__( 'Show more subpages of “%s”', 'hierarchy-guard' ),
		title
	);
}

/**
 * The name of the Tree view's "Try again" button: "Try again loading subpages of “About”".
 *
 * @param {string} title The opened page's title.
 * @return {string} Label.
 */
export function treeRetryLabel( title ) {
	return sprintf(
		/* translators: %s: page title. */
		__( 'Try again loading subpages of “%s”', 'hierarchy-guard' ),
		title
	);
}

/**
 * The Tree view's "Show more" row: "50 of 128 subpages shown".
 *
 * @param {number}  shown  Subpages on the screen.
 * @param {number}  total  Subpages in all, at most the cap.
 * @param {boolean} capped Whether more than the cap exist.
 * @return {string} Line.
 */
export function treeShownLine( shown, total, capped = false ) {
	return sprintf(
		/* translators: 1: subpages on the screen, such as 50, 2: subpages in all, such as 128 or 1,000+. */
		_n(
			'%1$s of %2$s subpage shown',
			'%1$s of %2$s subpages shown',
			total,
			'hierarchy-guard'
		),
		formatCount( shown ),
		formatCount( total, capped )
	);
}

/**
 * The Tree view's last row past the cap: "Only the 1,000 oldest subpages are shown.",
 * in menu order, as the route reads a large parent's subpages without sorting every one.
 *
 * @param {number} cap The most subpages the tree shows.
 * @return {string} Sentence.
 */
export function treeCappedSentence( cap ) {
	return sprintf(
		/* translators: %s: the most subpages the tree shows, such as 1,000. */
		_n(
			'Only the %s oldest subpage is shown.',
			'Only the %s oldest subpages are shown.',
			cap,
			'hierarchy-guard'
		),
		formatCount( cap )
	);
}

/**
 * The row actions and labels of a subpage the Tree view loaded, as core
 * words them for the rows it prints.
 *
 * @param {string} title Page title.
 * @return {Object<string,string>} Labels.
 */
export function treeRowLabels( title ) {
	return {
		edit: __( 'Edit', 'hierarchy-guard' ),
		editLabel: sprintf(
			/* translators: %s: page title. */
			__( 'Edit “%s”', 'hierarchy-guard' ),
			title
		),
		trash: _x( 'Trash', 'verb', 'hierarchy-guard' ),
		trashLabel: sprintf(
			/* translators: %s: page title. */
			__( 'Move “%s” to the Trash', 'hierarchy-guard' ),
			title
		),
		view: _x( 'View', 'verb', 'hierarchy-guard' ),
		viewLabel: sprintf(
			/* translators: %s: page title. */
			__( 'View “%s”', 'hierarchy-guard' ),
			title
		),
		subpages: __( 'View subpages', 'hierarchy-guard' ),
		subpagesLabel: sprintf(
			/* translators: %s: page title. */
			__( 'View subpages of “%s”', 'hierarchy-guard' ),
			title
		),
		details: __( 'Show more details', 'hierarchy-guard' ),
		noSubpages: __( 'No subpages', 'hierarchy-guard' ),
		noAuthor: __( '(no author)', 'hierarchy-guard' ),
		// The name WordPress 7.1 gives an untitled row's title cell.
		noTitle: __( 'no title', 'hierarchy-guard' ),
	};
}

/**
 * "View the 3 subpages of “About”", the label of a row's count link.
 *
 * @param {number}  count  Subpages.
 * @param {boolean} capped Whether more exist.
 * @param {string}  title  Page title.
 * @return {string} Label.
 */
export function viewSubpagesLabel( count, capped, title ) {
	return sprintf(
		/* translators: 1: number of subpages, such as 3 or 1,000+, 2: page title. */
		_n(
			'View the %1$s subpage of “%2$s”',
			'View the %1$s subpages of “%2$s”',
			count,
			'hierarchy-guard'
		),
		formatCount( count, capped ),
		title
	);
}

/**
 * A loaded row's description, as core gives its own rows: "Child of About".
 *
 * @param {string} title The parent page's title.
 * @return {string} Description.
 */
export function childOfLabel( title ) {
	return sprintf(
		/* translators: %s: parent page title. */
		__( 'Child of %s', 'hierarchy-guard' ),
		title
	);
}

/**
 * Core's lock notice on a row: "Priya is currently editing".
 *
 * @param {string} name The display name of the user holding the lock.
 * @return {string} Notice.
 */
export function lockedLabel( name ) {
	return sprintf(
		/* translators: %s: user's display name. */
		__( '%s is currently editing', 'hierarchy-guard' ),
		name
	);
}
