<?php
/**
 * Old and new URL pairs for the redirects a change needs.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Redirects;

use HierarchyGuard\Ledger;
use HierarchyGuard\Paths;
use HierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the old URLs a change left behind and where each leads now.
 *
 * A block starts at one old path (Pairs_Blocks). Its head is the post that
 * path leads to, or none. Below it come the published pages that lived under
 * the old path, depth first in menu order: the first-level pages at the
 * slugs they had under it, the pages below them at their current slugs,
 * which is exact while the change is fresh. Every block of a change is walked
 * together, one query pair per level, and no walk goes past the count cap or
 * the server's segment cap. Last, every pair is checked against a model of
 * the server (Batch_Resolver): the request must be a 404 by the site's
 * rewrite rules as Rules::is_404() reads them, and the resolver's rules must
 * lead to the pair's page, or to the URL target an administrator set on its
 * record, with the code chosen there. A pair the model cannot vouch for is
 * left out. Nothing is stored: the collected pairs are cached for a few
 * minutes, keyed on the posts' and the ledger's last change.
 */
final class Pairs {

	public const PER_PAGE  = 20;
	public const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Why an old URL has no new one: a live page uses it, the page it leads
	 * to isn't published, it is in the Trash, or nothing is served there.
	 * The scripts word each one.
	 */
	public const REASON_IN_USE      = 'in_use';
	public const REASON_UNPUBLISHED = 'unpublished';
	public const REASON_TRASH       = 'trash';
	public const REASON_NONE        = 'none';

	public const REASONS = [
		self::REASON_IN_USE,
		self::REASON_UNPUBLISHED,
		self::REASON_TRASH,
		self::REASON_NONE,
	];

	/**
	 * Every pair of a change: one block per page a save moved or renamed, or
	 * per root of a trash whose subpages moved up, while it is in the trash.
	 * Once one of those pages is deleted for good, the list is gone, with no
	 * pairs.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return array{post_type:string,pairs:array<int,array{old:string,id:int,temporary:bool,url:string}>,unresolved:array<int,array{old:string,reason:string}>,capped:bool,gone:bool}
	 */
	public function collect_change( array $change ): array {
		return $this->cached(
			'change:' . (string) ( $change['id'] ?? '' ) . ':' . (int) ( $change['updated'] ?? 0 ),
			function () use ( $change ): array {
				$gone              = false;
				$blocks            = Pairs_Blocks::change_blocks( $change, $gone );
				$collected         = $this->collect( $blocks, (string) ( $change['post_type'] ?? 'page' ) );
				$collected['gone'] = $gone;
				return $collected;
			}
		);
	}

	/**
	 * Every pair of the blocks, up to the count cap.
	 *
	 * A block is skipped when its old path has no URL (plain permalinks, or a
	 * type without a permastruct), when it leads where it already is, or when
	 * its pages now sit under the trash. A block whose old path a live page
	 * uses now is unresolved: redirect plugins redirect before WordPress
	 * looks, so listing it would hide that page. Its old subpage paths no
	 * published page uses are still listed, as the resolver serves them.
	 *
	 * Each first-level page is listed at its old segment under the block's old
	 * path, and the pages below it at their current slugs. An old path the
	 * ledger gives to another live post leads to that post, so it is dropped
	 * here with the pages walked below it. When the newest live holder of a
	 * block's own old path is another page outside the trash, the whole block
	 * is unresolved. Last, each pair is checked against what the resolver
	 * serves.
	 *
	 * @param array<int,array<string,mixed>> $blocks    Blocks.
	 * @param string                         $post_type Post type name.
	 * @return array{post_type:string,pairs:array<int,array{old:string,id:int,temporary:bool,url:string}>,unresolved:array<int,array{old:string,reason:string}>,capped:bool}
	 */
	public function collect( array $blocks, string $post_type ): array {
		$cap        = Subtree::count_cap();
		$unresolved = [];
		$open       = self::open_blocks( $blocks, $post_type );
		$in_use     = self::in_use( $open, $post_type, $unresolved );
		$tree       = $this->walk( $open, $post_type, $cap );
		$listing    = self::listing( $open, $in_use, $tree, $cap, $unresolved );

		// The ledger as the resolver reads it, for every prefix of every path
		// listed, in one query.
		$olds  = array_merge( array_column( $listing['pairs'], 'old' ), array_map( static fn( array $block ): string => (string) $block['old'], $open ) );
		$facts = Batch_Resolver::ledger_facts( Batch_Resolver::prefixes( $olds ), $post_type );
		$gone  = self::dropped( $open, $listing, Batch_Resolver::holders( $olds, $facts ) );

		return [
			'post_type'  => $post_type,
			'pairs'      => self::served_only( $open, $listing, $gone, $post_type, $facts, $unresolved ),
			'unresolved' => $unresolved,
			'capped'     => $listing['capped'] || $tree['capped'] || in_array( true, array_column( $blocks, 'capped' ), true ),
		];
	}

	/**
	 * The blocks that can list anything: their old path has a URL, leads
	 * somewhere else than where it is, and their pages are not under the trash.
	 *
	 * @param array<int,array<string,mixed>> $blocks    Blocks.
	 * @param string                         $post_type Post type name.
	 * @return array<int,array<string,mixed>> Blocks by index.
	 */
	private static function open_blocks( array $blocks, string $post_type ): array {
		$open = [];
		foreach ( $blocks as $index => $block ) {
			$old  = (string) $block['old'];
			$base = (string) $block['base'];
			if ( '' === $old || '' === Paths::url( $post_type, $old ) || $old === $base || Paths::has_trashed_segment( $base ) ) {
				continue;
			}
			$open[ $index ] = $block;
		}
		return $open;
	}

	/**
	 * The blocks whose old path a live page uses now, each added as unresolved.
	 *
	 * @param array<int,array<string,mixed>>             $open       Blocks by index.
	 * @param string                                     $post_type  Post type name.
	 * @param array<int,array{old:string,reason:string}> $unresolved Unresolved rows; one is added per block.
	 * @return array<int,true> By block index.
	 */
	private static function in_use( array $open, string $post_type, array &$unresolved ): array {
		$owners = Batch_Resolver::owners( array_map( static fn( array $block ): string => (string) $block['old'], $open ), $post_type );
		$in_use = [];
		foreach ( $open as $index => $block ) {
			$old   = (string) $block['old'];
			$owner = $owners[ $old ] ?? 0;
			// The page there now is reached before any redirect; the old subpage paths no page uses still redirect.
			if ( $owner > 0 && $owner !== (int) $block['head'] && is_post_publicly_viewable( $owner ) ) {
				$in_use[ $index ] = true;
				$unresolved[]     = [
					'old'    => $old,
					'reason' => self::REASON_IN_USE,
				];
			}
		}
		return $in_use;
	}

	/**
	 * Each block's head and the pages listed below it, up to the cap, with the
	 * pairs of the block above each pair.
	 *
	 * @param array<int,array<string,mixed>>             $open       Blocks by index.
	 * @param array<int,true>                            $in_use     Blocks whose old path a live page uses, by index.
	 * @param array<string,mixed>                        $tree       The walk.
	 * @param int                                        $cap        Most pairs.
	 * @param array<int,array{old:string,reason:string}> $unresolved Unresolved rows; a head with no new URL is added.
	 * @return array{pairs:array<int,array{old:string,id:int}>,lineage:array<int,int[]>,block_of:array<int,int>,headless:array<int,true>,capped:bool}
	 */
	private static function listing( array $open, array $in_use, array $tree, int $cap, array &$unresolved ): array {
		$listing = [
			'pairs'    => [],
			'lineage'  => [],
			'block_of' => [],
			'headless' => [],
			'capped'   => false,
		];
		foreach ( $open as $index => $block ) {
			$at = self::list_head( $listing, $index, $block, isset( $in_use[ $index ] ), $unresolved );
			foreach ( self::listed_by_segment( $block, $tree['tops'][ $index ] ?? [], $tree['kids'] ) as [ $path, $id ] ) {
				if ( count( $listing['pairs'] ) >= $cap ) {
					$listing['capped'] = true;
					return $listing;
				}
				$at[ $path ] = self::add_pair( $listing, $index, $path, $id, self::above( $path, $at ) );
			}
		}
		return $listing;
	}

	/**
	 * Lists a block's own old path when it leads to a page anyone can view;
	 * otherwise the block is headless, and unresolved unless a live page uses
	 * its old path, which in_use() added already.
	 *
	 * @param array<string,mixed>                        $listing    The listing so far; see listing().
	 * @param int                                        $index      Block index.
	 * @param array<string,mixed>                        $block      Block.
	 * @param bool                                       $in_use     Whether a live page uses its old path.
	 * @param array<int,array{old:string,reason:string}> $unresolved Unresolved rows; a head with no new URL is added.
	 * @return array<string,int> The block's pairs listed so far, by old path: its own, or none.
	 */
	private static function list_head( array &$listing, int $index, array $block, bool $in_use, array &$unresolved ): array {
		$old  = (string) $block['old'];
		$head = (int) $block['head'];
		$post = $head > 0 ? get_post( $head ) : null;
		if ( ! $in_use && $post instanceof WP_Post && is_post_publicly_viewable( $post ) ) {
			return [ $old => self::add_pair( $listing, $index, $old, $head, null ) ];
		}
		$listing['headless'][ $index ] = true;
		if ( ! $in_use ) {
			$unresolved[] = [
				'old'    => $old,
				'reason' => (string) $block['reason'],
			];
		}
		return [];
	}

	/**
	 * The pairs of a block above an old path: those its old path lies under.
	 *
	 * @param string            $path Old path.
	 * @param array<string,int> $at   The block's pairs listed so far, by old path.
	 * @return int[] Pair indexes, nearest first.
	 */
	private static function above( string $path, array $at ): array {
		$above    = [];
		$segments = explode( '/', $path );
		for ( $length = count( $segments ) - 1; $length >= 1; $length-- ) {
			$prefix = implode( '/', array_slice( $segments, 0, $length ) );
			if ( isset( $at[ $prefix ] ) ) {
				$above[] = $at[ $prefix ];
			}
		}
		return $above;
	}

	/**
	 * Adds a pair to the listing.
	 *
	 * @param array<string,mixed> $listing The listing so far; see listing().
	 * @param int                 $index   Its block's index.
	 * @param string              $old     Old path.
	 * @param int                 $id      The page it leads to.
	 * @param int[]|null          $above   The pairs of its block above it, or null for a block's own old path.
	 * @return int The pair's index.
	 */
	private static function add_pair( array &$listing, int $index, string $old, int $id, ?array $above ): int {
		$i = count( $listing['pairs'] );
		if ( null !== $above ) {
			$listing['lineage'][ $i ] = $above;
		}
		$listing['block_of'][ $i ] = $index;
		$listing['pairs'][]        = [
			'old' => $old,
			'id'  => $id,
		];
		return $i;
	}

	/**
	 * The pairs the ledger gives to another post, with the pages listed below
	 * them.
	 *
	 * The resolver rewrites an old path through the newest live post that
	 * holds its longest known prefix. When that post for a block's own old path
	 * is another page outside the trash, the block leads there: it is void.
	 * When that post sits under
	 * the trash the resolver passes over it to a shorter prefix, so the served
	 * check decides, and an old path that leads nowhere is in the trash.
	 *
	 * @param array<int,array<string,mixed>>           $open    Blocks by index.
	 * @param array<string,mixed>                      $listing From listing().
	 * @param array<string,array{id:int,trashed:bool}> $holders From Batch_Resolver::holders().
	 * @return array{void:array<int,true>,trashed:array<int,true>,dropped:array<int,true>} Blocks by index, then pairs by index.
	 */
	private static function dropped( array $open, array $listing, array $holders ): array {
		[ $void, $trashed ] = self::void_blocks( $open, $holders );
		return [
			'void'    => $void,
			'trashed' => $trashed,
			'dropped' => self::dropped_pairs( $listing, $holders, $void ),
		];
	}

	/**
	 * The blocks whose own old path the ledger gives to another page outside
	 * the trash, and those whose holder sits under the trash.
	 *
	 * @param array<int,array<string,mixed>>           $open    Blocks by index.
	 * @param array<string,array{id:int,trashed:bool}> $holders From Batch_Resolver::holders().
	 * @return array{0:array<int,true>,1:array<int,true>} Void blocks, then blocks under the trash, by index.
	 */
	private static function void_blocks( array $open, array $holders ): array {
		$void    = [];
		$trashed = [];
		foreach ( $open as $index => $block ) {
			$holder = $holders[ (string) $block['old'] ] ?? null;
			if ( null === $holder ) {
				continue;
			}
			if ( $holder['trashed'] ) {
				$trashed[ $index ] = true;
			} elseif ( (int) ( $block['target'] ?? 0 ) !== $holder['id'] ) {
				$void[ $index ] = true;
			}
		}
		return [ $void, $trashed ];
	}

	/**
	 * The pairs to drop: those of a void block, those whose old path another
	 * live post holds, which leads to that post, and the pages walked below
	 * them. A holder under the trash holds nothing for the resolver.
	 *
	 * @param array<string,mixed>                      $listing From listing().
	 * @param array<string,array{id:int,trashed:bool}> $holders From Batch_Resolver::holders().
	 * @param array<int,true>                          $voided  Void blocks, by index.
	 * @return array<int,true> Pairs by index.
	 */
	private static function dropped_pairs( array $listing, array $holders, array $voided ): array {
		$dropped = [];
		foreach ( $listing['pairs'] as $i => $pair ) {
			$found  = $holders[ $pair['old'] ] ?? null;
			$holder = null !== $found && ! $found['trashed'] ? $found['id'] : 0;
			if ( isset( $voided[ $listing['block_of'][ $i ] ?? -1 ] ) || ( $holder > 0 && $holder !== $pair['id'] ) || [] !== array_intersect_key( array_flip( $listing['lineage'][ $i ] ?? [] ), $dropped ) ) {
				$dropped[ $i ] = true;
			}
		}
		return $dropped;
	}

	/**
	 * The pairs left that the server serves, and a row for each block's own
	 * old path that has no new URL here.
	 *
	 * Each pair is checked by Batch_Resolver::served(): a 404 at the old path
	 * by the 404 model, rewritten round by round to that page, with no type
	 * the server tries first taking it. A published page at the old path, as
	 * under a hidden page there now, is reached before any redirect.
	 * What the resolver does not serve is not listed; a block's own old path it
	 * serves elsewhere, or that something else is shown at, is in use, and one
	 * it serves nowhere leads nowhere, or is in the trash when the newest live
	 * page that held it sits under the trash. A pair the server answers with a
	 * 302, as a restore from the trash could still undo it, is temporary. A
	 * pair whose record has a URL target is listed with that URL, and a code
	 * chosen on its record decides whether it is temporary.
	 *
	 * @param array<int,array<string,mixed>>             $open       Blocks by index.
	 * @param array<string,mixed>                        $listing    From listing().
	 * @param array<string,array<int,true>>              $gone       From dropped().
	 * @param string                                     $post_type  Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[]}> $facts      Ledger facts read so far, by path.
	 * @param array<int,array{old:string,reason:string}> $unresolved Unresolved rows; one is added per old path with no new URL.
	 * @return array<int,array{old:string,id:int,temporary:bool,url:string}>
	 */
	private static function served_only( array $open, array $listing, array $gone, string $post_type, array $facts, array &$unresolved ): array {
		$left      = array_diff_key( $listing['pairs'], $gone['dropped'] );
		$heads     = self::void_heads( $open, $listing, $gone );
		$temporary = [];
		$chosen    = [];
		$served    = Batch_Resolver::served( array_values( array_unique( array_merge( array_column( $left, 'old' ), array_values( $heads ) ) ) ), $post_type, $facts, $temporary, $chosen );

		foreach ( $heads as $old ) {
			$unresolved[] = [
				'old'    => $old,
				'reason' => self::reason( $served[ $old ] ?? 0, false ),
			];
		}
		$kept = array_diff_key( $listing['pairs'], $gone['dropped'] + self::unserved( $left, $served, $listing, $gone, $unresolved ) );
		_prime_post_caches( array_column( $kept, 'id' ), false, false );
		return array_values( array_map( static fn( array $pair ): array => $pair + self::served_as( $pair, $post_type, $chosen[ $pair['old'] ] ?? [], isset( $temporary[ $pair['old'] ] ) ), $kept ) );
	}

	/**
	 * The own old paths of the void blocks that were listed, by block index.
	 *
	 * @param array<int,array<string,mixed>> $open    Blocks by index.
	 * @param array<string,mixed>            $listing From listing().
	 * @param array<string,array<int,true>>  $gone    From dropped().
	 * @return array<int,string>
	 */
	private static function void_heads( array $open, array $listing, array $gone ): array {
		$heads = [];
		foreach ( array_keys( $gone['void'] ) as $index ) {
			if ( ! isset( $listing['headless'][ $index ] ) ) {
				$heads[ $index ] = (string) $open[ $index ]['old'];
			}
		}
		return $heads;
	}

	/**
	 * The pairs left that the server does not send to their page or a URL
	 * target. A block's own old path among them is added as unresolved.
	 *
	 * @param array<int,array{old:string,id:int}>        $left       Pairs left, by index.
	 * @param array<string,int>                          $served     From Batch_Resolver::served().
	 * @param array<string,mixed>                        $listing    From listing().
	 * @param array<string,array<int,true>>              $gone       From dropped().
	 * @param array<int,array{old:string,reason:string}> $unresolved Unresolved rows; one is added per block's own old path.
	 * @return array<int,true> Pairs by index.
	 */
	private static function unserved( array $left, array $served, array $listing, array $gone, array &$unresolved ): array {
		$dropped = [];
		foreach ( $left as $i => $pair ) {
			$target = $served[ $pair['old'] ] ?? 0;
			if ( $target === $pair['id'] || Batch_Resolver::URL === $target ) {
				continue;
			}
			$dropped[ $i ] = true;
			if ( ! isset( $listing['lineage'][ $i ] ) ) {
				$unresolved[] = [
					'old'    => $pair['old'],
					'reason' => self::reason( $target, isset( $gone['trashed'][ $listing['block_of'][ $i ] ?? -1 ] ) ),
				];
			}
		}
		return $dropped;
	}

	/**
	 * Why an old path the server does not send to its page has no new URL:
	 * it is served elsewhere, or something is shown there; else it is in the
	 * trash, or nothing is served there.
	 *
	 * @param int  $target  What the server answers for it, from Batch_Resolver::served().
	 * @param bool $trashed Whether the live page that held it sits under the trash.
	 * @return string One of the REASON_ constants.
	 */
	private static function reason( int $target, bool $trashed ): string {
		if ( 0 !== $target ) {
			return self::REASON_IN_USE;
		}
		return $trashed ? self::REASON_TRASH : self::REASON_NONE;
	}

	/**
	 * How the server sends a pair: the URL target its record sets, if any,
	 * and whether the status Server::status_for() gives it, through the
	 * status filter, is temporary. The URL filter is not applied: it needs
	 * the request it is sent for.
	 *
	 * @param array{old:string,id:int}  $pair      Pair.
	 * @param string                    $post_type Post type name.
	 * @param array{code?:int,url?:string} $chosen    What its record chose: a code, a URL target.
	 * @param bool                      $temporary Whether a restore could still undo the move it follows.
	 * @return array{temporary:bool,url:string}
	 */
	private static function served_as( array $pair, string $post_type, array $chosen, bool $temporary ): array {
		$url    = (string) ( $chosen['url'] ?? '' );
		$post   = '' === $url ? get_post( $pair['id'] ) : null;
		$status = Server::status_for( (int) ( $chosen['code'] ?? Overrides::CODE_AUTOMATIC ), $temporary, $post instanceof WP_Post ? $post : null, Server::request_path( Paths::url( $post_type, $pair['old'] ) ) );
		return [
			'temporary' => Server::is_temporary( $status ),
			'url'       => $url,
		];
	}

	/**
	 * One page of pairs as URLs relative to the home URL, a URL target absolute.
	 *
	 * @param array<string,mixed> $collected From collect_change().
	 * @param int                 $page      Page number, from 1.
	 * @param int                 $per_page  Pairs per page.
	 * @return array{pairs:array<int,array{old:string,new:string,temporary:bool}>,unresolved:array<int,array{old:string,reason:string}>,total:int,capped:bool,page:int,pages:int}
	 */
	public function page( array $collected, int $page, int $per_page ): array {
		$type     = (string) $collected['post_type'];
		$per_page = max( 1, $per_page );
		$total    = count( $collected['pairs'] );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( max( 1, $page ), $pages );

		return [
			'pairs'      => $this->urls( array_slice( $collected['pairs'], ( $page - 1 ) * $per_page, $per_page ), $type ),
			'unresolved' => array_map(
				static fn( array $row ): array => [
					'old'    => Paths::relative( Paths::url( $type, $row['old'] ) ),
					'reason' => $row['reason'],
				],
				$collected['unresolved']
			),
			'total'      => $total,
			'capped'     => (bool) $collected['capped'],
			'page'       => $page,
			'pages'      => $pages,
		];
	}

	/**
	 * Every pair as URLs relative to the home URL, a URL target absolute, for a download.
	 *
	 * @param array<string,mixed> $collected From collect_change().
	 * @return array<int,array{old:string,new:string,temporary:bool}>
	 */
	public function all( array $collected ): array {
		$out = [];
		foreach ( array_chunk( $collected['pairs'], 100 ) as $chunk ) {
			foreach ( $this->urls( $chunk, (string) $collected['post_type'] ) as $row ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * The number of pairs, stopping at the cap.
	 *
	 * @param array<string,mixed> $collected From collect_change().
	 * @return array{count:int,capped:bool}
	 */
	public function count( array $collected ): array {
		return [
			'count'  => count( $collected['pairs'] ),
			'capped' => (bool) $collected['capped'],
		];
	}

	/**
	 * Reads the collected pairs from the cache, or builds and caches them.
	 *
	 * @param string   $key   Source key.
	 * @param callable $build Builds the collected pairs.
	 * @return array<string,mixed>
	 */
	private function cached( string $key, callable $build ): array {
		// The pairs depend on the permalink structure, which a change of it does not bump, and on the ledger's overrides.
		$key = 'pairs:' . $key . ':' . md5( (string) get_option( 'permalink_structure' ) ) . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( Ledger::CACHE_GROUP );
		$hit = wp_cache_get( $key, Ledger::CACHE_GROUP );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$value = $build();
		// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- CACHE_TTL is 5 minutes.
		wp_cache_set( $key, $value, Ledger::CACHE_GROUP, self::CACHE_TTL );
		return $value;
	}

	/**
	 * Every block's pages, level by level for all blocks at once, within the
	 * budget. Under a block the walk goes no deeper than the server's segment
	 * cap leaves room for below its old path: a deeper old path is never
	 * looked up, so it can list nothing.
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks to walk, by index.
	 * @param string                         $type   Post type name.
	 * @param int                            $cap    Most pages to read.
	 * @return array{tops:array<int,array<int,array<string,mixed>>>,kids:array<int,array<int,array<string,mixed>>>,capped:bool}
	 */
	private function walk( array $blocks, string $type, int $cap ): array {
		$visited = 0;
		$levels  = self::levels( $blocks, $type );
		$tops    = self::first_level( $blocks, $levels, $type, $cap, $visited );
		$kids    = self::deeper( $tops, $levels, $type, $cap, $visited );
		return [
			'tops'   => $tops,
			'kids'   => $kids,
			'capped' => $visited > $cap,
		];
	}

	/**
	 * How many levels below its old path each block's pages may sit: the
	 * server's room for the type (Server::room()) less its old path's segments.
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks to walk, by index.
	 * @param string                         $type   Post type name.
	 * @return array<int,int> By block index.
	 */
	private static function levels( array $blocks, string $type ): array {
		$room   = Server::room( $type );
		$levels = [];
		foreach ( $blocks as $index => $block ) {
			$levels[ $index ] = $room - ( substr_count( (string) $block['old'], '/' ) + 1 );
		}
		return $levels;
	}

	/**
	 * Each block's first-level pages: those it names, then the children of
	 * the page it starts under, read for all blocks at once within the cap.
	 *
	 * @param array<int,array<string,mixed>> $blocks  Blocks to walk, by index.
	 * @param array<int,int>                 $levels  From levels().
	 * @param string                         $type    Post type name.
	 * @param int                            $cap     Most pages to read.
	 * @param int                            $visited Pages read so far; raised.
	 * @return array<int,array<int,array<string,mixed>>> Nodes by block index.
	 */
	private static function first_level( array $blocks, array $levels, string $type, int $cap, int &$visited ): array {
		$tops  = [];
		$froms = [];
		foreach ( $blocks as $index => $block ) {
			foreach ( (array) $block['children'] as $node ) {
				$tops[ $index ][] = $node;
				++$visited;
			}
			if ( (int) $block['from'] > 0 && $levels[ $index ] >= 1 ) {
				$froms[ (int) $block['from'] ] = $index;
			}
		}
		if ( [] !== $froms && $visited <= $cap ) {
			foreach ( Subtree::ordered_children( array_keys( $froms ), $type, $cap + 1 - $visited ) as $row ) {
				$tops[ $froms[ (int) $row['post_parent'] ] ][] = self::node( $row, (string) $row['post_name'] );
				++$visited;
			}
		}
		return $tops;
	}

	/**
	 * The pages below the first level, a level at a time for all blocks at
	 * once, no deeper than each block's levels and the walk's depth allow,
	 * within the cap.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $tops    From first_level().
	 * @param array<int,int>                            $levels  From levels().
	 * @param string                                    $type    Post type name.
	 * @param int                                       $cap     Most pages to read.
	 * @param int                                       $visited Pages read so far; raised.
	 * @return array<int,array<int,array<string,mixed>>> Nodes by parent ID.
	 */
	private static function deeper( array $tops, array $levels, string $type, int $cap, int &$visited ): array {
		// The levels each page read may still have below it.
		$below = [];
		foreach ( $tops as $index => $nodes ) {
			foreach ( $nodes as $node ) {
				$below[ (int) $node['id'] ] = max( $below[ (int) $node['id'] ] ?? PHP_INT_MIN, $levels[ $index ] - 1 );
			}
		}
		$kids  = [];
		$level = array_keys( array_filter( $below, static fn( int $left ): bool => $left >= 1 ) );
		for ( $depth = 0; [] !== $level && $visited <= $cap && $depth < Subtree::WALK_DEPTH; $depth++ ) {
			$rows = Subtree::ordered_children( $level, $type, $cap + 1 - $visited );
			$next = [];
			foreach ( $rows as $row ) {
				$node                      = self::node( $row, (string) $row['post_name'] );
				$kids[ $node['parent'] ][] = $node;
				$next[ $node['id'] ]       = max( $next[ $node['id'] ] ?? PHP_INT_MIN, $below[ $node['parent'] ] - 1 );
			}
			$visited += count( $rows );
			$below    = $next;
			$level    = array_keys( array_filter( $below, static fn( int $left ): bool => $left >= 1 ) );
		}
		return $kids;
	}

	/**
	 * Old and new URLs for pairs, priming the posts first, each saying
	 * whether the server answers it with a 302. A page's new URL is relative
	 * to the home URL; a URL target is listed as it was set, absolute, with
	 * its query and #fragment, as the server sends it, on this site too.
	 *
	 * @param array<int,array{old:string,id:int,temporary?:bool,url?:string}> $pairs Pairs.
	 * @param string                                                         $type  Post type name.
	 * @return array<int,array{old:string,new:string,temporary:bool}>
	 */
	private function urls( array $pairs, string $type ): array {
		_prime_post_caches( array_map( static fn( array $pair ): int => $pair['id'], $pairs ), false, false );

		$out = [];
		foreach ( $pairs as $pair ) {
			$old = Paths::url( $type, $pair['old'] );
			$url = (string) ( $pair['url'] ?? '' );
			$new = '' !== $url ? $url : get_permalink( $pair['id'] );
			if ( '' === $old || ! is_string( $new ) || '' === $new ) {
				continue;
			}
			$out[] = [
				'old'       => Paths::relative( $old ),
				'new'       => '' !== $url ? $url : Paths::relative( $new ),
				'temporary' => ! empty( $pair['temporary'] ),
			];
		}
		return $out;
	}

	/**
	 * A tree node from a posts row.
	 *
	 * @param array<string,mixed> $row     Row with ID, post_parent, post_name, post_status.
	 * @param string              $segment The node's segment in the old path.
	 * @return array{id:int,parent:int,segment:string,slug:string,status:string}
	 */
	public static function node( array $row, string $segment ): array {
		return [
			'id'      => (int) $row['ID'],
			'parent'  => (int) $row['post_parent'],
			'segment' => Paths::normalize( $segment ),
			'slug'    => Paths::normalize( (string) $row['post_name'] ),
			'status'  => (string) $row['post_status'],
		];
	}

	/**
	 * Every pair of a block: each first-level page at its old segment under
	 * the block's old path, its subpages below it, depth first.
	 *
	 * @param array<string,mixed>                          $block Block.
	 * @param array<int,array<string,mixed>>               $tops  The block's first-level pages.
	 * @param array<int,array<int,array<string,mixed>>>    $kids  Walked subpages by parent.
	 * @return array<int,array{0:string,1:int}> Old path and page ID, published pages only.
	 */
	private static function listed_by_segment( array $block, array $tops, array $kids ): array {
		$out   = [];
		$stack = array_map( static fn( array $node ): array => [ $node, (string) $block['old'] ], array_reverse( $tops ) );
		while ( [] !== $stack ) {
			[ $node, $parent ] = array_pop( $stack );
			// Core skips an empty slug when it builds a path, so the old path does too.
			$path = '' !== $node['segment'] ? $parent . '/' . $node['segment'] : $parent;
			if ( 'publish' === $node['status'] ) {
				$out[] = [ $path, (int) $node['id'] ];
			}
			foreach ( array_reverse( $kids[ $node['id'] ] ?? [] ) as $kid ) {
				$stack[] = [ $kid, $path ];
			}
		}
		return $out;
	}
}
