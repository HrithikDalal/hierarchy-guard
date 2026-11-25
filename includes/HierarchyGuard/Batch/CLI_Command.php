<?php
/**
 * WP-CLI access to the batch queue.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Batch;

use HierarchyGuard\Trash\Operations;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages Hierarchy Guard background jobs.
 */
final class CLI_Command {

	/**
	 * Queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Processor.
	 *
	 * @var Processor
	 */
	private Processor $processor;

	/**
	 * Constructor.
	 *
	 * @param Queue     $queue     Queue.
	 * @param Processor $processor Processor.
	 */
	public function __construct( Queue $queue, Processor $processor ) {
		$this->queue     = $queue;
		$this->processor = $processor;
	}

	/**
	 * Runs every queued job to completion.
	 *
	 * Use this where WP-Cron is disabled or only runs on traffic.
	 *
	 * ## OPTIONS
	 *
	 * [--sleep=<milliseconds>]
	 * : Pause between batches, to spare database replicas.
	 * ---
	 * default: 250
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp hierarchy-guard process-jobs
	 *     wp hierarchy-guard process-jobs --sleep=0
	 *
	 * @subcommand process-jobs
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function process_jobs( array $args, array $assoc_args ): void {
		$pause     = max( 0, (int) ( $assoc_args['sleep'] ?? 250 ) );
		$processed = 0;
		$skipped   = [];
		$idle      = [];
		$failed    = [];

		for ( $pass = 0; $pass < 100; $pass++ ) {
			$roots = array_diff( $this->queue->roots(), $skipped, $idle, $failed );
			if ( [] === $roots ) {
				break;
			}
			$before = $processed;
			foreach ( $roots as $root_id ) {
				try {
					$result = $this->drain( (int) $root_id, $pause );
				} catch ( Throwable $e ) {
					// As a cron run does: the root is passed over, and the roots behind it go on.
					\WP_CLI::warning( sprintf( 'Page %d: its job failed, so it is left for the next run: %s', $root_id, $e->getMessage() ) );
					$failed[] = $root_id;
					continue;
				}
				if ( 'busy' === $result['state'] ) {
					\WP_CLI::log( sprintf( 'Page %d: skipped, another process is working on it.', $root_id ) );
					$skipped[] = $root_id;
					continue;
				}
				// Nothing to step, such as a row that did not decode: not a job.
				if ( 'idle' === $result['state'] ) {
					$idle[] = $root_id;
					continue;
				}
				if ( null !== $result['job'] ) {
					\WP_CLI::log( self::describe( $result['job'] ) );
				}
				++$processed;
			}
			if ( $processed === $before ) {
				break;
			}
		}

		\WP_CLI::success( self::summary( $processed, [] !== $skipped || [] !== $failed ) );
	}

	/**
	 * The run's last line.
	 *
	 * @param int  $processed Jobs run to completion.
	 * @param bool $passed    Whether a root was passed over, busy or failing.
	 * @return string
	 */
	private static function summary( int $processed, bool $passed ): string {
		if ( 0 === $processed && ! $passed ) {
			return 'No queued jobs.';
		}
		return 1 === $processed ? 'Processed 1 job.' : sprintf( 'Processed %d jobs.', $processed );
	}

	/**
	 * One line about a finished job.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return string
	 */
	public static function describe( array $job ): string {
		$root   = (int) $job['root'];
		$counts = (array) $job['counts'];

		return match ( $job['type'] ) {
			Operations::TYPE_REPARENT => (int) $job['to'] > 0
				? sprintf( 'Page %d: moved %s up under page %d.', $root, self::subpages( (int) $counts['moved'] ), (int) $job['to'] )
				: sprintf( 'Page %d: moved %s to the top level.', $root, self::subpages( (int) $counts['moved'] ) ),
			Operations::TYPE_TRASH    => sprintf( 'Page %d: trashed %s.', $root, self::subpages( (int) $counts['trashed'] ) ),
			Operations::TYPE_RESTORE  => self::describe_restore( $root, $counts ),
			Operations::TYPE_CLEANUP  => sprintf( 'Page %d: cleaned up after the deleted page.', $root ),
		};
	}

	/**
	 * One line about a finished restore.
	 *
	 * @param int               $root   Root page.
	 * @param array<string,int> $counts The job's counts.
	 * @return string
	 */
	private static function describe_restore( int $root, array $counts ): string {
		if ( (int) $counts['restored'] > 0 && 0 === (int) $counts['moved'] ) {
			return sprintf( 'Page %d: restored %s from the trash.', $root, self::subpages( (int) $counts['restored'] ) );
		}
		if ( (int) $counts['restored'] > 0 ) {
			return sprintf( 'Page %d: moved %s back and restored %s from the trash.', $root, self::subpages( (int) $counts['moved'] ), number_format( (int) $counts['restored'] ) );
		}
		return sprintf( 'Page %d: moved %s back.', $root, self::subpages( (int) $counts['moved'] ) );
	}

	/**
	 * "1 subpage", "1,200 subpages".
	 *
	 * @param int $count Count.
	 * @return string
	 */
	public static function subpages( int $count ): string {
		return number_format( $count ) . ( 1 === $count ? ' subpage' : ' subpages' );
	}

	/**
	 * Runs a root's job until it is done or another process holds it, after
	 * dropping a row of it that does not decode.
	 *
	 * @param int $root_id Root page.
	 * @param int $pause   Pause between steps, in milliseconds.
	 * @return array{state:string,job:array<string,mixed>|null}
	 */
	private function drain( int $root_id, int $pause ): array {
		$this->queue->drop_unreadable( $root_id );
		$result = $this->processor->run( $root_id, 0, $pause );
		for ( $i = 0; $i < 1000 && 'queued' === $result['state']; $i++ ) {
			$result = $this->processor->run( $root_id, 0, $pause );
		}
		return $result;
	}
}
