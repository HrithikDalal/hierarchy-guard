<?php
/**
 * What the current admin request is about to do.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Trash;

use HierarchyGuard\Admin\Contract;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core's Pages list trashes and restores bulk selections one ID at a time and
 * stops with wp_die() when an ID is already in, or already out of, the trash.
 * The plugin leaves those IDs to core instead of handling them as subpages.
 * Its Bulk Edit saves a selection one page at a time too.
 */
final class Request {

	/**
	 * Core's bulk trash or untrash last read, with the request it was read from.
	 *
	 * @var array{raw:array<int,mixed>,action:string,ids:int[]}|null
	 */
	private static ?array $core = null;

	/**
	 * Hooks into core.
	 */
	public static function register(): void {
		add_action( 'load-edit.php', [ self::class, 'prime' ] );
	}

	/**
	 * Reads core's bulk selection when the list loads, before core's loop
	 * runs: the loop's own trashes and restores change the statuses the
	 * read checks, so a read made inside it would stop at a page core had
	 * just handled.
	 */
	public static function prime(): void {
		self::core_bulk();
	}

	/**
	 * Post IDs that core's bulk trash or untrash in edit.php will process in
	 * this request, read as its loop reads them: the IDs before the first
	 * one core stops at with wp_die(), as for an ID it can't find or the
	 * user may not trash or restore, and for a trash without the pages
	 * someone else is editing, which core passes over.
	 *
	 * @return int[]
	 */
	public static function core_ids(): array {
		return self::core_bulk()['ids'];
	}

	/**
	 * The IDs core's bulk untrash in edit.php restores in this request;
	 * empty for any other request.
	 *
	 * @return int[]
	 */
	public static function restored_ids(): array {
		$bulk = self::core_bulk();
		return 'untrash' === $bulk['action'] ? $bulk['ids'] : [];
	}

	/**
	 * Core's bulk trash or untrash in edit.php, read once per request: every
	 * page it trashes or restores asks for it, and it can hold 999 IDs. It is
	 * read again only when the request or its user changes, as in tests.
	 *
	 * @return array{raw:array<int,mixed>,action:string,ids:int[]} The action, '' outside a bulk trash or untrash, and its IDs.
	 */
	private static function core_bulk(): array {
		$raw = self::raw_bulk();
		if ( null === self::$core || $raw !== self::$core['raw'] ) {
			$action     = 'edit.php' === $raw[0] && empty( $raw[1] ) && in_array( $raw[2], [ 'trash', 'untrash' ], true ) ? $raw[2] : '';
			self::$core = [
				'raw'    => $raw,
				'action' => $action,
				'ids'    => '' === $action ? [] : self::loop( $action, self::selection( $raw[3], $raw[4], $raw[5] ) ),
			];
		}
		return self::$core;
	}

	/**
	 * What core's bulk trash or untrash reads from the request, as it sent
	 * it: the screen, the filter, the action, the selection fields core
	 * reads, and the user.
	 *
	 * @return array<int,mixed>
	 */
	private static function raw_bulk(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read only, to compare with the request read last; core verified the bulk-posts nonce before it calls wp_trash_post() or wp_untrash_post().
		$raw = [
			$GLOBALS['pagenow'] ?? '',
			$_REQUEST[ Contract::CORE_FILTER ] ?? '',
			$_REQUEST[ Contract::CORE_BULK_ACTION ] ?? '',
			$_REQUEST['media'] ?? null,
			$_REQUEST['ids'] ?? null,
			$_REQUEST['post'] ?? null,
			get_current_user_id(),
		];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		return $raw;
	}

	/**
	 * The selection as core's edit.php reads it: the media field first, as
	 * it is, nothing when empty; else the ids list Undo sends, split as it
	 * is; else the checked rows, each through intval(). Core fails on a
	 * list or a string where it expects the other, and acts on nothing then.
	 *
	 * @param mixed $media The media field.
	 * @param mixed $ids   The ids field.
	 * @param mixed $post  The post field.
	 * @return array<int,mixed>
	 */
	private static function selection( $media, $ids, $post ): array {
		if ( null !== $media ) {
			// Core loops over it as ( array ), each value through get_post().
			return empty( $media ) ? [] : (array) wp_unslash( $media );
		}
		if ( null !== $ids ) {
			return is_string( $ids ) ? explode( ',', wp_unslash( $ids ) ) : [];
		}
		return is_array( $post ) && [] !== $post ? array_map( 'intval', $post ) : [];
	}

	/**
	 * The IDs core's loop acts on. It stops with wp_die() at the first ID
	 * the user may not trash or restore, as for one that names no post, and
	 * at the first whose trash or restore fails: a page already in the Trash
	 * for a trash, or out of it for a restore, as a page listed twice is by
	 * the time core reaches it again. A trash passes over a page someone else
	 * is editing first, as core checks that before trashing.
	 *
	 * @param string                $action trash or untrash.
	 * @param array<int,mixed>      $values The selection, as core reads it.
	 * @return int[]
	 */
	private static function loop( string $action, array $values ): array {
		$trash = 'untrash' !== $action;
		_prime_post_caches( array_filter( array_map( 'intval', $values ), static fn( int $id ): bool => $id > 0 ), false, $trash );
		$ids = [];
		foreach ( $values as $value ) {
			// Core's loop reaches each value through get_post(), in its capability check and its trash or restore, so
			// what counts as a post, and which one, is core's to say: its answer for "12abc" differs by version, and it
			// reads 0 as the global post.
			$post = get_post( $value );
			if ( ! $post instanceof WP_Post || ! current_user_can( 'delete_post', $value ) ) {
				break;
			}
			if ( $trash && false !== wp_check_post_lock( $value ) ) {
				continue;
			}
			$id = (int) $post->ID;
			if ( isset( $ids[ $id ] ) || ( 'trash' === $post->post_status ) === $trash ) {
				break;
			}
			$ids[ $id ] = $id;
		}
		return array_values( $ids );
	}

	/**
	 * The Bulk Edit selection last read, with its IDs and their key.
	 *
	 * @var array{raw:array<int|string,mixed>,ids:int[],key:string}|null
	 */
	private static ?array $bulk = null;

	/**
	 * Post IDs core's Bulk Edit in edit.php saves in this request, in the
	 * list's order, which bulk_edit_posts() keeps.
	 *
	 * @return int[]
	 */
	public static function bulk_edit_ids(): array {
		return self::bulk_edit()['ids'];
	}

	/**
	 * The same IDs as one string, to tell one selection from another; empty
	 * outside a Bulk Edit.
	 *
	 * @return string
	 */
	public static function bulk_edit_key(): string {
		return self::bulk_edit()['key'];
	}

	/**
	 * The Bulk Edit selection, parsed once per request: every save in a Bulk
	 * Edit asks for it, and it can hold 999 IDs. It is parsed again only
	 * when the request's selection is a different one, as in tests.
	 *
	 * @return array{ids:int[],key:string,raw?:array<int|string,mixed>} The IDs and their key; inside a Bulk Edit also raw, the selection as the request sent it, kept only to tell whether it changed.
	 */
	private static function bulk_edit(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only; core verified the bulk-posts nonce before bulk_edit_posts() saves anything.
		if ( 'edit.php' !== ( $GLOBALS['pagenow'] ?? '' ) || ! isset( $_REQUEST['bulk_edit'], $_REQUEST['post'] ) ) {
			return [
				'ids' => [],
				'key' => '',
			];
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only compared with the selection read last, to tell whether it changed; it is sanitized below.
		$raw = (array) $_REQUEST['post'];
		if ( null === self::$bulk || $raw !== self::$bulk['raw'] ) {
			// Through intval(), as bulk_edit_posts() reads it, after sanitizing: a negative ID names no page, so only IDs above 0 are kept.
			$ids        = array_values( array_unique( array_filter( array_map( 'intval', array_map( 'sanitize_text_field', (array) wp_unslash( $raw ) ) ), static fn( int $id ): bool => $id > 0 ) ) );
			self::$bulk = [
				'raw' => $raw,
				'ids' => $ids,
				'key' => implode( ',', $ids ),
			];
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return self::$bulk;
	}
}
