<?php
/**
 * Status screen (§11; docs/admin-ui.html).
 *
 * @package AivisOS
 */

declare( strict_types=1 );

namespace AivisOS\Admin;

use AivisOS\Cache\PurgeResult;
use AivisOS\Delivery\Language;
use AivisOS\Plugin;
use AivisOS\Sync\Scheduler;

final class StatusPage {

	public function __construct( private readonly Plugin $plugin ) {}

	public function render(): void {
		$o        = $this->plugin->options();
		$biz      = $o->business();
		$state    = $o->sync_state();
		$counts   = $this->plugin->repository()->counts();
		$interval = $o->sync_interval();
		$next     = Scheduler::next_sync();
		$purge    = (array) ( $state['last_purge'] ?? [] );
		$adapter  = $this->plugin->cache()->adapter();
		$chains   = (array) ( $state['chain_summaries'] ?? [] );
		$diag     = array_reverse( array_slice( $o->diagnostics(), -10 ) );
		$last     = (int) ( $state['last_complete_at'] ?? 0 );
		$auth     = $state['last_authoritative'] ?? null;
		$verify   = (array) ( $state['verify'] ?? [] );
		$conf     = $o->conflicts();
		$conflict_by_url = (array) $conf['items'];
		$map      = $o->chain_languages();
		$langs    = Language::site_languages();
		$summary  = $this->plugin->assignment()->summary( null );
		$by_chain = $this->plugin->repository()->counts_by_chain();
		$mismatch = (array) ( $state['language_mismatch'] ?? [] );
		$unassigned_chains = array_values( array_filter( array_keys( $chains ), static fn( string $id ): bool => ! isset( $map[ $id ] ) ) );
		// §11b (G-09): a page that no longer exists here needs nobody on this site,
		// so "Needs attention" counts without it; it has a box of its own.
		$gone      = $o->gone_pages();
		$attention = [ 'suspended' => (int) $counts['suspended'], 'hold' => (int) $counts['hold'] ];
		if ( $gone ) {
			foreach ( [ 'suspended' => 'suspended', 'hold' => 'holding' ] as $k => $view ) {
				$w               = PagesQuery::excluding( PagesQuery::where( [ 'state' => $view, 'language' => '', 'chain' => '', 'search' => '' ] ), array_keys( $gone ) );
				$attention[ $k ] = $this->plugin->repository()->count_where( $w['sql'], $w['args'] );
			}
		}
		?>
		<div class="wrap aivis-os">
			<h1>Aivis-OS</h1>
			<p class="description"><?php esc_html_e( 'Publishes the structured data (JSON-LD) that Aivis-OS has prepared for this domain.', 'aivis-os' ); ?></p>
			<?php echo Menu::tabs( Menu::SLUG_STATUS ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

			<div class="aivis-cols">
				<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Connection', 'aivis-os' ); ?>
					<?php if ( $last && false !== $auth ) : ?><span class="aivis-chip aivis-chip--ok"><?php esc_html_e( 'Syncing', 'aivis-os' ); ?></span>
					<?php elseif ( false === $auth ) : ?><span class="aivis-chip aivis-chip--warn"><?php esc_html_e( 'Last sync incomplete', 'aivis-os' ); ?></span><?php endif; ?></h2>
					<div class="inside"><dl class="aivis-kv">
						<dt><?php esc_html_e( 'Environment', 'aivis-os' ); ?></dt><dd><?php
							// A custom host is the site's own and is shown; the two instances are named (§11).
							echo 'constant' === $o->api_base_source()
								? '<code>' . esc_html( \AivisOS\Storage\Options::instance_label( (string) wp_parse_url( $o->api_base(), PHP_URL_HOST ) ) ) . '</code>'
								: esc_html( \AivisOS\Storage\Options::environment_label( $o->environment() ) );
							if ( 'constant' === $o->api_base_source() ) {
								echo ' <span class="description">(' . esc_html__( 'fixed by AIVIS_API_BASE_URL', 'aivis-os' ) . ')</span>';
							} elseif ( 'test' === $o->environment() ) {
								echo ' <span class="aivis-chip aivis-chip--warn">' . esc_html__( 'Test instance', 'aivis-os' ) . '</span>';
							}
						?></dd>
						<dt><?php esc_html_e( 'API', 'aivis-os' ); ?></dt><dd><?php
							$api = $o->api_info();
							if ( '' === $api['version'] ) {
								echo '<span class="description">' . esc_html__( 'no response recorded yet', 'aivis-os' ) . '</span>';
							} else {
								echo esc_html( sprintf( /* translators: 1: contract version, 2: minimum client, 3: plugin version */ __( 'contract %1$s · minimum client %2$s · this plugin %3$s', 'aivis-os' ), $api['version'], $api['min_client'] ?: '?', AIVIS_OS_VERSION ) );
								if ( true === $o->client_too_old() ) {
									echo ' <span class="aivis-chip aivis-chip--bad">' . esc_html__( 'update required', 'aivis-os' ) . '</span>';
								} elseif ( null !== $api['next_min_client'] && version_compare( AIVIS_OS_VERSION, $api['next_min_client']['version'], '<' ) ) {
									echo ' <span class="aivis-chip aivis-chip--warn">' . esc_html( sprintf( /* translators: 1: version, 2: date */ __( '%1$s required from %2$s', 'aivis-os' ), $api['next_min_client']['version'], $api['next_min_client']['effective_from'] ) ) . '</span>';
								}
							}
						?></dd>
						<dt><?php esc_html_e( 'Business', 'aivis-os' ); ?></dt><dd><?php echo '' !== $biz['business_name'] ? esc_html( $biz['business_name'] ) : '<span class="description">' . esc_html__( 'not bound', 'aivis-os' ) . '</span>'; ?></dd>
						<dt><?php esc_html_e( 'Domain', 'aivis-os' ); ?></dt><dd><code><?php echo esc_html( $o->site_host() ); ?></code> <?php esc_html_e( 'matched to', 'aivis-os' ); ?> <code><?php echo esc_html( (string) wp_parse_url( $biz['base_url'], PHP_URL_HOST ) ?: '—' ); ?></code></dd>
						<dt><?php esc_html_e( 'Languages', 'aivis-os' ); ?></dt><dd><?php
							$parts = [];
							foreach ( $summary['languages'] as $l ) {
								$parts[] = $l['chains']
									? esc_html( $l['name'] ) . ' → ' . esc_html( implode( ', ', array_map( static fn( string $id ) => (string) ( $chains[ $id ]['name'] ?? $id ), $l['chains'] ) ) )
									: '<span class="aivis-chip aivis-chip--bad">' . esc_html( sprintf( /* translators: %s: language */ __( '%s — no chain', 'aivis-os' ), $l['name'] ) ) . '</span>';
							}
							echo implode( ' · ', $parts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							echo ' <span class="description">(' . esc_html( Language::provider_label( Language::provider() ) ) . ')</span>';
						?></dd>
						<dt><?php esc_html_e( 'JSON-LD pipeline', 'aivis-os' ); ?></dt><dd><?php
							// §06a: which pipeline's documents are delivered, and how many served blocks the other one built.
							$pipeline = $o->pipeline();
							echo esc_html( \AivisOS\Storage\Options::pipeline_label( $pipeline ) );
							if ( 'v1' !== $pipeline && false === $o->pipeline_available( $pipeline ) ) {
								echo ' <span class="aivis-chip aivis-chip--bad">' . esc_html__( 'Not offered by this instance', 'aivis-os' ) . '</span>';
							} elseif ( 'v1' !== $pipeline ) {
								echo ' <span class="aivis-chip aivis-chip--warn">' . esc_html__( 'Test pipeline', 'aivis-os' ) . '</span>';
							}
							$other = '' !== $o->business()['business_id'] ? $this->plugin->repository()->count_from_other_pipeline( $o->business()['business_id'], $pipeline ) : 0;
							if ( $other > 0 ) {
								echo ' <span class="description">' . esc_html( sprintf( /* translators: 1: number of pages, 2: pipeline name */ _n( '%1$d page still carries a block the other pipeline built; it changes when %2$s has a document for it', '%1$d pages still carry a block the other pipeline built; each changes when %2$s has a document for it', $other, 'aivis-os' ), $other, \AivisOS\Storage\Options::pipeline_label( $pipeline ) ) ) . '</span>';
							}
						?></dd>
						<dt><?php esc_html_e( 'Token', 'aivis-os' ); ?></dt><dd><?php echo 'constant' === $o->token_source() ? esc_html__( 'From wp-config.php', 'aivis-os' ) : ( 'option' === $o->token_source() ? esc_html__( 'From the database', 'aivis-os' ) : esc_html__( 'None', 'aivis-os' ) ); ?> · <code><?php echo esc_html( $o->token_display() ); ?></code></dd>
						<dt><?php esc_html_e( 'Last complete sync', 'aivis-os' ); ?></dt><dd><?php echo $last ? esc_html( human_time_diff( $last ) . ' ' . __( 'ago', 'aivis-os' ) ) : '—'; ?> <?php if ( false === $auth ) : ?><span class="description">(<?php esc_html_e( 'incomplete — nothing retired', 'aivis-os' ); ?>)</span><?php endif; ?></dd>
						<dt><?php esc_html_e( 'Next sync', 'aivis-os' ); ?></dt><dd><?php echo $next ? esc_html( sprintf( /* translators: %s: time */ __( 'in %s', 'aivis-os' ), human_time_diff( $next ) ) ) : esc_html__( 'manual only', 'aivis-os' ); ?></dd>
					</dl></div>
				</div>
				<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Withdrawal latency', 'aivis-os' ); ?></h2><div class="inside">
					<p><?php esc_html_e( 'If a page is unpublished in Aivis-OS, it stops being served here within:', 'aivis-os' ); ?></p>
					<div class="aivis-big"><?php echo $interval > 0 ? esc_html( (string) (int) ( $interval / 60 ) ) . ' min' : esc_html__( 'next manual sync', 'aivis-os' ); ?> <span class="description">+ <?php esc_html_e( 'cache purge', 'aivis-os' ); ?></span></div>
					<p class="description"><?php esc_html_e( 'Worst case with an idle pipeline and no backlog: the sync interval plus the time your cache takes to drop the page. While a chain is rebuilding in Aivis-OS it can take two intervals. Shorten the interval under Settings if this site publishes offers or prices that must be withdrawable quickly.', 'aivis-os' ); ?></p>
					<?php $backlog = count( (array) ( $state['pending'] ?? [] ) ); if ( $backlog > 0 ) : ?>
						<p><span class="aivis-chip aivis-chip--warn"><?php echo esc_html( sprintf( /* translators: %d: artifacts */ _n( 'Backlog: %d artifact pending', 'Backlog: %d artifacts pending', $backlog, 'aivis-os' ), $backlog ) ); ?></span> <span class="description"><?php esc_html_e( 'draining 20 per minute — withdrawals wait until it is done', 'aivis-os' ); ?></span></p>
					<?php endif; ?>
				</div></div>
			</div>

			<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Structured data on this site', 'aivis-os' ); ?></h2>
				<div class="aivis-tiles">
					<?php $tile = static fn( string $state, int $n, string $label, string $kind = '' ): string => '<a class="aivis-tile ' . esc_attr( $kind ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_PAGES . '&state=' . $state ) ) . '"><div class="n">' . $n . '</div><div class="l">' . esc_html( $label ) . '</div></a>'; ?>
					<?php echo $tile( 'active', (int) $counts['active'], __( 'Injected', 'aivis-os' ), 'aivis-tile--ok' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $tile( 'stale', (int) $counts['stale'], __( 'Stale but served', 'aivis-os' ), 'aivis-tile--warn' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $tile( 'holding', (int) $counts['hold'], __( 'Awaiting Aivis-OS', 'aivis-os' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $tile( 'suspended', (int) $counts['suspended'], __( 'Suspended', 'aivis-os' ), 'aivis-tile--bad' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $tile( 'retired', (int) $counts['retired'], __( 'Retired', 'aivis-os' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $tile( 'conflict', count( $conflict_by_url ), __( 'Other JSON-LD found', 'aivis-os' ), $conflict_by_url && $o->conflicts_unacknowledged() ? 'aivis-tile--bad' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
				<div class="aivis-legend">
					<span><span class="aivis-chip aivis-chip--ok">Active</span> <?php esc_html_e( 'injected on the page', 'aivis-os' ); ?></span>
					<span><span class="aivis-chip aivis-chip--warn">Stale</span> <?php esc_html_e( 'source changed; still served', 'aivis-os' ); ?></span>
					<span><span class="aivis-chip aivis-chip--info">Holding</span> <?php esc_html_e( 'not generated yet; nothing removed', 'aivis-os' ); ?></span>
					<span><span class="aivis-chip aivis-chip--bad">Suspended</span> <?php esc_html_e( 'withdrawn upstream', 'aivis-os' ); ?></span>
					<span><span class="aivis-chip">Retired</span> <?php esc_html_e( 'gone; kept 30 days', 'aivis-os' ); ?></span>
				</div>
			</div>

			<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Languages', 'aivis-os' ); ?> <span class="description" style="font-weight:400"><?php esc_html_e( 'one chain per language', 'aivis-os' ); ?></span></h2>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Language', 'aivis-os' ); ?></th><th><?php esc_html_e( 'Chains', 'aivis-os' ); ?></th><th><?php esc_html_e( 'Injected', 'aivis-os' ); ?></th><th><?php esc_html_e( 'Holding', 'aivis-os' ); ?></th><th><?php esc_html_e( 'Suspended', 'aivis-os' ); ?></th></tr></thead><tbody>
				<?php foreach ( $summary['languages'] as $l ) :
					$tot = [ 'active' => 0, 'hold' => 0, 'suspended' => 0 ];
					foreach ( $l['chains'] as $id ) {
						foreach ( $tot as $k => $v ) {
							$tot[ $k ] += (int) ( $by_chain[ $id ][ $k ] ?? 0 );
						}
					}
					?>
					<tr><td><strong><?php echo esc_html( $l['name'] ); ?></strong> <code><?php echo esc_html( $l['code'] ); ?></code><?php if ( $l['default'] ) : ?> <span class="description"><?php esc_html_e( 'default', 'aivis-os' ); ?></span><?php endif; ?></td>
					<td><?php echo $l['chains'] ? esc_html( implode( ', ', array_map( static fn( string $id ) => (string) ( $chains[ $id ]['name'] ?? $id ), $l['chains'] ) ) ) : '<span class="aivis-chip aivis-chip--bad">' . esc_html__( 'no chain — nothing is injected on these pages', 'aivis-os' ) . '</span>'; ?></td>
					<td><?php echo (int) $tot['active']; ?></td><td><?php echo (int) $tot['hold']; ?></td><td><?php echo (int) $tot['suspended']; ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<?php if ( $unassigned_chains ) : ?><p class="description" style="padding:8px 12px"><?php echo esc_html( sprintf( /* translators: %s: chain names */ _n( 'Not synced — no language assigned: %s', 'Not synced — no language assigned: %s', count( $unassigned_chains ), 'aivis-os' ), implode( ', ', array_map( static fn( string $id ) => (string) ( $chains[ $id ]['name'] ?? $id ), $unassigned_chains ) ) ) ); ?> — <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS . '#aivis-languages' ) ); ?>"><?php esc_html_e( 'assign under Settings', 'aivis-os' ); ?></a></p><?php endif; ?>
			</div>

			<?php $moved = (array) ( $state['moved'] ?? [] ); if ( $moved ) : ?>
			<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Moved pages', 'aivis-os' ); ?> <span class="aivis-chip aivis-chip--warn"><?php echo (int) count( $moved ); ?></span></h2>
				<div class="inside"><p class="description"><?php esc_html_e( 'These pages changed their address since Aivis-OS crawled them. The structured data stays with the URL Aivis-OS has, so the new address gets nothing until Aivis-OS re-crawls. Nothing is changed here — this is a fact for Aivis-OS, and it is in the status document.', 'aivis-os' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_PAGES . '&state=moved' ) ); ?>"><?php esc_html_e( 'List them', 'aivis-os' ); ?></a></p></div>
			</div>
			<?php endif; ?>

			<?php if ( $gone ) : ?>
			<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'No longer on this site', 'aivis-os' ); ?> <span class="aivis-chip aivis-chip--warn"><?php echo (int) count( $gone ); ?></span></h2>
				<div class="inside"><p class="description"><?php esc_html_e( 'Aivis-OS lists these addresses, but they no longer lead to a published page on this site: the page was deleted, is not published, or the site answers "not found". Nothing is delivered for them. Nothing is changed here because of it: the plugin reports the fact to Aivis-OS in the status document. Remove the address in Aivis-OS.', 'aivis-os' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_PAGES . '&state=gone' ) ); ?>"><?php esc_html_e( 'List them', 'aivis-os' ); ?></a><?php if ( ! empty( $state['gone_checked_at'] ) ) : ?> · <?php echo esc_html( sprintf( /* translators: %s: time span */ __( 'checked %s ago', 'aivis-os' ), human_time_diff( (int) $state['gone_checked_at'] ) ) ); ?><?php endif; ?></p></div>
			</div>
			<?php endif; ?>

			<?php if ( $chains ) : ?>
			<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Pipelines', 'aivis-os' ); ?></h2>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Chain', 'aivis-os' ); ?></th><th><?php esc_html_e( 'Language', 'aivis-os' ); ?></th><th><?php esc_html_e( 'Pipeline state', 'aivis-os' ); ?></th><th><?php esc_html_e( 'Knowledge graph', 'aivis-os' ); ?></th><th><?php esc_html_e( 'URLs', 'aivis-os' ); ?></th></tr></thead><tbody>
				<?php foreach ( $chains as $id => $c ) : ?>
					<tr><td><strong><?php echo esc_html( (string) $c['name'] ); ?></strong></td>
					<td><?php
						if ( isset( $map[ $id ] ) ) {
							echo esc_html( ( $langs[ $map[ $id ] ]['name'] ?? $map[ $id ] ) ) . ' <code>' . esc_html( $map[ $id ] ) . '</code>';
							if ( isset( $mismatch[ $id ] ) ) {
								echo ' <span class="aivis-chip aivis-chip--bad">' . esc_html( sprintf( /* translators: 1: count, 2: code */ __( 'Aivis-OS reports %1$d pages as %2$s', 'aivis-os' ), (int) $mismatch[ $id ]['count'], (string) $mismatch[ $id ]['aivis'] ) ) . '</span>';
							}
						} else {
							echo '<span class="aivis-chip aivis-chip--warn">' . esc_html__( 'not assigned — not synced', 'aivis-os' ) . '</span>';
						}
					?></td>
					<td><?php echo 'ready' === $c['state'] ? '<span class="aivis-chip aivis-chip--ok">' . esc_html__( 'Ready', 'aivis-os' ) . '</span>' : '<span class="aivis-chip aivis-chip--info">' . esc_html( ucfirst( str_replace( '_', ' ', (string) $c['state'] ) ) ) . '</span>'; ?> <span class="description"><?php echo esc_html( sprintf( /* translators: %d: step */ __( 'step %d of 9', 'aivis-os' ), (int) $c['step'] ) ); ?></span></td>
					<td><?php echo $c['kg'] ? esc_html__( 'Built', 'aivis-os' ) : '<span class="description">' . esc_html__( 'Not built', 'aivis-os' ) . '</span>'; ?></td>
					<td><?php echo (int) $c['urlCount']; ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			</div>
			<?php endif; ?>

			<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Needs attention', 'aivis-os' ); ?>
				<span style="float:right;font-weight:400">
					<?php echo $this->purge_chip( (string) ( $purge['state'] ?? '' ), $adapter->id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo Menu::action_form( 'sync_run', __( 'Sync now', 'aivis-os' ), [], 'button button-small' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</span></h2>
				<div class="inside">
				<?php
				$pages_url = static fn( string $state ): string => admin_url( 'admin.php?page=' . Menu::SLUG_PAGES . '&state=' . $state );
				$items     = [
					[ $attention['suspended'], __( 'pages suspended — withdrawn in Aivis-OS, awaiting confirmation', 'aivis-os' ), $pages_url( 'suspended' ), 'bad' ],
					[ $attention['hold'], __( 'pages holding last good — Aivis-OS has not generated them yet, or was unreachable', 'aivis-os' ), $pages_url( 'holding' ), 'info' ],
					[ count( (array) ( $state['moved'] ?? [] ) ), __( 'pages moved since Aivis-OS crawled them — Aivis-OS needs to re-crawl', 'aivis-os' ), $pages_url( 'moved' ), 'warn' ],
					[ $o->conflicts_unacknowledged() ? count( $conflict_by_url ) : 0, __( 'pages carry other JSON-LD — switch it off in that plugin', 'aivis-os' ), $pages_url( 'conflict' ), 'bad' ],
					[ count( $summary['missing'] ), __( 'languages without a chain — assign under Settings', 'aivis-os' ), admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS . '#aivis-languages' ), 'bad' ],
					[ count( $unassigned_chains ), __( 'chains not assigned to a language — not synced', 'aivis-os' ), admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS . '#aivis-languages' ), 'warn' ],
				];
				$items = array_values( array_filter( $items, static fn( array $i ): bool => $i[0] > 0 ) );
				if ( ! $items ) :
				?>
					<p><span class="aivis-chip aivis-chip--ok"><?php esc_html_e( 'Nothing needs you', 'aivis-os' ); ?></span> <span class="description"><?php echo esc_html( sprintf( /* translators: %d: pages */ __( '%d pages are delivered as Aivis-OS generated them.', 'aivis-os' ), (int) $counts['active'] + (int) $counts['stale'] ) ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_PAGES ) ); ?>"><?php esc_html_e( 'Find a page', 'aivis-os' ); ?></a></span></p>
				<?php else : ?>
					<ul style="margin:0">
					<?php foreach ( $items as [ $n, $text, $href, $kind ] ) : ?>
						<li><span class="aivis-chip aivis-chip--<?php echo esc_attr( $kind ); ?>"><?php echo (int) $n; ?></span> <?php echo esc_html( $text ); ?> — <a href="<?php echo esc_url( $href ); ?>"><?php esc_html_e( 'show', 'aivis-os' ); ?></a></li>
					<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<p class="description" style="margin-top:8px"><?php echo wp_kses_post( sprintf( /* translators: %s: link */ __( 'The full list — paginated, searchable, filterable by state, language and chain — is under %s. You do not have to read it.', 'aivis-os' ), '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_PAGES ) ) . '">' . esc_html__( 'Pages', 'aivis-os' ) . '</a>' ) ); ?></p>
				</div>
			</div>

			<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Recent problems', 'aivis-os' ); ?>
				<?php if ( $diag ) : ?><span style="float:right;font-weight:400"><?php echo Menu::action_form( 'clear_diagnostics', __( 'Clear', 'aivis-os' ), [], 'button button-small' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><?php endif; ?></h2>
				<div class="inside">
				<?php if ( ! $diag ) : ?><p class="description"><?php esc_html_e( 'Nothing recorded.', 'aivis-os' ); ?></p>
				<?php else : ?><dl class="aivis-kv"><?php foreach ( $diag as $d ) : ?>
					<dt><code><?php echo esc_html( (string) $d['code'] ); ?></code></dt><dd><?php echo esc_html( human_time_diff( (int) $d['t'] ) . ' ago — ' . (string) $d['message'] . ( $d['url'] ? ' (' . $d['url'] . ')' : '' ) ); ?></dd>
				<?php endforeach; ?></dl><?php endif; ?>
				<?php if ( $verify ) : ?><p class="description"><?php echo esc_html( sprintf( /* translators: 1: result, 2: time */ __( 'Last live verification: %1$s, %2$s ago.', 'aivis-os' ), (string) ( $verify['result'] ?? '' ), human_time_diff( (int) ( $verify['at'] ?? time() ) ) ) ); ?></p><?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/** @param array<string,mixed> $r */
	private function state_of( array $r ): string {
		if ( ! empty( $r['retired_at'] ) || (int) $r['active'] === 0 ) {
			return 'retired';
		}
		if ( ! empty( $r['suspended_at'] ) ) {
			return 'suspended';
		}
		if ( null !== $r['last_error_code'] ) {
			return 'hold';
		}
		if ( (int) $r['source_stale'] === 1 ) {
			return 'stale';
		}
		return 'active';
	}

	/**
	 * The chip for a row state. Accepts both vocabularies in use: this screen's
	 * (`active`, `hold`) and the status document's (`published`, `holding`,
	 * `inactive`), which the Pages screen passes. The fallback used to read
	 * "Retired" — so every healthy page on the Pages screen was labelled
	 * Retired while it was being served (marketos.ro, 2026-09-09, #71).
	 */
	public static function chip_for( string $st ): string {
		return match ( $st ) {
			'active', 'published' => '<span class="aivis-chip aivis-chip--ok">' . esc_html__( 'Active', 'aivis-os' ) . '</span>',
			'stale'               => '<span class="aivis-chip aivis-chip--warn">' . esc_html__( 'Stale', 'aivis-os' ) . '</span>',
			'hold', 'holding'     => '<span class="aivis-chip aivis-chip--info">' . esc_html__( 'Holding last good', 'aivis-os' ) . '</span>',
			'suspended'           => '<span class="aivis-chip aivis-chip--bad">' . esc_html__( 'Suspended', 'aivis-os' ) . '</span>',
			'inactive'            => '<span class="aivis-chip">' . esc_html__( 'Not injected', 'aivis-os' ) . '</span>',
			'retired'             => '<span class="aivis-chip">' . esc_html__( 'Retired', 'aivis-os' ) . '</span>',
			default               => '<span class="aivis-chip">' . esc_html( $st ) . '</span>',
		};
	}

	private function purge_chip( string $state, string $adapter ): string {
		if ( 'manual' === $adapter ) {
			return '<span class="aivis-chip">' . esc_html__( 'Manual purge required', 'aivis-os' ) . '</span>';
		}
		return match ( $state ) {
			PurgeResult::CONFIRMED => '<span class="aivis-chip aivis-chip--ok">' . esc_html__( 'Purge confirmed', 'aivis-os' ) . '</span>',
			PurgeResult::REQUESTED => '<span class="aivis-chip aivis-chip--warn">' . esc_html__( 'Purge requested, not confirmed', 'aivis-os' ) . '</span>',
			PurgeResult::FAILED    => '<span class="aivis-chip aivis-chip--bad">' . esc_html__( 'Purge failed', 'aivis-os' ) . '</span>',
			default                => '<span class="aivis-chip">' . esc_html__( 'No purge yet', 'aivis-os' ) . '</span>',
		};
	}

	/**
	 * §11b — why a page counts as no longer on this site, and since when.
	 *
	 * @param array<string,mixed> $gone An entry of the gone list.
	 */
	public static function explain_gone( array $gone ): string {
		$why = match ( (string) ( $gone['reason'] ?? '' ) ) {
			'deleted'     => __( 'the page was deleted', 'aivis-os' ),
			'unpublished' => __( 'the page is not published', 'aivis-os' ),
			default       => __( 'the site answers "not found" for this address', 'aivis-os' ),
		};
		return sprintf(
			/* translators: 1: reason, 2: time span */
			__( 'No longer on this site: %1$s (noticed %2$s ago). Nothing is delivered for it; remove the address in Aivis-OS.', 'aivis-os' ),
			$why,
			human_time_diff( (int) ( $gone['since'] ?? time() ) )
		);
	}

	public static function explain_code( string $code, string $st ): string {
		return match ( $code ) {
			'AIVIS_NOT_GENERATED' => __( 'Not generated yet in Aivis-OS — nothing injected, nothing removed', 'aivis-os' ),
			'AIVIS_RETRACTED'     => 'suspended' === $st ? __( 'Aivis-OS reports the page deleted (url_not_found) — injection stopped, cache purged, awaiting inventory confirmation', 'aivis-os' ) : __( 'Unpublished or withdrawn in Aivis-OS — injection stopped; resumes when republished', 'aivis-os' ),
			'AIVIS_HTTP_TIMEOUT', 'AIVIS_HTTP_ERROR' => __( 'Serving last known good — Aivis-OS unreachable at last check', 'aivis-os' ),
			'AIVIS_AUTH_401'      => __( 'Serving last known good — token rejected', 'aivis-os' ),
			'AIVIS_ACCOUNT_403'   => __( 'Serving last known good — Aivis-OS account deactivated', 'aivis-os' ),
			'AIVIS_RATE_LIMITED'  => __( 'Serving last known good — Aivis-OS rate limit reached, retried on the next tick', 'aivis-os' ),
			'AIVIS_CLIENT_TOO_OLD' => __( 'Serving last known good — Aivis-OS requires a newer plugin', 'aivis-os' ),
			'AIVIS_SCHEMA_INVALID' => __( 'Last response failed validation — previous artifact kept', 'aivis-os' ),
			'AIVIS_ADMIN_DISABLED' => __( 'Disabled on this site by an administrator', 'aivis-os' ),
			'AIVIS_LANGUAGE_UNASSIGNED' => __( 'Its chain is not assigned to a language — not synced, not injected', 'aivis-os' ),
			'AIVIS_ENVIRONMENT_SWITCHED' => __( 'Synced from the other Aivis-OS instance before the environment was switched — not injected', 'aivis-os' ),
			default               => $code,
		};
	}
}
