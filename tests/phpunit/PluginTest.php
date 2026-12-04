<?php
/**
 * Smoke test: the plugin loads inside the test suite.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Admin\Contract;
use HierarchyGuard\Admin\Redirect_Edit;
use HierarchyGuard\Admin\Settings_Page;
use HierarchyGuard\Admin\Tree_View;
use HierarchyGuard\Batch\Queue;
use HierarchyGuard\Ledger;
use HierarchyGuard\Meta_Guard;
use HierarchyGuard\Plugin;
use HierarchyGuard\Recent_Records;
use HierarchyGuard\Redirects\Pairs;
use HierarchyGuard\Redirects\Records;
use HierarchyGuard\Redirects\Server;
use HierarchyGuard\Settings;
use HierarchyGuard\Subtree;
use HierarchyGuard\Trash\Change_Log;
use HierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * @covers \HierarchyGuard\Plugin
 */
final class PluginTest extends WP_UnitTestCase {

	public function test_plugin_is_loaded(): void {
		$this->assertTrue( defined( 'HIERARCHY_GUARD_VERSION' ) );
		$this->assertSame( '0.1.0', HIERARCHY_GUARD_VERSION );
		$this->assertInstanceOf( Plugin::class, Plugin::instance() );
		$this->assertSame( Plugin::instance(), Plugin::instance() );
	}

	public function test_a_site_is_set_up_once_per_version_and_a_fresh_one_schedules_nothing(): void {
		delete_option( Plugin::VERSION_OPTION );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		wp_clear_scheduled_hook( Queue::WATCHDOG );

		Plugin::maybe_upgrade();

		$this->assertSame( HIERARCHY_GUARD_VERSION, get_option( Plugin::VERSION_OPTION ) );
		$this->assertFalse( wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'No entry, so no rebuild.' );
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'No job, so no watchdog.' );
		$queries = get_num_queries();
		Plugin::maybe_upgrade();
		$this->assertSame( $queries, get_num_queries(), 'Set up already: an autoloaded read.' );
	}

	public function test_activation_sets_the_site_up(): void {
		$root = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$jobs = new Queue();
		$jobs->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		delete_option( Plugin::VERSION_OPTION );
		wp_clear_scheduled_hook( Queue::WATCHDOG );

		do_action( 'activate_' . plugin_basename( HIERARCHY_GUARD_FILE ), false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's activation hook for this plugin.

		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'The job waiting from before is resumed.' );
		$this->assertSame( HIERARCHY_GUARD_VERSION, get_option( Plugin::VERSION_OPTION ) );
		$jobs->delete( $root );
		wp_clear_scheduled_hook( Queue::WATCHDOG );
	}

	public function test_an_update_schedules_the_rebuild_a_site_with_entries_needs(): void {
		$page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		Meta_Guard::writing( static fn() => add_post_meta( $page, Ledger::key( 'page', 'old' ), 'old', true ) );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		update_option( Plugin::VERSION_OPTION, '0.0.1', true );

		Plugin::maybe_upgrade();

		$this->assertNotFalse( wp_next_scheduled( Recent_Records::REBUILD_HOOK ) );
		$this->assertSame( HIERARCHY_GUARD_VERSION, get_option( Plugin::VERSION_OPTION ) );
	}

	public function test_a_subsite_is_set_up_again_after_the_plugin_is_network_activated_again(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		$root = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$jobs = new Queue();
		$jobs->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		Plugin::setup();
		wp_clear_scheduled_hook( Queue::WATCHDOG );

		Plugin::maybe_upgrade();
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'Same version, same network activation: nothing to do.' );

		$again = static fn(): array => [ plugin_basename( HIERARCHY_GUARD_FILE ) => 1700000000 ];
		add_filter( 'pre_site_option_active_sitewide_plugins', $again );
		Plugin::maybe_upgrade();
		remove_filter( 'pre_site_option_active_sitewide_plugins', $again );

		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'The job waiting here is resumed.' );
		$this->assertSame( 1700000000, (int) get_option( Plugin::NETWORK_OPTION ) );
		$jobs->delete( $root );
		wp_clear_scheduled_hook( Queue::WATCHDOG );
	}

	public function test_an_integration_can_reach_and_unhook_the_plugin_s_own_objects(): void {
		$server = Plugin::instance()->get( Server::class );

		$this->assertInstanceOf( Server::class, $server );
		$this->assertSame( $server, Plugin::instance()->get( '\\' . Server::class ), 'With or without the leading backslash.' );
		$this->assertSame( Server::PRIORITY, has_action( 'template_redirect', [ $server, 'maybe_redirect' ] ) );
		$this->assertTrue( remove_action( 'template_redirect', [ $server, 'maybe_redirect' ], Server::PRIORITY ) );
		add_action( 'template_redirect', [ $server, 'maybe_redirect' ], Server::PRIORITY );
		$this->assertInstanceOf( Ledger::class, Plugin::instance()->get( Ledger::class ) );
	}

	public function test_asking_for_a_class_the_plugin_has_no_object_of_says_so_in_development(): void {
		$this->setExpectedIncorrectUsage( 'HierarchyGuard\\Plugin::get' );

		$this->assertNull( Plugin::instance()->get( 'HierarchyGuard\\Redirects\\Sever' ), 'Null, as the signature says, with a notice naming the class.' );
	}

	public function test_every_public_hook_says_since_when(): void {
		$public    = [];
		$seen      = [];
		$elsewhere = 0;
		$root      = dirname( __DIR__, 2 ) . '/includes';
		$files     = [ dirname( __DIR__, 2 ) . '/hierarchy-guard.php' ];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$files[] = $file->getPathname();
		}
		foreach ( $files as $path ) {
			$code  = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local source file.
			$class = basename( $path, '.php' );
			preg_match_all( '#\b(?:apply_filters|do_action)(?:_ref_array|_deprecated)?\(\s*([^,)]+?)\s*[,)]#', $code, $calls, PREG_OFFSET_CAPTURE );
			foreach ( $calls[1] as [ $hook, $offset ] ) {
				$declared = str_starts_with( $hook, 'self::' );
				$hook     = str_replace( 'self::', $class . '::', $hook );
				$seen[]   = $hook;
				// The docblock right above the call's own line.
				$before = substr( $code, 0, $offset );
				$end    = (int) strrpos( $before, '*/' );
				$doc    = substr( $before, (int) strrpos( substr( $before, 0, $end ), '/**' ), $end );
				$above  = 1 === preg_match( '#\A[ \t]*\n[^\n;{}]*\z#', substr( $before, $end + 2 ) );
				if ( ! $declared && in_array( $hook, [ 'List_Table::SCRIPT', 'Tree_View::SCRIPT' ], true ) ) {
					$this->assertTrue( $above && str_contains( $doc, 'This action is documented in includes/HierarchyGuard/Admin/' . strstr( $hook, '::', true ) . '.php' ), $class . ' points ' . $hook . ' at the docblock that declares it.' );
				}
				if ( 1 !== preg_match( "#^'(hierarchy_guard_[a-z_]+)'$#", $hook, $name ) ) {
					continue;
				}
				$this->assertTrue( $above, $name[1] . ' has a docblock right above it.' );
				if ( str_contains( $doc, 'is documented in' ) ) {
					++$elsewhere;
					$this->assertSame( 'hierarchy_guard_children_reparented', $name[1], 'Only the restore\'s second call refers to another docblock.' );
					continue;
				}
				$this->assertStringContainsString( '@since 1.0.0', $doc, $name[1] );
				$public[] = $name[1];
			}
		}

		sort( $public );
		$this->assertSame(
			[
				'hierarchy_guard_batch_threshold',
				'hierarchy_guard_children_reparented',
				'hierarchy_guard_core_call_threshold',
				'hierarchy_guard_count_cap',
				'hierarchy_guard_default_trash_policy',
				'hierarchy_guard_job_finished',
				'hierarchy_guard_max_segments',
				'hierarchy_guard_post_types',
				'hierarchy_guard_redirect_providers',
				'hierarchy_guard_redirect_status',
				'hierarchy_guard_redirect_url',
				'hierarchy_guard_should_record',
				'hierarchy_guard_trash_policy',
			],
			$public,
			'The 13 public hooks, each documented once.'
		);
		$this->assertSame( 1, $elsewhere );

		// Every other call is a core hook or one of the two internal signals, each counted.
		$others = array_count_values( array_diff( $seen, array_map( static fn( string $hook ): string => "'{$hook}'", $public ), [ "'hierarchy_guard_children_reparented'" ] ) );
		ksort( $others );
		$this->assertSame(
			[
				'"edit_{$post_type}_per_page"' => 1,
				"'edit_posts_per_page'"        => 1,
				"'editable_slug'"              => 1,
				"'the_title'"                  => 1,
				"'wp_check_post_lock_window'"  => 1,
				'List_Table::SCRIPT'           => 5,
				'Tree_View::SCRIPT'            => 1,
			],
			$others
		);
		foreach ( [ 'Admin/List_Table.php', 'Admin/Tree_View.php' ] as $declares ) {
			$code = (string) file_get_contents( $root . '/HierarchyGuard/' . $declares ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local source file.
			$this->assertSame( 1, preg_match( '#@internal\s*\*/\s*do_action\( self::SCRIPT \)#', $code ), $declares . ' marks its signal internal.' );
		}
	}

	public function test_every_level_by_level_walk_stops_at_the_one_named_depth_limit(): void {
		$named = 0;
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$code = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local source file.
			$this->assertSame( 0, preg_match( '/\$depth\s*<=?\s*\d/', $code ), $file->getFilename() . ' bounds a walk with a bare number.' );
			$named += preg_match_all( '/\$depth < (?:Subtree|self)::WALK_DEPTH\b/', $code );
		}
		$this->assertSame( 5, $named, 'The subtree counts and walks, the search\'s parent paths, the batch resolver\'s ancestors and the pairs\' levels.' );
		$this->assertSame( 50, Subtree::WALK_DEPTH );
	}

	public function test_a_record_s_hash_is_worked_out_in_one_place(): void {
		$counted = self::calls( [ 'md5', 'hash', 'sha1', 'crc32' ] );

		$this->assertSame(
			[
				'Ledger::hash calls md5'        => 1,
				'Ledger::holders calls hash'    => 1,
				'Ledger::key calls hash'        => 1,
				'Ledger::target calls hash'     => 1,
				'Ledger::target_key calls hash' => 1,
				'Pairs::cached calls md5'       => 1,
				'Records::find calls hash'      => 1,
				'Records::id calls hash'        => 1,
			],
			$counted,
			'Ledger::hash() is the one md5 of a type and path, read by the two keys, the two cache keys, and the record IDs and their check. The one other md5, the pairs\' cache key, hashes the permalink structure.'
		);
	}

	public function test_the_redirect_codes_are_written_only_in_overrides(): void {
		$found = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$found ): void {
				$token = $tokens[ $i ];
				if ( is_array( $token ) && in_array( $token[0], [ T_LNUMBER, T_CONSTANT_ENCAPSED_STRING ], true ) && in_array( trim( $token[1], '\'"' ), [ '301', '302' ], true ) ) {
					$at           = $method . ' ' . $token[1];
					$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
				}
			}
		);
		ksort( $found );

		$this->assertSame(
			[
				'Overrides::CODE_301 301' => 1,
				'Overrides::CODE_302 302' => 1,
				// The statuses the server takes from its status filter, and the one it falls back to.
				'Server::status_for 301'  => 2,
				'Server::status_for 302'  => 1,
			],
			$found,
			'Overrides names the codes; the Edit view, the Code column, the resolver, the pairs, the CSV and the server read its constants.'
		);
	}

	public function test_the_post_types_on_offer_are_read_in_one_place(): void {
		$this->assertSame( [ 'Post_Types::candidates calls get_post_types' => 1 ], self::calls( [ 'get_post_types' ] ), 'The Settings tab, its save and the supported list all ask Post_Types::candidates().' );
	}

	public function test_which_statuses_are_live_is_written_once(): void {
		$found = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$found ): void {
				$token = $tokens[ $i ];
				if ( is_array( $token ) && in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) && 1 === preg_match( '/auto-draft|\binherit\b|NOT IN/i', $token[1] ) ) {
					$found[] = $method . ' ' . $token[1];
				}
			}
		);

		$this->assertSame(
			[
				"Yoast::with_children  c WHERE c.post_parent = p.ID AND c.post_type <> 'revision' AND c.post_status <> 'auto-draft' )",
				'Pairs_Blocks::rows  ) AND post_type = %s AND post_status NOT IN ( ',
				"Subtree::NOT_LIVE 'auto-draft'",
				"Subtree::NOT_LIVE 'inherit'",
				// Each query that keeps to live posts (Pairs_Blocks::rows above, then Subtree's, in file order): one %s per status, the statuses passed as its values.
				'Subtree::live_children  WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( ',
				'Subtree::children_to_trash  WHERE post_parent = %d AND post_type = %s AND ID > %d AND ( post_status NOT IN ( ',
				'Subtree::count_live_children  WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( ',
				'Subtree::count_live_descendants  ) AND post_type = %s AND post_status NOT IN ( ',
				'Subtree::with_live_children  ) AND post_type = %s AND post_status NOT IN ( ',
				'Subtree::child_counts  WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( ',
				'Subtree::ordered_children  ) AND post_type = %s AND post_status NOT IN ( ',
			],
			$found,
			'Subtree::NOT_LIVE is the one place the statuses are named; the queries and the pairs\' rows pass them as prepared values, one %s each, and is_live() reads them. The one exception is Yoast\'s own rule, not liveness: which children it keeps indexables for.'
		);
	}

	public function test_which_page_a_redirect_is_served_to_is_decided_once(): void {
		$reads = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$reads ): void {
				$token = $tokens[ $i ];
				if ( is_array( $token ) && T_STRING === $token[0] && in_array( $token[1], [ 'is_post_publicly_viewable', 'has_trashed_segment' ], true ) ) {
					$reads[ $method ][ $token[1] ] = true;
				}
			}
		);

		$this->assertSame(
			[ 'Rules::accepts' ],
			array_keys( array_filter( $reads, static fn( array $read ): bool => 2 === count( $read ) ) ),
			'Rules::accepts() is the one rule for a page a redirect may be sent to, viewable by anyone and not under the Trash; the Redirects tab\'s statuses and the Edit view read it.'
		);
	}

	public function test_what_follows_from_the_switches_that_stop_the_server_reads_their_one_owner(): void {
		$reads = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$reads ): void {
				$token = $tokens[ $i ];
				if ( in_array( $method, [ 'Notices::setup_url', 'Settings_Page::redirects_notices' ], true ) && is_array( $token ) && T_STRING === $token[0] && in_array( $token[1], [ 'serve_redirects', 'pretty', 'switch_refusal', 'switch_refusals' ], true ) ) {
					$reads[] = $method . ' ' . $token[1];
				}
			}
		);

		$this->assertSame(
			[
				'Notices::setup_url switch_refusals',
				'Settings_Page::redirects_notices switch_refusals',
			],
			$reads,
			'Server::switch_refusals() lists every switch that stops the server; where "Set up redirects" leads and the Redirects tab\'s notices follow each one it lists.'
		);
	}

	public function test_each_closed_set_s_values_are_written_only_where_its_constants_are_declared(): void {
		$this->assertSame(
			[
				// The script bundles named classic, redirects, editor and tree.
				"Assets::enqueue_admin 'classic'"          => 1,
				"Assets::enqueue_admin 'redirects'"        => 1,
				"Assets::enqueue_editor 'editor'"          => 1,
				// Core's screen base edit, the Pages list.
				"Assets::enqueue_list_table 'edit'"        => 1,
				// The script bundle named tree.
				"Assets::enqueue_list_table 'tree'"        => 1,
				// Core's own trash: a post status, or core's trash request.
				"Batch_Resolver::fold_rows 'trash'"        => 2,
				// A ledger fact's trashed holders, an array key.
				"Batch_Resolver::holders 'trashed'"        => 1,
				// A ledger fact's trashed holders, an array key.
				"Batch_Resolver::ledger_facts 'trashed'"   => 1,
				// Core's own trash again, here and below unless stated.
				"Change_Listener::on_post_updated 'trash'" => 2,
				"Change_Listener::on_status_changed 'trash'" => 2,
				"Change_Listener::record_on_children 'trash'" => 1,
				// The count keys moved and trashed.
				"Change_Log::COUNT_KEYS 'moved'"           => 1,
				"Change_Log::COUNT_KEYS 'trashed'"         => 1,
				// Core's own Trash bulk action and row action, and its Quick Edit's edit(), which the scripts read.
				"Contract::CORE_BULK_TRASH 'trash'"        => 1,
				"Contract::CORE_QUICK_EDIT 'edit'"         => 1,
				"Contract::CORE_TRASH_ACTION 'trash'"      => 1,
				// Yoast's import format named plain.
				"Csv::row 'plain'"                         => 1,
				// The hierarchy route's tree argument.
				"Hierarchy_Controller::routes 'tree'"      => 1,
				"Hierarchy_Controller::trash_preview 'trash'" => 1,
				"Ledger::answer 'trash'"                   => 1,
				"Ledger::newest_in_trash 'trash'"          => 1,
				"List_Table::count_parts 'trash'"          => 1,
				"List_Table::parent_cell 'trash'"          => 2,
				"List_Table::screen_counts 'trash'"        => 1,
				"List_Table::trail 'trash'"                => 1,
				// A move's result, an array key.
				"Mover::move 'moved'"                      => 2,
				// Core's trashed message.
				"Notices::core_slot 'trashed'"             => 1,
				"Notices::first_sentence 'trashed'"        => 1,
				// Core's screen base edit, the Pages list.
				"Notices::render 'edit'"                   => 1,
				"Operations::restore_row 'trash'"          => 1,
				"Operations::restore_trashed 'trash'"      => 2,
				"Operations::step_reparent 'trash'"        => 1,
				"Operations::step_restore 'trash'"         => 1,
				"Operations::step_trash_children 'trash'"  => 1,
				"Operations::trash_child 'trash'"          => 1,
				// The editor model's redirects field.
				"Overview::describe 'redirects'"           => 1,
				"Overview::lock_holder 'trash'"            => 1,
				"Overview::ref 'trash'"                    => 1,
				// Core's author-other row class.
				"Overview::row_classes 'other'"            => 1,
				"Overview::trash_link 'trash'"             => 1,
				"Pairs_Blocks::live_target 'trash'"        => 1,
				"Pairs_Blocks::trash_blocks 'trash'"       => 1,
				// Core's trash status, for the slug core gives a page it trashes.
				"Paths::trashed_slug 'trash'"              => 1,
				// Each redirect plugin's active field.
				"Providers::all 'active'"                  => 7,
				"Records::page_reason 'trash'"             => 1,
				"Records::reachable 'trash'"               => 1,
				"Request::core_bulk 'trash'"               => 1,
				"Request::loop 'trash'"                    => 1,
				// The route kinds none and other, a closed set of their own, which share their values with the unresolved reason and the origin.
				"Rules::KIND_NONE 'none'"                  => 1,
				"Rules::KIND_OTHER 'other'"                => 1,
				"Rules::holder_base 'trash'"               => 1,
				// Core's key for a plugin's Settings link.
				"Settings_Page::action_links 'settings'"   => 1,
				"Subtree::NOT_LIVE 'trash'"                => 1,
				"Trash_Choice::trashes 'trash'"            => 1,
				"Trash_Handler::on_transition 'trash'"     => 2,
				// The Tree view's query value, Tree_View::VIEW.
				"Tree_View::VIEW 'tree'"                   => 1,
				"Tree_View::chain 'trash'"                 => 1,
			],
			self::set_literals_outside_their_owners(),
			'Each value of a closed set is written once, as its constant; every other literal that spells one is counted here, by method.'
		);
	}

	public function test_each_name_the_scripts_read_is_written_only_in_the_contract(): void {
		$this->assertContains( 'data-hierarchy-guard-confirm', self::contract_names(), 'The guard reads the names Contract declares.' );
		$this->assertContains( 'hierarchy_guard_under', self::contract_names(), 'And those it takes from another class.' );
		$this->assertArrayHasKey( 'List_Table::QUERY_VAR', self::contract_owners(), 'Whose own declaration is the one literal.' );
		$this->assertNotContains( 'inline-edit-save', self::contract_names(), 'Core’s own names are core’s.' );
		$this->assertSame(
			[
				// Other names that share a value with the Hierarchy column's key: the object cache group, and the settings group, which is the settings-error slug too, and section.
				"Ledger::CACHE_GROUP 'hierarchy_guard'"    => 1,
				// The job type that trashes subpages, a closed set of its own, which shares its value with the policy.
				"Operations::TYPE_TRASH 'trash_children'"  => 1,
				// The redirect status in use, a closed set of its own, which shares its value with the unresolved reason.
				"Records::STATUS_IN_USE 'in_use'"          => 1,
				"Settings::GROUP 'hierarchy_guard'"        => 1,
				"Settings_Page::SECTION 'hierarchy_guard'" => 1,
			],
			self::contract_names_outside_the_contract(),
			'Each class, data attribute, argument and key the server prints for the scripts is written once, where it is declared, and printed through its constant; the other literals that spell one are counted here, by method.'
		);
	}

	/**
	 * Every string in includes/ that spells a name of the Contract, by the
	 * method it sits in: a whole literal, or a name inside a longer string
	 * such as markup, with no letter, digit, - or _ on either side. The one
	 * literal allowed is each name's own declaration: in Contract, or in the
	 * class Contract takes it from. Core's own names are core's.
	 *
	 * @return array<string,int> "Class::method 'name'" => uses.
	 */
	private static function contract_names_outside_the_contract(): array {
		$names  = self::contract_names();
		$owners = self::contract_owners();
		$found  = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( $names, $owners, &$found ): void {
				$token = $tokens[ $i ];
				if ( ! is_array( $token ) || ! in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) ) {
					return;
				}
				$text = static fn( int $at ): string => isset( $tokens[ $at ] ) ? ( is_array( $tokens[ $at ] ) ? $tokens[ $at ][1] : $tokens[ $at ] ) : '';
				if ( '=' === $text( $i - 1 ) && 'const' === strtolower( $text( $i - 3 ) ) && isset( $owners[ $method ] ) ) {
					return;
				}
				foreach ( $names as $name ) {
					if ( 1 === preg_match( '/(?<![\w-])' . preg_quote( $name, '/' ) . '(?![\w-])/', $token[1] ) ) {
						$at           = $method . " '" . $name . "'";
						$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
					}
				}
			}
		);
		ksort( $found );
		return $found;
	}

	/**
	 * The Contract's names that hold a - or an _, and so can be found inside a
	 * longer string, whether Contract declares them or takes them from
	 * another class; not core's CORE_ names.
	 *
	 * @return string[]
	 */
	private static function contract_names(): array {
		$names = [];
		foreach ( ( new \ReflectionClass( Contract::class ) )->getConstants() as $constant => $value ) {
			if ( ! str_starts_with( $constant, 'CORE_' ) && is_string( $value ) && 1 === preg_match( '/[-_]/', $value ) ) {
				$names[] = $value;
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Where each Contract name is declared, as "Class::CONSTANT": Contract's
	 * own constant for a name it declares, the other class's for a name it
	 * takes from there.
	 *
	 * @return array<string,true>
	 */
	private static function contract_owners(): array {
		$owners = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner ) use ( &$owners ): void {
				if ( 'Contract' !== $owner || ! is_array( $tokens[ $i ] ) || T_CONST !== $tokens[ $i ][0] ) {
					return;
				}
				$text  = static fn( int $at ): string => isset( $tokens[ $at ] ) ? ( is_array( $tokens[ $at ] ) ? $tokens[ $at ][1] : $tokens[ $at ] ) : '';
				$taken = '::' === $text( $i + 4 );
				$owners[ $taken ? $text( $i + 3 ) . '::' . $text( $i + 5 ) : 'Contract::' . $text( $i + 1 ) ] = true;
			}
		);
		return $owners;
	}

	/**
	 * The closed sets: each is the constants of a class that start with a
	 * prefix, and whether its values are array keys, so a key or index
	 * spelling one counts as a use.
	 *
	 * @return array<int,array{0:class-string,1:string,2:bool}>
	 */
	private static function closed_sets(): array {
		return [
			[ Settings::class, 'KEY_', true ],
			[ Settings::class, 'POLICY_', false ],
			[ Operations::class, 'TYPE_', false ],
			[ Operations::class, 'PHASE_', false ],
			[ Change_Log::class, 'ACTION_', false ],
			[ Change_Log::class, 'ORIGIN_', false ],
			[ Records::class, 'STATUS_', false ],
			[ Server::class, 'REFUSAL_', false ],
			[ Pairs::class, 'REASON_', false ],
			[ Tree_View::class, 'MODE_', false ],
			[ Settings_Page::class, 'TAB_', false ],
			[ Recent_Records::class, 'STATE_', false ],
			[ Records::class, 'ERROR_', false ],
			[ Redirect_Edit::class, 'ACTION_', false ],
		];
	}

	/**
	 * Every string literal in includes/ that spells a value of a closed set,
	 * outside the declaration of that set's constant, by the method it sits
	 * in. A value inside a longer string, such as SQL, and comments are not
	 * such a literal, except a key written as a form field's name spells it,
	 * [key]. For a set whose values are not keys, an index into an array
	 * that is read or written is another set's key, and is not counted; a
	 * literal in an array literal, a key before =>, and a match arm are.
	 *
	 * @return array<string,int> "Class::method 'value'" => uses.
	 */
	private static function set_literals_outside_their_owners(): array {
		$values   = [];
		$declared = [];
		foreach ( self::closed_sets() as [ $class, $prefix, $keys ] ) {
			$short = substr( (string) strrchr( '\\' . $class, '\\' ), 1 );
			foreach ( ( new \ReflectionClass( $class ) )->getConstants() as $name => $value ) {
				if ( str_starts_with( $name, $prefix ) && is_string( $value ) && '' !== $value ) {
					$values[ $value ]                  = ( $values[ $value ] ?? false ) || $keys;
					$declared[ $short . '::' . $name ] = true;
				}
			}
		}

		$found = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( $values, $declared, &$found ): void {
				$token = $tokens[ $i ];
				if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
					return;
				}
				$value = substr( $token[1], 1, -1 );
				foreach ( array_keys( array_filter( $values ) ) as $name ) {
					// A form field's name spells a key inside a longer string: option[key].
					if ( str_contains( $value, '[' . $name . ']' ) ) {
						$value = (string) $name;
					}
				}
				if ( ! isset( $values[ $value ] ) ) {
					return;
				}
				$text = static fn( int $at ): string => isset( $tokens[ $at ] ) ? ( is_array( $tokens[ $at ] ) ? $tokens[ $at ][1] : $tokens[ $at ] ) : '';
				if ( '=' === $text( $i - 1 ) && 'const' === strtolower( $text( $i - 3 ) ) && isset( $declared[ $owner . '::' . $text( $i - 2 ) ] ) ) {
					return;
				}
				// An index into an array that is read or written, such as $counts['moved'], is another set's key.
				$into  = $tokens[ $i - 2 ] ?? '';
				$index = '[' === $text( $i - 1 ) && ']' === $text( $i + 1 ) && ( in_array( $into, [ ']', ')' ], true ) || ( is_array( $into ) && in_array( $into[0], [ T_VARIABLE, T_STRING ], true ) ) );
				if ( $index && ! $values[ $value ] ) {
					return;
				}
				$at           = $method . ' ' . $token[1];
				$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
			}
		);
		ksort( $found );
		return $found;
	}

	/**
	 * Every call in includes/ of the named functions, or of methods of the
	 * same names, by the method it sits in.
	 *
	 * @param string[] $functions Function names, lower case.
	 * @return array<string,int> "Class::method calls function" => calls.
	 */
	private static function calls( array $functions ): array {
		$calls = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( $functions, &$calls ): void {
				$token = $tokens[ $i ];
				// A name as written, or written from the global namespace, such as \md5.
				if ( ! is_array( $token ) || ! in_array( $token[0], [ T_STRING, T_NAME_FULLY_QUALIFIED ], true ) || '(' !== $tokens[ $i + 1 ] ) {
					return;
				}
				$before   = is_array( $tokens[ $i - 1 ] ) ? $tokens[ $i - 1 ][1] : $tokens[ $i - 1 ];
				$function = strtolower( ltrim( $token[1], '\\' ) );
				if ( in_array( $function, $functions, true ) && 'function' !== $before ) {
					$at           = $method . ' calls ' . $function;
					$calls[ $at ] = ( $calls[ $at ] ?? 0 ) + 1;
				}
			}
		);
		ksort( $calls );
		return $calls;
	}

	/**
	 * Visits every code token of every PHP file in includes/, comments and
	 * whitespace left out, with the class and the member it sits in:
	 * Class::method inside a method, Class::CONSTANT inside a constant's
	 * declaration, and the class's name elsewhere.
	 *
	 * @param callable(array<int,mixed>,int,string,string):void $visit Gets the file's tokens, the index, the class and the method.
	 */
	private static function each_token( callable $visit ): void {
		// Sorted by path, so lists the guards build read the same on every filesystem.
		$files = iterator_to_array( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes', \FilesystemIterator::SKIP_DOTS ) ), false );
		usort( $files, static fn( \SplFileInfo $a, \SplFileInfo $b ): int => strcmp( $a->getPathname(), $b->getPathname() ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$tokens = array_values(
				array_filter(
					token_get_all( (string) file_get_contents( $file->getPathname() ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local source file.
					static fn( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true )
				)
			);
			$class  = $file->getBasename( '.php' );
			$method = $class;
			$depth  = 0;
			$body   = null;
			$opens  = false;
			foreach ( $tokens as $i => $token ) {
				$kind = is_array( $token ) ? $token[0] : $token;
				$at   = $tokens[ $i - 1 ] ?? '';
				if ( in_array( $kind, [ T_CLASS, T_INTERFACE, T_TRAIT ], true ) && ! ( is_array( $at ) && in_array( $at[0], [ T_DOUBLE_COLON, T_NEW ], true ) ) ) {
					$opens = true;
				} elseif ( in_array( $kind, [ '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ], true ) ) {
					++$depth;
					$body  = $opens ? $depth : $body;
					$opens = false;
				} elseif ( '}' === $kind ) {
					--$depth;
					// A method's closing brace, or the class's: what follows belongs to the class.
					$method = null !== $body && $depth <= $body ? $class : $method;
					$body   = null !== $body && $depth < $body ? null : $body;
				} elseif ( T_STRING === $kind && is_array( $at ) && T_FUNCTION === $at[0] ) {
					$method = $class . '::' . $token[1];
				} elseif ( T_CONST === $kind && $depth === $body ) {
					$method = $class . '::' . ( is_array( $tokens[ $i + 1 ] ) ? $tokens[ $i + 1 ][1] : '' );
				}
				$visit( $tokens, $i, $class, $method );
				if ( ';' === $kind && $depth === $body ) {
					// The end of a constant or a property: what follows belongs to the class.
					$method = $class;
				}
			}
		}
	}

	public function test_every_post_meta_write_runs_inside_meta_guard_writing_and_every_key_starts_from_its_prefix(): void {
		$writes    = [ 'add_post_meta', 'update_post_meta', 'delete_post_meta', 'delete_post_meta_by_key', 'add_metadata', 'update_metadata', 'delete_metadata', 'update_metadata_by_mid', 'delete_metadata_by_mid' ];
		$root      = dirname( __DIR__, 2 ) . '/includes/HierarchyGuard/';
		$wrapped   = [];
		$unwrapped = [];
		$keys      = [];
		$literals  = [];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$name   = substr( $file->getPathname(), strlen( $root ) );
			$tokens = array_values(
				array_filter(
					token_get_all( (string) file_get_contents( $file->getPathname() ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local source file.
					static fn( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true )
				)
			);
			$text   = static fn( int $i ): string => isset( $tokens[ $i ] ) ? ( is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ] ) : '';
			$parens = [];
			foreach ( $tokens as $i => $token ) {
				if ( '(' === $token ) {
					// Open inside a Meta_Guard::writing( call, or not.
					$parens[] = 'writing' === $text( $i - 1 ) && '::' === $text( $i - 2 ) && str_ends_with( $text( $i - 3 ), 'Meta_Guard' );
					continue;
				}
				if ( ')' === $token ) {
					array_pop( $parens );
					continue;
				}
				if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match( '/^[\'"]_hierarchy_guard_/', $token[1] ) ) {
					$literals[] = $name . ':' . $token[1];
				}
				if ( is_array( $token ) && T_CONST === $token[0] && str_ends_with( $text( $i + 3 ), 'Meta_Guard' ) && '::' === $text( $i + 4 ) && 'PREFIX' === $text( $i + 5 ) ) {
					$keys[] = $name . ':' . $text( $i + 1 );
				}
				$function = is_array( $token ) ? strtolower( ltrim( $token[1], '\\' ) ) : '';
				if ( ! in_array( $function, $writes, true ) || '(' !== $text( $i + 1 ) || in_array( $text( $i - 1 ), [ '->', '?->', '::', 'function' ], true ) ) {
					continue;
				}
				if ( in_array( true, $parens, true ) ) {
					$wrapped[ $name ] = ( $wrapped[ $name ] ?? 0 ) + 1;
					continue;
				}
				// A write outside writing(): named by the key it writes, its second argument.
				$unwrapped[] = $name . ':' . $function . '(' . $text( $i + 4 ) . ')';
			}
		}
		ksort( $wrapped );
		sort( $keys );

		$this->assertSame(
			[
				'Compat/Yoast.php'     => 2,
				'Ledger.php'           => 7,
				'Trash/Operations.php' => 2,
			],
			$wrapped,
			'Each of the plugin\'s meta writes, found inside Meta_Guard::writing().'
		);
		$this->assertSame( [ "Trash/Operations.php:update_post_meta('_wp_desired_post_slug')" ], $unwrapped, 'Only core\'s own key is written outside writing(), exactly once.' );
		$this->assertSame( [ "Meta_Guard.php:'_hierarchy_guard_'" ], $literals, 'The prefix is written out once; every key is built from it.' );
		$this->assertSame(
			[
				'Compat/Yoast.php:PENDING',
				'Ledger.php:KEY_PREFIX',
				'Ledger.php:TARGET_PREFIX',
				'Trash/Markers.php:ALIASES',
				'Trash/Markers.php:MOVED_PREFIX',
				'Trash/Markers.php:TRASHED_PREFIX',
			],
			$keys,
			'The plugin\'s six meta keys and key prefixes, each starting from Meta_Guard::PREFIX.'
		);
	}

	public function test_the_main_file_and_every_file_in_includes_stop_when_requested_directly(): void {
		$root  = dirname( __DIR__, 2 );
		$files = [ $root . '/hierarchy-guard.php' ];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		$this->assertGreaterThan( 40, count( $files ) );

		foreach ( $files as $file ) {
			$code  = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local source file.
			$guard = preg_match( "/if \\( ! defined\\( 'ABSPATH' \\) \\) \\{\\s*exit;\\s*\\}/", $code, $match, PREG_OFFSET_CAPTURE ) ? $match[0][1] : false;
			$this->assertNotFalse( $guard, $file );
			$this->assertLessThan( 50, substr_count( substr( $code, 0, (int) $guard ), "\n" ), $file . ': within the first 50 lines, where Plugin Check looks.' );
			if ( preg_match( '/^(?:final class|class|interface|trait|require|spl_autoload_register|if \\( ! class_exists)/m', $code, $first, PREG_OFFSET_CAPTURE ) ) {
				$this->assertLessThan( $first[0][1], $guard, $file . ': before any code runs.' );
			}
		}
	}
}
