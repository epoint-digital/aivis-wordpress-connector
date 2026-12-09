<?php
/**
 * Typed access to the plugin's options and constants.
 *
 * Every option is stored with autoload=false (§05): none of them is needed
 * on the public render path, which reads only the artifact table.
 *
 * @package AivisOS
 */

declare( strict_types=1 );

namespace AivisOS\Storage;

final class Options {

	/** Production. Dev/staging override via the AIVIS_API_BASE_URL constant (Q-01). */
	public const DEFAULT_API_BASE = 'https://app.aivis-os.com';

	/**
	 * The two Aivis-OS instances a site may talk to (Q-01). A closed list on
	 * purpose: the bearer token goes to whichever is selected and nowhere
	 * else, so this is a switch, never a free URL field.
	 */
	public const ENVIRONMENTS = [
		'production' => 'https://app.aivis-os.com',
		'test'       => 'https://aivis-new.dev.onepoint.ro',
	];
	public const DIAGNOSTICS_CAP  = 100;

	/* ── token (§13) ──────────────────────────────────────────────────── */

	/** 'constant' | 'option' | 'none' */
	public function token_source(): string {
		if ( defined( 'AIVIS_API_TOKEN' ) && is_string( AIVIS_API_TOKEN ) && '' !== AIVIS_API_TOKEN ) {
			return 'constant';
		}
		return '' !== (string) get_option( 'aivis_os_token', '' ) ? 'option' : 'none';
	}

	/** Never log, echo or expose the return value (WP-I6). */
	public function token(): string {
		if ( 'constant' === $this->token_source() ) {
			return (string) AIVIS_API_TOKEN;
		}
		return (string) get_option( 'aivis_os_token', '' );
	}

	public function set_token( string $token ): void {
		if ( '' === $token ) {
			delete_option( 'aivis_os_token' );
			return;
		}
		update_option( 'aivis_os_token', $token, false );
	}

	/** Safe display handle: prefix and last four, never the middle. */
	public function token_display(): string {
		$t = $this->token();
		if ( strlen( $t ) < 12 ) {
			return '' === $t ? '' : 'aivis_…';
		}
		return 'aivis_…' . substr( $t, -4 );
	}

	/**
	 * The last connection test. `bound` and the business fields come from
	 * `/me` on a business-bound token (API-1); `failure` says why the last
	 * test did not pass — kind, HTTP status, detail, and the host contacted.
	 *
	 * @return array{valid:bool|null, token_name:string, email:string, bound:bool, business_id:string, business_name:string, business_base_url:string, permissions:list<string>, failure:array{kind:string,status:int,detail:string,host:string}|null, checked_at:int}
	 */
	public function token_status(): array {
		$d = (array) get_option( 'aivis_os_token_status', [] );
		$f = $d['failure'] ?? null;
		return [
			'valid'             => $d['valid'] ?? null,
			'token_name'        => (string) ( $d['token_name'] ?? '' ),
			'email'             => (string) ( $d['email'] ?? '' ),
			'bound'             => ! empty( $d['bound'] ),
			'business_id'       => (string) ( $d['business_id'] ?? '' ),
			'business_name'     => (string) ( $d['business_name'] ?? '' ),
			'business_base_url' => (string) ( $d['business_base_url'] ?? '' ),
			'permissions'       => array_values( array_map( 'strval', (array) ( $d['permissions'] ?? [] ) ) ),
			'failure'           => is_array( $f ) ? [
				'kind'   => (string) ( $f['kind'] ?? '' ),
				'status' => (int) ( $f['status'] ?? 0 ),
				'detail' => (string) ( $f['detail'] ?? '' ),
				'host'   => (string) ( $f['host'] ?? '' ),
			] : null,
			'checked_at'        => (int) ( $d['checked_at'] ?? 0 ),
		];
	}

	/**
	 * @param array<string,mixed> $extra bound, business_id, business_name, business_base_url, permissions, failure.
	 */
	public function set_token_status( ?bool $valid, string $token_name = '', string $email = '', array $extra = [] ): void {
		update_option(
			'aivis_os_token_status',
			$extra + [
				'valid'      => $valid,
				'token_name' => $token_name,
				'email'      => $email,
				'checked_at' => time(),
			],
			false
		);
	}

	/**
	 * Record what `/me` said (contract ≥ 1.3.0): a bound token names its one
	 * business and reads nothing else; an account-wide token has an email.
	 *
	 * @param array<string,mixed> $me
	 */
	public function set_token_status_from_me( array $me ): void {
		$biz = is_array( $me['business'] ?? null ) ? $me['business'] : [];
		$this->set_token_status(
			true,
			(string) ( $me['tokenName'] ?? '' ),
			(string) ( $me['email'] ?? '' ),
			[
				'bound'             => '' !== (string) ( $me['businessId'] ?? '' ),
				'business_id'       => (string) ( $me['businessId'] ?? '' ),
				'business_name'     => (string) ( $biz['name'] ?? '' ),
				'business_base_url' => (string) ( $biz['baseUrl'] ?? '' ),
				'permissions'       => array_values( array_filter( array_map( 'strval', (array) ( $me['permissions'] ?? [] ) ) ) ),
				'failure'           => null,
			]
		);
	}

	/* ── contract observed on the wire (§03) ──────────────────────────── */

	/**
	 * @return array{version:string, min_client:string, too_old:bool, next_min_client:?array{version:string,effective_from:string}, rate_limit:?array{limit:int,window:int}, seen_at:int}
	 */
	public function api_info(): array {
		$d = (array) get_option( 'aivis_os_api_info', [] );
		$n = $d['next_min_client'] ?? null;
		$r = $d['rate_limit'] ?? null;
		return [
			'version'         => (string) ( $d['version'] ?? '' ),
			'min_client'      => (string) ( $d['min_client'] ?? '' ),
			'too_old'         => ! empty( $d['too_old'] ),
			'next_min_client' => is_array( $n ) && '' !== (string) ( $n['version'] ?? '' ) ? [ 'version' => (string) $n['version'], 'effective_from' => (string) ( $n['effective_from'] ?? '' ) ] : null,
			'rate_limit'      => is_array( $r ) ? [ 'limit' => (int) ( $r['limit'] ?? 0 ), 'window' => (int) ( $r['window'] ?? 0 ) ] : null,
			'seen_at'         => (int) ( $d['seen_at'] ?? 0 ),
		];
	}

	/** @param array<string,mixed> $patch */
	public function set_api_info( array $patch ): void {
		update_option( 'aivis_os_api_info', $patch + (array) get_option( 'aivis_os_api_info', [] ), false );
	}

	/**
	 * Is this connector below the minimum the instance announced (§03)? Null
	 * when nothing was announced yet.
	 */
	public function client_too_old(): ?bool {
		$info = $this->api_info();
		if ( '' === $info['min_client'] ) {
			// A 426 without a minimum header: too old until a later response says otherwise.
			return $info['too_old'] ? true : null;
		}
		// The flag alone does not decide: after a plugin update the version comparison must win.
		return version_compare( AIVIS_OS_VERSION, $info['min_client'], '<' );
	}

	/* ── API base (§03) ───────────────────────────────────────────────── */

	/**
	 * The API base: the AIVIS_API_BASE_URL constant when defined (a custom
	 * host, development only), otherwise the selected environment. Never a
	 * free-text setting — an arbitrary endpoint would receive the bearer token.
	 */
	public function api_base(): string {
		if ( 'constant' === $this->api_base_source() ) {
			return rtrim( (string) AIVIS_API_BASE_URL, '/' );
		}
		return self::ENVIRONMENTS[ $this->environment() ];
	}

	/** 'constant' | 'setting' */
	public function api_base_source(): string {
		return defined( 'AIVIS_API_BASE_URL' ) && is_string( AIVIS_API_BASE_URL ) && '' !== AIVIS_API_BASE_URL ? 'constant' : 'setting';
	}

	/** 'production' | 'test' — the selected Aivis-OS instance (Settings → Connection). */
	public function environment(): string {
		$e = (string) get_option( 'aivis_os_environment', 'production' );
		return isset( self::ENVIRONMENTS[ $e ] ) ? $e : 'production';
	}

	public function set_environment( string $environment ): void {
		if ( isset( self::ENVIRONMENTS[ $environment ] ) ) {
			update_option( 'aivis_os_environment', $environment, false );
		}
	}

	public static function environment_label( string $environment ): string {
		return 'test' === $environment ? 'Test' : 'Production';
	}

	public static function environment_host( string $environment ): string {
		return (string) wp_parse_url( self::ENVIRONMENTS[ $environment ] ?? self::DEFAULT_API_BASE, PHP_URL_HOST );
	}

	/**
	 * How an API host is named in anything a person reads (§11). The two
	 * Aivis-OS instances are named by their environment, never by address;
	 * the addresses live in ENVIRONMENTS and nowhere in the interface. A
	 * custom host set through AIVIS_API_BASE_URL is the site's own and is shown.
	 */
	public static function instance_label( string $host ): string {
		foreach ( self::ENVIRONMENTS as $key => $url ) {
			if ( '' !== $host && 0 === strcasecmp( (string) wp_parse_url( $url, PHP_URL_HOST ), $host ) ) {
				return 'test' === $key ? __( 'the Test environment', 'aivis-os' ) : __( 'the Production environment', 'aivis-os' );
			}
		}
		return $host;
	}

	/** The same rule for free text: transport errors echo the address they could not reach. */
	public static function name_instances( string $text ): string {
		foreach ( self::ENVIRONMENTS as $url ) {
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );
			$text = str_ireplace( [ $url, $host ], self::instance_label( $host ), $text );
		}
		return $text;
	}

	/* ── pipeline (§06a) ──────────────────────────────────────────────── */

	/**
	 * Which pipeline's JSON-LD this site delivers. `v1` is the standard
	 * pipeline. `v2` is the Universal Pipeline, which Aivis-OS runs beside it
	 * and serves on routes of its own from contract 1.11.0.
	 */
	public const PIPELINES = [ 'v1', 'v2' ];
	/** The contract version from which an instance offers a pipeline. */
	public const PIPELINE_MIN_CONTRACT = [ 'v2' => '1.11.0' ];

	public function pipeline(): string {
		$p = (string) get_option( 'aivis_os_pipeline', 'v1' );
		return in_array( $p, self::PIPELINES, true ) ? $p : 'v1';
	}

	/** @return bool True when the choice changed. */
	public function set_pipeline( string $pipeline ): bool {
		if ( ! in_array( $pipeline, self::PIPELINES, true ) || $pipeline === $this->pipeline() ) {
			return false;
		}
		update_option( 'aivis_os_pipeline', $pipeline, false );
		return true;
	}

	public static function pipeline_label( string $pipeline ): string {
		return 'v2' === $pipeline ? __( 'Universal Pipeline (V2)', 'aivis-os' ) : __( 'Standard pipeline (V1)', 'aivis-os' );
	}

	/**
	 * Whether the selected instance offers a pipeline: true, false, or null
	 * while no response has announced its contract version yet.
	 */
	public function pipeline_available( string $pipeline ): ?bool {
		if ( ! in_array( $pipeline, self::PIPELINES, true ) ) {
			return false;
		}
		$min = self::PIPELINE_MIN_CONTRACT[ $pipeline ] ?? null;
		if ( null === $min ) {
			return true;
		}
		$have = $this->api_info()['version'];
		return '' === $have ? null : version_compare( $have, $min, '>=' );
	}

	/* ── business binding (§06, §07) ─────────────────────────────────── */

	/** @return array{business_id:string, business_name:string, base_url:string, allowed_hosts:list<string>, chains:array<string,string>} */
	public function business(): array {
		$d = (array) get_option( 'aivis_os_business', [] );
		return [
			'business_id'   => (string) ( $d['business_id'] ?? '' ),
			'business_name' => (string) ( $d['business_name'] ?? '' ),
			'base_url'      => (string) ( $d['base_url'] ?? '' ),
			'allowed_hosts' => array_values( array_filter( array_map( 'strval', (array) ( $d['allowed_hosts'] ?? [] ) ) ) ),
			'chains'        => self::clean_chain_map( (array) ( $d['chains'] ?? [] ) ),
		];
	}

	public function set_business( string $id, string $name, string $base_url, array $allowed_hosts ): void {
		$prev = $this->business();
		update_option(
			'aivis_os_business',
			[
				'business_id'   => $id,
				'business_name' => $name,
				'base_url'      => $base_url,
				'allowed_hosts' => array_values( array_unique( array_map( 'strtolower', array_map( 'strval', $allowed_hosts ) ) ) ),
				// Chain assignments belong to a business; binding a different one starts over.
				'chains'        => $prev['business_id'] === $id ? $prev['chains'] : [],
			],
			false
		);
	}

	/* ── §07a chain → language assignment ───────────────────────────── */

	/**
	 * Each chain is one language in Aivis-OS. This is the admin's statement of
	 * which WordPress language each chain's pages are in.
	 *
	 * @return array<string,string> chain_id => language code (normalised)
	 */
	public function chain_languages(): array {
		return $this->business()['chains'];
	}

	/** @param array<string,string> $map chain_id => language code; '' unassigns. */
	public function set_chain_languages( array $map ): void {
		$d           = (array) get_option( 'aivis_os_business', [] );
		$d['chains'] = self::clean_chain_map( $map );
		update_option( 'aivis_os_business', $d, false );
	}

	/** @return list<string> chain ids assigned to any language — the only chains that sync. */
	public function assigned_chain_ids(): array {
		return array_keys( $this->chain_languages() );
	}

	/** @return list<string> chains assigned to this language (region-insensitive). */
	public function chains_for_language( string $code ): array {
		$out = [];
		foreach ( $this->chain_languages() as $chain => $lang ) {
			if ( \AivisOS\Delivery\Language::same( $lang, $code ) ) {
				$out[] = $chain;
			}
		}
		return $out;
	}

	public function language_for_chain( string $chain_id ): ?string {
		return $this->chain_languages()[ $chain_id ] ?? null;
	}

	/** @param array<mixed,mixed> $map @return array<string,string> */
	private static function clean_chain_map( array $map ): array {
		$out = [];
		foreach ( $map as $chain => $lang ) {
			$chain = trim( (string) $chain );
			$lang  = \AivisOS\Delivery\Language::normalize( (string) $lang );
			if ( '' !== $chain && '' !== $lang ) {
				$out[ $chain ] = $lang;
			}
		}
		return $out;
	}

	public function clear_business(): void {
		delete_option( 'aivis_os_business' );
	}

	/** Hosts this site answers to: home_url, site_url, plus configured aliases. */
	public function allowed_hosts(): array {
		$biz   = $this->business();
		$hosts = $biz['allowed_hosts'];
		// This site's own hosts, and the bound business's host as Aivis-OS knows it —
		// with the www/non-www twin of each, the one variant that arises from
		// ordinary WordPress configuration rather than from a different page.
		foreach ( [ home_url(), site_url(), $biz['base_url'] ] as $u ) {
			$h = is_string( $u ) && '' !== $u ? wp_parse_url( $u, PHP_URL_HOST ) : null;
			if ( is_string( $h ) && '' !== $h ) {
				$h       = strtolower( $h );
				$hosts[] = $h;
				$hosts[] = str_starts_with( $h, 'www.' ) ? substr( $h, 4 ) : 'www.' . $h;
			}
		}
		// Language subdomains (de.example.com) are this site too (§07a). A
		// separate domain per language is not: that needs its own business.
		foreach ( \AivisOS\Delivery\Language::hosts() as $h ) {
			$hosts[] = $h;
		}
		/**
		 * Filter the hosts an artifact's URL may name.
		 *
		 * @param list<string> $hosts Lower-cased host names.
		 */
		$hosts = (array) apply_filters( 'aivis_connector_allowed_hosts', array_values( array_unique( $hosts ) ) );
		return array_values( array_unique( array_map( 'strtolower', array_map( 'strval', $hosts ) ) ) );
	}

	public function site_host(): string {
		$h = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $h ) ? strtolower( $h ) : '';
	}

	/** The domain rule (§06): equal hosts modulo a leading www. Empty never matches. */
	public static function same_host( string $a, string $b ): bool {
		$s = static fn( string $h ): string => (string) preg_replace( '/^www\./', '', strtolower( trim( $h ) ) );
		return '' !== $s( $a ) && $s( $a ) === $s( $b );
	}

	/* ── delivery (§09) ──────────────────────────────────────────────── */

	public function injection_enabled(): bool {
		$d = (array) get_option( 'aivis_os_delivery', [] );
		return (bool) ( $d['enabled'] ?? true );
	}

	/** §05 on-demand miss lookups. Off by default: on a large site every unknown URL would write a transient. */
	public function on_demand_enabled(): bool {
		$d = (array) get_option( 'aivis_os_delivery', [] );
		return (bool) ( $d['on_demand'] ?? false );
	}

	public function set_on_demand_enabled( bool $on ): void {
		$d              = (array) get_option( 'aivis_os_delivery', [] );
		$d['on_demand'] = $on;
		update_option( 'aivis_os_delivery', $d, false );
	}

	public function set_injection_enabled( bool $on ): void {
		$d            = (array) get_option( 'aivis_os_delivery', [] );
		$d['enabled'] = $on;
		update_option( 'aivis_os_delivery', $d, false );
	}

	/* ── sync (§05 Cron, §06) ────────────────────────────────────────── */

	/** Seconds between syncs; 0 = manual only. */
	public function sync_interval(): int {
		$d       = (array) get_option( 'aivis_os_sync_state', [] );
		$seconds = (int) ( $d['interval'] ?? 900 );
		/**
		 * Filter the sync interval in seconds.
		 *
		 * @param int $seconds Interval; 0 disables scheduled syncs.
		 */
		return max( 0, (int) apply_filters( 'aivis_connector_sync_interval', $seconds ) );
	}

	public function set_sync_interval( int $seconds ): void {
		$this->patch_sync_state( [ 'interval' => max( 0, $seconds ) ] );
	}

	/** @return array<string,mixed> */
	public function sync_state(): array {
		return (array) get_option( 'aivis_os_sync_state', [] );
	}

	/**
	 * §11b — listed pages that no longer exist on this site, by url_key:
	 * `url`, `reason` (deleted | unpublished | not_found), `since`. Longest
	 * gone first.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function gone_pages(): array {
		$out = [];
		foreach ( (array) ( $this->sync_state()['gone'] ?? [] ) as $key => $g ) {
			if ( is_array( $g ) && '' !== (string) ( $g['url'] ?? '' ) ) {
				$out[ (string) $key ] = $g;
			}
		}
		// Longest gone first: the entries Aivis-OS has had most time to act on.
		uasort( $out, static fn( array $a, array $b ): int => [ (int) ( $a['since'] ?? 0 ), (string) $a['url'] ] <=> [ (int) ( $b['since'] ?? 0 ), (string) $b['url'] ] );
		return $out;
	}

	/** @param array<string,mixed> $patch */
	public function patch_sync_state( array $patch ): void {
		$d = array_merge( $this->sync_state(), $patch );
		update_option( 'aivis_os_sync_state', $d, false );
	}

	/* ── cache (§10) ─────────────────────────────────────────────────── */

	public function cache_adapter(): string {
		$d = (array) get_option( 'aivis_os_delivery', [] );
		return (string) ( $d['cache_adapter'] ?? 'auto' );
	}

	public function set_cache_adapter( string $slug ): void {
		$d                  = (array) get_option( 'aivis_os_delivery', [] );
		$d['cache_adapter'] = $slug;
		update_option( 'aivis_os_delivery', $d, false );
	}

	/* ── diagnostics ring buffer (§05) ───────────────────────────────── */

	/** @return list<array{t:int, code:string, message:string, url:string}> */
	public function diagnostics(): array {
		return array_values( (array) get_option( 'aivis_os_diagnostics', [] ) );
	}

	public function record( string $code, string $message, string $url = '' ): void {
		$d   = $this->diagnostics();
		$d[] = [
			't'       => time(),
			'code'    => $code,
			'message' => $this->redact( $message ),
			'url'     => $url,
		];
		if ( count( $d ) > self::DIAGNOSTICS_CAP ) {
			$d = array_slice( $d, -self::DIAGNOSTICS_CAP );
		}
		update_option( 'aivis_os_diagnostics', $d, false );
	}

	public function clear_diagnostics(): void {
		delete_option( 'aivis_os_diagnostics' );
	}

	/** Bearer-shaped strings never reach the diagnostics (WP-I6). The status key matches too, by design. */
	public function redact( string $s ): string {
		return (string) preg_replace( '/aivis_[A-Za-z0-9_\-]{8,}/', 'aivis_[redacted]', $s );
	}

	/* ── structured-data conflicts (§09a) ────────────────────────────── */

	/** @return array{fingerprint:string, scanned_at:int, pages_scanned:int, items:array<string,array<string,mixed>>, acknowledged:?string, plugins:list<string>} */
	public function conflicts(): array {
		$d = (array) get_option( 'aivis_os_conflicts', [] );
		return [
			'fingerprint'   => (string) ( $d['fingerprint'] ?? '' ),
			'scanned_at'    => (int) ( $d['scanned_at'] ?? 0 ),
			'pages_scanned' => (int) ( $d['pages_scanned'] ?? 0 ),
			'items'         => (array) ( $d['items'] ?? [] ),
			'acknowledged'  => isset( $d['acknowledged'] ) ? (string) $d['acknowledged'] : null,
			'plugins'       => array_values( (array) ( $d['plugins'] ?? [] ) ),
		];
	}

	/** @param array<string,mixed> $patch */
	public function patch_conflicts( array $patch ): void {
		update_option( 'aivis_os_conflicts', array_merge( $this->conflicts(), $patch ), false );
	}

	/** Override: silence the red warning for exactly this conflict set. */
	public function acknowledge_conflicts(): void {
		$this->patch_conflicts( [ 'acknowledged' => $this->conflicts()['fingerprint'] ] );
	}

	public function conflicts_unacknowledged(): bool {
		$c = $this->conflicts();
		return '' !== $c['fingerprint'] && $c['acknowledged'] !== $c['fingerprint'];
	}


	/* ── status for Aivis-OS (§11a) — fetched, never pushed ─────────────── */

	public const STATUS_KEY_PREFIX = 'aivis_status_';

	/**
	 * The read-only key Aivis-OS presents to fetch this site's publishing status.
	 * Issued here, entered in Aivis-OS by the admin. Empty = endpoint disabled.
	 * It is not the API token and reaches nothing but the status document.
	 */
	public function status_key(): string {
		return (string) get_option( 'aivis_os_status_key', '' );
	}

	/** Generate one if none exists (activation, first Settings render). */
	public function ensure_status_key(): string {
		$k = $this->status_key();
		if ( '' === $k && ! get_option( 'aivis_os_status_disabled', false ) ) {
			$k = $this->regenerate_status_key();
		}
		return $k;
	}

	public function regenerate_status_key(): string {
		$k = self::STATUS_KEY_PREFIX . wp_generate_password( 40, false, false );
		update_option( 'aivis_os_status_key', $k, false );
		delete_option( 'aivis_os_status_disabled' );
		return $k;
	}

	public function disable_status_key(): void {
		delete_option( 'aivis_os_status_key' );
		update_option( 'aivis_os_status_disabled', true, false );
	}

	/* ── uninstall ───────────────────────────────────────────────────── */

	public function keep_data_on_uninstall(): bool {
		return (bool) get_option( 'aivis_os_uninstall_retention', false );
	}

	public function set_keep_data_on_uninstall( bool $keep ): void {
		update_option( 'aivis_os_uninstall_retention', $keep, false );
	}
}
