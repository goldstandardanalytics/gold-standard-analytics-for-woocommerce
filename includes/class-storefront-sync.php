<?php
/** Product-only, explicitly opted-in synchronization to the customer's GSA account. */
namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;
final class Storefront_Sync {
	const KEY     = 'goldstan_product_sync_key';
	const ENABLED = 'goldstan_product_sync_enabled';
	const STATE   = 'goldstan_product_sync_state';
	const STATUS  = 'goldstan_product_sync_status';
	const DIRTY   = 'goldstan_product_sync_dirty';
	const HOOK    = 'goldstan_product_sync_tick';
	const PAGE    = 'goldstan-product-sync';
	private $products;
	private $catalog;
	public function __construct( Product $products, Catalog $catalog ) {
		$this->products = $products;
		$this->catalog  = $catalog; }
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_goldstan_save_product_sync', array( $this, 'save' ) );
		add_action( self::HOOK, array( $this, 'tick' ) );
		foreach ( array( 'woocommerce_update_product', 'woocommerce_new_product', 'woocommerce_update_product_variation', 'woocommerce_new_product_variation', 'woocommerce_delete_product', 'woocommerce_delete_product_variation' ) as $hook ) {
			add_action( $hook, array( $this, 'changed' ) );
		}
		if ( get_option( self::ENABLED ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::HOOK ); }
	}
	public function menu() {
		add_submenu_page( 'woocommerce', __( 'GSA Product Sync', 'gold-standard-analytics-for-woocommerce' ), __( 'GSA Product Sync', 'gold-standard-analytics-for-woocommerce' ), 'manage_woocommerce', self::PAGE, array( $this, 'page' ) ); }
	public function page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return; }
		$status = get_option( self::STATUS, __( 'Not connected. Create a product-sync key in your GSA account.', 'gold-standard-analytics-for-woocommerce' ) );
		?>
		<div class="wrap"><h1><?php esc_html_e( 'GSA Product Sync', 'gold-standard-analytics-for-woocommerce' ); ?></h1><p><?php esc_html_e( 'Send products marked for GSA testing to your client portal and sample-submission picker. Product names, SKUs, variations, lots and testing selections are shared. Customer orders, addresses and payment information are not sent by product sync.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
		<p><a href="https://www.goldstandardanalytics.com/account/storefront" target="_blank" rel="noopener"><?php esc_html_e( 'Create or manage your GSA store connection ↗', 'gold-standard-analytics-for-woocommerce' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="goldstan_save_product_sync"><?php wp_nonce_field( 'goldstan_save_product_sync' ); ?>
		<table class="form-table"><tr><th><label for="gsa-sync-key"><?php esc_html_e( 'Product-sync key', 'gold-standard-analytics-for-woocommerce' ); ?></label></th><td><input id="gsa-sync-key" name="sync_key" type="password" class="regular-text" value="" autocomplete="new-password"><p class="description"><?php esc_html_e( 'Paste the product-only key from Account → Storefront products. Leave blank to keep the saved key. Your existing COA/order integration key is separate.', 'gold-standard-analytics-for-woocommerce' ); ?></p></td></tr>
		<tr><th><?php esc_html_e( 'Automatic product sync', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( (bool) get_option( self::ENABLED ) ); ?>> <?php esc_html_e( 'Enable product sync to my GSA account', 'gold-standard-analytics-for-woocommerce' ); ?></label><p class="description"><?php esc_html_e( 'Only published products or variations enabled for GSA testing are included. Set the exact category, compound and lot in each product’s GSA settings. Changes sync automatically through WordPress scheduled events; a daily refresh also reconciles removed products.', 'gold-standard-analytics-for-woocommerce' ); ?></p></td></tr>
		<tr><th><?php esc_html_e( 'Disconnect', 'gold-standard-analytics-for-woocommerce' ); ?></th><td><label><input type="checkbox" name="remove_key" value="1"> <?php esc_html_e( 'Remove the saved product-sync key and stop future sync', 'gold-standard-analytics-for-woocommerce' ); ?></label><p class="description"><?php esc_html_e( 'You can also revoke the connection in your GSA account. Historical orders and certificates are retained.', 'gold-standard-analytics-for-woocommerce' ); ?></p></td></tr></table>
		<?php submit_button( __( 'Save and sync products', 'gold-standard-analytics-for-woocommerce' ) ); ?></form><h2><?php esc_html_e( 'Sync status', 'gold-standard-analytics-for-woocommerce' ); ?></h2><p role="status"><?php echo esc_html( $status ); ?></p></div>
		<?php
	}
	public function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage product sync.', 'gold-standard-analytics-for-woocommerce' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( 'goldstan_save_product_sync' );
		$key = isset( $_POST['sync_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['sync_key'] ) ) ) : '';
		if ( $key && ! preg_match( '/^gsa_live_[A-Za-z0-9_-]{12}_[A-Za-z0-9_-]{43}$/', $key ) ) {
			wp_die( esc_html__( 'Invalid product-sync key. Copy the complete key from your GSA account.', 'gold-standard-analytics-for-woocommerce' ) ); }
		if ( $key ) {
			update_option( self::KEY, $key, false ); }
		$remove = isset( $_POST['remove_key'] );
		if ( $remove ) {
			delete_option( self::KEY ); }
		$enabled = ! $remove && isset( $_POST['enabled'] ) && (bool) get_option( self::KEY );
		update_option( self::ENABLED, $enabled, false );
		delete_option( self::STATE );
		wp_clear_scheduled_hook( self::HOOK );
		update_option( self::STATUS, $enabled ? __( 'Queued. Products will appear after the first complete sync. Refresh this page for status.', 'gold-standard-analytics-for-woocommerce' ) : __( 'Sync is off. No product data is being sent.', 'gold-standard-analytics-for-woocommerce' ), false );
		if ( $enabled ) {
			wp_schedule_single_event( time() + 1, self::HOOK ); }
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}
	public function changed() {
		if ( ! get_option( self::ENABLED ) ) {
			return; }
		update_option( self::DIRTY, true, false );
		$next = wp_next_scheduled( self::HOOK );
		if ( $next && $next > time() + 120 ) {
			wp_clear_scheduled_hook( self::HOOK );
			$next = false; }
		if ( ! $next ) {
			wp_schedule_single_event( time() + 60, self::HOOK ); }
	}
	private function request( $body ) {
		$response = wp_safe_remote_post(
			API_Client::PRODUCTION_BASE_URL . '/storefront/products',
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . (string) get_option( self::KEY ),
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'        => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException( esc_html__( 'Network unavailable. The saved product list is preserved; retry is scheduled.', 'gold-standard-analytics-for-woocommerce' ) ); }
		$status = wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 409 === $status ) {
			delete_option( self::STATE );
			throw new \RuntimeException( esc_html__( 'Sync restarted after an expired job.', 'gold-standard-analytics-for-woocommerce' ) ); }
		if ( $status < 200 || $status >= 300 || ! isset( $data['data'] ) ) {
			throw new \RuntimeException( 401 === $status || 403 === $status ? esc_html__( 'Connection denied. Check the key and active store connection in your GSA account.', 'gold-standard-analytics-for-woocommerce' ) : esc_html__( 'Sync unavailable. Previous products are preserved; retry is scheduled.', 'gold-standard-analytics-for-woocommerce' ) ); }
		return $data['data'];
	}
	public function tick() {
		if ( ! get_option( self::ENABLED ) || ! get_option( self::KEY ) ) {
			return; }
		$lock = 'goldstan_product_sync_lock';
		if ( (int) get_option( $lock ) < time() - 180 ) {
			delete_option( $lock ); }
		if ( ! add_option( $lock, time(), '', false ) ) {
			return; }
		$delay = DAY_IN_SECONDS;
		try {
			$cache = $this->catalog->cache();
			if ( empty( $cache['items'] ) || empty( $cache['synced_at'] ) || strtotime( $cache['synced_at'] ) < time() - DAY_IN_SECONDS ) {
				$this->catalog->sync(); }
			$state = get_option( self::STATE );
			if ( ! is_array( $state ) || empty( $state['sync_id'] ) ) {
				$begin = $this->request( array( 'action' => 'begin' ) );
				$state = array(
					'sync_id' => $begin['syncId'],
					'page'    => 1,
				);
				update_option( self::STATE, $state, false );
				delete_option( self::DIRTY );
			}
			$query = new \WP_Query(
				array(
					'post_type'      => array( 'product', 'product_variation' ),
					'post_status'    => 'publish',
					'posts_per_page' => 50,
					'paged'          => $state['page'],
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			$batch = array();
			foreach ( $query->posts as $id ) {
				$product = wc_get_product( $id );
				if ( ! $product || $product->is_type( 'variable' ) ) {
					continue; }
				$config = $this->products->config_for_product( $id );
				if ( empty( $config['enabled'] ) ) {
					continue; }
				$variation = $product->is_type( 'variation' ) ? wc_get_formatted_variation( $product, true, false, true ) : '';
				$batch[]   = array(
					'externalId'   => (string) $id,
					'parentId'     => $product->get_parent_id() ? (string) $product->get_parent_id() : null,
					'name'         => substr( wp_strip_all_tags( $product->get_name() ), 0, 300 ),
					'sku'          => substr( $product->get_sku(), 0, 160 ),
					'productUrl'   => get_permalink( $id ),
					'categoryId'   => '' !== (string) $config['category_id'] ? $config['category_id'] : null,
					'compoundName' => '' !== (string) $config['compound_name'] ? $config['compound_name'] : null,
					'lotNumber'    => $config['lot_number'],
					'testIds'      => array_values( $config['test_ids'] ),
					'variation'    => substr( wp_strip_all_tags( $variation ), 0, 500 ),
				);
			}
			$this->request(
				array(
					'action'   => 'batch',
					'syncId'   => $state['sync_id'],
					'products' => $batch,
				)
			);
			if ( count( $query->posts ) === 50 ) {
				++$state['page'];
				update_option( self::STATE, $state, false );
				$delay = 5;
				/* translators: %d: page number */
				update_option( self::STATUS, sprintf( __( 'Sync in progress. Reading product page %d.', 'gold-standard-analytics-for-woocommerce' ), (int) $state['page'] ), false );
			} else {
				$done = $this->request(
					array(
						'action' => 'complete',
						'syncId' => $state['sync_id'],
					)
				);
				delete_option( self::STATE );
				/* translators: 1: number of products, 2: UTC date and time */
				update_option( self::STATUS, sprintf( __( 'Completed: %1$d products at %2$s UTC. Product data only; no order or payment was created.', 'gold-standard-analytics-for-woocommerce' ), isset( $done['count'] ) ? (int) $done['count'] : 0, gmdate( 'Y-m-d H:i:s' ) ), false );
				if ( get_option( self::DIRTY ) ) {
					$delay = 60; }
			}
		} catch ( \Throwable $e ) {
			update_option( self::STATUS, sanitize_text_field( $e->getMessage() ), false );
			$delay = 300; } finally {
			delete_option( $lock ); }
			if ( get_option( self::ENABLED ) && ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_single_event( time() + $delay, self::HOOK ); }
	}
}
