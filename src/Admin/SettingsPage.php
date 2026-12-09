<?php
/**
 * Settings screen (§11, §13; docs/admin-ui.html).
 *
 * @package AivisOS
 */

declare( strict_types=1 );

namespace AivisOS\Admin;

use AivisOS\Delivery\Language;
use AivisOS\Domain\ErrorCode;
use AivisOS\Plugin;
use AivisOS\Storage\Options;
use AivisOS\Sync\Scheduler;

final class SettingsPage {

	public function __construct( private readonly Plugin $plugin ) {}

	public function render(): void {
		$o      = $this->plugin->options();
		$source = $o->token_source();
		$status = $o->token_status();
		$biz    = $o->business();
		$host   = $o->site_host();
		$businesses = $this->businesses();
		$matching   = array_values( array_filter( $businesses, fn( $b ) => $this->host_eq( (string) wp_parse_url( (string) $b['baseUrl'], PHP_URL_HOST ), $host ) ) );
		$interval   = $o->sync_interval();
		$adapters   = $this->plugin->cache()->all();
		$current    = $this->plugin->cache()->adapter();
		?>
		<div class="wrap aivis-os">
			<h1>Aivis-OS</h1>
			<p class="description"><?php esc_html_e( 'Publishes the structured data (JSON-LD) that Aivis-OS has prepared for this domain.', 'aivis-os' ); ?></p>
			<?php echo Menu::tabs( Menu::SLUG_SETTINGS ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'aivis_os_action' ); ?>
				<input type="hidden" name="action" value="aivis_os_action">

				<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Connection', 'aivis-os' ); ?></h2><div class="inside">
					<table class="form-table" role="presentation">
						<tr><th scope="row"><label for="aivis_env"><?php esc_html_e( 'Environment', 'aivis-os' ); ?></label></th><td>
							<?php if ( 'constant' === $o->api_base_source() ) : ?>
								<p><code>AIVIS_API_BASE_URL</code> <?php esc_html_e( 'is defined in wp-config.php:', 'aivis-os' ); ?> <code><?php echo esc_html( $o->api_base() ); ?></code></p>
								<p class="description"><?php esc_html_e( 'The constant overrides this setting. Remove it from wp-config.php to choose between the Aivis-OS test and production instances here.', 'aivis-os' ); ?></p>
							<?php else : ?>
								<select id="aivis_env" name="environment">
									<?php foreach ( array_keys( \AivisOS\Storage\Options::ENVIRONMENTS ) as $key ) : // Named, never spelled out (§11). ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $o->environment(), $key ); ?>><?php echo esc_html( \AivisOS\Storage\Options::environment_label( $key ) ); ?></option>
									<?php endforeach; ?>
								</select>
								<?php if ( 'test' === $o->environment() ) : ?><span class="aivis-chip aivis-chip--warn"><?php esc_html_e( 'Test instance', 'aivis-os' ); ?></span><?php endif; ?>
								<p class="description"><?php esc_html_e( 'Only these two Aivis-OS instances can be chosen; the token is sent to the selected one and nowhere else. A token issued on the test instance works only there. Switching unbinds the business, stops serving everything synced from the other instance, purges the affected pages and needs a fresh connection test and sync.', 'aivis-os' ); ?></p>
							<?php endif; ?>
						</td></tr>
						<tr><th scope="row"><label for="aivis_token"><?php esc_html_e( 'API token', 'aivis-os' ); ?></label></th><td>
							<?php if ( 'constant' === $source ) : ?>
								<p><code>AIVIS_API_TOKEN</code> <?php esc_html_e( 'is defined in wp-config.php', 'aivis-os' ); ?> <span class="aivis-chip aivis-chip--ok"><?php esc_html_e( 'Recommended', 'aivis-os' ); ?></span></p>
								<p class="description"><?php esc_html_e( 'Held outside the database, so it does not travel in backups, staging clones or migrations. To change it, edit wp-config.php.', 'aivis-os' ); ?></p>
							<?php else : ?>
								<input type="password" id="aivis_token" name="aivis_token" class="regular-text" autocomplete="off" value="" placeholder="<?php echo esc_attr( '' !== $o->token_display() ? $o->token_display() : 'aivis_…' ); ?>">
								<p class="description"><?php esc_html_e( 'Stored in this site’s database. Prefer defining AIVIS_API_TOKEN in wp-config.php — see the warning below. Leave blank to keep the current token.', 'aivis-os' ); ?></p>
							<?php endif; ?>
							<p style="margin-top:10px"><?php echo Menu::action_button( 'save_and_test', __( 'Save & test connection', 'aivis-os' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php if ( true === $status['valid'] ) : ?>
								<span class="aivis-chip aivis-chip--ok"><?php
									echo esc_html( $status['bound']
										? sprintf( /* translators: %s: business name */ __( 'Connected — bound to %s', 'aivis-os' ), $status['business_name'] )
										: sprintf( /* translators: %s: email */ __( 'Connected as %s', 'aivis-os' ), $status['email'] ) );
								?></span>
							<?php elseif ( false === $status['valid'] ) : ?>
								<span class="aivis-chip aivis-chip--bad"><?php echo esc_html( self::failure_label( $status['failure'] ) ); ?></span>
							<?php endif; ?></p>
							<p class="description"><?php esc_html_e( 'Saves everything on this page, then verifies the token against the selected instance.', 'aivis-os' ); ?></p>
						</td></tr>
						<tr><th scope="row"><?php esc_html_e( 'What this token can reach', 'aivis-os' ); ?></th><td>
							<?php if ( true === $status['valid'] && $status['bound'] ) : ?>
								<p><span class="aivis-chip aivis-chip--ok"><?php esc_html_e( 'Business-bound token', 'aivis-os' ); ?></span>
								<?php echo wp_kses_post( sprintf(
									/* translators: 1: business name, 2: domain */
									__( 'This token reads <strong>%1$s</strong> (<code>%2$s</code>) and nothing else on the account — the right kind for a customer-managed site.', 'aivis-os' ),
									esc_html( $status['business_name'] ),
									esc_html( (string) wp_parse_url( $status['business_base_url'], PHP_URL_HOST ) )
								) ); ?></p>
								<p class="description"><?php echo wp_kses_post( __( 'Keeping it in <code>wp-config.php</code> rather than the database still limits where copies of it end up.', 'aivis-os' ) ); ?></p>
							<?php else : ?>
								<div class="notice notice-warning inline" style="margin:0"><p>
									<?php echo wp_kses_post( true === $status['valid']
										? sprintf(
											/* translators: %d: number of businesses */
											__( 'This is an <strong>account-wide</strong> token: it can read structured data for <strong>all %d businesses</strong> on the account, not only this site’s.', 'aivis-os' ),
											count( $businesses )
										)
										: __( 'An account-wide Aivis-OS token can read structured data for <strong>every business</strong> on the account, not only this site’s.', 'aivis-os' ) ); ?></p>
									<p><?php echo wp_kses_post( __( 'Prefer a token <strong>bound to this business</strong> — create it on the profile page in Aivis-OS and pick the business there. Use an account-wide token only on sites you control, and keep it in <code>wp-config.php</code> rather than the database.', 'aivis-os' ) ); ?></p>
								</div>
							<?php endif; ?>
						</td></tr>
					</table>
				</div></div>

				<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Business', 'aivis-os' ); ?></h2><div class="inside">
					<table class="form-table" role="presentation">
						<tr><th scope="row"><?php esc_html_e( 'This site serves', 'aivis-os' ); ?></th><td>
							<?php if ( 'none' === $source || true !== $status['valid'] ) : ?>
								<p class="description"><?php esc_html_e( 'Add a valid token and test the connection first — the list of businesses comes from Aivis-OS.', 'aivis-os' ); ?></p>
							<?php elseif ( 0 === count( $matching ) && $status['bound'] ) : ?>
								<p><?php echo wp_kses_post( sprintf( /* translators: 1: business name, 2: its domain, 3: this site's host */ __( 'This token is bound to <strong>%1$s</strong>, whose domain is <code>%2$s</code> — not <code>%3$s</code>.', 'aivis-os' ), esc_html( $status['business_name'] ), esc_html( (string) wp_parse_url( $status['business_base_url'], PHP_URL_HOST ) ), esc_html( $host ) ) ); ?></p>
								<p class="description"><?php esc_html_e( 'Issue a token for the business whose domain is this site, or correct that business’s base URL in Aivis-OS, then test the connection again. A business on another domain is never bound.', 'aivis-os' ); ?></p>
							<?php elseif ( 0 === count( $matching ) ) : ?>
								<p><?php echo wp_kses_post( sprintf( /* translators: %s: host */ __( 'No business on this account uses <code>%s</code>.', 'aivis-os' ), esc_html( $host ) ) ); ?></p>
								<p class="description"><?php esc_html_e( 'A business has exactly one domain in Aivis-OS. Create one for this site, or correct its base URL there, then test the connection again. Businesses on other domains are not offered — binding one would serve another site’s data here.', 'aivis-os' ); ?></p>
							<?php elseif ( 1 === count( $matching ) ) : ?>
								<input type="hidden" name="business_id" value="<?php echo esc_attr( (string) $matching[0]['id'] ); ?>">
								<p><strong><?php echo esc_html( (string) $matching[0]['name'] ); ?></strong> <span class="aivis-chip aivis-chip--ok"><?php esc_html_e( 'Matched automatically', 'aivis-os' ); ?></span></p>
								<p class="description"><?php echo wp_kses_post( sprintf( /* translators: %s: host */ __( 'The only Aivis-OS business whose domain is <code>%s</code>. Nothing to choose.', 'aivis-os' ), esc_html( $host ) ) ); ?></p>
							<?php else : ?>
								<?php foreach ( $matching as $b ) : ?>
									<label style="display:block;margin-bottom:8px"><input type="radio" name="business_id" value="<?php echo esc_attr( (string) $b['id'] ); ?>" <?php checked( $biz['business_id'], $b['id'] ); ?>>
										<strong><?php echo esc_html( (string) $b['name'] ); ?></strong>
										<span class="description"> · <?php echo esc_html( sprintf( /* translators: 1: chains, 2: date */ __( '%1$d chains · created %2$s', 'aivis-os' ), (int) $b['chainCount'], substr( (string) $b['createdAt'], 0, 10 ) ) ); ?></span></label>
								<?php endforeach; ?>
								<p class="description"><?php echo wp_kses_post( sprintf( /* translators: %s: host */ __( 'More than one business uses <code>%s</code>. The plugin will not guess between them — binding the wrong one would publish another business’s structured data on these pages, with no visible error.', 'aivis-os' ), esc_html( $host ) ) ); ?></p>
							<?php endif; ?>
						</td></tr>
						<tr><th scope="row"><label for="aivis_hosts"><?php esc_html_e( 'Allowed hosts', 'aivis-os' ); ?></label></th><td>
							<input type="text" id="aivis_hosts" name="allowed_hosts" class="regular-text" value="<?php echo esc_attr( implode( ', ', $biz['allowed_hosts'] ) ); ?>" placeholder="<?php echo esc_attr( $host . ', www.' . $host ); ?>">
							<p class="description"><?php esc_html_e( 'Structured data is rejected unless the page it names is on one of these hosts (this site’s own host is always included). The check is what stops another business’s data appearing on this site.', 'aivis-os' ); ?></p>
						</td></tr>
					</table>
				</div></div>

				<div class="postbox" id="aivis-languages"><h2 class="hndle"><?php esc_html_e( 'Languages & chains', 'aivis-os' ); ?></h2><div class="inside">
					<?php $this->languages_box( $biz ); ?>
				</div></div>

				<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Delivery', 'aivis-os' ); ?></h2><div class="inside">
					<table class="form-table" role="presentation">
						<tr><th scope="row"><label for="aivis_pipeline"><?php esc_html_e( 'JSON-LD pipeline', 'aivis-os' ); ?></label></th><td>
							<select id="aivis_pipeline" name="pipeline">
								<?php foreach ( \AivisOS\Storage\Options::PIPELINES as $p ) : ?>
									<option value="<?php echo esc_attr( $p ); ?>" <?php selected( $o->pipeline(), $p ); ?>><?php echo esc_html( \AivisOS\Storage\Options::pipeline_label( $p ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( 'v1' !== $o->pipeline() && false === $o->pipeline_available( $o->pipeline() ) ) : ?><span class="aivis-chip aivis-chip--bad"><?php esc_html_e( 'Not offered by this instance', 'aivis-os' ); ?></span>
							<?php elseif ( 'v1' !== $o->pipeline() ) : ?><span class="aivis-chip aivis-chip--warn"><?php esc_html_e( 'Test pipeline', 'aivis-os' ); ?></span><?php endif; ?>
							<p class="description"><?php esc_html_e( 'Which Aivis-OS pipeline this site delivers structured data from. The Universal Pipeline (V2) runs beside the standard one as a test. With V2 selected, every page is asked for its own document on each sync. A page that has no V2 document yet keeps the block it has, and Status counts those pages. Unpublishing a page in Aivis-OS removes its block with either pipeline. Switching removes nothing by itself.', 'aivis-os' ); ?></p>
						</td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Injection', 'aivis-os' ); ?></th><td>
							<label><input type="checkbox" name="injection" value="1" <?php checked( $o->injection_enabled() ); ?>> <?php esc_html_e( 'Add Aivis-OS structured data to pages on this site', 'aivis-os' ); ?></label>
							<p class="description"><?php echo wp_kses_post( __( 'One <code>&lt;script type="application/ld+json" data-aivis="1"&gt;</code> in the page head. Existing structured data from your theme or SEO plugin is never read or changed.', 'aivis-os' ) ); ?></p>
						</td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Unknown pages', 'aivis-os' ); ?></th><td>
							<label><input type="checkbox" name="on_demand" value="1" <?php checked( $o->on_demand_enabled() ); ?>> <?php esc_html_e( 'When a page is viewed that has no structured data yet, ask Aivis-OS about it in the background', 'aivis-os' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default. The regular sync already picks up every page Aivis-OS knows; this only shortens the wait for brand-new pages, at the cost of a small database write the first time each unknown page is viewed.', 'aivis-os' ); ?></p>
						</td></tr>
						<tr><th scope="row"><label for="aivis_interval"><?php esc_html_e( 'Check Aivis-OS for changes', 'aivis-os' ); ?></label></th><td>
							<select id="aivis_interval" name="interval">
								<option value="300" <?php selected( $interval, 300 ); ?>><?php esc_html_e( 'Every 5 minutes', 'aivis-os' ); ?></option>
								<option value="900" <?php selected( $interval, 900 ); ?>><?php esc_html_e( 'Every 15 minutes (recommended)', 'aivis-os' ); ?></option>
								<option value="3600" <?php selected( $interval, 3600 ); ?>><?php esc_html_e( 'Hourly', 'aivis-os' ); ?></option>
								<option value="0" <?php selected( $interval, 0 ); ?>><?php esc_html_e( 'Manually only', 'aivis-os' ); ?></option>
							</select>
							<p class="description"><?php
							if ( 0 === $interval ) {
								esc_html_e( 'With manual syncing, a page unpublished in Aivis-OS keeps being served here until you sync. Only choose this if you sync from WP-CLI or a system cron.', 'aivis-os' );
							} else {
								echo wp_kses_post( sprintf( /* translators: 1: minutes, 2: twice the minutes */ __( 'A page unpublished in Aivis-OS stops being served here within <strong>%1$d minutes plus your cache purge</strong> while its pipeline is idle — up to %2$d minutes while a chain is rebuilding — plus any sync backlog shown on Status.', 'aivis-os' ), (int) ( $interval / 60 ), (int) ( $interval / 30 ) ) );
								if ( 300 === $interval ) {
									echo ' ' . esc_html__( 'Five minutes needs a real system cron — WordPress’s built-in cron only runs when someone visits the site.', 'aivis-os' );
								}
							}
							?></p>
						</td></tr>
					</table>
				</div></div>

				<div class="postbox" id="aivis-sources"><h2 class="hndle"><?php esc_html_e( 'Structured data sources', 'aivis-os' ); ?></h2><div class="inside">
					<p class="description"><?php esc_html_e( 'Aivis-OS is the primary source of structured data on this site. Anything else that emits JSON-LD is flagged here and in the admin bar. The connector never changes another plugin’s behaviour — it tells you where to switch that output off. Publishing continues either way.', 'aivis-os' ); ?></p>
					<?php
					$conf     = $o->conflicts();
					$active   = $conf['plugins'] ?: \AivisOS\Delivery\Conflicts::active_plugins();
					$found    = [];
					foreach ( (array) $conf['items'] as $f ) {
						foreach ( (array) ( $f['sources'] ?? [] ) as $s ) {
							$found[ (string) $s ] = ( $found[ (string) $s ] ?? 0 ) + 1;
						}
					}
					$rows = array_values( array_unique( array_merge( $active, array_keys( $found ) ) ) );
					if ( ! $rows ) :
					?>
						<p><span class="aivis-chip aivis-chip--ok"><?php esc_html_e( 'No other emitter detected', 'aivis-os' ); ?></span>
						<?php if ( $conf['scanned_at'] ) : ?><span class="description"> <?php echo esc_html( sprintf( /* translators: 1: pages, 2: time ago */ __( '%1$d pages scanned %2$s ago', 'aivis-os' ), $conf['pages_scanned'], human_time_diff( $conf['scanned_at'] ) ) ); ?></span><?php endif; ?></p>
					<?php else : ?>
					<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Source', 'aivis-os' ); ?></th><th><?php esc_html_e( 'Found on', 'aivis-os' ); ?></th><th><?php esc_html_e( 'How to switch it off there', 'aivis-os' ); ?></th></tr></thead><tbody>
					<?php foreach ( $rows as $key ) : ?>
						<tr>
							<td><strong><?php echo esc_html( \AivisOS\Delivery\Conflicts::label( $key ) ); ?></strong>
								<?php if ( in_array( $key, $active, true ) ) : ?><span class="description"> · <?php esc_html_e( 'plugin active', 'aivis-os' ); ?></span><?php endif; ?></td>
							<td><?php echo isset( $found[ $key ] ) ? '<span class="aivis-chip aivis-chip--bad">' . esc_html( sprintf( /* translators: %d: pages */ _n( '%d page', '%d pages', $found[ $key ], 'aivis-os' ), $found[ $key ] ) ) . '</span>' : '<span class="description">' . esc_html__( 'not seen in the last scan', 'aivis-os' ) . '</span>'; ?></td>
							<td><span class="description"><?php echo esc_html( \AivisOS\Delivery\Conflicts::guidance( $key ) ); ?></span></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
					<?php endif; ?>
					<p style="margin-top:10px"><?php echo Menu::action_button( 'scan_conflicts', __( 'Scan pages now', 'aivis-os' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					<p class="description"><?php esc_html_e( 'Nothing is sent from here — not to Aivis-OS, not by email. Aivis-OS fetches this site’s publishing status, conflicts included, and decides who is told (see Status for Aivis-OS below).', 'aivis-os' ); ?></p>
				</div></div>

				<div class="postbox" id="aivis-status-key"><h2 class="hndle"><?php esc_html_e( 'Status for Aivis-OS', 'aivis-os' ); ?></h2><div class="inside">
					<?php $this->status_box(); ?>
				</div></div>

				<div class="postbox"><h2 class="hndle"><?php esc_html_e( 'Page cache', 'aivis-os' ); ?></h2><div class="inside">
					<table class="form-table" role="presentation">
						<tr><th scope="row"><label for="aivis_cache"><?php esc_html_e( 'Cache plugin', 'aivis-os' ); ?></label></th><td>
							<select id="aivis_cache" name="cache_adapter">
								<option value="auto" <?php selected( $o->cache_adapter(), 'auto' ); ?>><?php echo esc_html( sprintf( /* translators: %s: adapter label */ __( 'Detect automatically (currently: %s)', 'aivis-os' ), $current->label() ) ); ?></option>
								<?php foreach ( $adapters as $a ) : ?>
									<option value="<?php echo esc_attr( $a->id() ); ?>" <?php selected( $o->cache_adapter(), $a->id() ); ?> <?php disabled( ! $a->is_available() ); ?>><?php echo esc_html( $a->label() ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Changed structured data purges the affected pages. The plugin reports a page as live only when the cache plugin confirmed the purge — never before.', 'aivis-os' ); ?></p>
						</td></tr>
						<tr><th scope="row"><?php esc_html_e( 'On uninstall', 'aivis-os' ); ?></th><td>
							<label><input type="checkbox" name="keep_data" value="1" <?php checked( $o->keep_data_on_uninstall() ); ?>> <?php esc_html_e( 'Keep synced structured data and settings when the plugin is deleted (the token is always removed)', 'aivis-os' ); ?></label>
						</td></tr>
					</table>
				</div></div>

				<p><?php echo Menu::action_button( 'save_settings', __( 'Save changes', 'aivis-os' ), 'button button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php if ( 'none' !== $source ) : ?>
					&nbsp; <?php echo Menu::action_button( 'disconnect', __( 'Disconnect and remove local data', 'aivis-os' ), 'button button-link-delete', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php endif; ?></p>
			</form>
		</div>
		<?php
	}

	/** @param array<string,mixed> $post */
	public function save( array $post ): string {
		$o        = $this->plugin->options();
		$switched = false;
		if ( isset( $post['environment'] ) && 'constant' !== $o->api_base_source() ) {
			$env = sanitize_key( (string) $post['environment'] );
			if ( isset( Options::ENVIRONMENTS[ $env ] ) && $env !== $o->environment() ) {
				$this->switch_environment( $env );
				$switched = true;
			}
		}
		if ( 'constant' !== $o->token_source() ) {
			$tok = trim( (string) ( $post['aivis_token'] ?? '' ) );
			if ( '' !== $tok ) {
				if ( ! str_starts_with( $tok, 'aivis_' ) ) {
					return 'token_format';
				}
				$o->set_token( $tok );
				$o->set_token_status( null );
			}
		}
		$injection = ! empty( $post['injection'] );
		if ( $injection !== $o->injection_enabled() ) {
			// The switch changes what every cached page should carry (#61): purge the
			// pages that had, or will have, the block. Honest result recorded either way.
			$o->set_injection_enabled( $injection );
			$this->plugin->synchronizer()->purge( $this->plugin->repository()->active_urls() );
		}
		if ( isset( $post['pipeline'] ) ) {
			$this->switch_pipeline( sanitize_key( (string) $post['pipeline'] ) );
		}
		$o->set_on_demand_enabled( ! empty( $post['on_demand'] ) );
		$interval = (int) ( $post['interval'] ?? 900 );
		if ( $interval !== $o->sync_interval() ) {
			$o->set_sync_interval( $interval );
			Scheduler::reschedule_sync( $interval );
		}
		$o->set_cache_adapter( sanitize_key( (string) ( $post['cache_adapter'] ?? 'auto' ) ) );
		$o->set_keep_data_on_uninstall( ! empty( $post['keep_data'] ) );

		$hosts = array_filter( array_map( 'trim', explode( ',', (string) ( $post['allowed_hosts'] ?? '' ) ) ) );
		$bid   = sanitize_text_field( (string) ( $post['business_id'] ?? '' ) );
		if ( $switched ) {
			// The posted business came from the other instance's list: never bind it.
			return 'environment_switched';
		}
		if ( '' !== $bid ) {
			$b = null;
			foreach ( $this->businesses() as $cand ) {
				if ( (string) $cand['id'] === $bid ) {
					$b = $cand;
				}
			}
			// Hard rule (§07): the business domain must match this site.
			if ( $b && $this->host_eq( (string) wp_parse_url( (string) $b['baseUrl'], PHP_URL_HOST ), $o->site_host() ) ) {
				$o->set_business( $bid, (string) $b['name'], (string) $b['baseUrl'], $hosts );
				Scheduler::request_sync_now();
			} else {
				$o->record( 'AIVIS_SCOPE_MISMATCH', 'refused to bind a business whose domain does not match this site' );
				return 'auth_failed';
			}
		} elseif ( '' !== $o->business()['business_id'] ) {
			$cur = $o->business();
			$o->set_business( $cur['business_id'], $cur['business_name'], $cur['base_url'], $hosts );
		}
		if ( isset( $post['chain_lang'] ) && is_array( $post['chain_lang'] ) ) {
			$this->save_chain_languages( (array) $post['chain_lang'] );
		}
		return 'saved';
	}

	/**
	 * §06a — deliver another pipeline's documents from now on. Nothing is taken
	 * down here: each block stays until the chosen pipeline's document for that
	 * page replaces it, and a page the chosen pipeline has no document for
	 * keeps the block it has. A run in flight was fetching the other pipeline's
	 * documents, so it is dropped and the next one walks everything.
	 *
	 * @return bool True when the pipeline changed.
	 */
	public function switch_pipeline( string $pipeline ): bool {
		$o    = $this->plugin->options();
		$from = $o->pipeline();
		if ( ! $o->set_pipeline( $pipeline ) ) {
			return false;
		}
		$o->patch_sync_state( [ 'in_progress' => '', 'inventory' => [], 'chains' => null, 'pending' => [], 'force_full' => true, 'pipeline_unavailable' => false ] );
		$o->record( ErrorCode::PIPELINE_SWITCHED, sprintf( 'switched from %s to %s; the next sync asks for every page again, nothing was removed', Options::pipeline_label( $from ), Options::pipeline_label( $pipeline ) ) );
		Scheduler::request_sync_now();
		return true;
	}

	/**
	 * Switch between the Aivis-OS test and production instances (Q-01). The two
	 * instances hold different accounts and businesses, so everything that
	 * belonged to the previous one is let go: the binding, the token check,
	 * cached lists, the in-progress sync — and every row stops serving now,
	 * with its cache purged, rather than lingering until a retirement pass
	 * that could never see it.
	 */
	public function switch_environment( string $environment ): void {
		$o = $this->plugin->options();
		if ( ! isset( Options::ENVIRONMENTS[ $environment ] ) ) {
			return;
		}
		$from = $o->environment();
		$o->set_environment( $environment );
		$o->set_token_status( null );
		$o->clear_business();
		delete_transient( 'aivis_os_businesses' );
		$o->patch_sync_state( [ 'in_progress' => '', 'inventory' => [], 'chains' => null, 'pending' => [], 'chain_summaries' => [], 'chain_ids' => [], 'language_mismatch' => [], 'moved' => [], 'gone' => [], 'gone_probe_after' => 0, 'last_authoritative' => null ] );
		$urls = $this->plugin->repository()->deactivate_chains_not_in( [], ErrorCode::ENVIRONMENT_SWITCHED );
		if ( $urls ) {
			$this->plugin->synchronizer()->purge( $urls );
		}
		$o->record( ErrorCode::ENVIRONMENT_SWITCHED, sprintf( 'switched from %s to %s; business unbound, %d page(s) stopped serving, caches purged', $from, $environment, count( $urls ) ) );
	}

	/**
	 * §07a — persist the chain → language assignment. Only chains of the bound
	 * business and only languages this site has; a chain that loses its language
	 * stops serving now (rows deactivated, caches purged) rather than on the
	 * next sync.
	 *
	 * @param array<mixed,mixed> $posted chain_id => language code ('' = unassigned)
	 */
	public function save_chain_languages( array $posted ): void {
		$o       = $this->plugin->options();
		$catalog = $this->plugin->assignment()->catalog();
		$ids     = null === $catalog ? null : array_map( static fn( array $c ): string => $c['id'], $catalog );
		$langs   = Language::site_languages();
		$map     = [];
		foreach ( $posted as $chain => $code ) {
			$chain = sanitize_text_field( (string) $chain );
			$code  = Language::normalize( sanitize_text_field( (string) $code ) );
			if ( '' === $chain || '' === $code || ! isset( $langs[ $code ] ) ) {
				continue;
			}
			if ( null !== $ids && ! in_array( $chain, $ids, true ) ) {
				continue;
			}
			$map[ $chain ] = $code;
		}
		if ( $map === $o->chain_languages() ) {
			return;
		}
		$o->set_chain_languages( $map );
		$urls = $this->plugin->repository()->deactivate_chains_not_in( array_keys( $map ), ErrorCode::LANGUAGE_UNASSIGNED );
		if ( $urls ) {
			$this->plugin->synchronizer()->purge( $urls );
		}
		Scheduler::request_sync_now();
	}

	/** §11a — the read-only status document Aivis-OS fetches, and the key that gates it. */
	private function status_box(): void {
		$o   = $this->plugin->options();
		$key = $o->ensure_status_key();
		$url = rest_url( \AivisOS\Rest\StatusController::NS . '/status' );
		?>
		<p><?php esc_html_e( 'This plugin never sends anything to Aivis-OS. It keeps the status of publishing here — per page: what is published, with which content, since when, and when this site last saw it on the page — and Aivis-OS can fetch it from the endpoint below, presenting the key.', 'aivis-os' ); ?></p>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Endpoint', 'aivis-os' ); ?></th><td><code><?php echo esc_html( $url ); ?></code><br><span class="description"><?php esc_html_e( 'Per-page detail at …/status/urls, paged by cursor. Read-only; GET only.', 'aivis-os' ); ?></span></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Status key', 'aivis-os' ); ?></th><td>
				<?php if ( '' === $key ) : ?>
					<span class="aivis-chip"><?php esc_html_e( 'Disabled', 'aivis-os' ); ?></span> <span class="description"><?php esc_html_e( 'The endpoint answers 404 until a key is issued.', 'aivis-os' ); ?></span>
					<p style="margin-top:8px"><?php echo Menu::action_button( 'status_key_regenerate', __( 'Issue a key', 'aivis-os' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<?php else : ?>
					<code id="aivis-status-key-value"><?php echo esc_html( $key ); ?></code>
					<p class="description"><?php esc_html_e( 'Enter this in Aivis-OS for this business. It is not the API token: it reaches nothing but the status document, which names this site’s pages and their publishing state and never the token.', 'aivis-os' ); ?></p>
					<pre style="margin:8px 0;padding:8px;background:#f6f7f7;overflow:auto">curl -H "Authorization: Bearer <?php echo esc_html( $key ); ?>" <?php echo esc_html( $url ); ?></pre>
					<p><?php echo Menu::action_button( 'status_key_regenerate', __( 'Regenerate', 'aivis-os' ), 'button', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo Menu::action_button( 'status_key_disable', __( 'Disable', 'aivis-os' ), 'button button-link-delete', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<?php endif; ?>
			</td></tr>
		</table>
		<?php
	}

	/** @param array<string,mixed> $biz */
	private function languages_box( array $biz ): void {
		$o        = $this->plugin->options();
		$provider = Language::provider();
		$langs    = Language::site_languages();
		$names    = array_map( static fn( array $l ): string => $l['name'] . ' (' . $l['code'] . ')' . ( $l['default'] ? ' · ' . __( 'default', 'aivis-os' ) : '' ), $langs );
		?>
		<p><?php echo wp_kses_post( sprintf(
			/* translators: 1: comma-separated languages, 2: provider name */
			_n( 'This site publishes in <strong>%1$s</strong> — %2$s.', 'This site publishes in <strong>%1$s</strong> — managed by %2$s.', count( $langs ), 'aivis-os' ),
			esc_html( implode( ', ', $names ) ),
			esc_html( Language::provider_label( $provider ) )
		) ); ?></p>
		<p class="description"><?php esc_html_e( 'Each chain is one language in Aivis-OS — intents and forensic prompts are bound per language. Assign every chain to the WordPress language its pages are in. A language without a chain receives no structured data; a chain without a language is not synced. Language subdomains (de.example.com) are fine; a separate domain per language needs its own Aivis-OS business and its own WordPress site.', 'aivis-os' ); ?></p>
		<?php
		if ( '' === $biz['business_id'] ) {
			echo '<p class="description">' . esc_html__( 'Bind a business first — the chains come from Aivis-OS.', 'aivis-os' ) . '</p>';
			return;
		}
		$assignment = $this->plugin->assignment();
		$catalog    = $assignment->catalog();
		if ( null === $catalog ) {
			echo '<div class="notice notice-warning inline" style="margin:0"><p>' . esc_html__( 'Aivis-OS could not be reached, so the chain list is unavailable right now. Existing assignments are unchanged.', 'aivis-os' ) . '</p></div>';
			return;
		}
		if ( ! $catalog ) {
			echo '<p>' . esc_html__( 'This business has no chains yet. Create one in Aivis-OS for each language of this site.', 'aivis-os' ) . '</p>';
			return;
		}
		$map      = $o->chain_languages();
		$counts   = $this->plugin->repository()->counts_by_chain();
		$mismatch = (array) ( $o->sync_state()['language_mismatch'] ?? [] );
		?>
		<table class="widefat striped"><thead><tr>
			<th><?php esc_html_e( 'Chain', 'aivis-os' ); ?></th>
			<th><?php esc_html_e( 'Language in Aivis-OS', 'aivis-os' ); ?></th>
			<th><?php esc_html_e( 'Serves WordPress language', 'aivis-os' ); ?></th>
			<th><?php esc_html_e( 'Pages', 'aivis-os' ); ?></th>
		</tr></thead><tbody>
		<?php foreach ( $catalog as $c ) :
			$hint    = $assignment->hint( $c['id'] );
			$current = $map[ $c['id'] ] ?? '';
			$suggest = '';
			if ( '' === $current && null !== $hint['language'] && ! $hint['mixed'] ) {
				foreach ( $langs as $code => $l ) {
					if ( Language::same( $hint['language'], $code ) ) {
						$suggest = $code;
						break;
					}
				}
			}
			$cnt = $counts[ $c['id'] ] ?? [ 'active' => 0, 'hold' => 0, 'suspended' => 0, 'inactive' => 0, 'total' => 0 ];
			?>
			<tr>
				<td><strong><?php echo esc_html( $c['name'] ); ?></strong><br><span class="description"><code><?php echo esc_html( $c['id'] ); ?></code> · <?php echo esc_html( sprintf( /* translators: 1: state, 2: url count */ __( '%1$s · %2$d URLs', 'aivis-os' ), ucfirst( str_replace( '_', ' ', $c['state'] ) ), $c['urlCount'] ) ); ?></span></td>
				<td><?php
					if ( null === $hint['language'] ) {
						echo '<span class="description">' . esc_html__( 'none reported — no pages and no single declared language', 'aivis-os' ) . '</span>';
					} elseif ( $hint['mixed'] ) {
						echo '<span class="aivis-chip aivis-chip--warn">' . esc_html( sprintf( /* translators: %s: comma-separated language codes */ __( 'mixed: %s — one chain, several languages; assign the one this site should take from it, or split the chain in Aivis-OS', 'aivis-os' ), implode( ', ', $hint['languages'] ) ) ) . '</span>';
					} else {
						echo '<code>' . esc_html( $hint['language'] ) . '</code>';
					}
					if ( isset( $mismatch[ $c['id'] ] ) ) {
						echo ' <span class="aivis-chip aivis-chip--bad">' . esc_html( sprintf( /* translators: 1: count, 2: code */ __( '%1$d pages reported as %2$s', 'aivis-os' ), (int) $mismatch[ $c['id'] ]['count'], (string) $mismatch[ $c['id'] ]['aivis'] ) ) . '</span>';
					}
				?></td>
				<td>
					<select name="chain_lang[<?php echo esc_attr( $c['id'] ); ?>]">
						<option value=""><?php esc_html_e( '— not assigned (not synced) —', 'aivis-os' ); ?></option>
						<?php foreach ( $langs as $code => $l ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( '' !== $current ? $current : $suggest, $code ); ?>><?php echo esc_html( $l['name'] . ' (' . $code . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php if ( '' === $current && '' !== $suggest ) : ?><br><span class="description"><?php esc_html_e( 'suggested from the chain’s language in Aivis-OS — save to confirm', 'aivis-os' ); ?></span><?php endif; ?>
				</td>
				<td><?php echo esc_html( sprintf( /* translators: 1: active, 2: holding */ __( '%1$d injected · %2$d holding', 'aivis-os' ), $cnt['active'], $cnt['hold'] ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<p style="margin-top:10px">
		<?php foreach ( $assignment->summary( $catalog )['languages'] as $l ) :
			if ( $l['chains'] ) : ?>
				<span class="aivis-chip aivis-chip--ok"><?php echo esc_html( sprintf( /* translators: 1: language, 2: chain count */ _n( '%1$s — %2$d chain', '%1$s — %2$d chains', count( $l['chains'] ), 'aivis-os' ), $l['name'], count( $l['chains'] ) ) ); ?></span>
			<?php else : ?>
				<span class="aivis-chip aivis-chip--bad"><?php echo esc_html( sprintf( /* translators: %s: language */ __( '%s — no chain: nothing is injected on these pages', 'aivis-os' ), $l['name'] ) ); ?></span>
			<?php endif;
		endforeach; ?>
		</p>
		<?php
	}

	/**
	 * The chip next to the test button: what went wrong, where (§11 / #69).
	 *
	 * @param array{kind:string,status:int,detail:string,host:string}|null $f
	 */
	public static function failure_label( ?array $f ): string {
		if ( null === $f ) {
			return __( 'Token invalid or revoked', 'aivis-os' );
		}
		// "the Test environment" / "the Production environment", or a custom host (§11).
		$where = Options::instance_label( (string) $f['host'] );
		return match ( $f['kind'] ) {
			'auth'           => sprintf( /* translators: %s: the environment */ __( 'Token rejected by %s', 'aivis-os' ), $where ),
			'account'        => sprintf( /* translators: %s: the environment */ __( 'Account deactivated on %s', 'aivis-os' ), $where ),
			'client_too_old' => __( 'Plugin update required', 'aivis-os' ),
			'throttled'      => sprintf( /* translators: %s: the environment */ __( 'Rate-limited by %s — retry in a minute', 'aivis-os' ), $where ),
			'transport'      => sprintf( /* translators: %s: the environment */ __( 'Could not reach %s', 'aivis-os' ), $where ),
			default          => sprintf( /* translators: 1: the environment, 2: HTTP status */ __( 'Unexpected answer from %1$s (HTTP %2$d)', 'aivis-os' ), $where, $f['status'] ),
		};
	}

	/**
	 * #73 — after a successful connection test, bind the one business whose
	 * domain is this site without waiting for a second Save (the Business box
	 * is empty until the token is verified, so the first Save posts no id).
	 * Two candidates still wait for the admin; none is reported by the box.
	 *
	 * @return string|null The bound business's name, or null when nothing was bound.
	 */
	public function auto_bind(): ?string {
		$o = $this->plugin->options();
		if ( '' !== $o->business()['business_id'] ) {
			return null;
		}
		$host     = $o->site_host();
		$matching = array_values( array_filter( $this->businesses(), fn( array $b ): bool => $this->host_eq( (string) wp_parse_url( (string) ( $b['baseUrl'] ?? '' ), PHP_URL_HOST ), $host ) ) );
		if ( 1 !== count( $matching ) ) {
			return null;
		}
		$b = $matching[0];
		$o->set_business( (string) $b['id'], (string) $b['name'], (string) $b['baseUrl'], [] );
		Scheduler::request_sync_now();
		return (string) $b['name'];
	}

	/** @return list<array<string,mixed>> cached briefly; this is admin-only. */
	private function businesses(): array {
		$o = $this->plugin->options();
		if ( 'none' === $o->token_source() ) {
			return [];
		}
		$cached = get_transient( 'aivis_os_businesses' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$all    = [];
		$cursor = null;
		$ok     = false;
		do {
			$r = $this->plugin->client()->businesses( $cursor );
			if ( ! $r->ok() ) {
				break;
			}
			$ok = true;
			foreach ( (array) ( $r->body['items'] ?? [] ) as $b ) {
				$all[] = $b;
			}
			$cursor = ( ! empty( $r->body['hasMore'] ) && is_string( $r->body['nextCursor'] ?? null ) ) ? $r->body['nextCursor'] : null;
		} while ( null !== $cursor );
		// Cache only a successful walk: a failed one must not hide the fixed
		// token behind five minutes of an empty list.
		if ( $ok ) {
			set_transient( 'aivis_os_businesses', $all, 5 * MINUTE_IN_SECONDS );
		}
		return $all;
	}

	private function host_eq( string $a, string $b ): bool {
		$s = static fn( string $h ): string => (string) preg_replace( '/^www\./', '', strtolower( $h ) );
		return '' !== $a && $s( $a ) === $s( $b );
	}
}
