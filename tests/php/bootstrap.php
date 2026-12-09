<?php
/**
 * Test bootstrap: a small, honest stand-in for the WordPress functions the
 * classes under test touch. There is no WordPress install in CI; what these
 * tests prove is the plugin's own logic, not WordPress.
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'AIVIS_OS_VERSION', '1.2.0' );
define( 'AIVIS_OS_BASENAME', 'aivis-os/aivis-os.php' );
define( 'AIVIS_OS_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'AIVIS_OS_URL', 'https://example.com/wp-content/plugins/aivis-os/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );
define( 'OBJECT', 'OBJECT' );

require dirname( __DIR__, 2 ) . '/src/autoload.php';
require __DIR__ . '/stubs/wp-cli.php';

/** Minimal $wpdb: enough for Repository to run its SQL without a database. */
final class WPDBStub {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public array $rows = [];
	/** Scripted return values for query() (shifted in order); 0 when exhausted. */
	public array $query_results = [];
	/** Scripted return values for get_var() (shifted in order); null when exhausted. */
	public array $vars = [];
	public function prepare( string $sql, mixed ...$args ): string { return vsprintf( str_replace( [ '%s', '%d' ], [ "'%s'", '%d' ], $sql ), array_map( fn( $a ) => is_array( $a ) ? $a[0] : $a, $args ) ); }
	public function get_row( string $sql, mixed $out = null ): ?array { $this->queries[] = $sql; return $this->rows[0] ?? null; }
	public function get_results( string $sql, mixed $out = null ): array { $this->queries[] = $sql; return $this->rows; }
	public function get_var( string $sql ): ?string { $this->queries[] = $sql; return $this->vars ? array_shift( $this->vars ) : null; }
	public function get_col( string $sql ): array { $this->queries[] = $sql; return array_values( array_map( fn( $r ) => (string) reset( $r ), $this->rows ) ); }
	public array $queries = [];
	/** Unscripted: an INSERT IGNORE claim succeeds (the lock is free), everything else affects 0 rows. */
	public function query( string $sql ): int|bool { $this->queries[] = $sql; if ( $this->query_results ) { return array_shift( $this->query_results ); } return str_starts_with( ltrim( $sql ), 'INSERT IGNORE' ) ? 1 : 0; }
	public array $writes = [];
	/** Writes refused because a value does not fit its column: [ kind, column, value ]. */
	public array $refused = [];
	/**
	 * What the real wpdb does and a stub that accepts everything hides (#84): a
	 * string longer than its char/varchar column is not truncated, the whole
	 * write is refused. Column lengths are read from the plugin's own schema.
	 */
	private function fits( string $kind, array $d ): bool {
		static $lengths = null;
		if ( null === $lengths ) {
			preg_match_all( '/^\s*([a-z_]+) (?:var)?char\((\d+)\)/m', (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Storage/Schema.php' ), $m, PREG_SET_ORDER );
			$lengths = array_column( $m, 2, 1 );
		}
		foreach ( $d as $column => $value ) {
			if ( is_string( $value ) && isset( $lengths[ $column ] ) && strlen( $value ) > (int) $lengths[ $column ] ) {
				$this->refused[] = [ $kind, $column, $value ];
				return false;
			}
		}
		return true;
	}
	public function update( string $t, array $d, array $w, mixed $f = null, mixed $wf = null ): int|false { if ( ! $this->fits( 'update', $d ) ) { return false; } $this->writes[] = [ 'update', $d, $w ]; return 1; }
	public function insert( string $t, array $d, mixed $f = null ): int|false { if ( ! $this->fits( 'insert', $d ) ) { return false; } $this->writes[] = [ 'insert', $d, [] ]; return 1; }
	public function get_charset_collate(): string { return ''; }
}
$GLOBALS['wpdb'] = new WPDBStub();

final class WPStub {
	public static array $options = [];
	public static array $transients = [];
	public static array $site_transients = [];
	public static array $http_queue = [];
	public static array $http_log = [];
	public static array $scheduled = [];
	public static array $flags = [];
	public static array $filters = [];
	public static array $mail = [];
	public static string $home = 'https://example.com';
	public static string $locale = 'de_DE';
	/** hook => value or Closure(value, ...args) — what apply_filters answers. */
	public static array $filter_values = [];
	/** url => post id, for url_to_postid(). */
	public static array $post_ids = [];
	public static array $rest_routes = [];
	/** Object model for get_permalink / get_term_link / archives (see stubs below). */
	public static array $objects = [];
	/** 'HEAD <url>' or 'GET <url>' => status code, or 'error': what the site itself answers over loopback (§11b). */
	public static array $site_answers = [];

	public static function reset(): void {
		self::$options = self::$transients = self::$site_transients = self::$http_queue = self::$http_log = self::$scheduled = self::$flags = self::$filters = self::$mail = self::$filter_values = self::$post_ids = self::$rest_routes = self::$objects = self::$site_answers = [];
		self::$home   = 'https://example.com';
		self::$locale = 'de_DE';
		\AivisOS\Delivery\Language::$force_provider = null;
		$GLOBALS['wpdb']->rows = [];
		$GLOBALS['wpdb']->queries = [];
		$GLOBALS['wpdb']->writes = [];
		$GLOBALS['wpdb']->refused = [];
		$GLOBALS['wpdb']->query_results = [];
		$GLOBALS['wpdb']->vars = [];
	}
	public static function queue( int $status, mixed $body, array $headers = [] ): void {
		self::$http_queue[] = [
			'response' => [ 'code' => $status, 'message' => '' ],
			'headers'  => $headers + [ 'content-type' => 'application/json' ],
			'body'     => is_string( $body ) ? $body : json_encode( $body ),
		];
	}
	public static function queue_error( string $msg ): void {
		self::$http_queue[] = new WP_Error( 'http_request_failed', $msg );
	}
}

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}
class WP_REST_Request {
	public function __construct( private array $headers = [], private array $params = [] ) {}
	public function get_header( string $k ): ?string { return $this->headers[ strtolower( $k ) ] ?? null; }
	public function get_param( string $k ): mixed { return $this->params[ $k ] ?? null; }
}
class WP_REST_Response {
	public array $headers = [];
	public function __construct( public mixed $data = null, public int $status = 200 ) {}
	public function header( string $k, string $v ): void { $this->headers[ $k ] = $v; }
	public function get_data(): mixed { return $this->data; }
}
function register_rest_route( string $ns, string $route, array $args ): bool { WPStub::$rest_routes[ $ns . $route ] = $args; return true; }
function rest_url( string $path = '' ): string { return WPStub::$home . '/wp-json/' . ltrim( $path, '/' ); }
if ( ! class_exists( 'WP_Post' ) ) { class WP_Post { public int $ID = 0; public string $post_type = 'post'; public string $post_status = 'publish'; public function __construct( int $id = 0 ) { $this->ID = $id; } } }
if ( ! class_exists( 'WP_Term' ) ) { class WP_Term { public int $term_id = 0; public string $taxonomy = 'category'; public string $slug = ''; public function __construct( int $id = 0, string $tax = 'category', string $slug = '' ) { $this->term_id = $id; $this->taxonomy = $tax; $this->slug = $slug; } } }
/** Object model stubs: WPStub::$objects = [ 'posts' => [id => url], 'terms' => [id => [tax, slug, url]], 'archives' => [type => url], 'taxonomies' => [name => slug] ] */
function get_permalink( mixed $post = 0 ): string|false { $id = is_object( $post ) ? (int) $post->ID : (int) $post; return WPStub::$objects['posts'][ $id ] ?? false; }
function get_term_link( mixed $term, string $tax = '' ): mixed { $id = is_object( $term ) ? (int) $term->term_id : (int) $term; return WPStub::$objects['terms'][ $id ][2] ?? new WP_Error( 'invalid_term', 'no term' ); }
function get_term_by( string $field, mixed $value, string $tax = '' ): mixed { foreach ( WPStub::$objects['terms'] ?? [] as $id => $t ) { if ( $t[0] === $tax && $t[1] === $value ) { return new WP_Term( (int) $id, $tax, (string) $value ); } } return false; }
function get_post_type_archive_link( string $type ): string|false { return WPStub::$objects['archives'][ $type ] ?? false; }
function get_post_types( array $args = [], string $output = 'names' ): array { $types = array_keys( WPStub::$objects['archives'] ?? [] ); $types = array_values( array_unique( array_merge( [ 'post', 'page' ], $types ) ) ); if ( 'objects' === $output ) { return array_map( fn( $t ) => (object) [ 'name' => $t, 'has_archive' => isset( WPStub::$objects['archives'][ $t ] ) ], $types ); } return $types; }
function get_taxonomies( array $args = [], string $output = 'names' ): array { $taxes = WPStub::$objects['taxonomies'] ?? [ 'category' => 'category', 'post_tag' => 'tag' ]; if ( 'objects' === $output ) { return array_map( fn( $slug, $name ) => (object) [ 'name' => $name, 'rewrite' => [ 'slug' => $slug ] ], $taxes, array_keys( $taxes ) ); } return array_keys( $taxes ); }
/** A post exists when it has an address in $objects['posts']; its status is $objects['status'][id], "publish" when not given. */
function get_post( mixed $post = null ): ?WP_Post { $id = is_object( $post ) ? (int) $post->ID : (int) $post; if ( ! isset( WPStub::$objects['posts'][ $id ] ) ) { return null; } $p = new WP_Post( $id ); $p->post_status = (string) ( WPStub::$objects['status'][ $id ] ?? 'publish' ); return $p; }
function is_post_publicly_viewable( mixed $post = null ): bool { $p = get_post( $post ); return null !== $p && 'publish' === $p->post_status; }
function get_term( mixed $term, string $tax = '' ): mixed { $id = is_object( $term ) ? (int) $term->term_id : (int) $term; return isset( WPStub::$objects['terms'][ $id ] ) ? new WP_Term( $id, (string) WPStub::$objects['terms'][ $id ][0], (string) WPStub::$objects['terms'][ $id ][1] ) : null; }
function get_post_type_object( string $name ): ?object { foreach ( get_post_types( [], 'objects' ) as $t ) { if ( $t->name === $name ) { return $t; } } return null; }
function _prime_post_caches( array $ids, bool $terms = true, bool $meta = true ): void {}
function add_meta_box( string $id, string $title, mixed $cb, mixed $screen = null, string $ctx = 'advanced', string $prio = 'default' ): void { WPStub::$flags['meta_boxes'][] = [ $id, $screen ]; }
function esc_url( string $u ): string { return $u; }
function wp_nonce_url( string $u, string $action = '' ): string { return $u . '&_wpnonce=stub'; }
function wp_unslash( mixed $v ): mixed { return $v; }
function get_user_option( string $k ): mixed { return WPStub::$options[ 'user:' . $k ] ?? false; }
function add_screen_option( string $k, array $a = [] ): void { WPStub::$flags['screen_options'][ $k ] = $a; }
function submit_button( string $t = '', string $type = 'primary', string $name = 'submit', bool $wrap = true, mixed $other = null ): void { echo '<button>' . htmlspecialchars( $t, ENT_QUOTES ) . '</button>'; }
function selected( mixed $a, mixed $b, bool $echo = true ): string { $s = (string) $a === (string) $b ? ' selected' : ''; if ( $echo ) { echo $s; } return $s; }
function wp_safe_redirect( string $u, int $code = 302 ): bool { WPStub::$flags['redirect'] = $u; return true; }
function current_user_can( string $cap ): bool { return WPStub::$flags['can'] ?? true; }
/**
 * Lenient by default. With WPStub::$flags['strict_nonce'] it behaves like WordPress: the request must
 * carry this action's nonce under this field name, or the request dies ("The link you followed has expired").
 */
function check_admin_referer( string $action = '', string $name = '_wpnonce' ): bool {
	if ( empty( WPStub::$flags['strict_nonce'] ) ) { return true; }
	if ( ( $_REQUEST[ $name ] ?? null ) !== 'nonce:' . $action ) { throw new RuntimeException( 'The link you followed has expired.' ); }
	return true;
}
function wp_nonce_field( string $a = '', string $n = '_wpnonce', bool $r = true, bool $e = true ): string { $h = '<input type="hidden" name="' . $n . '" value="' . ( empty( WPStub::$flags['strict_nonce'] ) ? 'stub' : 'nonce:' . $a ) . '">'; if ( $e ) { echo $h; } return $h; }
function esc_html_e( string $s, string $d = '' ): void { echo htmlspecialchars( $s, ENT_QUOTES ); }
function esc_attr_e( string $s, string $d = '' ): void { echo htmlspecialchars( $s, ENT_QUOTES ); }
function human_time_diff( int $from, int $to = 0 ): string { return '1 min'; }
function wp_generate_password( int $len = 12, bool $special = true, bool $extra = false ): string {
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	$out = '';
	for ( $i = 0; $i < $len; $i++ ) { $out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ]; }
	return $out;
}

function get_option( string $k, mixed $d = false ): mixed { return WPStub::$options[ $k ] ?? $d; }
function update_option( string $k, mixed $v, mixed $autoload = null ): bool { WPStub::$options[ $k ] = $v; return true; }
function delete_option( string $k ): bool { unset( WPStub::$options[ $k ] ); return true; }
function get_transient( string $k ): mixed { return WPStub::$transients[ $k ] ?? false; }
function set_transient( string $k, mixed $v, int $ttl = 0 ): bool { WPStub::$transients[ $k ] = $v; return true; }
function delete_transient( string $k ): bool { unset( WPStub::$transients[ $k ] ); return true; }
function get_site_transient( string $k ): mixed { return WPStub::$site_transients[ $k ] ?? false; }
function set_site_transient( string $k, mixed $v, int $ttl = 0 ): bool { WPStub::$site_transients[ $k ] = $v; return true; }

function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
function home_url( string $path = '' ): string { return WPStub::$home . $path; }
function site_url( string $path = '' ): string { return WPStub::$home . $path; }
function add_query_arg( array $args, string $url ): string {
	$p = parse_url( $url ); $q = [];
	if ( ! empty( $p['query'] ) ) { parse_str( $p['query'], $q ); }
	$q = array_merge( $q, $args );
	return ( $p['scheme'] ?? 'https' ) . '://' . ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . ( $p['path'] ?? '' ) . ( $q ? '?' . http_build_query( $q, '', '&', PHP_QUERY_RFC3986 ) : '' );
}
function url_to_postid( string $url ): int { return WPStub::$post_ids[ $url ] ?? 0; }
function get_locale(): string { return WPStub::$locale; }
function determine_locale(): string { return WPStub::$locale; }
function esc_url_raw( string $u ): string { return $u; }

function wp_json_encode( mixed $v, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $v, $flags, $depth ); }
function current_time( string $type, bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
function wp_generate_uuid4(): string { return sprintf( '%08x-%04x-4%03x-%04x-%012x', mt_rand(), mt_rand( 0, 0xffff ), mt_rand( 0, 0xfff ), mt_rand( 0, 0xffff ), mt_rand() ); }
function get_bloginfo( string $k ): string { return '7.1'; }
function apply_filters( string $hook, mixed $v, mixed ...$args ): mixed {
	if ( ! array_key_exists( $hook, WPStub::$filter_values ) ) { return $v; }
	$f = WPStub::$filter_values[ $hook ];
	return $f instanceof Closure ? $f( $v, ...$args ) : $f;
}
function do_action( string $hook, mixed ...$args ): void {}
function add_action( string $h, mixed $cb, int $p = 10, int $a = 1 ): void {}
function add_filter( string $h, mixed $cb, int $p = 10, int $a = 1 ): void { WPStub::$filters[] = [ $h, $cb, $p ]; }
function __( string $s, string $d = '' ): string { return $s; }
function _n( string $s, string $p, int $n, string $d = '' ): string { return 1 === $n ? $s : $p; }
function esc_html( string $s ): string { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html__( string $s, string $d = '' ): string { return $s; }
function esc_attr( string $s ): string { return htmlspecialchars( $s, ENT_QUOTES ); }
function wp_kses( string $s, array $a ): string { return $s; }
function wp_kses_post( string $s ): string { return $s; }
function sanitize_key( string $s ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $s ) ); }
function sanitize_text_field( string $s ): string { return trim( strip_tags( $s ) ); }

function is_admin(): bool { return WPStub::$flags['is_admin'] ?? false; }
function wp_doing_ajax(): bool { return WPStub::$flags['ajax'] ?? false; }
function wp_doing_cron(): bool { return WPStub::$flags['cron'] ?? false; }
function is_feed(): bool { return WPStub::$flags['feed'] ?? false; }
function is_robots(): bool { return WPStub::$flags['robots'] ?? false; }
function is_trackback(): bool { return WPStub::$flags['trackback'] ?? false; }
function is_preview(): bool { return WPStub::$flags['preview'] ?? false; }
function is_404(): bool { return WPStub::$flags['404'] ?? false; }
function is_embed(): bool { return WPStub::$flags['embed'] ?? false; }
function is_customize_preview(): bool { return WPStub::$flags['customize'] ?? false; }
function is_favicon(): bool { return WPStub::$flags['favicon'] ?? false; }

function wp_next_scheduled( string $hook, array $args = [] ): int|false { return WPStub::$scheduled[ $hook ][0] ?? false; }
function wp_schedule_event( int $ts, string $rec, string $hook, array $args = [] ): bool|WP_Error {
	// Like WordPress: an unknown recurrence is refused. Custom ones exist only through the cron_schedules filter (#72).
	$known = [ 'hourly' => 1, 'twicedaily' => 1, 'daily' => 1, 'weekly' => 1 ];
	foreach ( WPStub::$filters as $f ) { if ( 'cron_schedules' === $f[0] && is_callable( $f[1] ) ) { $known = (array) call_user_func( $f[1], $known ); } }
	if ( ! isset( $known[ $rec ] ) ) { return new WP_Error( 'invalid_schedule', 'Event schedule does not exist.' ); }
	WPStub::$scheduled[ $hook ] = [ $ts, $rec ]; return true;
}
function wp_schedule_single_event( int $ts, string $hook, array $args = [] ): bool { WPStub::$scheduled[ $hook . ':' . md5( serialize( $args ) ) ] = [ $ts, 'single' ]; return true; }
function wp_clear_scheduled_hook( string $hook, array $args = [] ): int { unset( WPStub::$scheduled[ $hook ] ); return 1; }

/** The site's own answer over loopback, when a test scripted one for this method and URL. */
function aivis_test_site_answer( string $method, string $url ): mixed {
	$a = WPStub::$site_answers[ $method . ' ' . $url ] ?? null;
	if ( null === $a ) { return null; }
	return 'error' === $a ? new WP_Error( 'http_request_failed', 'loopback blocked' ) : [ 'response' => [ 'code' => (int) $a, 'message' => '' ], 'headers' => [], 'body' => '' ];
}
function wp_safe_remote_head( string $url, array $args = [] ): mixed {
	WPStub::$http_log[] = [ $url, $args + [ '_method' => 'HEAD' ] ];
	$a = aivis_test_site_answer( 'HEAD', $url );
	if ( null !== $a ) { return $a; }
	if ( ! WPStub::$http_queue ) { return new WP_Error( 'no_queue', 'test queue empty' ); }
	return array_shift( WPStub::$http_queue );
}
function wp_safe_remote_get( string $url, array $args = [] ): mixed {
	WPStub::$http_log[] = [ $url, $args ];
	$a = aivis_test_site_answer( 'GET', $url );
	if ( null !== $a ) { return $a; }
	if ( ! WPStub::$http_queue ) { return new WP_Error( 'no_queue', 'test queue empty' ); }
	return array_shift( WPStub::$http_queue );
}
function wp_safe_remote_post( string $url, array $args = [] ): mixed {
	WPStub::$http_log[] = [ $url, $args + [ '_method' => 'POST' ] ];
	if ( ! WPStub::$http_queue ) { return new WP_Error( 'no_queue', 'test queue empty' ); }
	return array_shift( WPStub::$http_queue );
}
function wp_mail( string $to, string $subject, string $message ): bool { WPStub::$mail[] = compact( 'to', 'subject', 'message' ); return true; }
function admin_url( string $path = '' ): string { return WPStub::$home . '/wp-admin/' . $path; }
function __return_false(): bool { return false; }
function wp_cache_delete( string $key, string $group = '' ): bool { return true; }
function __return_true(): bool { return true; }
function is_wp_error( mixed $x ): bool { return $x instanceof WP_Error; }
function wp_remote_retrieve_response_code( mixed $r ): int { return (int) ( $r['response']['code'] ?? 0 ); }
function wp_remote_retrieve_header( mixed $r, string $h ): string { return (string) ( $r['headers'][ strtolower( $h ) ] ?? '' ); }
function wp_remote_retrieve_body( mixed $r ): string { return (string) ( $r['body'] ?? '' ); }

/* ── rendering helpers used by the settings screen ─────────────────────── */
if ( ! function_exists( 'checked' ) ) { function checked( mixed $a, mixed $b = true, bool $echo = true ): string { $s = (string) $a === (string) $b ? " checked='checked'" : ''; if ( $echo ) { echo $s; } return $s; } }
if ( ! function_exists( 'disabled' ) ) { function disabled( mixed $a, mixed $b = true, bool $echo = true ): string { $s = (string) $a === (string) $b ? " disabled='disabled'" : ''; if ( $echo ) { echo $s; } return $s; } }
if ( ! function_exists( 'esc_js' ) ) { function esc_js( string $t ): string { return addslashes( $t ); } }
if ( ! function_exists( '_e' ) ) { function _e( string $t, string $d = 'default' ): void { echo $t; } }
if ( ! function_exists( 'plugin_basename' ) ) { function plugin_basename( string $f ): string { return basename( dirname( $f ) ) . '/' . basename( $f ); } }
if ( ! function_exists( 'load_plugin_textdomain' ) ) { function load_plugin_textdomain( string $d, mixed $a = false, mixed $p = false ): bool { return true; } }
/* ── admin menu registration, recorded for assertions (#74) ─────────────── */
if ( ! function_exists( 'add_menu_page' ) ) { function add_menu_page( string $pt, string $mt, string $cap, string $slug, mixed $cb = '', string $icon = '', mixed $pos = null ): string { WPStub::$flags['menu'][] = [ 'top', $slug, $cb ]; return 'toplevel_page_' . $slug; } }
if ( ! function_exists( 'add_submenu_page' ) ) { function add_submenu_page( string $parent, string $pt, string $mt, string $cap, string $slug, mixed $cb = '', mixed $pos = null ): string { WPStub::$flags['menu'][] = [ 'sub', $slug, $cb ]; return ( $slug === $parent ? 'toplevel' : $parent ) . '_page_' . $slug; } }
