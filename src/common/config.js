/**
 * The plugin's settings, printed by Admin\Assets before each bundle, keyed
 * by the contract's CONFIG_ names. The server always prints every value;
 * these empty ones stand in only where nothing was printed.
 */
const empty = {
	served: false,
	urlsChange: false,
	provider: null,
	settingsUrl: '',
	policyUrl: '',
	policies: [],
	postTypes: [],
	locale: '',
	restNonce: '',
};

export default { ...empty, ...( globalThis.hierarchyGuard || {} ) };
