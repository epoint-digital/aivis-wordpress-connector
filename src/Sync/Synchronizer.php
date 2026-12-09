<?php
/**
 * §06 — inventory walk, authoritative runs, artifact fetch, retirement.
 *
 * Two walk modes: a full inventory walk (authoritative — absent rows retire)
 * every FULL_WALK_EVERY, and the change feed (`?updatedSince=`, API-6) in
 * between, which only sees rows that changed. An unpublish arrives through
 * either as ready:false + suppressedAt; a deleted row only through the full walk.
 *
 * Runs from cron (and WP-CLI / the admin "Sync now"). Never on a public
 * request. Resumable: cursors and the in-progress inventory persist in
 * aivis_os_sync_state so a tick that hits its time budget picks up where it
 * left off instead of starting over.
 *
 * @package AivisOS
 */

declare( strict_types=1 );

namespace AivisOS\Sync;

use AivisOS\Api\Client;
use AivisOS\Api\Response;
use AivisOS\Cache\AdapterFactory;
use AivisOS\Delivery\Language;
use AivisOS\Delivery\ObjectResolver;
use AivisOS\Domain\Action;
use AivisOS\Domain\ErrorCode;
use AivisOS\Domain\UrlKey;
use AivisOS\Security\Binding;
use AivisOS\Security\Envelope;
use AivisOS\Security\Serializer;
use AivisOS\Storage\Options;
use AivisOS\Storage\Repository;

final class Synchronizer {

	/** Self-throttle (§04): the real rate limit, chosen by us. */
	public const MAX_ARTIFACTS_PER_JOB = 20;
	/** Wall-clock budget per tick before persisting cursors and yielding. */
	public const TIME_BUDGET_S = 20;
	/** Negative cache for unknown URLs (§05). */
	public const MISS_TTL = 6 * HOUR_IN_SECONDS;
	/**
	 * §06 — how often a full inventory walk runs. Between full walks the sync
	 * asks the change feed (API-6, `?updatedSince=`), which is authoritative for
	 * the rows it returns but never for absence: deleted rows leave no trace in
	 * the feed, so absent-means-deleted (R-02) needs the periodic full walk.
	 */
	public const FULL_WALK_EVERY = 6 * HOUR_IN_SECONDS;
	/** Safety margin subtracted from the previous run's start for `updatedSince` (clocks differ). */
	public const FEED_MARGIN = 5 * MINUTE_IN_SECONDS;
	/** Requests left in the rate-limit window below which a tick yields (§04). */
	public const RATE_RESERVE = 20;

	private float $started = 0.0;
	private bool $api_reachable = false;
	/** §06a — the pipeline this run delivers; fixed when the run starts. */
	private string $pipeline = 'v1';
	/** @var list<string> */
	private array $purge = [];
	private readonly ChainAssignment $assignment;

	public function __construct(
		private readonly Client $client,
		private readonly Repository $repository,
		private readonly Options $options,
		private readonly AdapterFactory $cache,
		?ChainAssignment $assignment = null
	) {
		$this->assignment = $assignment ?? new ChainAssignment( $client, $options );
	}

	/**
	 * One tick. Returns a summary for CLI/admin.
	 *
	 * @return array<string,mixed>
	 */
	public function run(): array {
		$this->started = microtime( true );
		$summary       = [ 'ok' => false ];

		if ( '' === $this->options->token() ) {
			return $summary + [ 'skipped' => 'no token' ];
		}
		$biz = $this->options->business();
		if ( '' === $biz['business_id'] ) {
			return $summary + [ 'skipped' => 'no business bound' ];
		}
		// Domain binding is re-checked on every run (§07): a business edited in
		// Aivis-OS to point elsewhere unbinds instead of quietly serving another
		// site's data.
		$biz_host = strtolower( (string) wp_parse_url( $biz['base_url'], PHP_URL_HOST ) );
		if ( '' !== $biz_host && ! $this->host_matches( $biz_host, $this->options->site_host() ) ) {
			$this->options->record( ErrorCode::SCOPE_MISMATCH, "bound business domain {$biz_host} no longer matches this site" );
			return $summary + [ 'skipped' => 'domain mismatch' ];
		}

		// §07a — only chains assigned to a WordPress language sync. Assign
		// automatically where there is nothing to decide (one language, or a
		// chain whose language Aivis-OS reports matches exactly one); otherwise
		// the admin must, and nothing runs until then.
		if ( ! $this->options->assigned_chain_ids() ) {
			$auto = $this->assignment->auto_assign();
			if ( ! $auto['map'] ) {
				if ( $auto['catalog_ok'] ) {
					$this->options->record( ErrorCode::LANGUAGE_UNASSIGNED, 'no chain is assigned to a language yet — assign chains under Settings → Languages & chains' );
				}
				return $summary + [ 'skipped' => 'no chain assigned to a language' ];
			}
		}

		$lock = new Lock( $this->options );
		if ( ! $lock->acquire( 'sync' ) ) {
			return $summary + [ 'skipped' => 'locked' ];
		}

		try {
			$state   = $this->options->sync_state();
			$sync_id = (string) ( $state['in_progress'] ?? '' );
			if ( '' === $sync_id ) {
				$sync_id = wp_generate_uuid4();
				$mode    = $this->next_mode( $state, $this->options->pipeline() );
				$state   = [
					'in_progress' => $sync_id,
					'pipeline'    => $this->options->pipeline(), // §06a: one pipeline per run
					'mode'        => $mode,  // full | incremental (§06)
					'since'       => 'incremental' === $mode ? gmdate( 'Y-m-d\\TH:i:s\\Z', (int) $state['last_run_started_at'] - self::FEED_MARGIN ) : null,
					'force_full'  => false,
					'chains'      => null,   // list of chain ids once listed
					'chain_pos'   => 0,
					'cursor'      => null,
					'inventory'   => [],     // url_key => compact row
					'totals'      => [],     // chain_id => [seen, total]
					'mismatch'    => [],     // chain_id => Aivis-OS languageCode vs assignment (§07a)
					'phase'       => 'inventory',
					'started_at'  => time(),
				];
				$this->options->patch_sync_state( $state );
			}

			$this->pipeline = in_array( (string) ( $state['pipeline'] ?? '' ), Options::PIPELINES, true ) ? (string) $state['pipeline'] : 'v1';

			if ( 'inventory' === $state['phase'] ) {
				$state = $this->walk_inventory( $state, $biz['business_id'] );
				$this->options->patch_sync_state( $state );
				if ( 'inventory' === $state['phase'] ) {
					Scheduler::request_continuation();
					return $summary + [
						'ok'      => true,
						'partial' => true,
						'phase'   => 'inventory',
						'sync_id' => $sync_id,
					];
				}
			}
			if ( 'aborted' === $state['phase'] ) {
				// Token rejected, account problem, or no assigned chain exists (§07a):
				// nothing to fetch, nothing to retire, and not a "partial" run either.
				// Purges queued on the way here (a chain that vanished, #56) still go out.
				$this->flush_purges();
				$this->options->patch_sync_state( [ 'in_progress' => '', 'inventory' => [], 'chains' => null, 'pending' => [] ] );
				do_action( 'aivis_connector_sync_failed', 'AIVIS_SYNC_ABORTED' );
				return $summary + [ 'skipped' => 'aborted', 'sync_id' => $sync_id ];
			}

			$mode          = (string) ( $state['mode'] ?? 'full' );
			$authoritative = $this->reconciles( $state );
			// R-03: an unpublish does not wait behind the artifact queue. With every
			// page asked on every run (§06a) that queue is the whole site.
			$this->deactivate_unpublished( (array) $state['inventory'] );
			$fetched       = $this->fetch_artifacts( $state, $biz, $sync_id );
			$this->options->patch_sync_state( $state );

			$retired = 0;
			if ( empty( $state['pending'] ) ) {
				$this->note_language_mismatch( (array) ( $state['mismatch'] ?? [] ) );
				// A row the walk saw is authoritative for itself in either mode: an
				// unpublish arrives through the change feed as ready:false + suppressedAt.
				$this->reconcile_rows( (array) $state['inventory'], $sync_id );
				$done = [
					'in_progress'           => '',
					'last_complete_at'      => time(),
					'last_complete_sync_id' => $sync_id,
					'last_mode'             => $mode,
					'last_run_started_at'   => (int) ( $state['started_at'] ?? time() ),
					'inventory'             => [],
					'chains'                => null,
					'pending'               => [],
				];
				if ( 'full' === $mode ) {
					if ( $authoritative ) {
						// Only a complete full walk may say a row is absent (R-02).
						$retired                    = $this->retire_absent( $biz['business_id'], $sync_id );
						$done['last_authoritative'] = true;
						$done['last_full_at']       = time();
					} else {
						// Walk done but not reconciled: a partial traversal never retires.
						$done['last_authoritative'] = false;
						$this->options->record( 'AIVIS_SYNC_PARTIAL', 'inventory did not reconcile with totals; nothing retired' );
					}
				}
				$this->options->patch_sync_state( $done );
			}

			$this->flush_purges();
			$left = count( (array) ( $this->options->sync_state()['pending'] ?? [] ) );
			if ( $left > 0 ) {
				// Backlog: keep draining at the per-tick cap, a minute apart (#62).
				Scheduler::request_continuation();
			}
			do_action( 'aivis_connector_sync_completed', [ 'sync_id' => $sync_id, 'mode' => $mode, 'authoritative' => $authoritative, 'fetched' => $fetched, 'retired' => $retired, 'pending' => $left ] );

			return [
				'ok'            => true,
				'sync_id'       => $sync_id,
				'mode'          => $mode,
				'pipeline'      => $this->pipeline,
				'authoritative' => $authoritative,
				'fetched'       => $fetched,
				'retired'       => $retired,
				'pending'       => count( (array) ( $this->options->sync_state()['pending'] ?? [] ) ),
			];
		} catch ( \Throwable $e ) {
			$this->options->record( 'AIVIS_SYNC_FATAL', $e->getMessage() );
			do_action( 'aivis_connector_sync_failed', 'AIVIS_SYNC_FATAL' );
			return $summary + [ 'error' => $this->options->redact( $e->getMessage() ) ];
		} finally {
			$lock->release();
		}
	}

	/**
	 * Force one URL's re-check outside the schedule ("Refresh this URL now",
	 * on-demand lookups). API-5: each chain assigned to the page's language is
	 * asked for its row (`?url=`), which pins the chain and carries
	 * `captureStatus`; the artifact is then fetched by id. `/jsonld?url=` is
	 * never used here — it picks the freshest artifact across every chain and
	 * business on the account, which with one chain per language can be
	 * another language's page.
	 */
	public function refresh_url( string $absolute_url ): array {
		$biz = $this->options->business();
		if ( '' === $biz['business_id'] ) {
			return [ 'ok' => false, 'error' => 'no business bound' ];
		}
		if ( ! $this->options->assigned_chain_ids() ) {
			return [ 'ok' => false, 'error' => 'no chain assigned to a language' ];
		}
		try {
			if ( Repository::admin_disabled( $this->repository->find_by_key( UrlKey::of( $absolute_url ) ) ) ) {
				// "Restore" is how a disabled page comes back, not a refresh (§11).
				return [ 'ok' => true, 'action' => 'disabled', 'code' => ErrorCode::ADMIN_DISABLED ];
			}
		} catch ( \Throwable ) {
			return [ 'ok' => false, 'error' => 'not an http(s) URL' ];
		}
		// A plain UUID: the id is written to last_seen_sync_id, a char(36) column, and
		// wpdb refuses a write whose value does not fit (#84 — the "manual-" prefix
		// it used to carry made every store of a single-page refresh fail).
		$sync_id        = wp_generate_uuid4();
		$this->pipeline = $this->options->pipeline();
		if ( 'v1' !== $this->pipeline && ! $this->pipeline_offered() ) {
			return [ 'ok' => false, 'error' => 'the selected instance does not offer the chosen pipeline' ];
		}
		[ $chains, $context ] = $this->chains_for_url( $absolute_url );
		if ( [] === $chains ) {
			$out = $this->apply_lookup( $absolute_url, new Response( 404, null ), $biz, $sync_id, [], $context );
			$this->flush_purges();
			return $out;
		}
		try {
			$want = UrlKey::of( $absolute_url );
		} catch ( \Throwable ) {
			return [ 'ok' => false, 'error' => 'not an http(s) URL' ];
		}
		$best   = null;
		$failed = null;
		foreach ( $chains as $chain_id ) {
			$r = $this->client->urls( $chain_id, null, null, $absolute_url );
			if ( ! $r->ok() ) {
				$failed = $r;
				if ( in_array( $r->kind(), [ 'auth', 'account', 'client_too_old', 'throttled' ], true ) ) {
					break;
				}
				continue;
			}
			$this->api_reachable = true;
			foreach ( (array) ( $r->body['items'] ?? [] ) as $item ) {
				$row = $this->compact_row( $item, $chain_id );
				// Only the page asked for (or its slash alias): an instance that ignores
				// `?url=` would hand back an unfiltered page.
				if ( null === $row || UrlKey::of( (string) $row['url'] ) !== $want ) {
					continue;
				}
				if ( null === $best || self::wins( $row, $best ) ) {
					$best = $row;
				}
			}
		}
		if ( null === $best ) {
			$r = ( null !== $failed && ! $this->api_reachable )
				? $failed // nothing answered: hold, like any transport failure
				// Aivis-OS answered and no chain of this language holds the page: R-01.
				: new Response( 404, [ 'error' => [ 'code' => Response::CODE_URL_NOT_FOUND, 'message' => Response::NOT_FOUND ] ] );
			$out = $this->apply_lookup( $absolute_url, $r, $biz, $sync_id, $chains, $context );
		} elseif ( 'v1' === $this->pipeline ? ! empty( $best['jsonLd']['ready'] ) : empty( $best['jsonLd']['suppressedAt'] ) ) {
			// v1: the row says there is a document. Any other pipeline: the row cannot
			// say, so a published page is asked (§06a).
			$r = $this->client->jsonld_by_id( (string) $best['urlId'], $this->pipeline );
			$this->api_reachable = $this->api_reachable || 200 === $r->status;
			$out = $this->apply_lookup( $absolute_url, $r, $biz, $sync_id, $chains, $context );
		} else {
			$out = $this->apply_row( $absolute_url, $best, $sync_id );
		}
		$this->flush_purges();
		return $out;
	}

	/**
	 * §06 — full walk or change feed for the next run. Full when nothing
	 * complete happened yet, when the last full walk is older than
	 * FULL_WALK_EVERY, or when one was requested (`wp aivis sync --full`).
	 *
	 * With another pipeline than v1 every run is a full walk (§06a): the feed
	 * reports changes of the v1 document only, so a v2 document that was built
	 * or rebuilt never appears in it.
	 *
	 * @param array<string,mixed> $state
	 */
	private function next_mode( array $state, string $pipeline = 'v1' ): string {
		if ( 'v1' !== $pipeline ) {
			return 'full';
		}
		$last_full  = (int) ( $state['last_full_at'] ?? 0 );
		$last_start = (int) ( $state['last_run_started_at'] ?? 0 );
		/**
		 * Filter how long the sync may rely on the change feed before it walks
		 * the whole inventory again. Deleted URL rows are only noticed by a
		 * full walk; unpublished ones arrive through the feed.
		 *
		 * @param int $seconds Default 6 hours.
		 */
		$every = max( 15 * MINUTE_IN_SECONDS, (int) apply_filters( 'aivis_connector_full_walk_every', self::FULL_WALK_EVERY ) );
		if ( ! empty( $state['force_full'] ) || $last_full <= 0 || $last_start <= 0 || time() - $last_full >= $every ) {
			return 'full';
		}
		return 'incremental';
	}

	/** Purge a set of URLs now (used when an assignment change deactivates rows). */
	public function purge( array $urls ): void {
		foreach ( $urls as $u ) {
			$this->purge[] = (string) $u;
		}
		$this->flush_purges();
	}

	/**
	 * §07a — which chains may serve this URL: the ones assigned to the page's
	 * language. Falls back to every assigned chain only when the site has a
	 * single language (then they are the same set) or nothing narrower exists.
	 *
	 * @return array{0:list<string>,1:string}
	 */
	private function chains_for_url( string $url ): array {
		$lang   = Language::of_url( $url );
		$chains = $this->options->chains_for_language( $lang );
		// A known language with no chain receives nothing (#57): the empty list is
		// preserved all the way down and rejects, it never widens to "any chain".
		return [ $chains, '' === $lang || $chains ? "language {$lang}" : "language {$lang} (no chain assigned)" ];
	}

	/* ── phase 1: inventory ──────────────────────────────────────────── */

	/** @param array<string,mixed> $state */
	private function walk_inventory( array $state, string $business_id ): array {
		if ( null === $state['chains'] ) {
			$all = $this->list_all_chains( $business_id );
			if ( null === $all ) {
				return $state; // transport problem; try again next tick
			}
			// §07a: an assignment to a chain that no longer exists is dropped; the
			// walk covers assigned chains only, so unassigned ones never sync.
			$map   = $this->options->chain_languages();
			$stale = array_diff( array_keys( $map ), $all );
			if ( $stale ) {
				// The listing succeeded and these chains are not in it: Aivis-OS removed or
				// archived them, and their pages with them. Retire the rows now (#56) —
				// kept 30 days for rollback, never injected — and purge their caches.
				$this->options->set_chain_languages( array_diff_key( $map, array_flip( $stale ) ) );
				$gone = $this->repository->retire_chains( array_values( $stale ), ErrorCode::RETRACTED );
				foreach ( $gone as $u ) {
					$this->purge[] = $u;
				}
				$this->options->record( ErrorCode::LANGUAGE_UNASSIGNED, sprintf( 'chain(s) no longer exist in Aivis-OS, assignment dropped and %d page(s) retired: %s', count( $gone ), implode( ', ', $stale ) ) );
			}
			$chains = array_values( array_intersect( $all, $this->options->assigned_chain_ids() ) );
			if ( ! $chains ) {
				$this->options->record( ErrorCode::LANGUAGE_UNASSIGNED, 'none of this business\'s chains is assigned to a language; nothing synced' );
				$state['phase'] = 'aborted';
				return $state;
			}
			$state['chains']    = $chains;
			$state['chain_pos'] = 0;
			$state['cursor']    = null;
		}
		$chains     = (array) $state['chains'];
		$page_langs = [];
		while ( $state['chain_pos'] < count( $chains ) ) {
			if ( $this->over_budget() ) {
				return $state;
			}
			$chain_id   = (string) $chains[ $state['chain_pos'] ];
			$chain_lang = (string) ( $this->options->language_for_chain( $chain_id ) ?? '' );
			$r          = $this->client->urls( $chain_id, $state['cursor'], is_string( $state['since'] ?? null ) ? $state['since'] : null );
			if ( ! $r->ok() ) {
				$this->note_failure( $r, "inventory {$chain_id}" );
				if ( in_array( $r->kind(), [ 'auth', 'account', 'client_too_old' ], true ) ) {
					$state['phase'] = 'aborted';
				}
				return $state;
			}
			$this->api_reachable = true;
			// An empty chain reconciles to zero, not to "never counted" (#56).
			$state['totals'][ $chain_id ]['seen'] = (int) ( $state['totals'][ $chain_id ]['seen'] ?? 0 );
			foreach ( (array) ( $r->body['items'] ?? [] ) as $item ) {
				// Count every row the API returned BEFORE filtering: `seen` must
				// reconcile with `total`, or the run can never be authoritative.
				$state['totals'][ $chain_id ]['seen'] = ( $state['totals'][ $chain_id ]['seen'] ?? 0 ) + 1;
				$compact = $this->compact_row( (array) $item, $chain_id );
				if ( null === $compact ) {
					continue;
				}
				$url = (string) $compact['url'];
				$key = UrlKey::of( $url );
				// ZT-03 on the row itself (contract ≥ 1.6.0): a row that names another
				// business is never stored, whatever chain it came through.
				if ( '' !== (string) $compact['businessId'] && (string) $compact['businessId'] !== $business_id ) {
					if ( empty( $state['scope_noted'][ $chain_id ] ) ) {
						$state['scope_noted'][ $chain_id ] = true;
						$this->options->record( ErrorCode::SCOPE_MISMATCH, sprintf( 'inventory row of chain %s belongs to business %s, not the bound %s; skipped', $chain_id, (string) $compact['businessId'], $business_id ), $url );
					}
					continue;
				}
				// Aivis-OS's own language for the row vs the admin's assignment: a
				// disagreement is reported, not acted on — the assignment is the
				// admin's decision.
				$aivis_lang = Language::normalize( (string) $compact['languageCode'] );
				if ( '' !== $aivis_lang && '' !== $chain_lang && ! Language::same( $aivis_lang, $chain_lang ) ) {
					$m                              = (array) ( $state['mismatch'][ $chain_id ] ?? [ 'aivis' => $aivis_lang, 'assigned' => $chain_lang, 'count' => 0, 'url' => $url ] );
					$m['count']                     = (int) $m['count'] + 1;
					$state['mismatch'][ $chain_id ] = $m;
				}
				// Same URL in two chains (#58): a row with an artifact always beats one
				// without — the API's tie-break (non-stale first, then newest) only ever
				// ranks candidates that have artifacts. Among servable rows, prefer the
				// chain assigned to the page's own language, then apply the tie-break.
				$prev = $state['inventory'][ $key ] ?? null;
				if ( null !== $prev ) {
					$page_lang = $page_langs[ $key ] ??= Language::of_url( $url );
					$a_match   = Language::same( (string) ( $this->options->language_for_chain( $chain_id ) ?? '' ), $page_lang );
					$b_match   = Language::same( (string) ( $this->options->language_for_chain( (string) $prev['chainId'] ) ?? '' ), $page_lang );
				}
				if ( null === $prev || self::wins( $compact, $prev, $a_match, $b_match ) ) {
					$state['inventory'][ $key ] = $compact;
				}
			}
			$state['totals'][ $chain_id ]['total'] = (int) ( $r->body['total'] ?? 0 );
			$next = $r->body['nextCursor'] ?? null;
			if ( is_string( $next ) && '' !== $next && ! empty( $r->body['hasMore'] ) ) {
				$state['cursor'] = $next;
			} else {
				$state['totals'][ $chain_id ]['complete'] = true;
				$state['chain_pos']++;
				$state['cursor'] = null;
			}
		}
		$state['phase']   = 'artifacts';
		$state['pending'] = $this->select_targets( $state );
		return $state;
	}

	/** @return list<string>|null */
	private function list_all_chains( string $business_id ): ?array {
		$ids       = [];
		$summaries = [];
		$cursor    = null;
		do {
			$r = $this->client->chains( $business_id, $cursor );
			if ( ! $r->ok() ) {
				$this->note_failure( $r, 'chains' );
				return null;
			}
			$this->api_reachable = true;
			foreach ( (array) ( $r->body['items'] ?? [] ) as $c ) {
				if ( ! empty( $c['id'] ) ) {
					$ids[]                            = (string) $c['id'];
					$summaries[ (string) $c['id'] ] = [
						'name'     => (string) ( $c['name'] ?? '' ),
						'state'    => (string) ( $c['state'] ?? '' ),
						'kg'       => ! empty( $c['knowledgeGraphReady'] ),
						'step'     => (int) ( $c['currentStep'] ?? 0 ),
						'urlCount' => (int) ( $c['urlCount'] ?? 0 ),
					];
				}
			}
			$cursor = ( ! empty( $r->body['hasMore'] ) && is_string( $r->body['nextCursor'] ?? null ) ) ? $r->body['nextCursor'] : null;
		} while ( null !== $cursor );
		$this->options->patch_sync_state( [ 'chain_ids' => $ids, 'chain_summaries' => $summaries ] );
		return $ids;
	}

	/**
	 * Does inventory row $a beat $b for the same URL? Servable (ready) first;
	 * then the row whose chain is assigned to the page's language; then the
	 * API's own tie-break: non-stale first, then newest.
	 *
	 * @param array<string,mixed> $a @param array<string,mixed> $b
	 */
	private static function wins( array $a, array $b, bool $a_lang_match = false, bool $b_lang_match = false ): bool {
		$ar = ! empty( $a['jsonLd']['ready'] );
		$br = ! empty( $b['jsonLd']['ready'] );
		if ( $ar !== $br ) {
			return $ar;
		}
		if ( $a_lang_match !== $b_lang_match ) {
			return $a_lang_match;
		}
		$as = ! empty( $a['jsonLd']['stale'] ) ? 1 : 0;
		$bs = ! empty( $b['jsonLd']['stale'] ) ? 1 : 0;
		if ( $as !== $bs ) {
			return $as < $bs;
		}
		return (int) strtotime( (string) ( $a['jsonLd']['generatedAt'] ?? '' ) ) > (int) strtotime( (string) ( $b['jsonLd']['generatedAt'] ?? '' ) );
	}

	/**
	 * Which inventory rows need an artifact fetch this run: ready rows that are
	 * new locally, or whose generatedAt / stale flag moved.
	 *
	 * @param array<string,mixed> $state
	 * @return list<string> url_keys
	 */
	private function select_targets( array $state ): array {
		$targets = [];
		$v1      = 'v1' === $this->pipeline;
		if ( ! $v1 && ! $this->pipeline_offered() ) {
			return [];
		}
		foreach ( (array) $state['inventory'] as $key => $row ) {
			if ( ! $v1 ) {
				// §06a: `ready`, `stale` and `generatedAt` describe the v1 document. For
				// any other pipeline the row says only that the page exists and whether
				// it is unpublished, so every published page is asked for its document.
				if ( empty( $row['jsonLd']['suppressedAt'] ) && ! Repository::admin_disabled( $this->repository->find_by_key( (string) $key ) ) ) {
					$targets[] = (string) $key;
				}
				continue;
			}
			if ( empty( $row['jsonLd']['ready'] ) ) {
				continue;
			}
			$local = $this->repository->find_by_key( (string) $key );
			if ( Repository::admin_disabled( $local ) ) {
				// "Disable here" (§11): a row retired because Aivis-OS dropped the page comes
				// back when Aivis-OS lists it again; one an administrator disabled does not.
				continue;
			}
			if ( null === $local || ! empty( $local['retired_at'] ) ) {
				$targets[] = (string) $key;
				continue;
			}
			$remote_gen = $row['jsonLd']['generatedAt'] ? gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $row['jsonLd']['generatedAt'] ) ) : null;
			$stale      = ! empty( $row['jsonLd']['stale'] ) ? 1 : 0;
			// A block another pipeline built is fetched again whatever the dates say (§06a).
			if ( $local['source_generated_at'] !== $remote_gen || (int) $local['source_stale'] !== $stale || ! empty( $local['suspended_at'] ) || null !== $local['last_error_code'] || 'v1' !== (string) ( $local['pipeline'] ?? 'v1' ) ) {
				$targets[] = (string) $key;
			}
		}
		return $targets;
	}

	/* ── phase 2: artifacts ──────────────────────────────────────────── */

	/** @param array<string,mixed> $state @param array<string,mixed> $biz */
	private function fetch_artifacts( array &$state, array $biz, string $sync_id ): int {
		$pending = (array) ( $state['pending'] ?? [] );
		$done    = 0;
		/**
		 * Filter how many artifacts one sync tick may fetch. Aivis-OS allows 600
		 * requests per minute per token (API-7); the tick also yields when the
		 * window runs low. Raise this for an initial import.
		 *
		 * @param int $n Default 20.
		 */
		$cap = max( 1, (int) apply_filters( 'aivis_connector_artifacts_per_job', self::MAX_ARTIFACTS_PER_JOB ) );
		while ( $pending && $done < $cap && ! $this->over_budget() ) {
			$key = (string) array_shift( $pending );
			$row = $state['inventory'][ $key ] ?? null;
			if ( null === $row ) {
				continue;
			}
			// Fetch by urlId: it pins the chain. /jsonld?url= would return the
			// freshest artifact across every chain (and business) on the account,
			// which with one chain per language can be another language's page.
			$url_id = (string) ( $row['urlId'] ?? '' );
			$etag   = $this->etag_for( $key );
			$r      = '' !== $url_id ? $this->client->jsonld_by_id( $url_id, $this->pipeline, $etag ) : $this->client->jsonld_by_url( (string) $row['url'], $this->pipeline, $etag );
			if ( 200 === $r->status || 304 === $r->status ) {
				$this->api_reachable = true;
			}
			// ZT-03 chain context: the chains assigned to this page's language.
			[ $chains, $context ] = $this->chains_for_url( (string) $row['url'] );
			$this->apply_lookup( (string) $row['url'], $r, $biz, $sync_id, $chains, $context );
			$done++;
			if ( 'throttled' === $r->kind() ) {
				// Honour Retry-After by yielding; never sleep in-process.
				array_unshift( $pending, $key );
				break;
			}
			if ( in_array( $r->kind(), [ 'auth', 'account', 'client_too_old' ], true ) ) {
				array_unshift( $pending, $key );
				break;
			}
			$left = $r->rate_remaining();
			if ( null !== $left && $left < self::RATE_RESERVE ) {
				// Leave headroom for on-demand lookups and Aivis-OS's own status fetch;
				// the continuation tick a minute later starts a fresh window.
				break;
			}
		}
		$state['pending'] = array_values( $pending );
		return $done;
	}

	/**
	 * Apply one lookup outcome to storage (R-01 / R-01a / serve).
	 *
	 * @param array<string,mixed> $biz
	 * @param list<string>|null   $known_chain_ids
	 * @return array<string,mixed>
	 */
	private function apply_lookup( string $url, Response $r, array $biz, string $sync_id, ?array $known_chain_ids, ?string $chain_context = null ): array {
		$key = UrlKey::of( $url );
		if ( [] === $known_chain_ids ) {
			// §07a: the page's language has no chain. Nothing may be stored for it,
			// whatever the API returned (#57). Remember the miss so on-demand lookups
			// do not retry every quarter hour.
			$this->options->record( ErrorCode::LANGUAGE_UNASSIGNED, 'no chain is assigned to this page\'s language; nothing stored' . ( $chain_context ? " ({$chain_context})" : '' ), $url );
			set_transient( 'aivis_os_miss_' . $key, 1, self::MISS_TTL );
			return [ 'ok' => false, 'action' => 'reject', 'code' => ErrorCode::LANGUAGE_UNASSIGNED ];
		}
		// R-01 needs confirmed reachability in the same run. If this 404 is the
		// first thing we heard from the API, ask /me once rather than assume.
		if ( 'url_gone' === $r->kind() && ! $this->api_reachable ) {
			$this->api_reachable = $this->client->reachable();
		}
		$local = $this->repository->find_by_key( $key );
		if ( Repository::admin_disabled( $local ) ) {
			// Whatever Aivis-OS answered: nothing is stored for, and nothing is written
			// over, a page an administrator disabled.
			return [ 'ok' => true, 'action' => 'disabled', 'code' => ErrorCode::ADMIN_DISABLED ];
		}
		if ( 'not_modified' === $r->kind() ) {
			// 304 to our own ETag (API-8): the stored document is the current one.
			if ( $local ) {
				$this->repository->mark_seen( $key, $sync_id );
			}
			return [ 'ok' => true, 'action' => 'keep' ];
		}
		$decision = Decision::from_lookup( $r, $this->api_reachable );

		switch ( $decision['action'] ) {
			case Action::SERVE:
				$v = Envelope::validate( $r->body );
				if ( ! $v['ok'] ) {
					$this->options->record( ErrorCode::SCHEMA_INVALID, implode( '; ', $v['errors'] ), $url );
					if ( $local ) {
						$this->repository->mark_hold( $key, ErrorCode::SCHEMA_INVALID, $sync_id );
					}
					return [ 'ok' => false, 'action' => 'hold', 'code' => ErrorCode::SCHEMA_INVALID ];
				}
				$b = Binding::check( $r->body, (string) $biz['business_id'], $this->options->allowed_hosts(), $known_chain_ids, $url, $chain_context );
				if ( ! $b['ok'] ) {
					$this->options->record( ErrorCode::SCOPE_MISMATCH, implode( '; ', $b['errors'] ), $url );
					return [ 'ok' => false, 'action' => 'reject', 'code' => ErrorCode::SCOPE_MISMATCH ];
				}
				try {
					$serialized = Serializer::serialize( (array) $r->body['jsonLd'] );
				} catch ( \Throwable $e ) {
					$this->options->record( ErrorCode::SCHEMA_INVALID, $e->getMessage(), $url );
					return [ 'ok' => false, 'action' => 'hold', 'code' => ErrorCode::SCHEMA_INVALID ];
				}
				$res = $this->repository->upsert_artifact(
					[
						'url_key'             => $key,
						'source_url'          => (string) $r->body['url'],
						'url_id'              => (string) $r->body['urlId'],
						'chain_id'            => (string) $r->body['chainId'],
						'business_id'         => (string) $r->body['businessId'],
						'language_code'       => (string) $r->body['languageCode'],
						'source_generated_at' => gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $r->body['generatedAt'] ) ),
						'source_stale'        => (bool) $r->body['stale'],
						'local_post_id'       => $this->post_id_for( $url ),
						'object_type'         => ( $ref = ObjectResolver::for_url( $url ) )['type'] ?? null,
						'object_id'           => $ref['id'] ?? null,
						'pipeline'            => $this->pipeline,
						'source_etag'         => $r->etag(),
						'sync_id'             => $sync_id,
					],
					$serialized
				);
				if ( null === $res ) {
					$this->options->record( ErrorCode::DB_WRITE, 'upsert failed', $url );
					return [ 'ok' => false, 'action' => 'hold', 'code' => ErrorCode::DB_WRITE ];
				}
				if ( $res['changed'] || $res['activated'] ) {
					$this->purge[] = $url;
					do_action( 'aivis_connector_artifact_changed', $url, $local['content_hash'] ?? '', $res['hash'] );
				}
				return [ 'ok' => true, 'action' => 'serve', 'changed' => $res['changed'] ];

			case Action::SUSPEND:
				if ( $local && empty( $local['suspended_at'] ) ) {
					$this->repository->suspend( $key, $sync_id );
					$this->purge[] = $url;
					$this->options->record( ErrorCode::RETRACTED, 'deleted upstream (url_not_found); injection suspended pending inventory confirmation', $url );
				} elseif ( ! $local ) {
					// Nothing to suspend: an unknown page. Remember the miss (§05).
					set_transient( 'aivis_os_miss_' . $key, 1, self::MISS_TTL );
				}
				return [ 'ok' => true, 'action' => 'suspend', 'rule' => 'R-01' ];

			case Action::DEACTIVATE:
				// 410 withdrawn (R-01b): explicit, so no confirmation round. The row
				// stays; a republish brings it back through the inventory.
				if ( $local && (int) $local['active'] === 1 ) {
					$this->repository->deactivate( $key, ErrorCode::RETRACTED );
					$this->purge[] = $url;
					$this->options->record( ErrorCode::RETRACTED, 'unpublished in Aivis-OS (410 withdrawn); injection stopped, cache purged — resumes when republished', $url );
				} elseif ( ! $local ) {
					set_transient( 'aivis_os_miss_' . $key, 1, self::MISS_TTL );
				}
				return [ 'ok' => true, 'action' => 'deactivate', 'rule' => 'R-01b' ];

			case Action::HOLD:
			default:
				if ( 'not_generated' === $decision['kind'] && 'v1' !== $this->pipeline ) {
					// §06a: every page is asked, so "no document yet" is the usual answer for
					// part of a site, not an event. The block the page has stays (R-01a); the
					// row is marked once and said once, and a page with nothing stored is
					// not reported at all.
					if ( $local && ErrorCode::NOT_GENERATED !== $local['last_error_code'] ) {
						$this->repository->mark_hold( $key, ErrorCode::NOT_GENERATED, $sync_id );
						$this->options->record( ErrorCode::NOT_GENERATED, sprintf( 'no %s document for this page yet; the block it has stays', Options::pipeline_label( $this->pipeline ) ), $url );
					} elseif ( $local ) {
						$this->repository->mark_seen( $key, $sync_id );
					}
					return [ 'ok' => true, 'action' => 'hold', 'rule' => $decision['rule'], 'kind' => $decision['kind'] ];
				}
				if ( $local ) {
					$code = match ( $decision['kind'] ) {
						'not_generated'  => ErrorCode::NOT_GENERATED,
						'auth'           => ErrorCode::AUTH_401,
						'account'        => ErrorCode::ACCOUNT_403,
						'throttled'      => ErrorCode::RATE_LIMITED,
						'client_too_old' => ErrorCode::CLIENT_TOO_OLD,
						'transport'      => ErrorCode::HTTP_TIMEOUT,
						default          => ErrorCode::HTTP_ERROR,
					};
					$this->repository->mark_hold( $key, $code, $sync_id );
				} elseif ( 'url_gone' === $decision['kind'] ) {
					set_transient( 'aivis_os_miss_' . $key, 1, self::MISS_TTL );
				}
				$this->note_failure( $r, $url );
				return [ 'ok' => true, 'action' => 'hold', 'rule' => $decision['rule'], 'kind' => $decision['kind'] ];
		}
	}

	/**
	 * One inventory row, reduced to what the sync keeps in state. Null when the
	 * row has no usable URL.
	 *
	 * @param array<string,mixed> $item
	 * @return array<string,mixed>|null
	 */
	private function compact_row( array $item, string $chain_id ): ?array {
		$url = (string) ( $item['url'] ?? '' );
		if ( '' === $url ) {
			return null;
		}
		try {
			UrlKey::of( $url );
		} catch ( \Throwable ) {
			return null;
		}
		return [
			'url'           => $url,
			'urlId'         => (string) ( $item['id'] ?? '' ),
			'chainId'       => '' !== (string) ( $item['chainId'] ?? '' ) ? (string) $item['chainId'] : $chain_id,
			'businessId'    => (string) ( $item['businessId'] ?? '' ),
			'languageCode'  => (string) ( $item['languageCode'] ?? '' ),
			'layer'         => (string) ( $item['layer'] ?? '' ),
			'captureStatus' => $item['captureStatus'] ?? null,
			'jsonLd'        => [
				'ready'        => ! empty( $item['jsonLd']['ready'] ),
				'stale'        => ! empty( $item['jsonLd']['stale'] ),
				'generatedAt'  => $item['jsonLd']['generatedAt'] ?? null,
				'suppressedAt' => $item['jsonLd']['suppressedAt'] ?? null,
			],
		];
	}

	/* ── phase 3: reconciliation and retirement ──────────────────────── */

	/**
	 * Rows the walk reports as unpublished (`suppressedAt`, R-02a) stop serving
	 * before any document is fetched. Idempotent: a tick that continues a run
	 * finds them already down.
	 *
	 * @param array<string,array<string,mixed>> $inventory
	 */
	private function deactivate_unpublished( array $inventory ): void {
		foreach ( $inventory as $key => $row ) {
			if ( empty( $row['jsonLd']['suppressedAt'] ) ) {
				continue;
			}
			$local = $this->repository->find_by_key( (string) $key );
			if ( $local && 1 === (int) $local['active'] ) {
				$this->repository->deactivate( (string) $key, ErrorCode::RETRACTED );
				$this->purge[] = (string) $row['url'];
				$this->options->record( ErrorCode::RETRACTED, 'unpublished in Aivis-OS; injection stopped, cache purged', (string) $row['url'] );
			}
		}
	}

	/**
	 * Rows the walk saw: apply R-02a and clear stale suspicions. Runs after a
	 * full walk and after a change-feed walk alike — a row that arrived is
	 * authoritative for itself.
	 *
	 * @param array<string,array<string,mixed>> $inventory
	 */
	private function reconcile_rows( array $inventory, string $sync_id ): void {
		foreach ( $inventory as $key => $row ) {
			$local = $this->repository->find_by_key( (string) $key );
			if ( null === $local ) {
				continue;
			}
			$d = Decision::from_inventory( true, $row, (int) $local['missing_complete_runs'], false, 'v1' === $this->pipeline );
			if ( Action::DEACTIVATE === $d['action'] && (int) $local['active'] === 1 ) {
				$this->repository->deactivate( (string) $key, ErrorCode::RETRACTED );
				$this->purge[] = (string) $row['url'];
				$this->options->record( ErrorCode::RETRACTED, ! empty( $row['jsonLd']['suppressedAt'] ) ? 'unpublished in Aivis-OS; injection stopped, cache purged' : 'no document and the capture is not running; injection stopped, cache purged', (string) $row['url'] );
			} elseif ( Action::SERVE === $d['action'] ) {
				if ( ! empty( $local['suspended_at'] ) ) {
					// Suspicion not confirmed: the URL is still in inventory and ready.
					$this->repository->unsuspend( (string) $key );
				}
				$this->repository->mark_seen( (string) $key, $sync_id );
			} else {
				$this->repository->mark_seen( (string) $key, $sync_id );
			}
		}
	}

	/**
	 * One row, outside a walk (API-5 refresh): the page is in inventory but has
	 * no document. R-02a for that row alone.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function apply_row( string $url, array $row, string $sync_id ): array {
		$key   = UrlKey::of( $url );
		$local = $this->repository->find_by_key( $key );
		$d     = Decision::from_inventory( true, $row, (int) ( $local['missing_complete_runs'] ?? 0 ), false, 'v1' === $this->pipeline );
		$capture = (string) ( $row['captureStatus'] ?? 'never captured' );
		if ( Action::DEACTIVATE === $d['action'] ) {
			if ( $local && (int) $local['active'] === 1 ) {
				$this->repository->deactivate( $key, ErrorCode::RETRACTED );
				$this->purge[] = $url;
			}
			$this->options->record( ErrorCode::RETRACTED, ! empty( $row['jsonLd']['suppressedAt'] ) ? 'unpublished in Aivis-OS; injection stopped, cache purged' : "no document and the capture is not running ({$capture}); injection stopped", $url );
			return [ 'ok' => true, 'action' => 'deactivate', 'rule' => 'R-02a' ];
		}
		if ( $local ) {
			$this->repository->mark_hold( $key, ErrorCode::NOT_GENERATED, $sync_id );
		} else {
			set_transient( 'aivis_os_miss_' . $key, 1, self::MISS_TTL );
		}
		$this->options->record( ErrorCode::NOT_GENERATED, "not generated yet (capture: {$capture}); nothing changed", $url );
		return [ 'ok' => true, 'action' => 'hold', 'rule' => 'R-02a' ];
	}

	/** Rows a complete full walk did NOT see: two authoritative absences retire (R-02). */
	private function retire_absent( string $business_id, string $sync_id ): int {
		$retired = 0;
		// A row whose chain is no longer assigned to a language is absent by the
		// admin's decision, not Aivis-OS's — it retires under its own code (§07a).
		$assigned  = $this->options->assigned_chain_ids();
		$summaries = (array) ( $this->options->sync_state()['chain_summaries'] ?? [] );
		foreach ( $this->repository->unseen_in_sync( $business_id, $sync_id ) as $local ) {
			$runs  = $this->repository->increment_missing( (string) $local['url_key'] );
			$chain = (string) $local['chain_id'];
			// Idle pipeline (ready/empty, or unknown): an absent URL is withdrawn, so
			// stop serving on the first authoritative absence and retire on the
			// second (#62). Building or re-ingesting: hold through the first.
			$idle = in_array( (string) ( $summaries[ $chain ]['state'] ?? 'ready' ), [ 'ready', 'empty' ], true );
			$d    = Decision::from_inventory( true, null, $runs - 1, $idle );
			if ( Action::SUSPEND === $d['action'] && (int) $local['active'] === 1 && empty( $local['suspended_at'] ) ) {
				$this->repository->suspend( (string) $local['url_key'], $sync_id );
				$this->purge[] = (string) $local['source_url'];
				$this->options->record( ErrorCode::RETRACTED, 'absent from a complete inventory; injection suspended, retires on the next absence', (string) $local['source_url'] );
			}
			if ( Action::RETIRE === $d['action'] ) {
				$code = in_array( $chain, $assigned, true ) ? ErrorCode::RETRACTED : ErrorCode::LANGUAGE_UNASSIGNED;
				$this->repository->retire( (string) $local['url_key'], $code );
				$this->purge[] = (string) $local['source_url'];
				$retired++;
			}
		}
		return $retired;
	}

	/* ── helpers ─────────────────────────────────────────────────────── */

	/** @param array<string,mixed> $state A change-feed walk is never authoritative for absence. */
	private function reconciles( array $state ): bool {
		return 'full' === (string) ( $state['mode'] ?? 'full' ) && self::is_reconciled( (array) ( $state['totals'] ?? [] ), (array) ( $state['chains'] ?? [] ) );
	}

	/**
	 * Authoritative = every chain walked to completion and seen == total.
	 *
	 * @param array<string,array{seen?:int,total?:int,complete?:bool}> $totals
	 * @param list<string> $chains
	 */
	public static function is_reconciled( array $totals, array $chains ): bool {
		if ( ! $chains ) {
			return false; // no chains at all is not vacuously authoritative
		}
		foreach ( $chains as $id ) {
			$t = $totals[ $id ] ?? null;
			if ( ! $t || empty( $t['complete'] ) || (int) ( $t['seen'] ?? -1 ) !== (int) ( $t['total'] ?? -2 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * §07a — persist the per-chain language disagreement for the Status screen
	 * and Site Health, and record one diagnostic per chain per run.
	 *
	 * @param array<string,array{aivis:string,assigned:string,count:int,url:string}> $mismatch
	 */
	private function note_language_mismatch( array $mismatch ): void {
		$this->options->patch_sync_state( [ 'language_mismatch' => $mismatch ] );
		foreach ( $mismatch as $chain_id => $m ) {
			$this->options->record(
				ErrorCode::LANGUAGE_MISMATCH,
				sprintf( 'chain %s is assigned to %s but Aivis-OS reports %d of its pages as %s', $chain_id, $m['assigned'], (int) $m['count'], $m['aivis'] ),
				(string) $m['url']
			);
		}
	}

	private function flush_purges(): void {
		$urls = array_values( array_unique( $this->purge ) );
		$this->purge = [];
		if ( ! $urls ) {
			return;
		}
		$result = $this->cache->adapter()->purge_urls( $urls );
		$this->options->patch_sync_state( [ 'last_purge' => [ 'state' => $result->state, 'count' => count( $urls ), 'at' => time() ] ] );
		foreach ( $urls as $u ) {
			$pid = $this->post_id_for( $u );
			if ( $pid ) {
				clean_post_cache( $pid );
			}
		}
		do_action( 'aivis_connector_purge_urls', $urls, [ 'state' => $result->state ] );
	}

	private function post_id_for( string $url ): ?int {
		$id = (int) url_to_postid( $url );
		return $id > 0 ? $id : null;
	}

	private function note_failure( Response $r, string $ctx ): void {
		$kind = $r->kind();
		$code = match ( $kind ) {
			'auth'           => ErrorCode::AUTH_401,
			'account'        => ErrorCode::ACCOUNT_403,
			'throttled'      => ErrorCode::RATE_LIMITED,
			'client_too_old' => ErrorCode::CLIENT_TOO_OLD,
			'transport'      => '' !== $r->transport_error ? ErrorCode::HTTP_TIMEOUT : ErrorCode::HTTP_ERROR,
			'not_generated'  => ErrorCode::NOT_GENERATED,
			'url_gone',
			'withdrawn'      => ErrorCode::RETRACTED,
			default          => ErrorCode::HTTP_ERROR,
		};
		if ( 'client_too_old' === $kind ) {
			return; // the client recorded it once, with the minimum version
		}
		if ( 'ok' !== $kind ) {
			$detail = '' !== $r->code() ? $r->code() . ': ' . $r->message() : ( $r->message() ?: $r->transport_error ?: ( 'HTTP ' . $r->status ) );
			$this->options->record( $code, $detail, $ctx );
		}
	}

	/**
	 * §06a — does the selected instance offer this run's pipeline? Unknown
	 * (no response announced a contract version yet) counts as yes: a route an
	 * instance does not have answers a 404 we cannot attribute, which holds.
	 * A known "no" is said once and asks nothing; what is served stays served.
	 */
	private function pipeline_offered(): bool {
		$noted = ! empty( $this->options->sync_state()['pipeline_unavailable'] );
		if ( false !== $this->options->pipeline_available( $this->pipeline ) ) {
			if ( $noted ) {
				$this->options->patch_sync_state( [ 'pipeline_unavailable' => false ] );
			}
			return true;
		}
		if ( ! $noted ) {
			$this->options->patch_sync_state( [ 'pipeline_unavailable' => true ] );
			$this->options->record(
				ErrorCode::PIPELINE_UNAVAILABLE,
				sprintf( '%1$s needs API contract %2$s; this instance reports %3$s. Nothing is fetched and what is served stays served', Options::pipeline_label( $this->pipeline ), Options::PIPELINE_MIN_CONTRACT[ $this->pipeline ] ?? '?', $this->options->api_info()['version'] )
			);
		}
		return false;
	}

	/**
	 * The ETag to offer for a page (API-8), or null. Only where every page is
	 * asked on every run (§06a), only for a healthy block, and only the ETag of
	 * a document the same pipeline built: the other route would compare it with
	 * another document.
	 */
	private function etag_for( string $url_key ): ?string {
		if ( 'v1' === $this->pipeline ) {
			return null;
		}
		$local = $this->repository->find_by_key( $url_key );
		if ( null === $local || (string) ( $local['pipeline'] ?? 'v1' ) !== $this->pipeline || 1 !== (int) $local['active'] || ! empty( $local['suspended_at'] ) || ! empty( $local['retired_at'] ) || null !== $local['last_error_code'] ) {
			return null;
		}
		$etag = (string) ( $local['source_etag'] ?? '' );
		return '' !== $etag ? $etag : null;
	}

	private function host_matches( string $a, string $b ): bool {
		$strip = static fn( string $h ): string => preg_replace( '/^www\./', '', strtolower( $h ) ) ?? $h;
		return $strip( $a ) === $strip( $b );
	}

	private function over_budget(): bool {
		return ( microtime( true ) - $this->started ) > self::TIME_BUDGET_S;
	}
}
