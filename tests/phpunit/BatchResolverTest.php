<?php
/**
 * The facts a batch of old paths is resolved on.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Redirects\Batch_Resolver;
use HierarchyGuard\Redirects\Prefetched_View;
use HierarchyGuard\Redirects\Rules;
use HierarchyGuard\Root_List;
use InvalidArgumentException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers \HierarchyGuard\Redirects\Prefetched_View
 * @covers \HierarchyGuard\Redirects\Batch_Resolver
 * @covers \HierarchyGuard\Redirects\Rules
 */
final class BatchResolverTest extends TestCase {

	public function test_a_view_answers_for_its_own_type_only(): void {
		$facts = [];
		$view  = new Prefetched_View( 'page', $facts );

		$this->expectException( InvalidArgumentException::class );
		$view->find( 'hg_docs', 'company' );
	}

	public function test_a_view_reads_the_root_list_once_for_all_its_prefixes(): void {
		$reads = 0;
		$list  = static function () use ( &$reads ): array {
			++$reads;
			return [ 'page' => [ 'old', 'old/a/b' ] ];
		};
		add_filter( 'pre_option_' . Root_List::OPTION, $list );
		$none  = [
			'live'    => 0,
			'held'    => false,
			'newest'  => false,
			'trashed' => [],
		];
		$facts = [
			'old'       => $none,
			'old/a'     => $none,
			'old/a/b'   => $none,
			'old/a/b/c' => $none,
		];
		$view  = new Prefetched_View( 'page', $facts );

		$found = array_map( static fn( string $prefix ): ?int => $view->find( 'page', $prefix ), array_keys( $facts ) );
		remove_filter( 'pre_option_' . Root_List::OPTION, $list );

		$this->assertSame( [ Rules::ROOT, null, Rules::ROOT, null ], $found );
		$this->assertSame( 1, $reads );
	}

	public function test_every_route_kind_has_its_own_answer_to_whether_a_request_is_a_404(): void {
		$kinds   = array_filter( ( new \ReflectionClass( Rules::class ) )->getConstants(), static fn( string $name ): bool => str_starts_with( $name, 'KIND_' ), ARRAY_FILTER_USE_KEY );
		$exists  = static fn( string $kind, string $slug ): bool => 'there' === $slug;
		$answers = [];
		foreach ( $kinds as $name => $kind ) {
			$answers[ $name ] = [ $kind, Rules::is_404( [ false, $kind, 'there' ], null, $exists ), Rules::is_404( [ false, $kind, 'gone' ], null, $exists ) ];
		}

		$this->assertSame(
			[
				'KIND_OWN'        => [ 'own', true, true ],
				'KIND_POST'       => [ 'post', false, true ],
				'KIND_ATTACHMENT' => [ 'attachment', false, true ],
				'KIND_CATEGORY'   => [ 'category', false, true ],
				'KIND_TAG'        => [ 'tag', false, true ],
				'KIND_NONE'       => [ 'none', true, true ],
				'KIND_OTHER'      => [ 'other', false, false ],
			],
			$answers,
			'Its value, then whether a request is a 404 when what the rule asks for is there, and when it is gone. With no post at the path a type\'s own rule shows nothing.'
		);
	}

	public function test_a_route_kind_the_404_model_does_not_know_fails_loudly(): void {
		$this->expectException( \UnhandledMatchError::class );

		Rules::is_404( [ false, 'feed', '' ], null, static fn(): bool => true );
	}

	public function test_a_path_shown_and_a_path_not_looked_up_are_told_apart(): void {
		$this->assertNotSame( Batch_Resolver::NOT_404, Batch_Resolver::UNKNOWN );
	}
}
