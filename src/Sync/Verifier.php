<?php
/**
 * Live verification (§11): fetch a sample page over loopback and confirm the
 * marker and the expected hash are present. The one remaining
 * "verify at build": loopback is blocked on some hosts, so a failure to
 * connect is reported as "could not verify", never as "not live".
 *
 * @package AivisOS
 */

declare( strict_types=1 );

namespace AivisOS\Sync;

use AivisOS\Delivery\Conflicts;
use AivisOS\Delivery\Markup;
use AivisOS\Delivery\ObjectResolver;
use AivisOS\Domain\ErrorCode;
use AivisOS\Storage\Options;
use AivisOS\Storage\Repository;

final class Verifier {

	public const SCAN_PAGES  = 10;
	public const MOVED_LIMIT = 2000;
	/** §11b — rows one presence check covers (G-02). */
	public const PRESENCE_LIMIT = 2000;
	/** §11b — addresses one check asks the site about (G-04); the manual sync uses fewer (G-06). */
	public const PRESENCE_PROBES        = 20;
	public const PRESENCE_PROBES_MANUAL = 5;
	/** §11b — seconds one check may spend asking (G-04). */
	public const PRESENCE_BUDGET_S = 20;
	/** §11b — timeout of one loopback request. */
	public const PRESENCE_TIMEOUT_S = 5;

	public function __construct(
		private readonly Repository $repository,
		private readonly Options $options
	) {}

	/** The daily job: verify one page, scan for conflicts, notice gone and moved pages. */
	public function daily(): void {
		$this->run();
		$this->scan_conflicts();
		$this->check_presence();
		$this->check_moved();
	}

	/**
	 * §11b — listed pages that no longer exist on this site. Aivis-OS goes on
	 * listing a page that was deleted or unpublished here; only the site
	 * knows. A fact for the Pages and Status screens and the status document.
	 * Nothing is decided: no row is written (G-01).
	 *
	 * The site's own data first (G-03); the site's own answer over loopback
	 * for addresses that data cannot settle (G-04), accepted only when a page
	 * known to be published answers in the same check (G-05).
	 *
	 * @param int $probes How many addresses may be asked over loopback.
	 * @return array{checked:int, gone:int, asked:int, http:string}
	 */
	public function check_presence( int $probes = self::PRESENCE_PROBES ): array {
		$state = $this->options->sync_state();
		$prev  = $this->options->gone_pages();
		$biz   = (string) $this->options->business()['business_id'];
		if ( '' === $biz ) {
			// G-02: without a bound business there are no listed pages.
			$this->options->patch_sync_state( [ 'gone' => [], 'gone_checked_at' => time(), 'gone_checked' => 0, 'gone_http' => 'not_needed' ] );
			return [ 'checked' => 0, 'gone' => 0, 'asked' => 0, 'http' => 'not_needed' ];
		}
		$rows = $this->repository->rows_for_presence( $biz, self::PRESENCE_LIMIT );
		$this->prime_posts( $rows );

		$gone      = [];
		$unsettled = []; // rows the site's data cannot settle
		$askable   = []; // … of which the site can ask itself
		$control   = null;
		foreach ( $rows as $row ) {
			$key     = (string) $row['url_key'];
			$url     = (string) $row['source_url'];
			$verdict = self::object_verdict( $row );
			if ( ObjectResolver::PRESENT === $verdict ) {
				if ( null === $control && self::on_this_site( $url ) ) {
					$control = $url;
				}
			} elseif ( null === $verdict ) {
				$unsettled[] = $row;
				// The site asks only itself. An address on another host (a staging copy
				// bound to the live business, a domain that changed) is never requested.
				if ( self::on_this_site( $url ) ) {
					$askable[] = $row;
				}
			} else {
				$gone[ $key ] = [ 'url' => $url, 'reason' => $verdict, 'since' => (int) ( $prev[ $key ]['since'] ?? time() ) ];
			}
		}

		// G-04 — what the site's data cannot settle, the site is asked.
		$asked    = 0;
		$http     = 'not_needed';
		$asked_of = null;
		$after = (int) ( $state['gone_probe_after'] ?? 0 );
		$todo  = [];
		if ( $askable && $probes > 0 ) {
			// In rotation by row id, so that every address is reached in turn.
			$later   = array_values( array_filter( $askable, static fn( array $r ): bool => (int) $r['id'] > $after ) );
			$earlier = array_values( array_filter( $askable, static fn( array $r ): bool => (int) $r['id'] <= $after ) );
			$todo    = array_slice( array_merge( $later, $earlier ), 0, $probes );
			// G-05 — answers count only when a page known to be published answers.
			$control ??= home_url( '/' );
			$http      = 200 === $this->status_of( $control, 'HEAD' ) ? 'ok' : 'unavailable';
			$asked_of  = [ 'url' => $control, 'answer' => $this->last_answer ];
		}
		$answered = [];
		if ( 'ok' === $http ) {
			$started = microtime( true );
			foreach ( $todo as $row ) {
				if ( microtime( true ) - $started > self::PRESENCE_BUDGET_S ) {
					break;
				}
				$asked++;
				$after = (int) $row['id'];
				$key   = (string) $row['url_key'];
				$url   = (string) $row['source_url'];
				$code  = $this->status_of( $url, 'HEAD' );
				if ( self::says_gone( $code ) ) {
					// Some stacks answer HEAD differently: only two agreeing answers count.
					$again = $this->status_of( $url, 'GET' );
					if ( self::says_gone( $again ) ) {
						$gone[ $key ]     = [ 'url' => $url, 'reason' => 'not_found', 'since' => (int) ( $prev[ $key ]['since'] ?? time() ), 'http' => $again ];
						$answered[ $key ] = true;
					} elseif ( null !== $again && $again >= 200 && $again < 300 ) {
						$answered[ $key ] = true; // present
					}
				} elseif ( null !== $code && $code >= 200 && $code < 300 ) {
					$answered[ $key ] = true; // present
				}
			}
		}
		// An address that was not asked, or whose answer is not evidence, keeps the verdict it had.
		foreach ( $unsettled as $row ) {
			$key = (string) $row['url_key'];
			if ( ! isset( $answered[ $key ] ) && isset( $prev[ $key ] ) && 'not_found' === ( $prev[ $key ]['reason'] ?? '' ) ) {
				$gone[ $key ] = $prev[ $key ];
			}
		}

		$this->options->patch_sync_state(
			[
				'gone'             => $gone,
				'gone_checked_at'  => time(),
				'gone_checked'     => count( $rows ),
				'gone_http'        => $http,
				// What the control request was and what it answered: the first thing to
				// look at when the site "does not answer itself".
				'gone_control'     => $asked_of,
				'gone_probe_after' => $after,
			]
		);
		$new = array_diff_key( $gone, $prev );
		if ( $new ) {
			// G-07: said once. A page that stays gone is not news.
			$this->options->record( ErrorCode::URL_GONE, sprintf( '%d address(es) Aivis-OS lists no longer lead to a published page on this site; nothing was changed', count( $new ) ), (string) reset( $new )['url'] );
		}
		return [ 'checked' => count( $rows ), 'gone' => count( $gone ), 'asked' => $asked, 'http' => $http ];
	}

	/**
	 * G-03 — what the site's own data says about one row: present, deleted,
	 * unpublished, or null when it cannot say (no recorded object, and the
	 * address leads to no object now).
	 *
	 * @param array<string,mixed> $row
	 */
	private static function object_verdict( array $row ): ?string {
		$type = (string) ( $row['object_type'] ?? '' );
		$was  = '' !== $type ? ObjectResolver::presence( $type, (string) ( $row['object_id'] ?? '' ) ) : null;
		if ( ObjectResolver::PRESENT === $was ) {
			return ObjectResolver::PRESENT;
		}
		// The recorded object is gone, or there is none: where does the address lead today?
		// Another page may have taken it over.
		$now = ObjectResolver::for_url( (string) $row['source_url'] );
		if ( null !== $now && ObjectResolver::PRESENT === ObjectResolver::presence( $now['type'], $now['id'] ) ) {
			return ObjectResolver::PRESENT;
		}
		return $was;
	}

	/**
	 * G-04 — is this address served by this site? Compared by host, without a
	 * leading "www.", as WordPress itself does when it resolves an address.
	 */
	public static function on_this_site( string $url ): bool {
		$host = static fn( string $u ): string => preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) ) ?? '';
		$own  = $host( home_url( '/' ) );
		return '' !== $own && $host( $url ) === $own;
	}

	/** One query for the posts a check is about to look at, instead of one each. */
	private function prime_posts( array $rows ): void {
		$ids = [];
		foreach ( $rows as $row ) {
			if ( ObjectResolver::POST === ( $row['object_type'] ?? null ) && (int) ( $row['object_id'] ?? 0 ) > 0 ) {
				$ids[] = (int) $row['object_id'];
			}
		}
		if ( $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_values( array_unique( $ids ) ), false, false );
		}
	}

	/** What the last loopback request answered, in words ("HTTP 503", "no answer: …"). */
	private string $last_answer = '';

	/** The site's own HTTP status for an address, or null when it gave none. */
	private function status_of( string $url, string $method ): ?int {
		$args = [ 'timeout' => self::PRESENCE_TIMEOUT_S ] + self::request_args();
		$res  = 'HEAD' === $method ? wp_safe_remote_head( $url, $args ) : wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $res ) ) {
			$this->last_answer = 'no answer: ' . $res->get_error_message();
			return null;
		}
		$code              = (int) wp_remote_retrieve_response_code( $res );
		$this->last_answer = 'HTTP ' . $code;
		return $code > 0 ? $code : null;
	}

	private static function says_gone( ?int $code ): bool {
		return 404 === $code || 410 === $code;
	}

	/**
	 * §11 — pages whose address changed since Aivis-OS crawled them. A fact for
	 * the Status screen, Site Health and the status document; nothing is
	 * decided here. The row stays keyed to the URL Aivis-OS has, and Aivis-OS
	 * decides whether to re-crawl, redirect or retire.
	 *
	 * @return array{checked:int, moved:int}
	 */
	public function check_moved(): array {
		$prev  = (array) ( $this->options->sync_state()['moved'] ?? [] );
		$moved = [];
		$rows  = $this->repository->rows_with_objects( self::MOVED_LIMIT );
		foreach ( $rows as $row ) {
			// §11b (G-08): a page that was deleted or is no longer public has not moved.
			// A trashed post's address ends in "__trashed"; that is not a new address.
			if ( ObjectResolver::PRESENT !== ObjectResolver::presence( (string) $row['object_type'], (string) $row['object_id'] ) ) {
				continue;
			}
			$now = ObjectResolver::url_of( (string) $row['object_type'], (string) $row['object_id'] );
			if ( null === $now || ObjectResolver::same_url( $now, (string) $row['source_url'] ) ) {
				continue;
			}
			$key           = (string) $row['url_key'];
			$moved[ $key ] = [
				'from'  => (string) $row['source_url'],
				'to'    => $now,
				'since' => (int) ( $prev[ $key ]['since'] ?? time() ),
			];
		}
		$this->options->patch_sync_state( [ 'moved' => $moved, 'moved_checked_at' => time(), 'moved_checked' => count( $rows ) ] );
		$new = array_diff_key( $moved, $prev );
		if ( $new ) {
			$this->options->record( ErrorCode::URL_MOVED, sprintf( '%d page(s) changed address since Aivis-OS crawled them; Aivis-OS still has the old URL', count( $new ) ), (string) reset( $new )['from'] );
		}
		return [ 'checked' => count( $rows ), 'moved' => count( $moved ) ];
	}

	/**
	 * §09a — fetch up to SCAN_PAGES active pages over loopback and find every
	 * JSON-LD block that is not ours. Merges into the conflict store, computes
	 * the fingerprint, and notifies when the set changed and is not the
	 * acknowledged one.
	 *
	 * @return array{pages:int, conflicts:int, changed:bool, unreachable:int}
	 */
	public function scan_conflicts( int $limit = self::SCAN_PAGES ): array {
		$prev  = $this->options->conflicts();
		$items = [];
		$pages = 0;
		$down  = 0;
		foreach ( $this->repository->all_for_admin( 200 ) as $row ) {
			if ( $pages >= $limit ) {
				break;
			}
			if ( (int) $row['active'] !== 1 || ! empty( $row['retired_at'] ) ) {
				continue;
			}
			$url = (string) $row['source_url'];
			$res = wp_safe_remote_get( $url, self::request_args() );
			if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				$down++;
				continue;
			}
			$pages++;
			$html = (string) wp_remote_retrieve_body( $res );
			if ( Markup::serves( $html, (string) $row['json_ld'] )['current'] ) {
				// Our element, uncommented, with exactly the stored bytes: that is what "published" means (§11a).
				$this->repository->mark_verified( (string) $row['url_key'], (string) $row['content_hash'] );
			}
			$scan = Conflicts::scan_html( $html );
			if ( $scan['blocks'] > 0 ) {
				$items[ $url ] = $scan + [ 'seen_at' => time() ];
			}
		}
		$fingerprint = Conflicts::fingerprint( $items );
		$changed     = $fingerprint !== $prev['fingerprint'];
		$this->options->patch_conflicts(
			[
				'fingerprint'   => $fingerprint,
				'scanned_at'    => time(),
				'pages_scanned' => $pages,
				'items'         => $items,
				'plugins'       => Conflicts::active_plugins(),
			]
		);
		return [ 'pages' => $pages, 'conflicts' => count( $items ), 'changed' => $changed, 'unreachable' => $down ];
	}

	/** @return array{result:string, url:?string, detail:string} */
	public function run( ?string $url = null ): array {
		$row = null;
		if ( null !== $url ) {
			try {
				$row = $this->repository->find_by_key( \AivisOS\Domain\UrlKey::of( $url ) );
			} catch ( \Throwable ) {
				$row = null;
			}
		} else {
			foreach ( $this->repository->all_for_admin( 50 ) as $cand ) {
				if ( (int) $cand['active'] === 1 && empty( $cand['retired_at'] ) && empty( $cand['suspended_at'] ) ) {
					$row = $cand;
					break;
				}
			}
		}
		if ( null === $row ) {
			return $this->done( 'nothing-to-verify', null, 'no active artifact' );
		}
		$target = (string) $row['source_url'];
		$res    = wp_safe_remote_get( $target, self::request_args() );
		if ( is_wp_error( $res ) ) {
			return $this->done( 'could-not-verify', $target, 'loopback blocked: ' . $res->get_error_message() . ' — check in a browser or run wp aivis verify' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			// A non-200 is not evidence about the block either way.
			return $this->done( 'could-not-verify', $target, "loopback answered HTTP {$code} — verify in a browser or run wp aivis verify" );
		}
		$served = Markup::serves( (string) wp_remote_retrieve_body( $res ), (string) $row['json_ld'] );
		if ( ! $served['present'] ) {
			return $this->done( 'marker-missing', $target, 'page served without a live Aivis-OS block — the page cache may not be purged, or the theme does not call wp_head()' );
		}
		if ( ! $served['current'] ) {
			return $this->done( 'stale-on-page', $target, 'Aivis-OS block present but its content differs from the stored artifact — cache not yet purged' );
		}
		$this->repository->mark_verified( (string) $row['url_key'], (string) $row['content_hash'] );
		return $this->done( 'live', $target, 'live Aivis-OS block with the current content' );
	}

	/**
	 * Loopback request settings. TLS is verified by default (#59); a host whose
	 * loopback presents a certificate for another name can relax it:
	 *
	 *     add_filter( 'aivis_connector_verify_sslverify', '__return_false' );
	 *
	 * @return array<string,mixed>
	 */
	public static function request_args(): array {
		return [
			'timeout'     => 10,
			'redirection' => 2,
			'sslverify'   => (bool) apply_filters( 'aivis_connector_verify_sslverify', true ),
			'user-agent'  => 'aivis-os-verify/' . AIVIS_OS_VERSION,
		];
	}

	/** @return array{result:string, url:?string, detail:string} */
	private function done( string $result, ?string $url, string $detail ): array {
		$this->options->patch_sync_state( [ 'verify' => [ 'result' => $result, 'url' => $url, 'detail' => $detail, 'at' => time() ] ] );
		return [ 'result' => $result, 'url' => $url, 'detail' => $detail ];
	}
}
