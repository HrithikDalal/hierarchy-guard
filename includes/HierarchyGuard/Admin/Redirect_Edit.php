<?php
/**
 * The Redirects tab's actions.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Admin;

use HierarchyGuard\Redirects\Overrides;
use HierarchyGuard\Redirects\Records;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Edit view of a recorded redirect, and the Redirects tab's actions:
 * save an edit, delete one record from its row or the Edit view, or delete
 * in bulk. The view and every action check manage_options and a nonce. An
 * action ends on the Redirects tab, with the list's search, filter and page
 * it came from, and a core notice that core's options header prints; a
 * save the records refuse prints the form again, with what was entered and
 * why it was not saved.
 */
final class Redirect_Edit {

	public const ACTION_EDIT   = 'edit';
	public const ACTION_SAVE   = 'save';
	public const ACTION_DELETE = 'delete';

	/**
	 * Every action the tab runs, from a link, the Edit form or the bulk selector.
	 */
	public const ACTIONS = [
		self::ACTION_EDIT,
		self::ACTION_SAVE,
		self::ACTION_DELETE,
	];

	public const NONCE_EDIT   = 'hierarchy_guard_edit_';
	public const NONCE_SAVE   = 'hierarchy_guard_save_';
	public const NONCE_DELETE = 'hierarchy_guard_delete_';
	public const NONCE_BULK   = 'bulk-hierarchy_guard_redirects';

	/**
	 * Records.
	 *
	 * @var Records
	 */
	private Records $records;

	/**
	 * A save the records refused: the record, what was entered, why, and
	 * whether what was entered is at fault.
	 *
	 * @var array{record:array<string,mixed>,url:string,code:int,message:string,invalid:bool}|null
	 */
	private ?array $refused = null;

	/**
	 * Constructor.
	 *
	 * @param Records $records Records.
	 */
	public function __construct( Records $records ) {
		$this->records = $records;
	}

	/**
	 * The Edit view's link for a record, behind its own nonce, carrying the
	 * list's search, filter and page so Save, Cancel and Delete return to it.
	 *
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing The list's arguments, from Redirects_Table::list_args(); null for the request's.
	 * @return string
	 */
	public static function edit_url( string $id, ?array $listing = null ): string {
		return self::action_url( self::ACTION_EDIT, $id, $listing, self::NONCE_EDIT );
	}

	/**
	 * The Delete link for a record, behind its own nonce, carrying the
	 * list's search, filter and page so it returns to that list.
	 *
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing The list's arguments, from Redirects_Table::list_args(); null for the request's.
	 * @return string
	 */
	public static function delete_url( string $id, ?array $listing = null ): string {
		return self::action_url( self::ACTION_DELETE, $id, $listing, self::NONCE_DELETE );
	}

	/**
	 * A link that runs an action on one record, behind the action's nonce.
	 *
	 * @param string                    $action  ACTION_EDIT or ACTION_DELETE.
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing The list's arguments; null for the request's.
	 * @param string                    $nonce   The action's nonce prefix.
	 * @return string
	 */
	private static function action_url( string $action, string $id, ?array $listing, string $nonce ): string {
		$args = [
			'action'   => $action,
			'redirect' => $id,
		];
		return wp_nonce_url( add_query_arg( $args + ( $listing ?? Redirects_Table::list_args() ), Settings_Page::url( Settings_Page::TAB_REDIRECTS ) ), $nonce . $id );
	}

	/**
	 * What a Delete asks before it runs, for one record.
	 *
	 * @param string $old The record's old URL.
	 * @return string
	 */
	public static function confirm_one( string $old ): string {
		/* translators: %s: an old URL, such as /about/team/. */
		$question = sprintf( __( 'Delete the redirect from %s?', 'hierarchy-guard' ), $old );
		return $question . ' ' . __( 'This can’t be undone.', 'hierarchy-guard' );
	}

	/**
	 * Runs the Redirects tab's action, before the page prints anything.
	 *
	 * @return string|null Where to send the browser, or null to print the page.
	 */
	public function handle(): ?string {
		$action = self::action();
		if ( '' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only drops the table form's own nonce and referer from the address.
			return empty( $_REQUEST['_wp_http_referer'] ) ? null : $this->tab_url( false );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change redirects.', 'hierarchy-guard' ), 403 );
		}
		return match ( $action ) {
			self::ACTION_EDIT   => $this->open( self::requested_id() ),
			self::ACTION_SAVE   => $this->save( self::requested_id() ),
			self::ACTION_DELETE => $this->delete(),
		};
	}

	/**
	 * Opens the Edit view of a record, behind its nonce.
	 *
	 * @param string $id Record ID.
	 * @return string|null The Redirects tab when the record is gone, or null to print the view.
	 */
	private function open( string $id ): ?string {
		check_admin_referer( self::NONCE_EDIT . $id );
		return null === $this->records->find( $id ) ? $this->gone() : null;
	}

	/**
	 * Deletes what a Delete link or the bulk selector names, behind its nonce.
	 *
	 * @return string The Redirects tab.
	 */
	private function delete(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Each branch checks its nonce before it changes anything.
		$ids   = isset( $_REQUEST['redirect'] ) ? map_deep( wp_unslash( $_REQUEST['redirect'] ), 'sanitize_text_field' ) : '';
		$nonce = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_key( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// The table's form, with or without rows ticked, carries the bulk nonce; a row's link its own.
		if ( is_array( $ids ) || false !== wp_verify_nonce( $nonce, self::NONCE_BULK ) ) {
			check_admin_referer( self::NONCE_BULK );
			$ids = is_array( $ids ) ? array_slice( array_values( array_filter( $ids, 'is_string' ) ), 0, Records::PER_PAGE ) : [];
			return [] === $ids ? $this->tab_url( false ) : $this->delete_many( $ids );
		}
		$id = is_string( $ids ) ? $ids : '';
		check_admin_referer( self::NONCE_DELETE . $id );
		return $this->delete_one( $id );
	}

	/**
	 * Prints the Edit view when the request asks for it, or when a save was
	 * refused: the old URL, read only; one field for a URL or a path; the
	 * code; Save, Cancel and Delete. A top-level root-list entry says where
	 * it leads and starts with the field empty. It works without JavaScript;
	 * with it, Delete asks first.
	 *
	 * @return bool Whether it printed.
	 */
	public function render(): bool {
		if ( null !== $this->refused ) {
			$record = $this->refused['record'];
			$url    = $this->refused['url'];
			$code   = $this->refused['code'];
		} else {
			$record = self::ACTION_EDIT === self::action() ? $this->records->find( self::requested_id() ) : null;
			if ( null === $record ) {
				return false;
			}
			$url  = Records::target_url( $record );
			$code = null !== $record['target'] ? $record['target']['code'] : Overrides::CODE_AUTOMATIC;
		}
		$old     = (string) $record['old'];
		$in_code = '<code>' . esc_html( $old ) . '</code>';
		$help    = [];
		// A refused save: the field is described by why and focused, and marked invalid when what was
		// entered is at fault. Core's notice says it too, but describing the field by the notice would
		// read its Dismiss button as well.
		$invalid = null !== $this->refused ? ( $this->refused['invalid'] ? ' aria-invalid="true"' : '' ) . ' autofocus' : '';
		$why     = null !== $this->refused ? '<span class="screen-reader-text" id="hierarchy-guard-target-error">' . esc_html( $this->refused['message'] ) . '</span>' : '';
		if ( Records::is_top_level( $record ) ) {
			/* translators: "them" are the URLs under the old URL, which go to the same pages at the top level. */
			$help[] = esc_html__( 'Leave this empty to keep sending them to the same page at the top level.', 'hierarchy-guard' );
			/* translators: "them" are the URLs under the old URL. */
			$help[] = esc_html__( 'Or enter a URL to send them somewhere else.', 'hierarchy-guard' );
		}
		/* translators: %s: the old URL, such as /about/team/. */
		$help[] = sprintf( esc_html__( 'If you enter a page on this site, the redirect follows that page when it moves, and URLs under %s go to the matching URLs under that page.', 'hierarchy-guard' ), $in_code );
		/* translators: %s: the old URL, such as /about/team/. */
		$help[] = sprintf( esc_html__( 'If you enter any other URL, only %s itself redirects there, and this redirect no longer covers the URLs under it.', 'hierarchy-guard' ), $in_code );
		/* translators: %s: an example path, /about/team/. */
		$help[] = sprintf( esc_html__( 'You can enter a path on this site, such as %s, instead of a full URL.', 'hierarchy-guard' ), '<code>/about/team/</code>' );

		echo '<h2>' . esc_html__( 'Edit redirect', 'hierarchy-guard' ) . '</h2>';
		printf( '<form method="post" action="%s">', esc_url( Settings_Page::url( Settings_Page::TAB_REDIRECTS ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION_SAVE ) );
		printf( '<input type="hidden" name="redirect" value="%s">', esc_attr( (string) $record['id'] ) );
		// The list's search, filter and page, for Save to return to.
		foreach ( Redirects_Table::list_args() as $key => $value ) {
			printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( $key ), esc_attr( rawurldecode( $value ) ) );
		}
		wp_nonce_field( self::NONCE_SAVE . $record['id'] );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html__( 'Old URL', 'hierarchy-guard' ), Redirects_Table::old_label( $record ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- old_label() escapes its parts.
		$example = trailingslashit( $old ) . 'example/';
		// The same page at the top level, under the type's own prefix, if it has one.
		$top = Records::old_url( (string) $record['post_type'], 'example' );
		/* translators: 1: the old URL, such as /about/; 2: a URL under it, such as /about/example/; 3: where that one leads, such as /example/. */
		$now = Records::is_top_level( $record ) ? '<p id="hierarchy-guard-target-now">' . sprintf( esc_html__( 'URLs under %1$s now go to the same page at the top level, for example %2$s to %3$s.', 'hierarchy-guard' ), $in_code, '<code>' . esc_html( $example ) . '</code>', '<code>' . esc_html( $top ) . '</code>' ) . '</p>' : '';
		printf(
			'<tr><th scope="row"><label for="hierarchy-guard-target">%1$s</label></th><td>%2$s<input type="text" class="regular-text code" id="hierarchy-guard-target" name="target" value="%3$s" dir="ltr" aria-describedby="%5$shierarchy-guard-target-description"%6$s><div id="hierarchy-guard-target-description"><p class="description">%4$s</p></div></td></tr>',
			esc_html__( 'Redirect to', 'hierarchy-guard' ),
			$now . $why, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			esc_attr( $url ),
			implode( '</p><p class="description">', $help ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each sentence is escaped above; the old URL is escaped inside its <code>.
			( '' !== $why ? 'hierarchy-guard-target-error ' : '' ) . ( '' !== $now ? 'hierarchy-guard-target-now ' : '' ),
			$invalid // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);
		echo '<tr><th scope="row">' . esc_html_x( 'Code', 'redirect code', 'hierarchy-guard' ) . '</th><td><fieldset><legend class="screen-reader-text"><span>' . esc_html_x( 'Code', 'redirect code', 'hierarchy-guard' ) . '</span></legend>';
		foreach ( Overrides::CODES as $choice ) {
			echo self::code_choice( $choice, $code ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- code_choice() escapes its parts.
		}
		echo '</fieldset></td></tr>';
		echo '</tbody></table>';
		echo '<p class="submit">';
		submit_button( __( 'Save', 'hierarchy-guard' ), 'primary', 'submit', false );
		printf( ' <a class="button" href="%1$s">%2$s</a>', esc_url( add_query_arg( Redirects_Table::list_args(), Settings_Page::url( Settings_Page::TAB_REDIRECTS ) ) ), esc_html__( 'Cancel', 'hierarchy-guard' ) );
		printf( ' <span id="delete-link"><a class="delete" href="%1$s" data-hierarchy-guard-confirm="%2$s">%3$s</a></span>', esc_url( self::delete_url( (string) $record['id'] ) ), esc_attr( self::confirm_one( $old ) ), esc_html__( 'Delete', 'hierarchy-guard' ) );
		echo '</p>';
		echo '</form>';
		return true;
	}

	/**
	 * One code's radio button, with its words.
	 *
	 * @param int $choice The code it chooses, one of Overrides::CODES.
	 * @param int $code   The code chosen now.
	 * @return string HTML.
	 */
	private static function code_choice( int $choice, int $code ): string {
		$described = Overrides::CODE_AUTOMATIC === $choice ? ' aria-describedby="hierarchy-guard-code-automatic-description"' : '';
		$input     = sprintf( '<input type="radio" name="code" value="%1$d"%2$s %3$s>', $choice, $described, checked( $choice, $code, false ) );
		return match ( $choice ) {
			Overrides::CODE_AUTOMATIC => sprintf( '<label>%1$s %2$s</label><p class="description" id="hierarchy-guard-code-automatic-description">%3$s</p>', $input, esc_html_x( 'Automatic', 'redirect code', 'hierarchy-guard' ), esc_html__( 'Uses 301 (permanent), or 302 (temporary) while a restore from the Trash can still undo the move.', 'hierarchy-guard' ) ),
			Overrides::CODE_301       => sprintf( '<label>%1$s %2$s</label><br>', $input, esc_html__( '301 (permanent)', 'hierarchy-guard' ) ),
			Overrides::CODE_302       => sprintf( '<label>%1$s %2$s</label>', $input, esc_html__( '302 (temporary)', 'hierarchy-guard' ) ),
		};
	}

	/**
	 * Whether this load shows the Edit view: asked for, or a save refused.
	 *
	 * @return bool
	 */
	public function is_editing(): bool {
		return null !== $this->refused || self::ACTION_EDIT === self::action();
	}

	/**
	 * The record ID the request names, as one string.
	 *
	 * @return string
	 */
	private static function requested_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The caller checks the nonce for this ID before anything changes.
		return isset( $_REQUEST['redirect'] ) && is_string( $_REQUEST['redirect'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['redirect'] ) ) : '';
	}

	/**
	 * Saves an edit, behind its nonce; a refused one is kept for the form to
	 * print again.
	 *
	 * @param string $id Record ID.
	 * @return string|null The Redirects tab, or null to print the form again.
	 */
	private function save( string $id ): ?string {
		check_admin_referer( self::NONCE_SAVE . $id );
		$record = $this->records->find( $id );
		if ( null === $record ) {
			return $this->gone();
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle() checked the save's nonce.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A URL or a path, as typed; Records::save() trims it and reads it through Overrides::url(), and sanitize_text_field() would strip its percent-encoding.
		$url = isset( $_POST['target'] ) && is_string( $_POST['target'] ) ? wp_unslash( $_POST['target'] ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Overrides::code() keeps one of its codes, or the automatic one.
		$code = Overrides::code( isset( $_POST['code'] ) ? wp_unslash( $_POST['code'] ) : null );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = $this->records->save( $record, $url, $code );
		if ( is_wp_error( $result ) ) {
			add_settings_error( 'hierarchy_guard', $result->get_error_code(), esc_html( $result->get_error_message() ), 'error' );
			$this->refused = [
				'record'  => $record,
				'url'     => $url,
				'code'    => $code,
				'message' => (string) $result->get_error_message(),
				'invalid' => [ 'invalid' => true ] === $result->get_error_data(),
			];
			return null;
		}
		return $this->notice( esc_html__( 'Redirect updated.', 'hierarchy-guard' ), 'success' );
	}

	/**
	 * The action asked for: the top bulk selector's, or the bottom one's, or
	 * a link's, read in any case. Pressing Filter runs none, as in core's
	 * list tables, and nor does an action the tab doesn't have.
	 *
	 * @return string One of ACTIONS, or ''.
	 */
	private static function action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only, to run nothing.
		if ( ! empty( $_REQUEST['filter_action'] ) ) {
			return '';
		}
		foreach ( [ 'action', 'action2' ] as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The action's nonce is checked before it runs.
			$value = isset( $_REQUEST[ $key ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $key ] ) ) : '';
			if ( '' !== $value && '-1' !== $value ) {
				return in_array( $value, self::ACTIONS, true ) ? $value : '';
			}
		}
		return '';
	}

	/**
	 * Deletes one record.
	 *
	 * @param string $id Record ID.
	 * @return string The Redirects tab.
	 */
	private function delete_one( string $id ): string {
		$record = $this->records->find( $id );
		if ( null === $record ) {
			return $this->gone();
		}
		// Deleted since it was found, by another tab or another administrator.
		if ( ! $this->records->delete( $record ) ) {
			return $this->gone();
		}
		// Says what was deleted, not what is no longer served: another record may still serve the same old URL.
		/* translators: %s: the deleted redirect's old URL, such as /about/team/. */
		$deleted = sprintf( esc_html__( 'The redirect from %s was deleted.', 'hierarchy-guard' ), '<code>' . esc_html( $record['old'] ) . '</code>' );
		return $this->notice( $deleted, 'success' );
	}

	/**
	 * Deletes the records a bulk action names, at most a page of them.
	 *
	 * @param string[] $ids Record IDs.
	 * @return string The Redirects tab.
	 */
	private function delete_many( array $ids ): string {
		$count = 0;
		foreach ( $ids as $id ) {
			$record = $this->records->find( $id );
			if ( null !== $record && $this->records->delete( $record ) ) {
				++$count;
			}
		}
		if ( 0 === $count ) {
			return $this->gone( count( $ids ) );
		}
		/* translators: %s: number of redirects. */
		$deleted = sprintf( _n( '%s redirect deleted.', '%s redirects deleted.', $count, 'hierarchy-guard' ), number_format_i18n( $count ) );
		return $this->notice( esc_html( $deleted ), 'success' );
	}

	/**
	 * The notice for records that are no longer there.
	 *
	 * @param int $count How many the request named.
	 * @return string The Redirects tab.
	 */
	private function gone( int $count = 1 ): string {
		return $this->notice( esc_html( _n( 'This redirect no longer exists.', 'These redirects no longer exist.', $count, 'hierarchy-guard' ) ), 'error' );
	}

	/**
	 * Keeps a notice for the next page load, as options.php does, and gives
	 * the Redirects tab's URL that shows it.
	 *
	 * @param string $message Message, escaped HTML.
	 * @param string $type    success or error.
	 * @return string
	 */
	private function notice( string $message, string $type ): string {
		add_settings_error( 'hierarchy_guard', 'hierarchy_guard_redirects', $message, $type );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		return $this->tab_url( true );
	}

	/**
	 * The Redirects tab, keeping the search, filter and page the request had.
	 *
	 * @param bool $notice Whether the next load shows the notice kept for it.
	 * @return string
	 */
	private function tab_url( bool $notice ): string {
		$args = Redirects_Table::list_args() + ( $notice ? [ 'settings-updated' => 'true' ] : [] );
		return add_query_arg( $args, Settings_Page::url( Settings_Page::TAB_REDIRECTS ) );
	}
}
