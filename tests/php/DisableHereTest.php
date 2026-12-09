<?php
declare( strict_types=1 );

use AivisOS\Admin\Menu;
use AivisOS\Api\Client;
use AivisOS\Cache\AdapterFactory;
use AivisOS\Delivery\Language;
use AivisOS\Domain\ErrorCode;
use AivisOS\Domain\UrlKey;
use AivisOS\Plugin;
use AivisOS\Storage\Options;
use AivisOS\Storage\Repository;
use AivisOS\Sync\Synchronizer;
use PHPUnit\Framework\TestCase;

/**
 * "Disable here" on the Pages screen, as reported from a live site: the bulk
 * action died with "The link you followed has expired", and a page that was
 * disabled came back with the next sync.
 */
final class DisableHereTest extends TestCase {

	private const A = 'https://example.com/a/';
	private const H = [ 'x-aivis-api-version' => '1.11.0', 'x-aivis-min-client' => '1.0.0' ];

	private Options $o;

	protected function setUp(): void {
		WPStub::reset();
		Language::$force_provider = Language::CORE;
		WPStub::$locale = 'de_DE';
		WPStub::$options['aivis_os_token'] = 'aivis_' . str_repeat( 'x', 40 );
		$this->o = new Options();
		$this->o->set_business( 'biz_live', 'Example', 'https://example.com', [] );
		$this->o->set_chain_languages( [ 'chain_de' => 'de' ] );
		$_GET = $_REQUEST = [];
	}

	protected function tearDown(): void {
		$_GET = $_REQUEST = [];
	}

	private function sync(): Synchronizer {
		return new Synchronizer( new Client( $this->o ), new Repository(), $this->o, new AdapterFactory( $this->o ) );
	}

	private static function list( array $items ): array {
		return [ 'items' => $items, 'nextCursor' => null, 'hasMore' => false, 'total' => count( $items ) ];
	}

	private static function chain(): array {
		return [ 'id' => 'chain_de', 'name' => 'chain_de', 'state' => 'ready', 'currentStep' => 9, 'knowledgeGraphReady' => true, 'urlCount' => 1, 'languageCode' => 'de', 'urlLanguageCodes' => [ 'de' ], 'declaredLanguageCodes' => [ 'de' ] ];
	}

	/** An inventory row with a ready document that is newer than what is stored. */
	private static function row(): array {
		return [ 'id' => 'u1', 'url' => self::A, 'chainId' => 'chain_de', 'businessId' => 'biz_live', 'languageCode' => 'de', 'layer' => 'editorial', 'captureStatus' => 'processed', 'jsonLd' => [ 'ready' => true, 'stale' => false, 'generatedAt' => '2026-12-01T00:00:00Z', 'suppressedAt' => null ] ];
	}

	/** The stored row after an administrator chose "Disable here". */
	private static function disabled(): array {
		return [ 'id' => 7, 'url_key' => UrlKey::of( self::A ), 'source_url' => self::A, 'url_id' => 'u1', 'chain_id' => 'chain_de', 'business_id' => 'biz_live', 'active' => 0, 'retired_at' => '2026-12-08 15:00:00', 'suspended_at' => null, 'last_error_code' => 'AIVIS_ADMIN_DISABLED', 'source_generated_at' => '2026-09-01 00:00:00', 'source_stale' => 0, 'missing_complete_runs' => 0, 'content_hash' => str_repeat( 'a', 64 ), 'published_at' => '2026-09-01 00:00:00', 'pipeline' => 'v1', 'source_etag' => null ];
	}

	private static function paths(): array {
		return array_map( static fn( $l ) => str_replace( '/api/public/v1', '', (string) parse_url( $l[0], PHP_URL_PATH ) ), WPStub::$http_log );
	}

	/** True when a write put a document in, or switched a row on. */
	private static function switched_on(): bool {
		foreach ( $GLOBALS['wpdb']->writes as [ , $data ] ) {
			if ( isset( $data['json_ld'] ) || ( array_key_exists( 'active', $data ) && 1 === (int) $data['active'] ) || ( array_key_exists( 'retired_at', $data ) && null === $data['retired_at'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** True when a write changed the reason the row carries. */
	private static function reason_overwritten(): bool {
		foreach ( $GLOBALS['wpdb']->writes as [ , $data ] ) {
			if ( array_key_exists( 'last_error_code', $data ) && 'AIVIS_ADMIN_DISABLED' !== $data['last_error_code'] ) {
				return true;
			}
		}
		return false;
	}

	/* ── the bulk action's security token ─────────────────────────────── */

	public function test_the_bulk_form_does_not_share_a_field_name_with_the_list_tables_own_nonce(): void {
		// WP_List_Table prints <input name="_wpnonce"> (action bulk-pages) into the same
		// form, after ours. A browser sends both and PHP keeps the last one.
		self::assertNotSame( '_wpnonce', Menu::BULK_NONCE_FIELD );
		WPStub::$flags['strict_nonce'] = true;
		$field = Menu::bulk_nonce_field();
		self::assertStringContainsString( 'name="' . Menu::BULK_NONCE_FIELD . '"', $field );
		self::assertStringNotContainsString( 'name="_wpnonce"', $field );
		self::assertStringNotContainsString( '_wp_http_referer', $field, 'the list table already prints the referer field' );
	}

	public function test_a_bulk_request_as_a_browser_sends_it_is_accepted(): void {
		WPStub::$flags['strict_nonce'] = true;
		$key = UrlKey::of( self::A );
		// What arrives: the list table's nonce under _wpnonce, ours under its own name.
		$_GET = $_REQUEST = [ 'page' => Menu::SLUG_PAGES, 'state' => 'attention', '_wpnonce' => 'nonce:bulk-pages', Menu::BULK_NONCE_FIELD => 'nonce:' . Menu::BULK_NONCE_ACTION, 'aivis_bulk' => 'disable', 'url_key' => [ $key ] ];
		$to = ( new Menu( Plugin::instance() ) )->pages_bulk();
		self::assertIsString( $to );
		self::assertStringContainsString( 'aivis_msg=bulk_disabled', $to );
		self::assertStringContainsString( 'state=attention', $to, 'back to the view the admin was on' );
		$retired = array_filter( $GLOBALS['wpdb']->writes, static fn( array $w ): bool => 'AIVIS_ADMIN_DISABLED' === ( $w[1]['last_error_code'] ?? null ) && ! empty( $w[1]['retired_at'] ) );
		self::assertCount( 1, $retired );
	}

	public function test_a_bulk_request_without_the_forms_own_nonce_is_refused(): void {
		WPStub::$flags['strict_nonce'] = true;
		$_GET = $_REQUEST = [ 'page' => Menu::SLUG_PAGES, '_wpnonce' => 'nonce:bulk-pages', 'aivis_bulk' => 'disable', 'url_key' => [ UrlKey::of( self::A ) ] ];
		try {
			( new Menu( Plugin::instance() ) )->pages_bulk();
			self::fail( 'a request without the form\'s nonce must not act' );
		} catch ( RuntimeException $e ) {
			self::assertSame( [], $GLOBALS['wpdb']->writes );
		}
	}

	public function test_a_page_load_without_a_bulk_action_is_not_a_bulk_request(): void {
		WPStub::$flags['strict_nonce'] = true;
		$_GET = $_REQUEST = [ 'page' => Menu::SLUG_PAGES, 's' => 'kontakt', 'aivis_bulk' => '' ];
		self::assertNull( ( new Menu( Plugin::instance() ) )->pages_bulk(), 'searching and filtering need no nonce' );
	}

	/* ── a disabled page stays disabled ───────────────────────────────── */

	public function test_the_sync_does_not_fetch_a_page_an_administrator_disabled(): void {
		$GLOBALS['wpdb']->rows = [ self::disabled() ];
		WPStub::queue( 200, self::list( [ self::chain() ] ), self::H );
		WPStub::queue( 200, self::list( [ self::row() ] ), self::H );
		$r = $this->sync()->run();
		self::assertTrue( $r['ok'], json_encode( $r ) );
		self::assertSame( 0, $r['fetched'], 'a newer document in Aivis-OS is not a reason to undo the admin\'s choice' );
		self::assertCount( 2, self::paths() );
		self::assertFalse( self::switched_on() );
		self::assertFalse( self::reason_overwritten() );
	}

	public function test_the_universal_pipeline_does_not_ask_for_a_disabled_page_either(): void {
		$this->o->set_pipeline( 'v2' );
		$GLOBALS['wpdb']->rows = [ self::disabled() ];
		WPStub::queue( 200, self::list( [ self::chain() ] ), self::H );
		WPStub::queue( 200, self::list( [ self::row() ] ), self::H );
		$r = $this->sync()->run();
		self::assertSame( 0, $r['fetched'] );
		self::assertCount( 2, self::paths() );
		self::assertFalse( self::switched_on() );
		self::assertFalse( self::reason_overwritten() );
	}

	public function test_refresh_now_on_a_disabled_page_changes_nothing(): void {
		$GLOBALS['wpdb']->rows = [ self::disabled() ];
		$out = $this->sync()->refresh_url( self::A );
		self::assertSame( 'disabled', $out['action'] ?? null, json_encode( $out ) );
		self::assertSame( [], self::paths(), 'Aivis-OS is not even asked: Restore is how a disabled page comes back' );
		self::assertSame( [], $GLOBALS['wpdb']->writes );
	}

	public function test_the_cleanup_never_forgets_a_disable(): void {
		( new Repository() )->delete_retired_before( 30 );
		$sql = (string) end( $GLOBALS['wpdb']->queries );
		self::assertStringContainsString( 'DELETE', $sql );
		self::assertStringContainsString( "last_error_code <> 'AIVIS_ADMIN_DISABLED'", $sql, 'rows retired because Aivis-OS dropped them go after 30 days; a row the admin disabled stays' );
		self::assertSame( 'AIVIS_ADMIN_DISABLED', ErrorCode::ADMIN_DISABLED );
	}

	public function test_disabling_or_restoring_one_page_purges_it_as_the_bulk_action_does(): void {
		$menu = new Menu( Plugin::instance() );
		$key  = UrlKey::of( self::A );
		foreach ( [ 'disable_url' => 'AIVIS_ADMIN_DISABLED', 'restore_url' => null ] as $do => $reason ) {
			$GLOBALS['wpdb']->rows   = [ [ 'source_url' => self::A ] ];
			$GLOBALS['wpdb']->writes = [];
			$this->o->patch_sync_state( [ 'last_purge' => null ] );
			self::assertSame( 'updated', $menu->toggle_page( $do, $key ) );
			$data = $GLOBALS['wpdb']->writes[0][1] ?? [];
			self::assertSame( $reason, $data['last_error_code'] ?? null, $do );
			self::assertSame( 1, $this->o->sync_state()['last_purge']['count'] ?? 0, $do . ': before 1.2.0 the row link changed the row and left the cached page as it was' );
		}
		$GLOBALS['wpdb']->writes = [];
		self::assertSame( 'nothing_selected', $menu->toggle_page( 'disable_url', "x' OR 1=1" ), 'not a url key' );
		self::assertSame( [], $GLOBALS['wpdb']->writes );
	}

	public function test_restore_is_what_brings_a_disabled_page_back(): void {
		self::assertTrue( Repository::admin_disabled( self::disabled() ) );
		self::assertFalse( Repository::admin_disabled( [ 'retired_at' => '2026-12-08 15:00:00', 'last_error_code' => 'AIVIS_RETRACTED' ] ), 'retired by Aivis-OS, not by the admin' );
		self::assertFalse( Repository::admin_disabled( [ 'retired_at' => null, 'last_error_code' => 'AIVIS_ADMIN_DISABLED' ] ), 'restored rows carry no retirement' );
		self::assertFalse( Repository::admin_disabled( null ) );
	}
}
