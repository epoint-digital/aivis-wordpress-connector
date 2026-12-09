<?php
declare( strict_types=1 );

use AivisOS\Admin\PagesQuery;
use AivisOS\Admin\StatusPage;
use AivisOS\Cache\AdapterFactory;
use AivisOS\Cli\Commands;
use AivisOS\Delivery\Language;
use AivisOS\Delivery\ObjectResolver;
use AivisOS\Plugin;
use AivisOS\Rest\StatusDocument;
use AivisOS\Storage\Options;
use AivisOS\Storage\Repository;
use AivisOS\Sync\Verifier;
use PHPUnit\Framework\TestCase;

/**
 * §11b — pages that no longer exist on this site. Aivis-OS goes on listing a
 * page that was deleted or unpublished on the website; only the site knows.
 * The connector establishes that fact, shows it and makes it readable for
 * Aivis-OS, and does nothing else. TG-01 to TG-17 of the specification.
 */
final class GonePagesTest extends TestCase {

	private const HOME    = 'https://example.com/';
	private const HELLO   = 'https://example.com/hello/';
	private const PRESS   = 'https://example.com/press-release';
	private const OLD     = 'https://example.com/old-campaign/';
	private const OLDER   = 'https://example.com/older-campaign/';
	private const OLDEST  = 'https://example.com/oldest-campaign/';

	private Options $o;

	protected function setUp(): void {
		WPStub::reset();
		Language::$force_provider = Language::CORE;
		$this->o = new Options();
		$this->o->set_business( 'biz_live', 'Example', 'https://example.com', [] );
		WP_CLI::reset();
	}

	private function verifier(): Verifier {
		return new Verifier( new Repository(), $this->o );
	}

	/** A stored row as the presence check reads it. */
	private static function row( int $id, string $url, ?string $type = null, ?string $object_id = null ): array {
		return [ 'id' => $id, 'url_key' => 'k' . $id, 'source_url' => $url, 'object_type' => $type, 'object_id' => $object_id ];
	}

	/** @return list<string> "METHOD url" of every loopback request, in order. */
	private static function asked(): array {
		return array_map( static fn( array $l ): string => ( $l[1]['_method'] ?? 'GET' ) . ' ' . $l[0], WPStub::$http_log );
	}

	/** @return array<string,array<string,mixed>> */
	private function gone(): array {
		return $this->o->gone_pages();
	}

	/* ── G-03: the site's own data ────────────────────────────────────── */

	/** TG-01 */
	public function test_a_page_whose_recorded_object_was_deleted_is_gone_and_nothing_is_done_about_it(): void {
		$GLOBALS['wpdb']->rows = [ self::row( 1, self::PRESS, 'post', '9' ) ];
		$r = $this->verifier()->check_presence();
		self::assertSame( 1, $r['checked'] );
		self::assertSame( 1, $r['gone'] );
		self::assertSame( [ 'k1' ], array_keys( $this->gone() ) );
		self::assertSame( self::PRESS, $this->gone()['k1']['url'] );
		self::assertSame( 'deleted', $this->gone()['k1']['reason'] );
		self::assertEqualsWithDelta( time(), $this->gone()['k1']['since'], 5 );
		self::assertSame( [], $GLOBALS['wpdb']->writes, 'G-01: reported, never acted on — no row is retired, deleted or deactivated' );
		self::assertSame( [], self::asked(), 'object evidence costs no request' );
		self::assertSame( 'not_needed', $r['http'] );
	}

	/** TG-02 */
	public function test_a_page_in_the_trash_or_back_in_draft_is_gone_as_unpublished(): void {
		WPStub::$objects['posts']  = [ 9 => 'https://example.com/press-release__trashed/', 10 => 'https://example.com/?page_id=10' ];
		WPStub::$objects['status'] = [ 9 => 'trash', 10 => 'draft' ];
		$GLOBALS['wpdb']->rows     = [ self::row( 1, self::PRESS, 'post', '9' ), self::row( 2, self::OLD, 'post', '10' ) ];
		$this->verifier()->check_presence();
		$reasons = array_map( static fn( array $g ): string => $g['reason'], $this->gone() );
		ksort( $reasons );
		self::assertSame( [ 'k1' => 'unpublished', 'k2' => 'unpublished' ], $reasons );
		self::assertSame( 'deleted', ObjectResolver::presence( 'post', '99' ) );
		self::assertSame( 'unpublished', ObjectResolver::presence( 'post', '9' ) );
	}

	/** TG-03 */
	public function test_an_address_that_another_published_page_took_over_is_not_gone(): void {
		WPStub::$objects['posts'] = [ 12 => self::PRESS ];
		WPStub::$post_ids         = [ self::PRESS => 12 ];
		$GLOBALS['wpdb']->rows    = [ self::row( 1, self::PRESS, 'post', '9' ) ];
		$r = $this->verifier()->check_presence();
		self::assertSame( 0, $r['gone'], 'the recorded page was deleted, but the address leads to a published page again' );
		self::assertSame( [], $this->gone() );
	}

	public function test_an_address_that_resolves_to_an_unpublished_page_is_not_thereby_present(): void {
		// url_to_postid() answers ?p=12 style addresses without looking at the status.
		WPStub::$objects['posts']  = [ 12 => self::PRESS ];
		WPStub::$objects['status'] = [ 12 => 'draft' ];
		WPStub::$post_ids          = [ self::PRESS => 12 ];
		$GLOBALS['wpdb']->rows     = [ self::row( 1, self::PRESS, 'post', '9' ) ];
		$this->verifier()->check_presence();
		self::assertSame( 'deleted', $this->gone()['k1']['reason'] ?? null );
	}

	/** TG-04 */
	public function test_a_row_without_a_recorded_object_whose_address_resolves_now_is_present_without_a_request(): void {
		WPStub::$objects['posts'] = [ 12 => self::HELLO ];
		WPStub::$post_ids         = [ self::HELLO => 12 ];
		$GLOBALS['wpdb']->rows    = [ self::row( 1, self::HELLO ) ];
		$r = $this->verifier()->check_presence();
		self::assertSame( 0, $r['gone'] );
		self::assertSame( [], self::asked() );
	}

	public function test_terms_and_archives_are_judged_by_whether_they_still_exist(): void {
		WPStub::$objects['archives'] = [ 'product' => 'https://example.com/products/' ];
		WPStub::$objects['terms']    = [ 3 => [ 'category', 'news', 'https://example.com/category/news/' ] ];
		self::assertSame( 'present', ObjectResolver::presence( 'term', '3' ) );
		self::assertSame( 'deleted', ObjectResolver::presence( 'term', '4' ) );
		self::assertSame( 'present', ObjectResolver::presence( 'archive', 'product' ) );
		self::assertSame( 'deleted', ObjectResolver::presence( 'archive', 'event' ), 'the post type is gone, or no longer has an archive' );
		self::assertSame( 'deleted', ObjectResolver::presence( 'archive', 'post' ), 'registered, but without an archive' );
	}

	/* ── G-04, G-05: the site's own answer ────────────────────────────── */

	/** The usual setting: one page the site knows is published, one address it cannot attribute. */
	private function one_known_one_unsettled(): void {
		WPStub::$objects['posts'] = [ 7 => self::HELLO ];
		$GLOBALS['wpdb']->rows    = [ self::row( 1, self::HELLO, 'post', '7' ), self::row( 2, self::OLD ) ];
	}

	/** TG-05 */
	public function test_an_unattributable_address_is_gone_when_the_site_answers_not_found_twice_and_the_control_answers(): void {
		$this->one_known_one_unsettled();
		WPStub::$site_answers = [ 'HEAD ' . self::HELLO => 200, 'HEAD ' . self::OLD => 404, 'GET ' . self::OLD => 404 ];
		$r = $this->verifier()->check_presence();
		self::assertSame( [ 'HEAD ' . self::HELLO, 'HEAD ' . self::OLD, 'GET ' . self::OLD ], self::asked(), 'control first, then HEAD, then GET to confirm' );
		self::assertSame( 'not_found', $this->gone()['k2']['reason'] ?? null );
		self::assertSame( 404, $this->gone()['k2']['http'] );
		self::assertSame( 'ok', $r['http'] );
		self::assertSame( 1, $r['asked'] );
		self::assertSame( 2, WPStub::$http_log[1][1]['redirection'], 'a HEAD follows at most two redirects' );
		self::assertSame( [], $GLOBALS['wpdb']->writes );
	}

	public function test_410_counts_like_404(): void {
		$this->one_known_one_unsettled();
		WPStub::$site_answers = [ 'HEAD ' . self::HELLO => 200, 'HEAD ' . self::OLD => 410, 'GET ' . self::OLD => 410 ];
		$this->verifier()->check_presence();
		self::assertSame( 410, $this->gone()['k2']['http'] ?? null );
	}

	/** TG-06 */
	public function test_a_head_that_says_not_found_and_a_get_that_says_ok_is_not_gone(): void {
		$this->one_known_one_unsettled();
		WPStub::$site_answers = [ 'HEAD ' . self::HELLO => 200, 'HEAD ' . self::OLD => 404, 'GET ' . self::OLD => 200 ];
		$r = $this->verifier()->check_presence();
		self::assertSame( 0, $r['gone'], 'some stacks answer HEAD differently; both requests must agree' );
	}

	/** TG-07 */
	public function test_when_the_control_does_not_answer_200_nothing_is_asked_and_earlier_verdicts_stay(): void {
		foreach ( [ 404, 500, 'error' ] as $control ) {
			WPStub::reset();
			$this->o = new Options();
			$this->o->set_business( 'biz_live', 'Example', 'https://example.com', [] );
			$this->one_known_one_unsettled();
			$this->o->patch_sync_state( [ 'gone' => [ 'k2' => [ 'url' => self::OLD, 'reason' => 'not_found', 'since' => 1000, 'http' => 404 ] ] ] );
			WPStub::$site_answers = [ 'HEAD ' . self::HELLO => $control, 'HEAD ' . self::OLD => 404, 'GET ' . self::OLD => 404 ];
			$r = $this->verifier()->check_presence();
			self::assertSame( [ 'HEAD ' . self::HELLO ], self::asked(), "control {$control}: a site that answers not-found for everything must not be reported as a site without pages" );
			self::assertSame( 'unavailable', $r['http'] );
			self::assertSame( 1000, $this->gone()['k2']['since'] ?? null, 'what an earlier check established is not forgotten' );
			$note = $this->o->sync_state()['gone_control'];
			self::assertSame( self::HELLO, $note['url'] );
			self::assertSame( 'error' === $control ? 'no answer: loopback blocked' : 'HTTP ' . $control, $note['answer'], 'why nothing was asked is on record' );
		}
	}

	public function test_without_a_known_page_the_home_page_is_the_control(): void {
		$GLOBALS['wpdb']->rows = [ self::row( 2, self::OLD ) ];
		WPStub::$site_answers  = [ 'HEAD ' . self::HOME => 200, 'HEAD ' . self::OLD => 404, 'GET ' . self::OLD => 404 ];
		$this->verifier()->check_presence();
		self::assertSame( 'HEAD ' . self::HOME, self::asked()[0] );
		self::assertSame( 'not_found', $this->gone()['k2']['reason'] ?? null );
	}

	/** TG-18 */
	public function test_the_site_asks_only_itself_an_address_on_another_host_is_never_requested(): void {
		// A staging copy bound to the live business: every listed address is on the live host.
		$elsewhere = 'https://live.example.org/old-campaign/';
		WPStub::$objects['posts'] = [ 7 => 'https://live.example.org/hello/' ];
		$GLOBALS['wpdb']->rows    = [ self::row( 1, 'https://live.example.org/hello/', 'post', '7' ), self::row( 2, $elsewhere ), self::row( 3, self::OLD ) ];
		WPStub::$site_answers     = [ 'HEAD ' . self::HOME => 200, 'HEAD ' . self::OLD => 404, 'GET ' . self::OLD => 404 ];
		$r = $this->verifier()->check_presence();
		self::assertSame( [ 'HEAD ' . self::HOME, 'HEAD ' . self::OLD, 'GET ' . self::OLD ], self::asked(), 'neither the control nor a question goes to another host' );
		self::assertSame( [ 'k3' ], array_keys( $this->gone() ), 'what the site cannot ask itself, it does not judge' );
		self::assertSame( 3, $r['checked'] );

		// What an earlier check established about such an address stays: it was not asked (G-04).
		$this->o->patch_sync_state( [ 'gone' => [ 'k2' => [ 'url' => $elsewhere, 'reason' => 'not_found', 'since' => 1000, 'http' => 404 ] ] ] );
		WPStub::$http_log = [];
		$this->verifier()->check_presence();
		self::assertSame( 1000, $this->gone()['k2']['since'] ?? null );
		self::assertNotContains( 'HEAD ' . $elsewhere, self::asked() );

		self::assertTrue( Verifier::on_this_site( 'http://www.example.com/a' ), 'scheme and a leading www. do not make another site' );
		self::assertFalse( Verifier::on_this_site( 'https://example.com.evil.test/a' ) );
		self::assertFalse( Verifier::on_this_site( 'not a url' ) );
	}

	public function test_the_recorded_object_still_speaks_for_an_address_on_another_host(): void {
		// The domain changed and Aivis-OS still lists the old one: a deleted page is still a deleted page.
		$GLOBALS['wpdb']->rows = [ self::row( 1, 'https://old-domain.example.org/press-release/', 'post', '9' ) ];
		$this->verifier()->check_presence();
		self::assertSame( 'deleted', $this->gone()['k1']['reason'] ?? null );
		self::assertSame( [], self::asked() );
	}

	/** TG-08 */
	public function test_an_answer_that_is_not_evidence_leaves_the_verdict_as_it_was(): void {
		foreach ( [ 500, 403, 301, 'error' ] as $answer ) {
			// Nothing known before: nothing is claimed.
			WPStub::reset();
			$this->o = new Options();
			$this->o->set_business( 'biz_live', 'Example', 'https://example.com', [] );
			$this->one_known_one_unsettled();
			WPStub::$site_answers = [ 'HEAD ' . self::HELLO => 200, 'HEAD ' . self::OLD => $answer ];
			self::assertSame( 0, $this->verifier()->check_presence()['gone'], "answer {$answer}" );

			// Known as gone before: it stays gone, since the same day.
			$this->o->patch_sync_state( [ 'gone' => [ 'k2' => [ 'url' => self::OLD, 'reason' => 'not_found', 'since' => 1000, 'http' => 404 ] ] ] );
			$this->verifier()->check_presence();
			self::assertSame( 1000, $this->gone()['k2']['since'] ?? null, "answer {$answer}" );
		}
	}

	public function test_a_page_that_answers_again_leaves_the_list(): void {
		$this->one_known_one_unsettled();
		$this->o->patch_sync_state( [ 'gone' => [ 'k2' => [ 'url' => self::OLD, 'reason' => 'not_found', 'since' => 1000, 'http' => 404 ] ] ] );
		WPStub::$site_answers = [ 'HEAD ' . self::HELLO => 200, 'HEAD ' . self::OLD => 200 ];
		$this->verifier()->check_presence();
		self::assertSame( [], $this->gone() );
	}

	/** TG-09 */
	public function test_the_budget_is_kept_and_the_next_check_goes_on_where_this_one_stopped(): void {
		$GLOBALS['wpdb']->rows = [ self::row( 1, self::OLD ), self::row( 2, self::OLDER ), self::row( 3, self::OLDEST ) ];
		WPStub::$site_answers  = [ 'HEAD ' . self::HOME => 200, 'HEAD ' . self::OLD => 200, 'HEAD ' . self::OLDER => 200, 'HEAD ' . self::OLDEST => 404, 'GET ' . self::OLDEST => 404 ];
		$r = $this->verifier()->check_presence( 2 );
		self::assertSame( 2, $r['asked'] );
		self::assertSame( [ 'HEAD ' . self::HOME, 'HEAD ' . self::OLD, 'HEAD ' . self::OLDER ], self::asked() );
		self::assertSame( [], $this->gone() );

		WPStub::$http_log = [];
		$this->verifier()->check_presence( 2 );
		self::assertSame( [ 'HEAD ' . self::HOME, 'HEAD ' . self::OLDEST, 'GET ' . self::OLDEST, 'HEAD ' . self::OLD ], self::asked(), 'the third address comes first, then the round starts again' );
		self::assertSame( [ 'k3' ], array_keys( $this->gone() ) );

		WPStub::$http_log = [];
		$this->verifier()->check_presence( 0 );
		self::assertSame( [], self::asked(), 'a budget of zero asks nothing, not even the control' );
		self::assertSame( [ 'k3' ], array_keys( $this->gone() ), 'and forgets nothing' );
	}

	/* ── G-07: first seen, and forgotten at once ──────────────────────── */

	/** TG-10 */
	public function test_the_first_seen_time_is_kept_and_a_page_that_is_back_leaves_the_list(): void {
		$GLOBALS['wpdb']->rows = [ self::row( 1, self::PRESS, 'post', '9' ) ];
		$this->o->patch_sync_state( [ 'gone' => [ 'k1' => [ 'url' => self::PRESS, 'reason' => 'deleted', 'since' => 1000 ] ] ] );
		$this->verifier()->check_presence();
		self::assertSame( 1000, $this->gone()['k1']['since'] );

		WPStub::$objects['posts'] = [ 9 => self::PRESS ]; // restored
		$r = $this->verifier()->check_presence();
		self::assertSame( 0, $r['gone'] );
		self::assertSame( [], $this->gone() );
		self::assertGreaterThan( 0, (int) $this->o->sync_state()['gone_checked_at'] );
		self::assertSame( 1, (int) $this->o->sync_state()['gone_checked'] );
	}

	/** TG-11 */
	public function test_a_new_entry_is_recorded_once(): void {
		$GLOBALS['wpdb']->rows = [ self::row( 1, self::PRESS, 'post', '9' ) ];
		$this->verifier()->check_presence();
		$codes = array_count_values( array_column( $this->o->diagnostics(), 'code' ) );
		self::assertSame( 1, $codes['AIVIS_URL_GONE'] ?? 0 );
		$this->verifier()->check_presence();
		$codes = array_count_values( array_column( $this->o->diagnostics(), 'code' ) );
		self::assertSame( 1, $codes['AIVIS_URL_GONE'] ?? 0, 'a page that stays gone is not news' );
	}

	/* ── G-02: which rows are checked ─────────────────────────────────── */

	/** TG-12 */
	public function test_the_rows_checked_are_the_bound_business_listed_pages_including_those_disabled_here(): void {
		( new Repository() )->rows_for_presence( 'biz_live', 2000 );
		$sql = (string) end( $GLOBALS['wpdb']->queries );
		self::assertStringContainsString( "business_id = 'biz_live'", $sql );
		self::assertStringContainsString( "retired_at IS NULL OR last_error_code = 'AIVIS_ADMIN_DISABLED'", $sql, 'a row Aivis-OS dropped is not a listed page; a row disabled here still is' );
		self::assertStringContainsString( 'ORDER BY id ASC LIMIT 2000', $sql );
	}

	/** TG-13 */
	public function test_without_a_bound_business_nothing_is_checked_and_the_list_is_emptied(): void {
		$this->o->patch_sync_state( [ 'gone' => [ 'k1' => [ 'url' => self::PRESS, 'reason' => 'deleted', 'since' => 1000 ] ] ] );
		$this->o->clear_business();
		$GLOBALS['wpdb']->rows    = [ self::row( 1, self::PRESS, 'post', '9' ) ];
		$GLOBALS['wpdb']->queries = [];
		$r = $this->verifier()->check_presence();
		self::assertSame( 0, $r['checked'] );
		self::assertSame( [], $this->gone() );
		self::assertSame( [], $GLOBALS['wpdb']->queries );
	}

	/* ── G-08: gone is not moved ──────────────────────────────────────── */

	/** TG-14 */
	public function test_a_trashed_page_is_not_reported_as_moved_to_its_trashed_address(): void {
		WPStub::$objects['posts']  = [ 7 => 'https://example.com/hello__trashed/', 8 => 'https://example.com/new-address/' ];
		WPStub::$objects['status'] = [ 7 => 'trash' ];
		$GLOBALS['wpdb']->rows     = [ self::row( 1, self::HELLO, 'post', '7' ), self::row( 2, self::OLD, 'post', '8' ) ];
		$r = $this->verifier()->check_moved();
		self::assertSame( 1, $r['moved'] );
		self::assertSame( [ 'k2' ], array_keys( (array) $this->o->sync_state()['moved'] ), 'the page that really has a new address is still reported' );
	}

	/* ── G-09: where it shows ─────────────────────────────────────────── */

	/** TG-15 */
	public function test_the_pages_query_has_a_gone_view_and_needs_attention_leaves_gone_pages_out(): void {
		$base = [ 'language' => '', 'chain' => '', 'search' => '' ];
		self::assertContains( 'gone', PagesQuery::STATES );
		self::assertSame( 'No longer on this site', PagesQuery::label( 'gone' ) );

		$g = PagesQuery::where( $base + [ 'state' => 'gone' ], [], [], [ 'g1', 'g2' ] );
		self::assertSame( 'url_key IN (%s,%s)', $g['sql'] );
		self::assertSame( [ 'g1', 'g2' ], $g['args'] );
		self::assertSame( 'url_key IN (1=0)', PagesQuery::where( $base + [ 'state' => 'gone' ] )['sql'], 'no gone pages: matches nothing, never everything' );

		$a = PagesQuery::where( $base + [ 'state' => 'attention' ], [ 'm1' ], [ 'https://example.com/x/' ], [ 'g1', 'g2' ] );
		self::assertStringEndsWith( ') AND url_key NOT IN (%s,%s)', $a['sql'] );
		self::assertSame( [ 'm1', 'https://example.com/x/', 'g1', 'g2' ], $a['args'], 'the arguments follow the placeholders' );
		self::assertStringNotContainsString( 'NOT IN', PagesQuery::where( $base + [ 'state' => 'attention' ], [ 'm1' ] )['sql'] );
		self::assertStringNotContainsString( 'NOT IN', PagesQuery::where( $base + [ 'state' => 'holding' ], [], [], [ 'g1' ] )['sql'], 'the other views show a gone page with its note' );
	}

	public function test_the_status_screen_has_a_box_for_gone_pages_and_says_what_it_means(): void {
		ob_start();
		( new StatusPage( Plugin::instance() ) )->render();
		self::assertStringNotContainsString( 'state=gone', (string) ob_get_clean(), 'no box while nothing is gone' );

		$this->o->patch_sync_state( [ 'gone' => [ 'k1' => [ 'url' => self::PRESS, 'reason' => 'deleted', 'since' => 1000 ] ], 'gone_checked_at' => time() ] );
		ob_start();
		( new StatusPage( Plugin::instance() ) )->render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'No longer on this site', $html );
		self::assertStringContainsString( 'state=gone', $html );
		self::assertStringContainsString( 'Nothing is changed here because of it', $html );
	}

	public function test_the_command_line_shows_the_list_and_runs_the_check_on_demand(): void {
		$c = new Commands( Plugin::instance() );
		$c->gone( [], [] );
		self::assertStringContainsString( 'wp aivis gone --check', WP_CLI::messages( 'warning' )[0] ?? '', 'never checked: say so instead of "nothing is gone"' );

		$GLOBALS['wpdb']->rows = [ self::row( 1, self::PRESS, 'post', '9' ) ];
		WP_CLI::reset();
		$c->gone( [], [ 'check' => true ] );
		self::assertStringContainsString( '1 pages checked', WP_CLI::messages( 'log' )[0] ?? '' );
		[ $format, $items, $fields ] = WP_CLI::$tables[0];
		self::assertSame( 'table', $format );
		self::assertSame( [ 'url', 'reason', 'since' ], $fields );
		self::assertSame( self::PRESS, $items[0]['url'] );
		self::assertSame( 'deleted', $items[0]['reason'] );

		WPStub::$objects['posts'] = [ 9 => self::PRESS ];
		WP_CLI::reset();
		$c->gone( [], [ 'check' => true ] );
		self::assertSame( 'Every page Aivis-OS lists is still on this site.', WP_CLI::messages( 'success' )[0] ?? '' );
		self::assertSame( [], WP_CLI::$tables );

		$GLOBALS['wpdb']->rows = [ self::row( 2, self::OLD ) ];
		WPStub::$site_answers  = [ 'HEAD ' . self::HOME => 503 ];
		WP_CLI::reset();
		$c->gone( [], [ 'check' => true ] );
		self::assertStringContainsString( self::HOME . ': HTTP 503', WP_CLI::messages( 'warning' )[0] ?? '', 'the command says what the site answered itself' );
		$GLOBALS['wpdb']->rows = [];
		WPStub::$site_answers  = [];

		WP_CLI::reset();
		$c->gone( [], [ 'format' => 'json' ] );
		self::assertSame( [ 'json', [], [ 'url', 'reason', 'since' ] ], WP_CLI::$tables[0], 'a script gets an empty list, not a sentence' );
	}

	public function test_a_manual_sync_asks_fewer_addresses_than_the_daily_check(): void {
		self::assertSame( 20, Verifier::PRESENCE_PROBES );
		self::assertSame( 5, Verifier::PRESENCE_PROBES_MANUAL );
		self::assertSame( 2000, Verifier::PRESENCE_LIMIT );
		self::assertSame( 20, Verifier::PRESENCE_BUDGET_S );
		self::assertSame( 200, StatusDocument::GONE_MAX );
	}

	/* ── G-10: readable for Aivis-OS ──────────────────────────────────── */

	/** TG-16 */
	public function test_the_status_document_lists_gone_pages_longest_gone_first_and_per_page(): void {
		$this->o->patch_sync_state(
			[
				'gone'            => [
					'k3' => [ 'url' => self::OLDEST, 'reason' => 'not_found', 'since' => 3000, 'http' => 404 ],
					'k1' => [ 'url' => self::PRESS, 'reason' => 'deleted', 'since' => 1000 ],
					'k2' => [ 'url' => self::OLD, 'reason' => 'unpublished', 'since' => 2000 ],
				],
				'gone_checked_at' => 5000,
			]
		);
		$full = [ 'url_id' => 'u', 'chain_id' => 'c', 'language_code' => 'de', 'content_hash' => str_repeat( 'a', 64 ), 'source_generated_at' => null, 'source_stale' => 0, 'active' => 1, 'suspended_at' => null, 'retired_at' => null, 'last_error_code' => null, 'last_synced_at' => null, 'published_at' => null, 'verified_at' => null, 'verified_hash' => null ];
		$GLOBALS['wpdb']->rows = [ self::row( 1, self::PRESS, 'post', '9' ) + $full, self::row( 7, self::HELLO, 'post', '7' ) + $full ];
		$doc      = new StatusDocument( $this->o, new Repository(), new AdapterFactory( $this->o ) );
		$delivery = $doc->build()['delivery'];
		self::assertSame(
			[
				[ 'url' => self::PRESS, 'reason' => 'deleted', 'since' => gmdate( 'c', 1000 ) ],
				[ 'url' => self::OLD, 'reason' => 'unpublished', 'since' => gmdate( 'c', 2000 ) ],
				[ 'url' => self::OLDEST, 'reason' => 'not_found', 'since' => gmdate( 'c', 3000 ) ],
			],
			$delivery['gone']
		);
		self::assertSame( 3, $delivery['goneCount'] );
		self::assertSame( gmdate( 'c', 5000 ), $delivery['goneCheckedAt'] );
		self::assertArrayHasKey( 'moved', $delivery, 'additions only' );

		$items = $doc->urls()['items'];
		self::assertSame( 'deleted', $items[0]['goneReason'] );
		self::assertSame( gmdate( 'c', 1000 ), $items[0]['goneSince'] );
		self::assertNull( $items[1]['goneReason'], 'a page that is there' );
		self::assertNull( $items[1]['goneSince'] );
		self::assertSame( 1, StatusDocument::SCHEMA, 'additions do not bump the schema' );
	}

	public function test_the_document_lists_at_most_200_gone_pages_and_counts_all(): void {
		$gone = [];
		for ( $i = 1; $i <= 205; $i++ ) {
			$gone[ 'k' . $i ] = [ 'url' => 'https://example.com/p' . $i, 'reason' => 'deleted', 'since' => 10000 - $i ];
		}
		$this->o->patch_sync_state( [ 'gone' => $gone ] );
		$delivery = ( new StatusDocument( $this->o, new Repository(), new AdapterFactory( $this->o ) ) )->build()['delivery'];
		self::assertCount( 200, $delivery['gone'] );
		self::assertSame( 205, $delivery['goneCount'] );
		self::assertSame( 'https://example.com/p205', $delivery['gone'][0]['url'], 'the one gone longest leads' );
		self::assertNull( $delivery['goneCheckedAt'], 'never checked: an empty list would say nothing' );
	}

	/* ── G-11: the recorded object is kept ────────────────────────────── */

	/** TG-17 */
	public function test_storing_a_document_keeps_the_recorded_object_when_the_address_resolves_to_nothing(): void {
		$fields = [ 'url_key' => 'k1', 'source_url' => self::PRESS, 'url_id' => 'u1', 'chain_id' => 'c1', 'business_id' => 'biz_live', 'language_code' => 'de', 'source_generated_at' => '2026-12-01 00:00:00', 'source_stale' => false, 'local_post_id' => null, 'sync_id' => 's1' ];
		$prev   = [ 'id' => 1, 'url_key' => 'k1', 'content_hash' => 'x', 'active' => 1, 'retired_at' => null, 'suspended_at' => null, 'published_at' => '2026-09-01 00:00:00', 'object_type' => 'post', 'object_id' => '9' ];

		$GLOBALS['wpdb']->rows = [ $prev ];
		( new Repository() )->upsert_artifact( $fields + [ 'object_type' => null, 'object_id' => null ], '{"a":1}' );
		$data = $GLOBALS['wpdb']->writes[0][1];
		self::assertSame( [ 'post', '9' ], [ $data['object_type'], $data['object_id'] ], 'the evidence that the page was deleted is not thrown away' );

		$GLOBALS['wpdb']->writes = [];
		( new Repository() )->upsert_artifact( $fields + [ 'object_type' => 'post', 'object_id' => '12' ], '{"a":1}' );
		$data = $GLOBALS['wpdb']->writes[0][1];
		self::assertSame( [ 'post', '12' ], [ $data['object_type'], $data['object_id'] ], 'another object at the address is recorded' );

		$GLOBALS['wpdb']->rows   = [];
		$GLOBALS['wpdb']->writes = [];
		( new Repository() )->upsert_artifact( $fields + [ 'object_type' => null, 'object_id' => null ], '{"a":1}' );
		$data = $GLOBALS['wpdb']->writes[0][1];
		self::assertSame( [ null, null ], [ $data['object_type'], $data['object_id'] ], 'a new row for an address that never resolved' );
	}
}
