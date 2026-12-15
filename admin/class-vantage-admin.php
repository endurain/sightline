<?php
/**
 * Admin screens.
 *
 *   Vantage > Dashboard  (page=vantage)           Phase 5 attribution dashboard;
 *                                                 rendered by assets/js/dashboard.js
 *                                                 from the /reports/* REST API.
 *   Vantage > Settings   (page=vantage-settings)  table counts, privacy (consent,
 *                                                 retention, erasure, uninstall, pepper),
 *                                                 iframe form attribution, AI access,
 *                                                 demo data.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_vantage_seed', array( __CLASS__, 'handle_seed' ) );
		add_action( 'admin_post_vantage_clear', array( __CLASS__, 'handle_clear' ) );
		add_action( 'admin_post_vantage_save_iframe', array( __CLASS__, 'handle_save_iframe' ) );
		add_action( 'admin_post_vantage_save_fields', array( __CLASS__, 'handle_save_fields' ) );
		add_action( 'admin_post_vantage_create_key', array( __CLASS__, 'handle_create_key' ) );
		add_action( 'admin_post_vantage_revoke_key', array( __CLASS__, 'handle_revoke_key' ) );
		add_action( 'admin_post_vantage_key_rows', array( __CLASS__, 'handle_key_rows' ) );
		add_action( 'admin_post_vantage_save_privacy', array( __CLASS__, 'handle_save_privacy' ) );
		add_action( 'admin_post_vantage_pepper', array( __CLASS__, 'handle_pepper' ) );
	}

	const DASHBOARD_HOOK = 'toplevel_page_vantage';

	public static function menu() {
		add_menu_page(
			'Vantage',
			'Vantage',
			'manage_options',
			'vantage',
			array( __CLASS__, 'render_dashboard' ),
			'dashicons-chart-line',
			58
		);
		add_submenu_page( 'vantage', 'Vantage dashboard', 'Dashboard', 'manage_options', 'vantage', array( __CLASS__, 'render_dashboard' ) );
		add_submenu_page( 'vantage', 'Vantage settings', 'Settings', 'manage_options', 'vantage-settings', array( __CLASS__, 'render' ) );
	}

	/**
	 * Dashboard assets, on the dashboard screen ONLY (ECharts is ~1.1 MB).
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue( $hook ) {
		if ( self::DASHBOARD_HOOK !== $hook ) {
			return;
		}
		wp_enqueue_style( 'vantage-dashboard', VANTAGE_URL . 'assets/css/dashboard.css', array(), VANTAGE_VERSION );
		// Bundled locally (WP.org disallows CDN libraries). Apache-2.0; see assets/vendor/echarts/.
		wp_enqueue_script( 'vantage-echarts', VANTAGE_URL . 'assets/vendor/echarts/echarts.min.js', array(), '6.1.0', true );
		wp_enqueue_script( 'vantage-dashboard', VANTAGE_URL . 'assets/js/dashboard.js', array( 'vantage-echarts' ), VANTAGE_VERSION, true );
		wp_localize_script(
			'vantage-dashboard',
			'VantageDashboard',
			array(
				'api'         => esc_url_raw( rest_url( Vantage_REST::NAMESPACE . '/reports/' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'today'       => wp_date( 'Y-m-d' ),
				'timezone'    => wp_timezone_string(),
				'tzNamed'     => '' !== (string) get_option( 'timezone_string' ),
				'tzUrl'       => esc_url_raw( admin_url( 'options-general.php#timezone_string' ) ),
				'settingsUrl' => esc_url_raw( admin_url( 'admin.php?page=vantage-settings' ) ),
			)
		);
	}

	public static function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// The whole UI is built by dashboard.js; this is the mount point plus a
		// no-JS fallback.
		?>
		<div class="wrap vt-dash-wrap">
			<h1 class="screen-reader-text">Vantage dashboard</h1>
			<div id="vt-dash" class="vt-dash">
				<noscript><p>The Vantage dashboard needs JavaScript.</p></noscript>
			</div>
		</div>
		<?php
	}

	/**
	 * Row counts for the three tables.
	 *
	 * @return array
	 */
	public static function counts() {
		global $wpdb;
		$out = array();
		foreach ( array( 'visitors', 'touches', 'conversions' ) as $short ) {
			$table           = Vantage_Schema::table( $short );
			$out[ $short ]   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ); // phpcs:ignore WordPress.DB
		}
		return $out;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$counts = self::counts();

		// Notices from redirects.
		if ( isset( $_GET['seeded'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$n = (int) $_GET['seeded']; // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>Seeded ' . esc_html( number_format_i18n( $n ) ) . ' visitors.</p></div>';
		}
		if ( isset( $_GET['cleared'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>Vantage data cleared.</p></div>';
		}
		if ( isset( $_GET['iframe_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>Iframe form attribution settings saved.</p></div>';
		}
		$iframe_on      = Vantage_Iframe::enabled();
		$iframe_domains = Vantage_Iframe::domains();
		?>
		<div class="wrap">
			<h1>Vantage settings</h1>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=vantage' ) ); ?>">&larr; Back to the dashboard</a></p>

			<h2>Database</h2>
			<table class="widefat striped" style="max-width:420px">
				<tbody>
					<tr><td>Visitors</td><td><strong><?php echo esc_html( number_format_i18n( $counts['visitors'] ) ); ?></strong></td></tr>
					<tr><td>Touches</td><td><strong><?php echo esc_html( number_format_i18n( $counts['touches'] ) ); ?></strong></td></tr>
					<tr><td>Conversions</td><td><strong><?php echo esc_html( number_format_i18n( $counts['conversions'] ) ); ?></strong></td></tr>
				</tbody>
			</table>

			<?php self::render_privacy(); ?>

			<h2>Iframe form attribution</h2>
			<p style="max-width:640px">
				For CRM forms embedded as an iframe (Pardot, HubSpot share links), Vantage
				can't reach inside the form, but it can add first- and last-touch UTMs to the
				iframe's URL before it loads. Only iframes on the domains below are changed.
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="vantage_save_iframe">
				<?php wp_nonce_field( 'vantage_save_iframe' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Enable iframe form attribution</th>
						<td>
							<label>
								<input type="checkbox" name="vantage_iframe_enabled" value="1" <?php checked( $iframe_on ); ?>>
								Add attribution to allowlisted form iframes
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vantage_iframe_domains">Form domain allowlist</label></th>
						<td>
							<textarea id="vantage_iframe_domains" name="vantage_iframe_domains" rows="5" cols="40" class="code"><?php echo esc_textarea( implode( "\n", $iframe_domains ) ); ?></textarea>
							<p class="description">
								One domain per line. Subdomains match too. Add your Pardot
								custom tracker domain (for example <code>go.yourcompany.com</code>).
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( 'Save iframe settings' ); ?>
			</form>

			<h3>Setup checklist (required for the data to land)</h3>
			<ol style="max-width:640px">
				<li>Use the field names your form already has: list them under
					<strong>Form fields</strong> below. Without that, the iframe URL carries
					<code>utm_source</code>, <code>utm_medium</code>, <code>utm_campaign</code>
					(last touch) and Vantage's own first / last touch names.</li>
				<li><strong>Pardot:</strong> the hidden fields must be set to prefill from the
					URL. If this isn't set, the values arrive in the iframe URL but are
					silently ignored.</li>
				<li><strong>HubSpot share links:</strong> HubSpot prefills hidden fields from
					URL parameters matching the property's internal name.</li>
				<li>Add the form's domain to the allowlist, enable the toggle, then load a page
					with <code>?utm_source=test</code> and confirm the iframe URL carries
					<code>utm_source=test</code> (browser devtools &rarr; Elements).</li>
			</ol>

			<?php self::render_fields(); ?>

			<?php self::render_ai_access(); ?>

			<h2>Demo data</h2>
			<p style="max-width:640px">
				Generate ~2,000 synthetic visitors with realistic multi-touch
				journeys so later phases have data to build against. No real data
				is used and no email addresses are stored.
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
				<input type="hidden" name="action" value="vantage_seed">
				<?php wp_nonce_field( 'vantage_seed' ); ?>
				<button class="button button-primary">Seed demo data</button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('Clear all Vantage data? This cannot be undone.');">
				<input type="hidden" name="action" value="vantage_clear">
				<?php wp_nonce_field( 'vantage_clear' ); ?>
				<button class="button">Clear data</button>
			</form>
		</div>
		<?php
	}

	/** Settings section: consent, retention, erasure, uninstall, pepper (Phase 6). */
	private static function render_privacy() {
		$saved   = isset( $_GET['privacy_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$pmsg    = isset( $_GET['pepper'] ) ? sanitize_key( $_GET['pepper'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$mode    = Vantage_Consent::mode();
		$cat     = Vantage_Consent::category();
		$without = Vantage_Consent::without();
		$api     = Vantage_Consent::api_active();
		$days    = Vantage_Retention::days();
		$last    = get_option( 'vantage_retention_last' );
		$keep    = (bool) get_option( 'vantage_keep_data' );
		$pstate  = Vantage_Pepper::check();
		$stored  = Vantage_Pepper::stored();
		$line    = $stored ? "define( 'VANTAGE_PEPPER', '" . $stored . "' );" : '';
		?>
		<h2 id="vantage-privacy">Privacy</h2>
		<?php if ( $saved ) : ?>
			<div class="notice notice-success inline"><p>Privacy settings saved.</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vantage_save_privacy">
			<?php wp_nonce_field( 'vantage_save_privacy' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Consent</th>
					<td>
						<fieldset>
							<label><input type="radio" name="consent_mode" value="auto" <?php checked( 'auto', $mode ); ?>>
								Follow the consent banner if there is one (recommended)</label><br>
							<label><input type="radio" name="consent_mode" value="require" <?php checked( 'require', $mode ); ?>>
								Always wait for consent</label><br>
							<label><input type="radio" name="consent_mode" value="off" <?php checked( 'off', $mode ); ?>>
								Ignore consent signals</label>
						</fieldset>
						<p class="description" style="max-width:640px">
							<?php if ( $api ) : ?>
								The WP Consent API is active, so Vantage follows your consent banner: nothing is stored in the visitor's browser until they agree.
							<?php else : ?>
								No consent banner that uses the WP Consent API was found, so Vantage captures every visitor unless you pick "Always wait".
								Most banners (Complianz, CookieYes and others) report through the free WP Consent API plugin.
								Other banners can call <code>window.vantageConsent = true</code> when the visitor agrees.
							<?php endif; ?>
						</p>
						<p>
							<label for="consent_category">Consent category Vantage needs</label>
							<select id="consent_category" name="consent_category">
								<option value="statistics" <?php selected( 'statistics', $cat ); ?>>Statistics</option>
								<option value="marketing" <?php selected( 'marketing', $cat ); ?>>Marketing</option>
							</select>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Visitors without consent</th>
					<td>
						<fieldset>
							<label><input type="radio" name="without_consent" value="full" <?php checked( 'full', $without ); ?>>
								Count their visits, and credit a form sent from the page they landed on (recommended)</label><br>
							<label><input type="radio" name="without_consent" value="count" <?php checked( 'count', $without ); ?>>
								Count their visits only</label><br>
							<label><input type="radio" name="without_consent" value="none" <?php checked( 'none', $without ); ?>>
								Nothing</label>
						</fieldset>
						<p class="description" style="max-width:640px">
							Neither stores anything in the visitor's browser or gives them an id. Visits are counted per hour and source, with no id, IP or URL.
							Crediting a form puts the landing page's campaign on that form, so the submission is credited to it (one touch, no earlier visits).
							That links a campaign to the person's email without consent, which relies on legitimate interest: mention it in your privacy policy.
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="retention_days">Keep data for</label></th>
					<td>
						<select id="retention_days" name="retention_days">
							<?php foreach ( Vantage_Retention::CHOICES as $d => $label ) : ?>
								<option value="<?php echo esc_attr( $d ); ?>" <?php selected( $d, $days ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description" style="max-width:640px">
							Visits and form submissions older than this are deleted once a day. Reports for older dates will be empty.
							<?php if ( is_array( $last ) && ! empty( $last['time'] ) ) : ?>
								Last run <?php echo esc_html( human_time_diff( strtotime( $last['time'] ) ) ); ?> ago:
								<?php echo esc_html( number_format_i18n( (int) $last['touches'] ) ); ?> visits and
								<?php echo esc_html( number_format_i18n( (int) $last['conversions'] ) ); ?> submissions deleted.
							<?php endif; ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">When the plugin is deleted</th>
					<td>
						<label><input type="checkbox" name="keep_data" value="1" <?php checked( $keep ); ?>>
							Keep Vantage's data (otherwise all of it is removed)</label>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Save privacy settings' ); ?>
		</form>

		<h3>Requests from a person</h3>
		<p style="max-width:640px">
			To delete or export what Vantage holds about someone, use WordPress's
			<a href="<?php echo esc_url( admin_url( 'erase-personal-data.php' ) ); ?>">Erase Personal Data</a> and
			<a href="<?php echo esc_url( admin_url( 'export-personal-data.php' ) ); ?>">Export Personal Data</a>
			tools with their email address. Vantage finds them by the same one-way hash it uses for form submissions.
			Visits from a device they never submitted a form on can't be linked to the email.
		</p>

		<h3>Pepper</h3>
		<p style="max-width:640px">
			The pepper is the secret Vantage mixes into each email before hashing it, so
			stored hashes can't be matched against lists of known emails.
		</p>
		<?php if ( 'dropped' === $pmsg ) : ?>
			<div class="notice notice-success inline"><p>The database copy of the pepper was removed.</p></div>
		<?php elseif ( 'accepted' === $pmsg ) : ?>
			<div class="notice notice-success inline"><p>The current pepper is now the one Vantage checks against.</p></div>
		<?php endif; ?>

		<?php if ( 'constant' === $pstate ) : ?>
			<p><strong>Stored in wp-config.php.</strong> This is the recommended setup.</p>
		<?php elseif ( 'both' === $pstate ) : ?>
			<p><strong>Stored in wp-config.php</strong>, and a copy is still in the database.
				Remove the copy so a stolen database doesn't include it.</p>
			<?php self::pepper_button( 'drop', 'Remove the database copy' ); ?>
		<?php elseif ( 'database' === $pstate ) : ?>
			<div class="notice notice-warning inline" style="max-width:640px">
				<p><strong>Stored in the database, next to the hashes.</strong> It works, but anyone with a copy
					of the database has both. Move it to <code>wp-config.php</code> if your host allows it:</p>
				<ol>
					<li>Add this line to <code>wp-config.php</code>, above "That's all, stop editing". Use exactly this value: a different one breaks matching for everyone already recorded.
						<details><summary>Show the line</summary><p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $line ); ?>" onclick="this.select()"></p></details>
					</li>
					<li>Reload this page and click "Remove the database copy".</li>
				</ol>
			</div>
		<?php elseif ( 'mismatch' === $pstate ) : ?>
			<div class="notice notice-error inline" style="max-width:640px">
				<p><strong>The VANTAGE_PEPPER in wp-config.php is different from the one Vantage was using.</strong>
					New form submissions won't match the people already recorded, so one person can be counted twice.
					Erasure requests still find both. To fix it, set wp-config.php to the original value:</p>
				<details><summary>Show the line</summary><p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $line ); ?>" onclick="this.select()"></p></details>
			</div>
		<?php else : ?>
			<div class="notice notice-error inline" style="max-width:640px">
				<p><strong>The pepper has changed, and the original is no longer on this site.</strong>
					This happens when VANTAGE_PEPPER is removed from or edited in wp-config.php after the database copy was deleted.
					Put the original line back in wp-config.php if you have it. Until then, people recorded before the change
					can't be matched to new submissions or found by erasure requests.</p>
				<p>If the original is lost, accept the current pepper to clear this warning.</p>
				<?php self::pepper_button( 'accept', 'Accept the current pepper' ); ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param string $op    drop | accept.
	 * @param string $label Button text.
	 */
	private static function pepper_button( $op, $label ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vantage_pepper">
			<input type="hidden" name="op" value="<?php echo esc_attr( $op ); ?>">
			<?php wp_nonce_field( 'vantage_pepper' ); ?>
			<button class="button"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	public static function handle_save_privacy() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_save_privacy' );
		$mode = isset( $_POST['consent_mode'] ) ? sanitize_key( wp_unslash( $_POST['consent_mode'] ) ) : 'auto';
		$cat  = isset( $_POST['consent_category'] ) ? sanitize_key( wp_unslash( $_POST['consent_category'] ) ) : 'statistics';
		update_option( Vantage_Consent::OPT_MODE, in_array( $mode, Vantage_Consent::MODES, true ) ? $mode : 'auto' );
		update_option( Vantage_Consent::OPT_CATEGORY, in_array( $cat, Vantage_Consent::CATEGORIES, true ) ? $cat : 'statistics' );
		$without = isset( $_POST['without_consent'] ) ? sanitize_key( wp_unslash( $_POST['without_consent'] ) ) : 'full';
		update_option( Vantage_Consent::OPT_WITHOUT, in_array( $without, Vantage_Consent::WITHOUT, true ) ? $without : 'full' );
		Vantage_Retention::set_days( isset( $_POST['retention_days'] ) ? (int) $_POST['retention_days'] : 0 );
		update_option( 'vantage_keep_data', empty( $_POST['keep_data'] ) ? 0 : 1, false );
		wp_safe_redirect( admin_url( 'admin.php?page=vantage-settings&privacy_saved=1#vantage-privacy' ) );
		exit;
	}

	public static function handle_pepper() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_pepper' );
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$msg = '';
		if ( 'drop' === $op && Vantage_Pepper::drop_db_copy() ) {
			$msg = 'dropped';
		} elseif ( 'accept' === $op && 'changed' === Vantage_Pepper::check() ) {
			Vantage_Pepper::accept_current();
			$msg = 'accepted';
		}
		wp_safe_redirect( admin_url( 'admin.php?page=vantage-settings&pepper=' . $msg . '#vantage-privacy' ) );
		exit;
	}

	/** Settings section: API keys for the AI assistant endpoint. */
	private static function render_ai_access() {
		$new_key = get_transient( 'vantage_new_key_' . get_current_user_id() );
		if ( $new_key ) {
			delete_transient( 'vantage_new_key_' . get_current_user_id() );
		}
		$revoked = isset( $_GET['key_revoked'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$keys    = Vantage_API_Keys::all();
		$calls   = array_slice( Vantage_MCP::recent_calls(), 0, 10 );
		$https   = is_ssl() || 0 === strpos( Vantage_MCP::url(), 'https://' );
		?>
		<h2 id="vantage-ai">AI assistant access</h2>
		<p style="max-width:640px">
			Let an AI assistant (Claude, ChatGPT, Cursor, or an automation tool) answer
			questions about your attribution without logging in here. It connects to the
			endpoint below with an API key. Assistants get read-only summaries: credit per
			channel, path flows, traffic, drop-off and top pages. Never emails, names,
			form contents or internal ids.
		</p>
		<p style="max-width:640px">
			<strong>Per-conversion paths</strong> are off unless you allow them for a key. With
			them, the assistant can list each conversion with the channels that led to it, the
			times, the form and the page. There's no name or email in it, but someone with
			your CRM could match a row to a lead by its time, so it is personal data that goes
			to the assistant's provider. Allow it only for assistants you'd trust with that.
		</p>
		<p><strong>Endpoint (MCP):</strong> <code><?php echo esc_html( Vantage_MCP::url() ); ?></code></p>
		<?php if ( ! $https ) : ?>
			<p class="description">This site isn't on HTTPS, so the endpoint only works on local or development sites.</p>
		<?php endif; ?>

		<?php if ( $new_key ) : ?>
			<div class="notice notice-warning inline" style="max-width:640px">
				<p><strong>Copy this key now. It won't be shown again.</strong></p>
				<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $new_key ); ?>" onclick="this.select()"></p>
				<p>In your assistant's connector settings, use the endpoint above and send the key as
					<code>Authorization: Bearer &lt;key&gt;</code>.</p>
			</div>
		<?php elseif ( $revoked ) : ?>
			<div class="notice notice-success inline"><p>Key revoked. Assistants using it lose access immediately.</p></div>
		<?php endif; ?>

		<?php if ( $keys ) : ?>
			<table class="widefat striped" id="vantage-keys" style="max-width:860px">
				<thead><tr><th>Name</th><th>Key</th><th>Created</th><th>Last used</th><th>Per-conversion paths</th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $keys as $k ) : ?>
					<tr>
						<td><?php echo esc_html( $k['name'] ); ?></td>
						<td><code><?php echo esc_html( $k['prefix'] ); ?>&hellip;</code></td>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $k['created'] ) ) ); ?></td>
						<td><?php echo esc_html( $k['last_used'] ? human_time_diff( strtotime( $k['last_used'] ) ) . ' ago' : 'Never' ); ?></td>
						<td class="vt-key-rows">
							<?php $rows_on = Vantage_API_Keys::allows_rows( $k ); ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="vantage_key_rows">
								<input type="hidden" name="key_id" value="<?php echo esc_attr( $k['id'] ); ?>">
								<input type="hidden" name="rows" value="<?php echo $rows_on ? '0' : '1'; ?>">
								<?php wp_nonce_field( 'vantage_key_rows' ); ?>
								<?php echo $rows_on ? '<strong>Allowed</strong>' : 'Off'; ?>
								<button class="button button-small"><?php echo $rows_on ? 'Turn off' : 'Allow'; ?></button>
							</form>
						</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Revoke this key? Assistants using it lose access.');">
								<input type="hidden" name="action" value="vantage_revoke_key">
								<input type="hidden" name="key_id" value="<?php echo esc_attr( $k['id'] ); ?>">
								<?php wp_nonce_field( 'vantage_revoke_key' ); ?>
								<button class="button button-link-delete">Revoke</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
			<input type="hidden" name="action" value="vantage_create_key">
			<?php wp_nonce_field( 'vantage_create_key' ); ?>
			<label for="vantage_key_name">New key for</label>
			<input type="text" id="vantage_key_name" name="key_name" placeholder="e.g. Claude desktop (Pat)" maxlength="80" required>
			<label style="margin:0 8px"><input type="checkbox" id="vantage_key_rows" name="key_rows" value="1"> Allow per-conversion paths</label>
			<button class="button">Create key</button>
		</form>

		<?php if ( $calls ) : ?>
			<h3>Recent assistant requests</h3>
			<table class="widefat striped" style="max-width:760px">
				<thead><tr><th>When</th><th>Key</th><th>Report</th><th>Arguments</th></tr></thead>
				<tbody>
				<?php foreach ( $calls as $c ) : ?>
					<tr>
						<td><?php echo esc_html( human_time_diff( strtotime( $c['time'] ) ) . ' ago' ); ?></td>
						<td><?php echo esc_html( $c['name'] ); ?></td>
						<td><code><?php echo esc_html( $c['tool'] ); ?></code></td>
						<td><?php if ( $c['args'] ) : ?><code><?php echo esc_html( wp_json_encode( $c['args'] ) ); ?></code><?php else : ?><span class="description">defaults</span><?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	public static function handle_create_key() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_create_key' );
		$name = isset( $_POST['key_name'] ) ? sanitize_text_field( wp_unslash( $_POST['key_name'] ) ) : '';
		$made = Vantage_API_Keys::create( $name, ! empty( $_POST['key_rows'] ) );
		// Shown once on the next page load; never put in a URL.
		set_transient( 'vantage_new_key_' . get_current_user_id(), $made['key'], 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=vantage-settings#vantage-ai' ) );
		exit;
	}

	public static function handle_revoke_key() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_revoke_key' );
		$id = isset( $_POST['key_id'] ) ? sanitize_key( wp_unslash( $_POST['key_id'] ) ) : '';
		Vantage_API_Keys::revoke( $id );
		wp_safe_redirect( admin_url( 'admin.php?page=vantage-settings&key_revoked=1#vantage-ai' ) );
		exit;
	}

	public static function handle_key_rows() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_key_rows' );
		$id = isset( $_POST['key_id'] ) ? sanitize_key( wp_unslash( $_POST['key_id'] ) ) : '';
		Vantage_API_Keys::set_rows( $id, ! empty( $_POST['rows'] ) );
		wp_safe_redirect( admin_url( 'admin.php?page=vantage-settings#vantage-ai' ) );
		exit;
	}

	public static function handle_seed() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_seed' );

		$created = Vantage_Seeder::seed( 2000 );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => 'vantage-settings',
					'seeded' => $created,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public static function handle_save_iframe() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_save_iframe' );

		$enabled = ! empty( $_POST['vantage_iframe_enabled'] );
		$raw     = isset( $_POST['vantage_iframe_domains'] ) ? sanitize_textarea_field( wp_unslash( $_POST['vantage_iframe_domains'] ) ) : '';

		update_option( Vantage_Iframe::OPT_ENABLED, $enabled ? 1 : 0 );
		update_option( Vantage_Iframe::OPT_DOMAINS, Vantage_Iframe::sanitize_domains( $raw ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'vantage-settings',
					'iframe_saved' => 1,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** Settings section: which form fields / iframe parameters get which value. */
	private static function render_fields() {
		$saved    = isset( $_GET['fields_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$rejected = get_transient( 'vantage_fields_rejected_' . get_current_user_id() );
		if ( $rejected ) {
			delete_transient( 'vantage_fields_rejected_' . get_current_user_id() );
		}
		$custom   = Vantage_Fields::custom();
		$builtin  = array();
		foreach ( array( Vantage_Fields::standard_names(), Vantage_Fields::own_names() ) as $i => $set ) {
			foreach ( $set as $name => $key ) {
				$builtin[ $key ][] = array( $name, 0 === $i );
			}
		}
		?>
		<h2 id="vantage-fields">Form fields</h2>
		<?php if ( $saved ) : ?>
			<div class="notice notice-success inline"><p>Form field settings saved.</p></div>
		<?php endif; ?>
		<?php if ( $rejected ) : ?>
			<div class="notice notice-warning inline"><p>Not saved:</p><ul style="list-style:disc;margin-left:20px">
				<?php foreach ( (array) $rejected as $r ) : ?>
					<li><?php echo esc_html( $r ); ?></li>
				<?php endforeach; ?>
			</ul></div>
		<?php endif; ?>
		<p style="max-width:720px">
			Vantage fills hidden form fields (and iframe form URLs) that use the names below.
			Add the names your forms and CRM already use; there's no need to rename anything.
			Vantage only fills a field that is empty and only adds a URL parameter that isn't
			there yet, so it never overwrites a value.
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vantage_save_fields">
			<?php wp_nonce_field( 'vantage_save_fields' ); ?>
			<p>
				<label>
					<input type="checkbox" name="fields_standard" value="1" <?php checked( Vantage_Fields::standard_on() ); ?>>
					Fill the standard names: <code>utm_source</code>, <code>utm_medium</code>, <code>utm_campaign</code>,
					<code>utm_term</code>, <code>utm_content</code> with the <strong>last touch</strong>, and click ids
					(<code>gclid</code>, <code>fbclid</code>, ...) with the latest one
				</label>
			</p>
			<p class="description" style="max-width:720px">
				Last touch is what these names mean in GA4, HubSpot and most UTM scripts, so an
				existing <code>utm_source</code> field keeps its meaning. For the first touch, add
				your own name below (for example <code>Original_Source</code>).
			</p>
			<table class="widefat striped" id="vantage-fields-table" style="max-width:900px;margin-top:12px">
				<thead><tr><th>Value</th><th>Built-in names</th><th>Your field names (comma-separated)</th></tr></thead>
				<tbody>
				<?php foreach ( Vantage_Fields::values() as $key => $label ) : ?>
					<tr>
						<td><?php echo esc_html( $label ); ?></td>
						<td>
							<?php
							$shown = array();
							foreach ( isset( $builtin[ $key ] ) ? $builtin[ $key ] : array() as $b ) {
								$shown[] = '<code' . ( $b[1] ? ' class="vt-standard-name"' : '' ) . '>' . esc_html( $b[0] ) . '</code>';
							}
							echo wp_kses( implode( ' ', $shown ), array( 'code' => array( 'class' => true ) ) );
							?>
						</td>
						<td><input type="text" class="regular-text code" name="field_map[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( implode( ', ', isset( $custom[ $key ] ) ? (array) $custom[ $key ] : array() ) ); ?>"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description" style="max-width:720px">
				Names: letters, digits, <code>_</code> and <code>-</code>. A name can hold one value only.
				Iframe forms get Vantage's first / last touch source, medium and campaign, the
				standard <code>utm_source</code> / <code>utm_medium</code> / <code>utm_campaign</code>,
				and every name you add here (iframe URLs have length limits, so add only names
				the form reads).
			</p>
			<?php submit_button( 'Save form fields' ); ?>
		</form>
		<?php
	}

	public static function handle_save_fields() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_save_fields' );
		$raw = array();
		if ( isset( $_POST['field_map'] ) && is_array( $_POST['field_map'] ) ) {
			foreach ( wp_unslash( $_POST['field_map'] ) as $k => $v ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				if ( is_string( $k ) && is_string( $v ) ) {
					$raw[ sanitize_key( $k ) ] = sanitize_text_field( $v );
				}
			}
		}
		$clean = Vantage_Fields::sanitize_map( $raw );
		update_option( Vantage_Fields::OPT_MAP, $clean['map'] );
		update_option( Vantage_Fields::OPT_STANDARD, empty( $_POST['fields_standard'] ) ? 0 : 1 );
		if ( $clean['rejected'] ) {
			set_transient( 'vantage_fields_rejected_' . get_current_user_id(), $clean['rejected'], 300 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=vantage-settings&fields_saved=1#vantage-fields' ) );
		exit;
	}

	public static function handle_clear() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'vantage_clear' );

		Vantage_Seeder::clear();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'vantage-settings',
					'cleared' => 1,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
