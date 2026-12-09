<?php
/**
 * Capability-protected WooCommerce settings and explicit connection actions.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Admin {
	const PAGE_SLUG = 'gold-standard-analytics-for-woocommerce';

	private $api;
	private $catalog;
	private $orders;
	private $webhooks;
	private $logger;
	private $directory;
	private $coa;
	private $integration;

	/**
	 * Scopes the saved key needs for everything this plugin does. Shown on
	 * the settings screen and compared with the key's real scopes on the
	 * ordering screen.
	 */
	const REQUIRED_SCOPES = array( 'catalog:read', 'quotes:write', 'orders:read', 'orders:write', 'payments:read', 'shipments:read', 'results:read', 'webhooks:read', 'webhooks:write' );

	private $tabs;

	public function __construct( API_Client $api, Catalog $catalog, Orders $orders, Webhooks $webhooks, Logger $logger, Directory $directory, ?COA $coa = null, ?Integration $integration = null, ?Admin_Tabs $tabs = null ) {
		$this->tabs        = $tabs;
		$this->api         = $api;
		$this->catalog     = $catalog;
		$this->orders      = $orders;
		$this->webhooks    = $webhooks;
		$this->logger      = $logger;
		$this->directory   = $directory;
		$this->coa         = $coa;
		$this->integration = $integration;
	}

	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
		add_action( 'admin_post_goldstan_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_goldstan_connect', array( $this, 'connect' ) );
		add_action( 'admin_post_goldstan_sync_catalog', array( $this, 'sync_catalog' ) );
		add_action( 'admin_post_goldstan_sync_statuses', array( $this, 'sync_statuses' ) );
		add_action( 'admin_post_goldstan_disconnect', array( $this, 'disconnect' ) );
		add_action( 'admin_post_goldstan_export_audit', array( $this, 'export_audit' ) );
		add_action( 'admin_post_goldstan_clear_audit', array( $this, 'clear_audit' ) );
		add_action( 'admin_post_goldstan_attach_coa', array( $this, 'attach_coa' ) );
		add_action( 'admin_post_goldstan_dismiss_coa', array( $this, 'dismiss_coa' ) );
		add_action( 'admin_post_goldstan_poll_coas', array( $this, 'poll_coas' ) );
		add_action( 'admin_post_goldstan_check_store', array( $this, 'check_store' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GOLDSTAN_FILE ), array( $this, 'plugin_action_links' ) );
	}

	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ),
			__( 'Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function plugin_action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'gold-standard-analytics-for-woocommerce' ) . '</a>' );
		return $links;
	}

	public function render_page() {
		$this->require_capability();
		$tab = Admin_Tabs::current_tab();
		if ( '' !== $tab && $this->tabs ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'COA Library – Certificates of Analysis for WooCommerce', 'gold-standard-analytics-for-woocommerce' ) . '</h1>';
			Admin_Tabs::nav( $tab );
			$this->tabs->render( $tab );
			echo '</div>';
			return;
		}
		$settings     = Options::settings();
		$catalog      = Options::catalog_cache();
		$mappings     = Options::mappings();
		$connected_at = (string) get_option( Options::CONNECTED_AT, '' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'COA Library – Certificates of Analysis for WooCommerce', 'gold-standard-analytics-for-woocommerce' ); ?></h1>
			<?php Admin_Tabs::nav( '' ); ?>
			<p><?php esc_html_e( 'Nothing is sent until an administrator saves a key and selects Connect. Set each product’s compound and lot under Product data → GSA Testing, order testing from WooCommerce → Order Lab Testing (or from ticked lines on a WooCommerce order), and published certificates attach to the right product on their own.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
			<?php $this->render_waiting_certificates(); ?>

			<h2><?php esc_html_e( 'Configuration', 'gold-standard-analytics-for-woocommerce' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="goldstan_save_settings">
				<?php wp_nonce_field( 'goldstan_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="goldstan_api_key"><?php esc_html_e( 'GSA live API key', 'gold-standard-analytics-for-woocommerce' ); ?></label></th>
						<td>
							<?php if ( null !== Options::constant_api_key() ) : ?>
								<code><?php echo esc_html( Options::api_key_hint() ); ?></code>
								<p class="description"><?php esc_html_e( 'Managed by GOLDSTAN_API_KEY in wp-config.php.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
							<?php else : ?>
								<input class="regular-text" type="password" id="goldstan_api_key" name="api_key" value="" autocomplete="new-password" spellcheck="false">
								<p class="description"><?php echo esc_html( Options::api_key_hint() ? sprintf( /* translators: %s: masked key */ __( 'Current key: %s. Leave blank to keep it.', 'gold-standard-analytics-for-woocommerce' ), Options::api_key_hint() ) : __( 'Paste a gsa_live_ key. It is stored in a dedicated non-autoloaded option and never rendered back.', 'gold-standard-analytics-for-woocommerce' ) ); ?></p>
								<label><input type="checkbox" name="clear_api_key" value="1"> <?php esc_html_e( 'Remove the saved key and local webhook connection', 'gold-standard-analytics-for-woocommerce' ); ?></label>
							<?php endif; ?>
							<p class="description">
								<?php
								printf(
									/* translators: 1: link to the GSA developer page, 2: comma-separated list of API scopes. */
									esc_html__( 'Create the key at %1$s with these permissions: %2$s.', 'gold-standard-analytics-for-woocommerce' ),
									'<a href="https://www.goldstandardanalytics.com/account/developer" target="_blank" rel="noopener">' . esc_html__( 'Account → Developer', 'gold-standard-analytics-for-woocommerce' ) . '</a>',
									'<code>' . esc_html( implode( ', ', self::REQUIRED_SCOPES ) ) . '</code>'
								);
								?>
							</p>
							<p class="description"><?php esc_html_e( 'To list the store in the Gold Standard directory the key also needs directory:write. A key issued for this store at Account → Integrations has it.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr><th scope="row"><?php esc_html_e( 'Operational logging', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><label><input type="checkbox" name="enable_logging" value="1" <?php checked( ! empty( $settings['enable_logging'] ) ); ?>> <?php esc_html_e( 'Write redacted operational events to WooCommerce logs', 'gold-standard-analytics-for-woocommerce' ); ?></label></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Storefront COAs', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><label><input type="checkbox" name="show_coas" value="1" <?php checked( ! empty( $settings['show_coas'] ) ); ?>> <?php esc_html_e( 'Show locally stored, published COA PDFs on exact product and variation pages', 'gold-standard-analytics-for-woocommerce' ); ?></label></td></tr>
					<?php
					// Credit links are opt-in: never pre-ticked, so saving this
					// screen can never switch on a link the merchant did not choose.
					?>
					<?php
					$directory_state      = Directory::state();
					$directory_status     = Directory::status_text( $directory_state );
					$directory_categories = isset( $settings['directory_categories'] ) && is_array( $settings['directory_categories'] ) ? $settings['directory_categories'] : array();
					$directory_payload    = Directory::payload( $settings );
					?>
					<tr><th scope="row"><?php esc_html_e( 'Gold Standard directory', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
						<label><input type="checkbox" name="directory_listed" value="1" <?php checked( ! empty( $settings['directory_listed'] ) ); ?>> <?php esc_html_e( 'List my store in the Gold Standard directory', 'gold-standard-analytics-for-woocommerce' ); ?></label>
						<p class="description">
							<?php esc_html_e( 'Your store is listed at goldstandardanalytics.com/vendors once Gold Standard has verified it and your first public certificate is published. To verify the store, your pages carry an invisible gsa-site-verification tag while this is ticked. The listing adds no link or badge to your store; the “Verified by” link under Attribution is a separate, optional choice.', 'gold-standard-analytics-for-woocommerce' ); ?>
						</p>
						<p class="description">
							<?php esc_html_e( 'While ticked, the plugin checks in with Gold Standard every hour with your store address, plugin and platform versions, certificate counts, up to five product page addresses that show a certificate, and the store name below — nothing about your customers or orders. Unticking withdraws the listing and stops the check-ins.', 'gold-standard-analytics-for-woocommerce' ); ?>
						</p>
						<p>
							<label><?php esc_html_e( 'Store name to list', 'gold-standard-analytics-for-woocommerce' ); ?><br>
								<input type="text" class="regular-text" name="directory_name" maxlength="120" value="<?php echo esc_attr( isset( $settings['directory_name'] ) ? (string) $settings['directory_name'] : '' ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></label>
						</p>
						<fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Testing categories', 'gold-standard-analytics-for-woocommerce' ); ?></legend>
						<?php foreach ( Directory::categories() as $category_id => $category_label ) : ?>
							<label style="margin-right:14px"><input type="checkbox" name="directory_categories[]" value="<?php echo esc_attr( $category_id ); ?>" <?php checked( in_array( $category_id, $directory_categories, true ) ); ?>> <?php echo esc_html( $category_label ); ?></label>
						<?php endforeach; ?>
						</fieldset>
						<p class="description">
							<?php
							printf(
								/* translators: 1: store name that would be listed, 2: store address. */
								esc_html__( 'Listed as: %1$s — %2$s', 'gold-standard-analytics-for-woocommerce' ),
								'<strong>' . esc_html( $directory_payload['storeName'] ) . '</strong>',
								esc_html( $directory_payload['storeUrl'] )
							);
							?>
						</p>
						<?php if ( '' !== $directory_status ) : ?>
							<p class="description"><strong><?php echo esc_html( $directory_status ); ?></strong>
							<?php if ( ! empty( $directory_state['review_note'] ) ) : ?>
								<br><?php echo esc_html( (string) $directory_state['review_note'] ); ?>
							<?php endif; ?>
							</p>
						<?php endif; ?>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Public verification links', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
						<label><input type="checkbox" name="registry_links" value="1" <?php checked( ! isset( $settings['registry_links'] ) || ! empty( $settings['registry_links'] ) ); ?>> <?php esc_html_e( 'Link each COA to its permanent page in the Gold Standard Analytics public registry so customers can verify it at the laboratory', 'gold-standard-analytics-for-woocommerce' ); ?></label><br>
						<label><input type="checkbox" name="service_links" value="1" <?php checked( ! empty( $settings['service_links'] ) ); ?>> <?php esc_html_e( 'Link each certificate’s sample type to Gold Standard Analytics’ page about that kind of testing (off by default)', 'gold-standard-analytics-for-woocommerce' ); ?></label>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Attribution', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
						<label><input type="checkbox" name="attribution" value="1" <?php checked( ! empty( $settings['attribution'] ) ); ?>> <?php esc_html_e( 'Show “Independently tested by Gold Standard Analytics” with a link under COA lists (recommended — tells shoppers who stands behind the results)', 'gold-standard-analytics-for-woocommerce' ); ?></label><br>
						<label><input type="checkbox" name="footer_badge" value="1" <?php checked( ! empty( $settings['footer_badge'] ) ); ?>> <?php esc_html_e( 'Show a small site-wide “testing verified by” badge in the footer (marked sponsored, as a site-wide link should be)', 'gold-standard-analytics-for-woocommerce' ); ?></label><br>
						<label><input type="checkbox" name="verified_link" value="1" <?php checked( ! empty( $settings['verified_link'] ) ); ?>> <?php esc_html_e( 'Show a “Verified by Gold Standard Analytics” link under certificates, to the certificate’s page at goldstandardanalytics.com', 'gold-standard-analytics-for-woocommerce' ); ?></label><br>
						<label><input type="checkbox" name="attribution_nofollow" value="1" <?php checked( isset( $settings['attribution_rel'] ) && 'nofollow' === $settings['attribution_rel'] ); ?>> <?php esc_html_e( 'Add rel="nofollow" to attribution links', 'gold-standard-analytics-for-woocommerce' ); ?></label>
						<p class="description"><?php esc_html_e( 'Each of these adds a link to goldstandardanalytics.com on your public pages. All are off until you tick them and save, nothing else in the plugin depends on them, and you can turn them off at any time.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Panel display', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
						<label><?php esc_html_e( 'Position', 'gold-standard-analytics-for-woocommerce' ); ?>
							<select name="panel_position">
								<option value="summary" <?php selected( ! isset( $settings['panel_position'] ) || 'summary' === $settings['panel_position'] ); ?>><?php esc_html_e( 'Product summary (default)', 'gold-standard-analytics-for-woocommerce' ); ?></option>
								<option value="tab" <?php selected( isset( $settings['panel_position'] ) && 'tab' === $settings['panel_position'] ); ?>><?php esc_html_e( 'Product tab', 'gold-standard-analytics-for-woocommerce' ); ?></option>
								<option value="none" <?php selected( isset( $settings['panel_position'] ) && 'none' === $settings['panel_position'] ); ?>><?php esc_html_e( 'Nowhere (place manually with [goldstan_coa_panel])', 'gold-standard-analytics-for-woocommerce' ); ?></option>
							</select>
						</label><br>
						<label><?php esc_html_e( 'Heading', 'gold-standard-analytics-for-woocommerce' ); ?>
							<input type="text" class="regular-text" name="panel_heading" value="<?php echo esc_attr( isset( $settings['panel_heading'] ) ? (string) $settings['panel_heading'] : '' ); ?>" placeholder="<?php esc_attr_e( 'Certificates of Analysis', 'gold-standard-analytics-for-woocommerce' ); ?>">
						</label>
						<p class="description"><?php esc_html_e( 'Shortcodes: [goldstan_coa_panel] renders one product’s certificates; [goldstan_coa_library] renders the store-wide COA library page.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Automation', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
						<label><input type="checkbox" name="auto_attach_lot" value="1" <?php checked( ! empty( $settings['auto_attach_lot'] ) ); ?>> <?php esc_html_e( 'Attach certificates from orders placed outside this store (for example on goldstandardanalytics.com) when their compound and lot match exactly one product', 'gold-standard-analytics-for-woocommerce' ); ?></label>
						<p class="description"><?php esc_html_e( 'Orders placed from this store always attach to their product. Other certificates need a lot on both sides; anything else waits in “Certificates waiting for a product” above.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
						<label><input type="checkbox" name="auto_tag" value="1" <?php checked( ! empty( $settings['auto_tag'] ) ); ?>> <?php esc_html_e( 'Automatically tag products that hold a published COA (tag removed if the last certificate is retracted)', 'gold-standard-analytics-for-woocommerce' ); ?></label><br>
						<label><?php esc_html_e( 'Tag label', 'gold-standard-analytics-for-woocommerce' ); ?>
							<input type="text" class="regular-text" name="verified_tag_label" value="<?php echo esc_attr( isset( $settings['verified_tag_label'] ) ? (string) $settings['verified_tag_label'] : 'Lab Tested' ); ?>">
						</label>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Order testing in WordPress', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
						<label><input type="checkbox" name="ordering_console" value="1" <?php checked( ! empty( $settings['ordering_console'] ) ); ?>> <?php esc_html_e( 'Enable the “Order Lab Testing” console (WooCommerce → Order Lab Testing) to order testing on your products and pay on GSA’s hosted checkout', 'gold-standard-analytics-for-woocommerce' ); ?></label>
						<p class="description"><?php esc_html_e( 'Payment happens on a secure Gold Standard Analytics page; no card details are entered in WordPress.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Customer COA emails', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
						<label><input type="checkbox" name="customer_email_store" value="1" <?php checked( ! empty( $settings['customer_email_store'] ) ); ?>> <?php esc_html_e( 'Add verifiable GSA certificate links to your store’s own customer order emails (recommended — no customer data leaves your store)', 'gold-standard-analytics-for-woocommerce' ); ?></label><br>
						<label><input type="checkbox" name="customer_email_gsa_optin" value="1" <?php checked( ! empty( $settings['customer_email_gsa_optin'] ) ); ?>> <?php esc_html_e( 'Offer a checkout opt-in for customers to receive the certificate directly from Gold Standard Analytics’ domain', 'gold-standard-analytics-for-woocommerce' ); ?></label>
						<p class="description"><?php esc_html_e( 'Opt-in only: a customer’s email is shared with GSA solely when they tick the box, together with the consent timestamp. Disclose this in your privacy policy. Every send is written to the audit log.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Service endpoint', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><code><?php echo esc_html( $this->api->base_url() ); ?></code><p class="description"><?php esc_html_e( 'Production is fixed by default and may be changed only through the goldstan_api_base_url developer filter.', 'gold-standard-analytics-for-woocommerce' ); ?></p></td></tr>
				</table>
				<?php submit_button( __( 'Save settings', 'gold-standard-analytics-for-woocommerce' ) ); ?>
			</form>

			<?php $this->render_directory_status( $settings ); ?>

			<h2><?php esc_html_e( 'Connection and synchronization', 'gold-standard-analytics-for-woocommerce' ); ?></h2>
			<table class="widefat striped" style="max-width:900px"><tbody>
				<tr><th><?php esc_html_e( 'Connection', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><?php echo Options::is_connected() ? esc_html( sprintf( /* translators: %s: timestamp */ __( 'Connected at %s', 'gold-standard-analytics-for-woocommerce' ), $connected_at ) ) : esc_html__( 'Not connected', 'gold-standard-analytics-for-woocommerce' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Signed webhook URL', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><code><?php echo esc_html( $this->webhooks->webhook_url() ); ?></code></td></tr>
				<tr><th><?php esc_html_e( 'Catalog cache', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><?php echo esc_html( isset( $catalog['synced_at'] ) ? sprintf( /* translators: 1: timestamp, 2: item count */ __( '%1$s; %2$d items', 'gold-standard-analytics-for-woocommerce' ), $catalog['synced_at'], isset( $catalog['items'] ) && is_array( $catalog['items'] ) ? count( $catalog['items'] ) : 0 ) : __( 'Not synchronized', 'gold-standard-analytics-for-woocommerce' ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Products on GSA orders', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><?php echo esc_html( count( $mappings ) ); ?></td></tr>
			</tbody></table>

			<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:16px">
				<?php $this->action_form( 'goldstan_connect', __( 'Connect and register webhook', 'gold-standard-analytics-for-woocommerce' ), true, ! Options::api_key() ); ?>
				<?php $this->action_form( 'goldstan_sync_catalog', __( 'Synchronize catalog now', 'gold-standard-analytics-for-woocommerce' ), false, ! Options::is_connected() ); ?>
				<?php $this->action_form( 'goldstan_sync_statuses', __( 'Synchronize order statuses', 'gold-standard-analytics-for-woocommerce' ), false, ! Options::is_connected() ); ?>
				<?php $this->action_form( 'goldstan_poll_coas', __( 'Check for new certificates', 'gold-standard-analytics-for-woocommerce' ), false, ! Options::is_connected() ); ?>
				<?php $this->action_form( 'goldstan_disconnect', __( 'Disconnect locally', 'gold-standard-analytics-for-woocommerce' ), false, ! Options::is_connected() ); ?>
				<?php $this->action_form( 'goldstan_export_orders', __( 'Export testing orders (CSV)', 'gold-standard-analytics-for-woocommerce' ), false, false ); ?>
				<?php $this->action_form( 'goldstan_export_coas', __( 'Export COA library (CSV)', 'gold-standard-analytics-for-woocommerce' ), false, false ); ?>
			</div>
			<p class="description"><?php esc_html_e( 'Exports download directly to your browser and contain only this store’s testing mappings and certificate index. They are not sent anywhere.', 'gold-standard-analytics-for-woocommerce' ); ?></p>

			<h2><?php esc_html_e( 'Activity log', 'gold-standard-analytics-for-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Auditable record of testing orders, shipping labels, and customer COA emails (including opt-in consent). Email addresses are stored only as a one-way hash prefix.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
			<table class="widefat striped" style="max-width:900px"><thead><tr><th><?php esc_html_e( 'When', 'gold-standard-analytics-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Event', 'gold-standard-analytics-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Actor', 'gold-standard-analytics-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Details', 'gold-standard-analytics-for-woocommerce' ); ?></th></tr></thead><tbody>
			<?php
			$audit = Audit::entries( 25 );
			if ( ! $audit ) {
				echo '<tr><td colspan="4">' . esc_html__( 'No activity recorded yet.', 'gold-standard-analytics-for-woocommerce' ) . '</td></tr>';
			}
			foreach ( $audit as $entry ) {
				echo '<tr><td><code>' . esc_html( isset( $entry['ts'] ) ? (string) $entry['ts'] : '' ) . '</code></td><td>' . esc_html( isset( $entry['event'] ) ? (string) $entry['event'] : '' ) . '</td><td>' . esc_html( isset( $entry['actor'] ) ? (string) $entry['actor'] : '' ) . '</td><td><code style="font-size:11px">' . esc_html( wp_json_encode( isset( $entry['context'] ) ? $entry['context'] : array() ) ) . '</code></td></tr>';
			}
			?>
			</tbody></table>
			<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
				<?php $this->action_form( 'goldstan_export_audit', __( 'Export activity log (CSV)', 'gold-standard-analytics-for-woocommerce' ), false, false ); ?>
				<?php $this->action_form( 'goldstan_clear_audit', __( 'Clear activity log', 'gold-standard-analytics-for-woocommerce' ), false, false ); ?>
			</div>
			<p class="description"><?php esc_html_e( 'Disconnecting removes the local signing secret; it does not make a remote API call. Reconnecting finds the existing URL and rotates its secret.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
		</div>
		<?php
	}

	private function action_form( $action, $label, $primary, $disabled ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<button class="button <?php echo $primary ? 'button-primary' : ''; ?>" type="submit" <?php disabled( $disabled ); ?>><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	public function save_settings() {
		$this->require_capability();
		check_admin_referer( 'goldstan_save_settings' );
		// Every checkbox this screen renders, read from one list: update_settings()
		// rebuilds the whole array, so a flag missing here would be switched off.
		$input = array(
			'publish_raw_data'     => true,
			'attribution_rel'      => isset( $_POST['attribution_nofollow'] ) ? 'nofollow' : '',
			'verified_tag_label'   => isset( $_POST['verified_tag_label'] ) ? sanitize_text_field( wp_unslash( $_POST['verified_tag_label'] ) ) : 'Lab Tested',
			'panel_heading'        => isset( $_POST['panel_heading'] ) ? sanitize_text_field( wp_unslash( $_POST['panel_heading'] ) ) : '',
			'panel_position'       => isset( $_POST['panel_position'] ) ? sanitize_text_field( wp_unslash( $_POST['panel_position'] ) ) : 'summary',
			'directory_name'       => isset( $_POST['directory_name'] ) ? sanitize_text_field( wp_unslash( $_POST['directory_name'] ) ) : '',
			'directory_categories' => isset( $_POST['directory_categories'] ) && is_array( $_POST['directory_categories'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['directory_categories'] ) ) : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each entry is sanitized with sanitize_key here and filtered against the category list in Options.
		);
		foreach ( Options::BOOLEAN_SETTINGS as $flag ) {
			$input[ $flag ] = isset( $_POST[ $flag ] );
		}
		$was_listed = ! empty( Options::settings()['directory_listed'] );
		$settings   = Options::update_settings( $input );

		if ( null === Options::constant_api_key() ) {
			$clear = isset( $_POST['clear_api_key'] );
			$key   = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
			if ( $clear || '' !== $key ) {
				$result = Options::set_api_key( $clear ? '' : $key );
				if ( is_wp_error( $result ) ) {
					$this->redirect_with_notice( 'error', $result->get_error_message() );
				}
			}
		}

		// The directory is the one setting that leaves the store, and only
		// after the merchant asked for it: on the first tick, on an edit while
		// listed, and on untick to withdraw. It runs after the key is saved,
		// so the first save with a new key and the box ticked already counts.
		$directory_sent = false;
		$listed         = ! empty( $settings['directory_listed'] );
		if ( $listed || $was_listed ) {
			$this->directory->sync( $settings, $listed );
			if ( $this->integration ) {
				$state = Integration::state();
				// A store the plugin reported as removed starts over with
				// "activated"; the plugin is evidently running again.
				$event = isset( $state['integration']['status'] ) && 'removed' === $state['integration']['status'] && $listed ? 'activated' : 'settings_saved';
				$this->integration->send( $event, array( 'withdraw' => $was_listed && ! $listed ) );
			}
			$directory_sent = true;
		}
		$this->redirect_with_notice(
			'success',
			$directory_sent
				? __( 'Settings saved. Your directory listing choice was sent to Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' )
				: __( 'Gold Standard Analytics settings saved. No network request was made.', 'gold-standard-analytics-for-woocommerce' )
		);
	}

	public function connect() {
		$this->require_capability();
		check_admin_referer( 'goldstan_connect' );
		try {
			$this->webhooks->connect();
			$this->catalog->sync();
			$this->redirect_with_notice( 'success', __( 'Connected, webhook signing secret stored, and catalog synchronized.', 'gold-standard-analytics-for-woocommerce' ) );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Administrator connection action failed.', array( 'code' => $error->getCode() ) );
			$this->redirect_with_notice( 'error', $error->getMessage() );
		}
	}

	public function sync_catalog() {
		$this->require_capability();
		check_admin_referer( 'goldstan_sync_catalog' );
		try {
			$this->require_connection();
			$cache = $this->catalog->sync();
			$count = isset( $cache['items'] ) && is_array( $cache['items'] ) ? count( $cache['items'] ) : 0;
			$this->redirect_with_notice( 'success', sprintf( /* translators: %d: catalog item count */ __( 'Catalog synchronized: %d items.', 'gold-standard-analytics-for-woocommerce' ), $count ) );
		} catch ( \Throwable $error ) {
			$this->redirect_with_notice( 'error', $error->getMessage() );
		}
	}

	public function sync_statuses() {
		$this->require_capability();
		check_admin_referer( 'goldstan_sync_statuses' );
		try {
			$this->require_connection();
			$count = $this->orders->sync_all( 100 );
			$this->redirect_with_notice( 'success', sprintf( /* translators: %d: order count */ __( 'Synchronized up to %d mapped GSA orders.', 'gold-standard-analytics-for-woocommerce' ), $count ) );
		} catch ( \Throwable $error ) {
			$this->redirect_with_notice( 'error', $error->getMessage() );
		}
	}

	public function disconnect() {
		$this->require_capability();
		check_admin_referer( 'goldstan_disconnect' );
		Options::clear_connection();
		$this->redirect_with_notice( 'success', __( 'Local webhook connection removed. The saved API key and historical mappings were preserved.', 'gold-standard-analytics-for-woocommerce' ) );
	}

	/**
	 * Whether the current admin screen is one of this plugin's own: its
	 * settings, Order Lab Testing and product sync pages, or, with $objects,
	 * the product and order screens its forms return to.
	 *
	 * @param bool $objects Also count product and order edit screens.
	 * @return bool
	 */
	public static function is_plugin_screen( $objects = false ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		$id = (string) $screen->id;
		foreach ( array( self::PAGE_SLUG, Ordering::PAGE, Storefront_Sync::PAGE ) as $slug ) {
			if ( false !== strpos( $id, $slug ) ) {
				return true;
			}
		}
		return $objects && ( in_array( (string) $screen->post_type, array( 'product', 'shop_order' ), true ) || false !== strpos( $id, 'wc-orders' ) );
	}

	/**
	 * The one-time result of an action the administrator just took, shown
	 * only on this plugin's screens and the product or order screen the
	 * action returns to. Dismissible.
	 */
	public function render_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_plugin_screen( true ) ) {
			return;
		}
		$key    = 'goldstan_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( $key );
		$type = isset( $notice['type'] ) && 'error' === $notice['type'] ? 'error' : 'success';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
	}

	public function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content  = '<p>' . esc_html__( 'When a shop administrator intentionally connects this plugin, it sends configured product testing selections and selected WooCommerce order-line references to Gold Standard Analytics. Order references include the site-derived client reference, WooCommerce order and line identifiers in operational notes, product and variation identifiers, quantity, selected compound/tests, optional administrator-entered lot or batch, turnaround, and raw-data preference. It receives testing statuses and authorized published result metadata. For a matched published result, it follows the short-lived HTTPS COA URL returned by the authorized API; that URL may use GSA-controlled Supabase Storage. The PDF is stored in the WordPress Media Library.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		$content .= '<p>' . sprintf(
			/* translators: %s: the site's complete public Gold Standard Analytics webhook URL. */
			esc_html__( 'When an administrator selects Connect and register webhook, the plugin sends this complete public webhook URL to Gold Standard Analytics: %s. It requests subscriptions to order.created, order.status_changed, order.cancelled, coa.published, and coa.retracted so GSA can send those signed events to the store.', 'gold-standard-analytics-for-woocommerce' ),
			esc_html( $this->webhooks->webhook_url() )
		) . '</p>';
		$content .= '<p>' . esc_html__( 'The API key, webhook signing secret, catalog cache, idempotency mappings, and webhook deduplication records are stored locally. Optional WooCommerce logs are redacted and disabled by default. The plugin adds no advertising, tracking pixels, or remote assets. When an administrator lists the store in the Gold Standard directory, the plugin checks in with Gold Standard Analytics every hour (and when it is activated, deactivated, updated or uninstalled) with the store address, plugin and platform versions, certificate counts, up to five product page addresses that show a certificate, and the store name, and it adds a gsa-site-verification meta tag to the store’s pages. Links to goldstandardanalytics.com on the storefront (attribution, badges, a “Verified by Gold Standard Analytics” link) appear only if an administrator turns them on. No customer data is part of this.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		$content .= '<p><a href="https://www.goldstandardanalytics.com/privacy">' . esc_html__( 'Gold Standard Analytics Privacy Policy', 'gold-standard-analytics-for-woocommerce' ) . '</a> &middot; <a href="https://www.goldstandardanalytics.com/terms">' . esc_html__( 'Gold Standard Analytics Terms', 'gold-standard-analytics-for-woocommerce' ) . '</a></p>';
		wp_add_privacy_policy_content( __( 'COA Library – Certificates of Analysis for WooCommerce', 'gold-standard-analytics-for-woocommerce' ), wp_kses_post( wpautop( $content, false ) ) );
	}

	public function export_audit() {
		$this->require_capability();
		check_admin_referer( 'goldstan_export_audit' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gsa-activity-log-' . gmdate( 'Ymd-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a capability-checked CSV download.
		Audit::to_csv( $out );
		exit;
	}

	public function clear_audit() {
		// Erasing the audit trail (which exists to prove what was sent and
		// consented to) is an owner-grade action — require full admin, not
		// just Shop Manager (manage_woocommerce).
		$this->require_capability( 'manage_options' );
		check_admin_referer( 'goldstan_clear_audit' );
		Audit::clear();
		$this->redirect_with_notice( 'success', __( 'Activity log cleared.', 'gold-standard-analytics-for-woocommerce' ) );
	}


	private function require_capability( $capability = 'manage_woocommerce' ) {
		if ( ! current_user_can( $capability ) ) {
			wp_die(
				esc_html__( 'You do not have permission to manage this integration.', 'gold-standard-analytics-for-woocommerce' ),
				'',
				array( 'response' => 403 )
			);
		}
	}

	private function require_connection() {
		if ( ! Options::is_connected() ) {
			throw new API_Exception( esc_html__( 'Connect the plugin before synchronizing.', 'gold-standard-analytics-for-woocommerce' ), 'NOT_CONNECTED' );
		}
	}

	/**
	 * Queue a one-time notice for the current user's next admin page.
	 *
	 * @param string $type    'success' or 'error'.
	 * @param string $message Plain text.
	 */
	public static function queue_notice( $type, $message ) {
		set_transient(
			'goldstan_notice_' . get_current_user_id(),
			array(
				'type'    => 'error' === $type ? 'error' : 'success',
				'message' => sanitize_text_field( (string) $message ),
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	private function redirect_with_notice( $type, $message ) {
		self::queue_notice( $type, $message );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Published certificates no product claimed, each with a product picker.
	 * Suggestions are the products set up with the same compound.
	 */
	private function render_waiting_certificates() {
		$waiting = array_filter(
			Options::unmatched_coas(),
			static function ( $entry ) {
				return is_array( $entry ) && 'dismissed' !== ( isset( $entry['status'] ) ? $entry['status'] : '' );
			}
		);
		if ( ! $waiting ) {
			return;
		}
		$others = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => 200,
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		);
		echo '<div class="notice notice-info inline" style="padding:8px 12px;margin:16px 0">';
		echo '<h2 style="margin-top:8px">' . esc_html__( 'Certificates waiting for a product', 'gold-standard-analytics-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'These certificates were published for your GSA account, but the order was placed outside this store and no single product is set up with the same compound and lot. Choose the product each one covers, or hide it if it is not for a product you sell.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Certificate', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Compound', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Lot', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Published', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Attach to', 'gold-standard-analytics-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $waiting as $coa_id => $entry ) {
			$accession  = isset( $entry['accession_number'] ) ? (string) $entry['accession_number'] : (string) $coa_id;
			$candidates = isset( $entry['candidates'] ) && is_array( $entry['candidates'] ) ? array_map( 'absint', $entry['candidates'] ) : array();
			$published  = isset( $entry['published_at'] ) ? strtotime( (string) $entry['published_at'] ) : false;
			echo '<tr><td>';
			if ( Public_Site::is_public_gsa_record( $entry ) ) {
				echo '<a href="' . esc_url( Public_Site::coa_url( $accession ) ) . '" target="_blank" rel="noopener">' . esc_html( $accession ) . '</a>';
			} else {
				echo esc_html( $accession );
			}
			echo '</td><td>' . esc_html( isset( $entry['compound'] ) ? (string) $entry['compound'] : '' ) . '</td>';
			echo '<td>' . esc_html( isset( $entry['lot_number'] ) && '' !== $entry['lot_number'] ? (string) $entry['lot_number'] : '—' ) . '</td>';
			echo '<td>' . esc_html( $published ? wp_date( get_option( 'date_format' ), $published ) : '' ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-flex;gap:6px;align-items:center">';
			echo '<input type="hidden" name="action" value="goldstan_attach_coa"><input type="hidden" name="coa_id" value="' . esc_attr( (string) $coa_id ) . '">';
			wp_nonce_field( 'goldstan_attach_coa' );
			echo '<select name="product_id" required><option value="">' . esc_html__( '— Choose a product —', 'gold-standard-analytics-for-woocommerce' ) . '</option>';
			if ( $candidates ) {
				/* translators: %s: compound name */
				echo '<optgroup label="' . esc_attr( sprintf( __( 'Set up for %s', 'gold-standard-analytics-for-woocommerce' ), isset( $entry['compound'] ) ? (string) $entry['compound'] : '' ) ) . '">';
				foreach ( $candidates as $candidate_id ) {
					$candidate = wc_get_product( $candidate_id );
					if ( $candidate ) {
						echo '<option value="' . esc_attr( (string) $candidate_id ) . '"' . selected( 1 === count( $candidates ), true, false ) . '>' . esc_html( $candidate->get_name() ) . '</option>';
					}
				}
				echo '</optgroup>';
			}
			echo '<optgroup label="' . esc_attr__( 'All products', 'gold-standard-analytics-for-woocommerce' ) . '">';
			foreach ( (array) $others as $other ) {
				if ( ! in_array( $other->get_id(), $candidates, true ) ) {
					echo '<option value="' . esc_attr( (string) $other->get_id() ) . '">' . esc_html( $other->get_name() ) . '</option>';
				}
			}
			echo '</optgroup></select> <button type="submit" class="button button-primary">' . esc_html__( 'Attach', 'gold-standard-analytics-for-woocommerce' ) . '</button></form> ';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
			echo '<input type="hidden" name="action" value="goldstan_dismiss_coa"><input type="hidden" name="coa_id" value="' . esc_attr( (string) $coa_id ) . '">';
			wp_nonce_field( 'goldstan_dismiss_coa' );
			echo '<button type="submit" class="button-link">' . esc_html__( 'Hide', 'gold-standard-analytics-for-woocommerce' ) . '</button></form>';
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public function attach_coa() {
		$this->require_capability();
		check_admin_referer( 'goldstan_attach_coa' );
		$coa_id     = isset( $_POST['coa_id'] ) ? sanitize_text_field( wp_unslash( $_POST['coa_id'] ) ) : '';
		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		if ( ! $this->coa || '' === $coa_id || ! isset( Options::unmatched_coas()[ $coa_id ] ) ) {
			$this->redirect_with_notice( 'error', __( 'That certificate is no longer waiting for a product.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		try {
			$this->coa->attach_unmatched( $coa_id, $product_id );
			$this->redirect_with_notice( 'success', __( 'Certificate attached. It now shows on the product page.', 'gold-standard-analytics-for-woocommerce' ) );
		} catch ( \Throwable $error ) {
			$this->redirect_with_notice( 'error', $error->getMessage() );
		}
	}

	public function dismiss_coa() {
		$this->require_capability();
		check_admin_referer( 'goldstan_dismiss_coa' );
		$coa_id = isset( $_POST['coa_id'] ) ? sanitize_text_field( wp_unslash( $_POST['coa_id'] ) ) : '';
		if ( $this->coa && '' !== $coa_id ) {
			$this->coa->dismiss_unmatched( $coa_id );
		}
		$this->redirect_with_notice( 'success', __( 'Certificate hidden. It will not be attached to any product.', 'gold-standard-analytics-for-woocommerce' ) );
	}

	/**
	 * "Gold Standard directory": the connected store as Gold Standard last
	 * saw it, in plain words, with a button to run the site check now.
	 *
	 * @param array $settings Plugin settings.
	 */
	private function render_directory_status( $settings ) {
		$state       = Integration::state();
		$integration = isset( $state['integration'] ) && is_array( $state['integration'] ) ? $state['integration'] : array();
		$listing     = isset( $state['listing'] ) && is_array( $state['listing'] ) ? $state['listing'] : array();
		$onboarding  = isset( $state['onboarding'] ) && is_array( $state['onboarding'] ) ? $state['onboarding'] : array();
		$check       = isset( $integration['siteCheck'] ) && is_array( $integration['siteCheck'] ) ? $integration['siteCheck'] : array();
		$status      = isset( $integration['status'] ) ? (string) $integration['status'] : '';
		$yes_no      = static function ( $value ) {
			return $value ? __( 'found', 'gold-standard-analytics-for-woocommerce' ) : __( 'not found', 'gold-standard-analytics-for-woocommerce' );
		};
		?>
		<h2 id="gsa-directory"><?php esc_html_e( 'Gold Standard directory', 'gold-standard-analytics-for-woocommerce' ); ?></h2>
		<table class="widefat striped" style="max-width:900px"><tbody>
			<tr><th><?php esc_html_e( 'Connected store', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
				<?php
				if ( '' !== $status ) :
					?>
					<strong><?php echo esc_html( ucfirst( $status ) ); ?></strong> — <?php endif; ?>
				<?php echo esc_html( Integration::status_text( $status ) ); ?>
				<?php if ( empty( $settings['directory_listed'] ) && '' !== $status ) : ?>
					<br><em><?php esc_html_e( 'The listing box is not ticked, so the plugin is not checking in.', 'gold-standard-analytics-for-woocommerce' ); ?></em>
				<?php endif; ?>
			</td></tr>
			<tr><th><?php esc_html_e( 'Site id', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><code><?php echo esc_html( '' !== Integration::site_id() ? Integration::site_id() : '—' ); ?></code></td></tr>
			<tr><th><?php esc_html_e( 'Last check-in', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
				<?php
				$last = ! empty( $integration['lastHeartbeatAt'] ) ? (string) $integration['lastHeartbeatAt'] : ( isset( $state['last_sent_at'] ) ? (string) $state['last_sent_at'] : '' );
				echo esc_html( '' !== $last ? $last : __( 'Never', 'gold-standard-analytics-for-woocommerce' ) );
				if ( ! empty( $state['last_error'] ) ) {
					echo '<br><span style="color:#b32d2e">' . esc_html( sprintf( /* translators: %s: error explanation */ __( 'The last attempt failed: %s', 'gold-standard-analytics-for-woocommerce' ), Integration::error_text( $state['last_error'] ) ) ) . '</span>';
				}
				?>
			</td></tr>
			<tr><th><?php esc_html_e( 'Site check', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
				<?php if ( $check ) : ?>
					<strong><?php echo $check['ok'] ? esc_html__( 'Passed', 'gold-standard-analytics-for-woocommerce' ) : esc_html__( 'Not passed', 'gold-standard-analytics-for-woocommerce' ); ?></strong>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: found/not found, 2: found/not found, 3: yes/no, 4: timestamp */
							__( ' — verification tag %1$s; “Verified by” link %2$s; link followed: %3$s. Checked %4$s.', 'gold-standard-analytics-for-woocommerce' ),
							$yes_no( $check['meta'] ),
							$yes_no( $check['backlink'] ),
							$check['followed'] ? __( 'yes', 'gold-standard-analytics-for-woocommerce' ) : __( 'no', 'gold-standard-analytics-for-woocommerce' ),
							'' !== $check['checkedAt'] ? $check['checkedAt'] : '—'
						)
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'Not run yet.', 'gold-standard-analytics-for-woocommerce' ); ?>
				<?php endif; ?>
				<?php if ( ! empty( $integration['problems'] ) ) : ?>
					<ul style="margin:6px 0 0 18px;list-style:disc">
					<?php foreach ( $integration['problems'] as $problem ) : ?>
						<li><?php echo esc_html( Integration::problem_text( $problem ) ); ?></li>
					<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</td></tr>
			<tr><th><?php esc_html_e( 'Directory listing', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
				<?php
				$listing_status = isset( $listing['status'] ) ? (string) $listing['status'] : '';
				$listing_text   = Directory::status_text( array( 'status' => $listing_status ) );
				echo esc_html( '' !== $listing_text ? $listing_text : __( 'Not listed.', 'gold-standard-analytics-for-woocommerce' ) );
				if ( ! empty( $listing['suspendedReason'] ) ) {
					echo '<br>' . esc_html( (string) $listing['suspendedReason'] );
				}
				?>
			</td></tr>
			<?php if ( ! empty( $onboarding['eligible'] ) ) : ?>
			<tr><th><?php esc_html_e( 'Onboarding offer', 'gold-standard-analytics-for-woocommerce' ); ?></th><td>
				<?php
				$price = isset( $onboarding['priceCents'] ) && $onboarding['priceCents'] ? $onboarding['priceCents'] : 4999;
				echo esc_html(
					sprintf(
						/* translators: 1: price, e.g. $49.99 */
						__( 'Your first HPLC purity test is %1$s. Order it on goldstandardanalytics.com and answer Yes to the vendor-directory question for this store.', 'gold-standard-analytics-for-woocommerce' ),
						'$' . number_format( $price / 100, 2 )
					)
				);
				?>
			</td></tr>
			<?php endif; ?>
		</tbody></table>
		<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
			<?php $this->action_form( 'goldstan_check_store', __( 'Check my store now', 'gold-standard-analytics-for-woocommerce' ), false, '' === Options::api_key() ); ?>
		</div>
		<p class="description"><?php esc_html_e( 'Gold Standard reads your home page and up to three product pages and looks for the verification tag (and the optional “Verified by” link, if you turned it on). It can run once every five minutes.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
		<?php
	}

	public function check_store() {
		$this->require_capability();
		check_admin_referer( 'goldstan_check_store' );
		if ( ! $this->integration ) {
			$this->redirect_with_notice( 'error', __( 'The connected-store check is not available.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		$state = $this->integration->check_now();
		if ( ! empty( $state['last_error'] ) ) {
			$this->redirect_with_notice( 'error', Integration::error_text( $state['last_error'] ) );
		}
		$status = isset( $state['integration']['status'] ) ? (string) $state['integration']['status'] : '';
		$this->redirect_with_notice( 'success', Integration::status_text( $status ) );
	}

	public function poll_coas() {
		$this->require_capability();
		check_admin_referer( 'goldstan_poll_coas' );
		try {
			$this->require_connection();
			$count = $this->coa ? $this->coa->poll_recent( 50, 10 ) : 0;
			$this->redirect_with_notice(
				'success',
				$count
					/* translators: %d: number of certificates */
					? sprintf( _n( '%d new certificate processed.', '%d new certificates processed.', $count, 'gold-standard-analytics-for-woocommerce' ), $count )
					: __( 'No new certificates. Every published certificate on your account is already here.', 'gold-standard-analytics-for-woocommerce' )
			);
		} catch ( \Throwable $error ) {
			$this->redirect_with_notice( 'error', $error->getMessage() );
		}
	}
}
