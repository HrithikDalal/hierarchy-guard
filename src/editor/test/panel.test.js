// @vitest-environment happy-dom
/**
 * When the Hierarchy panel says it is loading.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../../common/api', () => ( {
	// The hierarchy never arrives, so the spinner stays.
	fetchHierarchy: () => new Promise( () => {} ),
	fetchPairs: () => new Promise( () => {} ),
} ) );
vi.mock( '@wordpress/data', () => ( {
	// A published page whose slug is edited, so the save warning loads the
	// hierarchy, with its panel stored as open.
	useSelect: () => ( {
		postId: 5,
		postType: 'page',
		status: 'publish',
		urlEdited: true,
		saving: false,
		autosaving: false,
		saved: false,
		opened: true,
	} ),
	useDispatch: () => ( { createNotice: () => {}, removeNotice: () => {} } ),
} ) );
vi.mock( '@wordpress/editor', () => ( {
	// Core fills the panel's body only while the sidebar shows it, whatever the stored preference.
	PluginDocumentSettingPanel: ( { children } ) =>
		globalThis.panelShown ? children : null,
	PluginPostStatusInfo: ( { children } ) => children,
	store: {},
} ) );

const { speak } = await import( '@wordpress/a11y' );
const { createElement, createRoot, flushSync } =
	await import( '@wordpress/element' );
const { default: config } = await import( '../../common/config' );
const { default: HierarchyPlugin } = await import( '../panel' );

/**
 * Lets React and the requests settle.
 *
 * @return {Promise<void>} Settled.
 */
const settle = () =>
	new Promise( ( resolve ) => window.setTimeout( resolve, 20 ) );

describe( 'the Hierarchy panel while it loads', () => {
	beforeEach( () => {
		config.postTypes = [ 'page' ];
		speak.mockClear();
	} );

	/**
	 * Renders the plugin, its panel on screen or not, and counts what it said.
	 *
	 * @param {boolean} shown Whether core shows the panel.
	 * @return {Promise<number>} "Loading…" announcements.
	 */
	const loadingSaid = async ( shown ) => {
		globalThis.panelShown = shown;
		const root = createRoot( window.document.createElement( 'div' ) );
		flushSync( () => root.render( createElement( HierarchyPlugin ) ) );
		await settle();
		const said = speak.mock.calls.filter(
			( [ text ] ) => 'Loading…' === text
		).length;
		root.unmount();
		return said;
	};

	it( 'says “Loading…” only while the panel is on screen, though stored as open', async () => {
		expect( await loadingSaid( false ) ).toBe( 0 );
		expect( await loadingSaid( true ) ).toBe( 1 );
		expect( speak ).toHaveBeenCalledWith( 'Loading…', 'polite' );
	} );
} );
