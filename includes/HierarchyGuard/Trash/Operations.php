<?php
/**
 * The trash flow's units of work.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Trash;

use HierarchyGuard\Ledger;
use HierarchyGuard\Meta_Guard;
use HierarchyGuard\Paths;
use HierarchyGuard\Settings;
use HierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves, trashes and restores subpages in bounded steps. A job is a plain
 * array, so the same step runs inline for small subtrees and from the batch
 * queue for large ones. Each step takes two budgets: raw moves, which are
 * cheap, and core trash or untrash calls, which run every plugin's save hooks.
 */
final class Operations {

	/**
	 * A job's type. Each place that reads one matches every type, with no
	 * default, so a stored job of a type it doesn't know fails its step.
	 */
	public const TYPE_REPARENT = 'reparent';
	public const TYPE_TRASH    = 'trash_children';
	public const TYPE_RESTORE  = 'restore';
	public const TYPE_CLEANUP  = 'cleanup';

	/**
	 * A restore's phase: moving subpages back, then restoring those trashed with it.
	 */
	public const PHASE_MOVED   = 'moved';
	public const PHASE_TRASHED = 'trashed';

	public const DEFAULT_THRESHOLD      = 200;
	public const DEFAULT_CORE_THRESHOLD = 25;

	/**
	 * A move younger than this is taken back without recording its interim URL:
	 * nobody has had time to link to it.
	 */
	public const INTERIM_AGE = HOUR_IN_SECONDS;

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Mover.
	 *
	 * @var Mover
	 */
	private Mover $mover;

	/**
	 * Constructor.
	 *
	 * @param Ledger $ledger Ledger.
	 * @param Mover  $mover  Mover.
	 */
	public function __construct( Ledger $ledger, Mover $mover ) {
		$this->ledger = $ledger;
		$this->mover  = $mover;
	}

	/**
	 * Raw moves per step.
	 *
	 * @return int
	 */
	public static function threshold(): int {
		/**
		 * Filters how many subpages one step moves with a direct update.
		 *
		 * @since 1.0.0
		 *
		 * @param int $threshold Moves per step, 200 by default.
		 */
		return max( 1, (int) apply_filters( 'hierarchy_guard_batch_threshold', self::DEFAULT_THRESHOLD ) );
	}

	/**
	 * Core trash and untrash calls per step.
	 *
	 * @return int
	 */
	public static function core_threshold(): int {
		/**
		 * Filters how many subpages one step trashes or restores through core,
		 * which runs every plugin's save hooks for each of them.
		 *
		 * @since 1.0.0
		 *
		 * @param int $threshold Core calls per step, 25 by default.
		 */
		return max( 1, (int) apply_filters( 'hierarchy_guard_core_call_threshold', self::DEFAULT_CORE_THRESHOLD ) );
	}

	/**
	 * The job a trash policy starts, or none for leaving subpages where they are.
	 *
	 * @param string $policy One of Settings::POLICIES.
	 * @return string|null One of the TYPE_ constants.
	 */
	public static function type_for_policy( string $policy ): ?string {
		return match ( $policy ) {
			Settings::POLICY_REPARENT       => self::TYPE_REPARENT,
			Settings::POLICY_TRASH_CHILDREN => self::TYPE_TRASH,
			Settings::POLICY_KEEP           => null,
		};
	}

	/**
	 * The change a job's work is part of, or none for a cleanup after a page
	 * deleted for good.
	 *
	 * @param string $type One of the TYPE_ constants.
	 * @return string|null One of the Change_Log::ACTION_ constants.
	 */
	public static function action_for( string $type ): ?string {
		return match ( $type ) {
			self::TYPE_REPARENT, self::TYPE_TRASH => Change_Log::ACTION_TRASH,
			self::TYPE_RESTORE => Change_Log::ACTION_RESTORE,
			self::TYPE_CLEANUP => null,
		};
	}

	/**
	 * How far a job has got: the subpages it has handled, and how many there
	 * are in all, or null when that isn't known, as for a total counted up
	 * to the cap, which is only where counting stopped.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array{done:int,total:int|null}
	 */
	public static function progress( array $job ): array {
		$done = 0;
		foreach ( array_diff( Change_Log::COUNT_KEYS, Change_Log::RECOUNT_KEYS ) as $key ) {
			$done += (int) ( $job['counts'][ $key ] ?? 0 );
		}
		$total = (int) $job['total'];
		return [
			'done'  => $done,
			'total' => $total > 0 && $total < Subtree::count_cap() ? $total : null,
		];
	}

	/**
	 * A fresh job.
	 *
	 * @param string              $type      One of the TYPE_ constants.
	 * @param int                 $root_id   The page being trashed, restored or deleted.
	 * @param string              $post_type Post type of the subtree.
	 * @param int                 $user_id   User whose capabilities apply, 0 for system contexts.
	 * @param array<string,mixed> $args      Optional: to, policy, fallback, paths, urls, total.
	 * @return array<string,mixed>
	 */
	public static function new_job( string $type, int $root_id, string $post_type, int $user_id, array $args = [] ): array {
		$urls = (array) ( $args['urls'] ?? [] );

		return [
			'id'        => wp_generate_uuid4(),
			'type'      => $type,
			'root'      => $root_id,
			'post_type' => $post_type,
			'user'      => $user_id,
			'change'    => '',
			'to'        => (int) ( $args['to'] ?? 0 ),
			'policy'    => (string) ( $args['policy'] ?? '' ),
			'fallback'  => (bool) ( $args['fallback'] ?? false ),
			'paths'     => array_values( array_map( 'strval', (array) ( $args['paths'] ?? [] ) ) ),
			'aliased'   => false,
			'urls'      => [
				'count'  => (int) ( $urls['count'] ?? 0 ),
				'capped' => (bool) ( $urls['capped'] ?? false ),
			],
			'total'     => (int) ( $args['total'] ?? 0 ),
			'cursor'    => 0,
			'phase'     => self::PHASE_MOVED,
			'stack'     => [ [ $root_id, 0 ] ],
			'counts'    => Change_Log::empty_counts(),
			'kept_ids'  => [],
			'work'      => [
				'moves' => 0,
				'calls' => 0,
			],
			'created'   => time(),
			'touched'   => time(),
			'finished'  => false,
		];
	}

	/**
	 * Runs one bounded step of a job.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most subpages this step may move or look at.
	 * @param int                 $calls Most core trash or untrash calls this step may make.
	 * @return array<string,mixed> The updated job; `work` says what this step spent.
	 */
	public function step( array $job, int $moves, int $calls ): array {
		$job['work'] = [
			'moves' => 0,
			'calls' => 0,
		];
		$moves       = max( 0, $moves );
		$calls       = max( 0, $calls );

		return match ( $job['type'] ) {
			self::TYPE_REPARENT => $this->step_reparent( $job, $moves ),
			self::TYPE_TRASH    => $this->step_trash_children( $job, $moves, $calls ),
			self::TYPE_RESTORE  => $this->step_restore( $job, $moves, $calls ),
			self::TYPE_CLEANUP  => $this->step_cleanup( $job, $moves ),
		};
	}

	/**
	 * Runs a job to completion in this process with the default budgets.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed> The finished job.
	 */
	public function run( array $job ): array {
		for ( $i = 0; $i < 10000 && empty( $job['finished'] ); $i++ ) {
			$job = $this->step( $job, self::threshold(), self::core_threshold() );
		}
		return $job;
	}

	/**
	 * Moves the trashed root's live children to the nearest live ancestor.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most children to look at.
	 * @return array<string,mixed>
	 */
	private function step_reparent( array $job, int $moves ): array {
		$root = (int) $job['root'];
		if ( 'trash' !== Subtree::status( $root ) ) {
			// The page left the trash; its restore takes back what was already moved.
			$job['finished'] = true;
			return $job;
		}
		if ( $moves < 1 ) {
			return $job;
		}

		$to = (int) $job['to'];
		if ( $to > 0 && ! Subtree::is_live( Subtree::status( $to ) ) ) {
			// The target went to the trash or away since the last step: move up past it.
			$post           = get_post( $root );
			$to             = $post instanceof WP_Post ? Subtree::nearest_live_ancestor( $post ) : 0;
			$job['to']      = $to;
			$job['aliased'] = false;
		}

		// A subpage must not take the slug the trashed page reclaims when it comes back under the same parent.
		$root_post = get_post( $root );
		$reserved  = '';
		if ( $root_post instanceof WP_Post && (int) $root_post->post_parent === $to ) {
			$reserved = (string) get_post_meta( $root, '_wp_desired_post_slug', true );
			if ( '' === $reserved ) {
				$reserved = Paths::strip_trashed_suffix( (string) $root_post->post_name );
			}
		}

		$type     = (string) $job['post_type'];
		$children = Subtree::live_children( $root, $type, $moves, (int) $job['cursor'] );
		_prime_post_caches( $children, false, false );
		$core  = Request::core_ids();
		$moved = [];
		$now   = time();

		foreach ( $children as $child_id ) {
			$job['cursor'] = $child_id;
			if ( in_array( $child_id, $core, true ) ) {
				// Core trashes this one next in its bulk loop, with its own policy.
				continue;
			}
			if ( ! $this->can( (int) $job['user'], 'edit_post', $child_id ) ) {
				$job = $this->keep( $job, $child_id, true );
				continue;
			}

			$result = $this->mover->move( $child_id, $to, '', $reserved );
			if ( ! $result['moved'] ) {
				$job = $this->keep( $job, $child_id, false );
				continue;
			}

			Markers::add( $child_id, Markers::moved_key( $root ), Markers::encode_moved( $to, $result['old_slug'], $result['slug'], $now ) );
			if ( $result['renamed'] ) {
				++$job['counts']['renamed'];
				if ( $result['recordable'] && $this->recording() ) {
					// The alias on the new parent can't reach a renamed slug, so record it here.
					$this->ledger->record( $child_id, $result['old_path'] );
				}
			}
			++$job['counts']['moved'];
			$moved[] = $child_id;
			if ( empty( $job['aliased'] ) ) {
				// Right after the first move, so a step that dies later still leaves the old URLs a route.
				$job = $this->record_aliases( $job );
			}
		}

		$job['work']['moves'] = count( $children );
		if ( [] !== $moved ) {
			/**
			 * Fires after subpages were moved to a new parent with a direct update,
			 * when their parent is trashed and again when it is restored. No
			 * save_post runs for them, so search indexes and SEO plugins that cache
			 * permalinks can re-sync these IDs here.
			 *
			 * @since 1.0.0
			 *
			 * @param int[] $ids  Moved post IDs.
			 * @param int   $from The parent they left: the trashed page, or on restore the page they had moved up to, 0 for top level.
			 * @param int   $to   Their new parent, 0 for top level.
			 */
			do_action( 'hierarchy_guard_children_reparented', $moved, $root, $to );
		}

		// A budget that ended on the last child leaves nothing to queue.
		$job['finished'] = count( $children ) < $moves || [] === Subtree::live_children( $root, $type, 1, (int) $job['cursor'] );
		return $job;
	}

	/**
	 * Trashes the trashed root's live descendants, depth first.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most subpages to look at.
	 * @param int                 $calls Most core trash calls.
	 * @return array<string,mixed>
	 */
	private function step_trash_children( array $job, int $moves, int $calls ): array {
		$root = (int) $job['root'];
		// With the trash turned off, wp_trash_post() would delete the subpages for good.
		if ( 'trash' !== Subtree::status( $root ) || Trash_Handler::trash_is_off() ) {
			$job['finished'] = true;
			return $job;
		}

		$type    = (string) $job['post_type'];
		$core    = Request::core_ids();
		$special = array_values( array_filter( array_map( 'intval', [ get_option( 'page_on_front' ), get_option( 'page_for_posts' ), get_option( 'wp_page_for_privacy_policy' ) ] ) ) );
		$stack   = (array) $job['stack'];
		$seen    = 0;
		$used    = 0;

		while ( [] !== $stack && $used < $calls && $seen < $moves ) {
			$top    = count( $stack ) - 1;
			$parent = (int) $stack[ $top ][0];
			$kids   = Subtree::live_children( $parent, $type, min( $calls - $used, $moves - $seen ), (int) $stack[ $top ][1] );
			if ( [] === $kids ) {
				array_pop( $stack );
				continue;
			}
			_prime_post_caches( $kids, false, false );

			$now_trashed = [];
			foreach ( $kids as $kid ) {
				$stack[ $top ][1] = $kid;
				++$seen;
				if ( in_array( $kid, $core, true ) ) {
					continue;
				}
				if ( in_array( $kid, $special, true ) ) {
					// Trashing the front page, posts page or privacy page would change site settings.
					$job = $this->keep( $job, $kid, false );
					continue;
				}
				if ( ! $this->can( (int) $job['user'], 'delete_post', $kid ) ) {
					$job = $this->keep( $job, $kid, true );
					continue;
				}

				++$used;
				// Marked first, so the row exists even if this request dies right after the trash; once, however often a step that died tried it.
				if ( ! metadata_exists( 'post', $kid, Markers::trashed_key( $root ) ) ) {
					Markers::add( $kid, Markers::trashed_key( $root ), '1' );
				}
				Guard::run( [ $kid ], static fn() => wp_trash_post( $kid ) );
				// A pre_trash_post filter can answer true without trashing, so the status decides.
				if ( 'trash' === Subtree::status( $kid ) ) {
					++$job['counts']['trashed'];
					$now_trashed[] = $kid;
					continue;
				}

				Markers::remove_key( $kid, Markers::trashed_key( $root ) );
				$job = $this->keep( $job, $kid, false );
			}

			foreach ( array_reverse( Subtree::with_live_children( $now_trashed, $type ) ) as $parent_id ) {
				$stack[] = [ $parent_id, 0 ];
			}
		}

		// A budget that ended on the last subpage leaves nothing to queue: drop the frames with no live child left.
		$frame = end( $stack );
		while ( false !== $frame && [] === Subtree::live_children( (int) $frame[0], $type, 1, (int) $frame[1] ) ) {
			array_pop( $stack );
			$frame = end( $stack );
		}

		$job['stack']    = $stack;
		$job['work']     = [
			'moves' => $seen,
			'calls' => $used,
		];
		$job['finished'] = [] === $stack;

		return $job;
	}

	/**
	 * Takes back the moves and trashes for a restored root: moved subpages
	 * first, then subpages trashed with it.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most moved subpages to handle.
	 * @param int                 $calls Most core untrash calls.
	 * @return array<string,mixed>
	 */
	private function step_restore( array $job, int $moves, int $calls ): array {
		if ( in_array( Subtree::status( (int) $job['root'] ), [ '', 'trash' ], true ) ) {
			$job['finished'] = true;
			return $job;
		}

		$job = match ( $job['phase'] ) {
			self::PHASE_MOVED   => $this->restore_moved( $job, $moves ),
			self::PHASE_TRASHED => $job,
		};
		if ( self::PHASE_MOVED === $job['phase'] ) {
			return $job;
		}

		$job = $this->restore_trashed( $job, $calls );
		if ( ! empty( $job['finished'] ) ) {
			$this->finish_restore( $job );
		}
		return $job;
	}

	/**
	 * Moves subpages back under the restored root. Listeners hear of the
	 * pages back before their rows go, and a row whose page is already back
	 * counts as moved back, so a step that died after moving some tells of
	 * them on its retry.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most rows to handle.
	 * @return array<string,mixed>
	 */
	private function restore_moved( array $job, int $moves ): array {
		if ( $moves < 1 ) {
			return $job;
		}

		$root = (int) $job['root'];
		$rows = Markers::rows( Markers::moved_key( $root ), $moves, (int) $job['cursor'] );
		_prime_post_caches( array_column( $rows, 'post_id' ), false, false );
		$by_from = [];
		$done    = [];
		foreach ( $rows as $row ) {
			$job['cursor'] = $row['meta_id'];
			$moved         = Markers::decode_moved( $row['value'] );
			$result        = $this->restore_row( $job, $row['post_id'], $moved );
			$job           = $result['job'];
			if ( $result['back'] ) {
				$by_from[ $moved['to'] ][] = $row['post_id'];
			}
			if ( ! $result['stays'] ) {
				$done[] = $row;
			}
		}

		foreach ( $by_from as $from => $ids ) {
			/** This action is documented in includes/HierarchyGuard/Trash/Operations.php */
			do_action( 'hierarchy_guard_children_reparented', $ids, (int) $from, $root );
		}
		Markers::remove( $done );
		$job['work']['moves'] = count( $rows );
		if ( count( $rows ) < $moves || [] === Markers::rows( Markers::moved_key( $root ), 1, (int) $job['cursor'] ) ) {
			$job['phase']  = self::PHASE_TRASHED;
			$job['cursor'] = 0;
		}

		return $job;
	}

	/**
	 * Moves one subpage back under the restored root and counts it.
	 *
	 * @param array<string,mixed>                                         $job   Job.
	 * @param int                                                         $id    Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool} The job with the subpage counted; back when the subpage sits under the root out of the Trash, for listeners; stays when its row stays, as an update that failed leaves it for a later restore.
	 */
	private function restore_row( array $job, int $id, array $moved ): array {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return self::row( $job, false, false );
		}
		if ( (int) $post->post_parent !== $moved['to'] ) {
			return $this->moved_since( $job, $post, $moved );
		}
		if ( 'trash' === $post->post_status ) {
			return $this->back_in_trash( $job, $post, $moved );
		}
		return $this->move_back( $job, $post, $moved );
	}

	/**
	 * A subpage no longer where the trash moved it: back under the root
	 * already, with the slug it had or was given, when a step that died
	 * moved it, else moved by an editor since, so it is left there.
	 *
	 * @param array<string,mixed>                                         $job   Job.
	 * @param WP_Post                                                     $post  Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function moved_since( array $job, WP_Post $post, array $moved ): array {
		$root = (int) $job['root'];
		if ( (int) $post->post_parent === $root && in_array( Paths::strip_trashed_suffix( (string) $post->post_name ), [ $moved['original'], $moved['assigned'] ], true ) ) {
			++$job['counts']['moved'];
			return self::row( $job, Subtree::is_live( (string) $post->post_status ), false );
		}
		++$job['counts']['left'];
		$this->keep_original_url( (int) $post->ID, $root, $moved['original'] );
		return self::row( $job, false, false );
	}

	/**
	 * A subpage moved up, then trashed on its own: put back under the root,
	 * still in the Trash, with the slug it is to get back when restored.
	 *
	 * @param array<string,mixed>                                         $job   Job.
	 * @param WP_Post                                                     $post  Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function back_in_trash( array $job, WP_Post $post, array $moved ): array {
		$id = (int) $post->ID;
		if ( ! $this->mover->reparent( $id, (int) $job['root'] ) ) {
			++$job['counts']['left'];
			return self::row( $job, false, true );
		}
		if ( $moved['original'] !== $moved['assigned'] && get_post_meta( $id, '_wp_desired_post_slug', true ) === $moved['assigned'] ) {
			update_post_meta( $id, '_wp_desired_post_slug', $moved['original'] );
		}
		++$job['counts']['moved'];
		return self::row( $job, false, false );
	}

	/**
	 * Moves a live subpage back under the root, with its original slug
	 * unless an editor renamed it since, and keeps the URLs it had.
	 *
	 * @param array<string,mixed>                                         $job   Job.
	 * @param WP_Post                                                     $post  Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function move_back( array $job, WP_Post $post, array $moved ): array {
		$id        = (int) $post->ID;
		$root      = (int) $job['root'];
		$preferred = ( '' !== $moved['original'] && (string) $post->post_name === $moved['assigned'] ) ? $moved['original'] : '';
		$interim   = Paths::uri( $post );
		$result    = $this->mover->move( $id, $root, $preferred );
		if ( ! $result['moved'] ) {
			++$job['counts']['left'];
			return self::row( $job, false, true );
		}

		if ( $result['recordable'] && $this->recording() && time() - $moved['time'] >= self::INTERIM_AGE ) {
			// Links made while the parent was in the trash keep working.
			$this->ledger->record( $id, $interim );
		}
		$this->ledger->prune( $id );
		if ( $result['slug'] !== $moved['original'] ) {
			$this->keep_original_url( $id, $root, $moved['original'] );
		}
		if ( '' !== $preferred ? $result['slug'] !== $preferred : $result['renamed'] ) {
			++$job['counts']['renamed'];
		}
		++$job['counts']['moved'];
		return self::row( $job, true, false );
	}

	/**
	 * What restore_row() returns.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param bool                $back  Whether the subpage sits under the root out of the Trash.
	 * @param bool                $stays Whether its row stays.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private static function row( array $job, bool $back, bool $stays ): array {
		return [
			'job'   => $job,
			'back'  => $back,
			'stays' => $stays,
		];
	}

	/**
	 * Restores subpages trashed together with the root. Their marker row makes
	 * core give them their previous status.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $calls Most rows to handle.
	 * @return array<string,mixed>
	 */
	private function restore_trashed( array $job, int $calls ): array {
		if ( $calls < 1 ) {
			return $job;
		}

		$root = (int) $job['root'];
		$core = Request::core_ids();
		$rows = Markers::rows( Markers::trashed_key( $root ), $calls, (int) $job['cursor'] );
		$done = [];
		$used = 0;
		_prime_post_caches( array_column( $rows, 'post_id' ), false, false );

		foreach ( $rows as $row ) {
			$job['cursor'] = $row['meta_id'];
			$id            = $row['post_id'];
			if ( in_array( $id, $core, true ) ) {
				// Core restores it next in its bulk loop; the row gives it its previous status.
				continue;
			}
			if ( 'trash' !== get_post_status( $id ) ) {
				$done[] = $row;
				continue;
			}

			++$used;
			Guard::run( [ $id ], static fn() => wp_untrash_post( $id ) );
			// A pre_untrash_post filter can answer true without restoring, so the status decides.
			$status = Subtree::status( $id );
			if ( 'trash' === $status ) {
				// Its row stays, so it still gets its previous status whenever it does leave the trash.
				++$job['counts']['left'];
				continue;
			}
			$done[] = $row;
			if ( '' !== $status ) {
				++$job['counts']['restored'];
			}
		}

		Markers::remove( $done );
		$job['work']['calls'] += $used;
		$job['finished']       = count( $rows ) < $calls || [] === Markers::rows( Markers::trashed_key( $root ), 1, (int) $job['cursor'] );

		return $job;
	}

	/**
	 * Removes the aliases the trash recorded, now that the subpages are back.
	 * The page's own entry for the path it is back at goes too; an entry for a
	 * path it no longer has stays and leads to it.
	 *
	 * @param array<string,mixed> $job Finished restore job.
	 */
	private function finish_restore( array $job ): void {
		$root    = (int) $job['root'];
		$aliases = get_post_meta( $root, Markers::ALIASES, true );
		foreach ( is_array( $aliases ) ? $aliases : [] as $alias ) {
			$this->ledger->forget_alias( (string) $job['post_type'], (int) ( $alias['to'] ?? 0 ), (string) ( $alias['path'] ?? '' ) );
		}
		Meta_Guard::writing( static fn() => delete_post_meta( $root, Markers::ALIASES ) );
		$this->ledger->prune( $root );
	}

	/**
	 * Records a subpage's URL from before the trash on it, when the restore
	 * could not give that URL back. The aliases that served it are about to go.
	 *
	 * @param int    $post_id  Subpage.
	 * @param int    $root_id  Restored root.
	 * @param string $original Slug the subpage had before the trash.
	 */
	private function keep_original_url( int $post_id, int $root_id, string $original ): void {
		$post = get_post( $post_id );
		$root = get_post( $root_id );
		if ( '' === $original || ! $this->recording() || ! $post instanceof WP_Post || ! $root instanceof WP_Post || ! Paths::is_recordable( $post ) ) {
			return;
		}
		$this->ledger->record( $post_id, Paths::normalize( Paths::untrashed_uri( $root ) . '/' . $original ) );
	}

	/**
	 * Deletes the moved rows that point at a permanently deleted root. Rows of
	 * subpages trashed with it stay, so those still come back with their
	 * previous status; they go when the subpage is restored or deleted.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most rows to delete.
	 * @return array<string,mixed>
	 */
	private function step_cleanup( array $job, int $moves ): array {
		if ( $moves < 1 ) {
			return $job;
		}

		$root = (int) $job['root'];
		$rows = Markers::rows( Markers::moved_key( $root ), $moves );
		Markers::remove( $rows );

		$job['work']['moves'] = count( $rows );
		$job['finished']      = count( $rows ) < $moves;
		return $job;
	}

	/**
	 * Records the old parent paths on the new parent, once per job and only
	 * after a subpage actually moved, and on the root itself. Remembers the
	 * aliases on the root so the restore can remove them.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	private function record_aliases( array $job ): array {
		$job['aliased'] = true;
		if ( ! $this->recording() ) {
			return $job;
		}

		$root    = (int) $job['root'];
		$to      = (int) $job['to'];
		$written = [];
		foreach ( (array) $job['paths'] as $path ) {
			if ( $this->ledger->record_alias( (string) $job['post_type'], $to, (string) $path ) ) {
				$written[] = [
					'to'   => $to,
					'path' => (string) $path,
				];
			}
			// Held by the page in the trash, the path tells the resolver not to redirect it.
			$this->ledger->record( $root, (string) $path );
		}

		if ( [] !== $written ) {
			$stored = get_post_meta( $root, Markers::ALIASES, true );
			Meta_Guard::writing( static fn() => update_post_meta( $root, Markers::ALIASES, array_merge( is_array( $stored ) ? $stored : [], $written ) ) );
		}
		return $job;
	}

	/**
	 * Counts a subpage left where it is.
	 *
	 * @param array<string,mixed> $job     Job.
	 * @param int                 $post_id Subpage.
	 * @param bool                $denied  Whether the user lacked the capability.
	 * @return array<string,mixed>
	 */
	private function keep( array $job, int $post_id, bool $denied ): array {
		++$job['counts']['kept'];
		if ( $denied ) {
			++$job['counts']['denied'];
		}
		if ( count( $job['kept_ids'] ) < Change_Log::MAX_KEPT ) {
			$job['kept_ids'][] = $post_id;
		}
		return $job;
	}

	/**
	 * Whether the job's user may act on a post. User 0 is a system context and trusted.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $capability Meta capability.
	 * @param int    $post_id    Post ID.
	 * @return bool
	 */
	private function can( int $user_id, string $capability, int $post_id ): bool {
		if ( $user_id <= 0 ) {
			return true;
		}
		if ( get_current_user_id() === $user_id ) {
			return current_user_can( $capability, $post_id );
		}
		return user_can( $user_id, $capability, $post_id );
	}

	/**
	 * Whether URL changes are worth recording (pretty permalinks are on).
	 *
	 * @return bool
	 */
	private function recording(): bool {
		return Paths::pretty();
	}
}
