<?php
/**
 * Plugin settings.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, defaults and sanitizes the single settings option.
 */
final class Settings {

	public const OPTION = 'hierarchy_guard_settings';

	/**
	 * The Settings API group the Settings tab saves.
	 */
	public const GROUP = 'hierarchy_guard';

	/**
	 * The option's keys. The Settings tab names its fields with them.
	 */
	public const KEY_POST_TYPES      = 'post_types';
	public const KEY_TRASH_POLICY    = 'trash_policy';
	public const KEY_SERVE_REDIRECTS = 'serve_redirects';

	public const POLICY_REPARENT       = 'reparent';
	public const POLICY_TRASH_CHILDREN = 'trash_children';
	public const POLICY_KEEP           = 'keep';

	public const POLICIES = [
		self::POLICY_REPARENT,
		self::POLICY_TRASH_CHILDREN,
		self::POLICY_KEEP,
	];

	/**
	 * Default values. post_types null means "every public hierarchical type".
	 *
	 * @return array{post_types:string[]|null,trash_policy:string,serve_redirects:bool}
	 */
	public static function defaults(): array {
		return [
			self::KEY_POST_TYPES      => null,
			self::KEY_TRASH_POLICY    => self::POLICY_REPARENT,
			self::KEY_SERVE_REDIRECTS => false,
		];
	}

	/**
	 * The stored choice of post types: null for every public hierarchical
	 * type, including ones registered later, else the names ticked. The
	 * hierarchy_guard_post_types filter is applied by Post_Types::supported().
	 *
	 * @return string[]|null
	 */
	public static function post_types(): ?array {
		return self::stored()[ self::KEY_POST_TYPES ];
	}

	/**
	 * Whether the built-in redirect server is on. Reads the strings "false" and "0" as off.
	 *
	 * @return bool
	 */
	public static function serve_redirects(): bool {
		return rest_sanitize_boolean( self::stored()[ self::KEY_SERVE_REDIRECTS ] );
	}

	/**
	 * The trash policy as saved, before the hierarchy_guard_default_trash_policy filter.
	 *
	 * @return string One of Settings::POLICIES.
	 */
	public static function saved_trash_policy(): string {
		return self::stored()[ self::KEY_TRASH_POLICY ];
	}

	/**
	 * The policy used when no dialog could ask the editor.
	 *
	 * @return string One of Settings::POLICIES.
	 */
	public static function trash_policy(): string {
		$policy = self::saved_trash_policy();

		/**
		 * Filters the default trash policy.
		 *
		 * @since 1.0.0
		 *
		 * @param string $policy One of Settings::POLICIES.
		 */
		$policy = (string) apply_filters( 'hierarchy_guard_default_trash_policy', $policy );

		return in_array( $policy, self::POLICIES, true ) ? $policy : self::POLICY_REPARENT;
	}

	/**
	 * Registers the option with its sanitize callback and defaults. Hooked on
	 * init, so the callback also covers WP-CLI and REST writes.
	 */
	public static function register_option(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ self::class, 'sanitize' ],
				'default'           => self::defaults(),
			]
		);
	}

	/**
	 * Sanitize callback for register_setting().
	 *
	 * @param mixed $input Raw option value.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : [];
		// Absent or null keeps null: every public hierarchical type. The form always
		// submits the key through a hidden input, so "none checked" arrives as [ '' ].
		$types = null;
		if ( isset( $input[ self::KEY_POST_TYPES ] ) ) {
			$types = array_map( 'sanitize_key', (array) $input[ self::KEY_POST_TYPES ] );
			$types = array_filter( $types, static fn( string $type ): bool => '' !== $type );
			$types = array_values( array_intersect( $types, Post_Types::candidates() ) );
			// Every box checked keeps the default: all types, including ones registered later.
			if ( [] !== Post_Types::candidates() && [] === array_diff( Post_Types::candidates(), $types ) ) {
				$types = null;
			}
		}

		$policy = isset( $input[ self::KEY_TRASH_POLICY ] ) && is_string( $input[ self::KEY_TRASH_POLICY ] ) ? sanitize_key( $input[ self::KEY_TRASH_POLICY ] ) : self::POLICY_REPARENT;
		if ( ! in_array( $policy, self::POLICIES, true ) ) {
			$policy = self::POLICY_REPARENT;
		}

		return [
			self::KEY_POST_TYPES      => $types,
			self::KEY_TRASH_POLICY    => $policy,
			self::KEY_SERVE_REDIRECTS => rest_sanitize_boolean( $input[ self::KEY_SERVE_REDIRECTS ] ?? false ),
		];
	}

	/**
	 * The stored values merged over the defaults. A save writes every key, so
	 * each holds what sanitize() gave it.
	 *
	 * @return array{post_types:string[]|null,trash_policy:string,serve_redirects:bool}
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, [] );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : [] );
	}
}
