<?php
namespace TLDers\Licenses;

use TLDers\Core\Features;
use TLDers\Core\Fields;
use TLDers\Core\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * TLDers License Manager: sell and deliver your own plugins and themes.
 */
final class Module extends \TLDers\Core\Module {

	public function slug(): string {
		return 'license-manager';
	}

	public function name(): string {
		return 'TLDers License Manager';
	}

	public function version(): string {
		return TLDERS_LM_VERSION;
	}

	public function description(): string {
		return __( 'License keys, site activations and automatic updates for your own plugins and themes.', 'tlders-license-manager' );
	}

	protected function menu_title(): string {
		return __( 'License Settings', 'tlders-license-manager' );
	}

	public function free_features(): array {
		return array(
			__( 'Licensed products, keys, site limits and expiry', 'tlders-license-manager' ),
			__( 'Free development sites and signed, expiring update downloads', 'tlders-license-manager' ),
			__( 'Licenses screen, WooCommerce issuing and the client SDK', 'tlders-license-manager' ),
		);
	}

	public function pro_features(): array {
		return array(
			'lm.reminders' => array( 'label' => __( 'Renewal reminders', 'tlders-license-manager' ), 'description' => __( 'Emails before a license expires, with a renewal link and optional discount code.', 'tlders-license-manager' ) ),
			'lm.portal' => array( 'label' => __( 'Customer portal', 'tlders-license-manager' ), 'description' => __( '[tlders_license_portal]: customers sign in by email link to see their licenses, manage sites and download.', 'tlders-license-manager' ) ),
			'lm.beta' => array( 'label' => __( 'Beta channel', 'tlders-license-manager' ), 'description' => __( 'Beta versions for opted-in licenses.', 'tlders-license-manager' ) ),
			'lm.reports' => array( 'label' => __( 'License reports', 'tlders-license-manager' ), 'description' => __( 'Active sites, versions in use, renewals due and licenses by status.', 'tlders-license-manager' ) ),
		);
	}

	public function settings_fields(): array {
		return array(
			'dev_free'    => array( 'type' => 'checkbox', 'label' => __( 'Free development sites', 'tlders-license-manager' ), 'default' => true, 'description' => __( 'localhost, *.local, *.test, staging.* and similar sites don\'t use up an activation.', 'tlders-license-manager' ) ),
			'email_keys'  => array( 'type' => 'checkbox', 'label' => __( 'Email new keys', 'tlders-license-manager' ), 'default' => true, 'description' => __( 'Send customers their key when a license is created for them (manually or by a WooCommerce order).', 'tlders-license-manager' ) ),
			'email_intro' => array( 'type' => 'textarea', 'label' => __( 'Email message', 'tlders-license-manager' ), 'default' => __( "Thanks for your purchase! Here is your license key. Enter it in the plugin's settings to get automatic updates.", 'tlders-license-manager' ) ),
		);
	}

	public static function product_fields(): array {
		return apply_filters(
			'tlders_lm_product_fields',
			array(
				'slug'             => array( 'type' => 'string', 'label' => __( 'Plugin slug', 'tlders-license-manager' ), 'help' => __( 'Folder name of your plugin, e.g. my-plugin. The client SDK sends it with every request.', 'tlders-license-manager' ) ),
				'version'          => array( 'type' => 'string', 'label' => __( 'Latest version', 'tlders-license-manager' ), 'help' => __( 'e.g. 1.4.2. Sites with an older version are offered this update.', 'tlders-license-manager' ) ),
				'package'          => array( 'type' => 'url', 'label' => __( 'Package (ZIP) URL', 'tlders-license-manager' ), 'public' => false, 'help' => __( 'Upload the ZIP to the Media Library and paste its URL (it is streamed, never revealed), or use an external URL (S3 etc.).', 'tlders-license-manager' ) ),
				'requires_wp'      => array( 'type' => 'string', 'label' => __( 'Requires WordPress', 'tlders-license-manager' ) ),
				'requires_php'     => array( 'type' => 'string', 'label' => __( 'Requires PHP', 'tlders-license-manager' ) ),
				'tested'           => array( 'type' => 'string', 'label' => __( 'Tested up to', 'tlders-license-manager' ) ),
				'homepage'         => array( 'type' => 'url', 'label' => __( 'Product page', 'tlders-license-manager' ) ),
				'changelog'        => array( 'type' => 'textarea', 'label' => __( 'Changelog', 'tlders-license-manager' ), 'help' => __( 'Shown in the "View details" popup. One change per line.', 'tlders-license-manager' ) ),
				'activation_limit' => array( 'type' => 'integer', 'label' => __( 'Sites per license', 'tlders-license-manager' ), 'default' => 1, 'help' => __( 'Default for new licenses. 0 = unlimited.', 'tlders-license-manager' ) ),
				'duration_days'    => array( 'type' => 'integer', 'label' => __( 'License length (days)', 'tlders-license-manager' ), 'default' => 365, 'help' => __( 'Default for new licenses. 0 = lifetime.', 'tlders-license-manager' ) ),
			)
		);
	}

	protected function hooks(): void {
		add_action( 'admin_init', array( Store::class, 'maybe_upgrade' ), 1 );
		add_action( 'admin_menu', array( $this, 'licenses_page' ), 15 );
		add_action( 'add_meta_boxes_' . Api::PRODUCT, array( $this, 'add_meta_box' ) );
		add_action( 'save_post_' . Api::PRODUCT, array( $this, 'save_product' ) );
		add_filter( 'manage_' . Api::PRODUCT . '_posts_columns', array( $this, 'product_columns' ) );
		add_action( 'manage_' . Api::PRODUCT . '_posts_custom_column', array( $this, 'product_column' ), 10, 2 );
		foreach ( array( 'create', 'edit', 'delete', 'unsite' ) as $action ) {
			add_action( 'admin_post_tlders_lm_' . $action, array( $this, 'handle_' . $action ) );
		}
		( new WooCommerce( $this ) )->hooks();
	}

	public function init(): void {
		register_post_type(
			Api::PRODUCT,
			array(
				'labels'       => array(
					'name'          => __( 'Licensed Products', 'tlders-license-manager' ),
					'singular_name' => __( 'Licensed Product', 'tlders-license-manager' ),
					'add_new_item'  => __( 'Add licensed product', 'tlders-license-manager' ),
					'edit_item'     => __( 'Edit licensed product', 'tlders-license-manager' ),
					'menu_name'     => __( 'Licensed Products', 'tlders-license-manager' ),
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => Plugin::MENU_SLUG,
				'supports'     => array( 'title' ),
				'map_meta_cap' => true,
				'capability_type' => 'post',
				'capabilities' => array( 'create_posts' => 'manage_options' ),
			)
		);
		Fields::register( Api::PRODUCT, Api::PREFIX, self::product_fields() );
		// Customer portal: a TLDers Pro feature. Without Pro it outputs nothing.
		add_shortcode( 'tlders_license_portal', static fn( $atts ) => (string) apply_filters( 'tlders_license_portal_html', '', (array) $atts ) );
	}

	public function register_routes(): void {
		( new Api( $this ) )->register();
	}

	/* ------------------------------------------------------------------ Products */

	public function add_meta_box(): void {
		add_meta_box( 'tlders_lm', __( 'Product details', 'tlders-license-manager' ), array( $this, 'render_meta_box' ), Api::PRODUCT, 'normal', 'high' );
	}

	public function render_meta_box( \WP_Post $post ): void {
		wp_nonce_field( 'tlders_lm_save', 'tlders_lm_nonce' );
		Fields::render_table( $post->ID, Api::PREFIX, self::product_fields(), 'tlders_lm' );
		echo '<p class="description">' . esc_html__( 'Add the client SDK (client/class-tlders-license-client.php) to your plugin to connect it to this store.', 'tlders-license-manager' ) . '</p>';
	}

	public function save_product( int $post_id ): void {
		if ( ! Fields::can_save( $post_id, 'tlders_lm_nonce', 'tlders_lm_save' ) ) {
			return;
		}
		$input         = Fields::posted( 'tlders_lm' );
		$input['slug'] = sanitize_key( (string) ( $input['slug'] ?? '' ) ) ?: sanitize_key( (string) get_post_field( 'post_name', $post_id ) );
		Fields::save( $post_id, Api::PREFIX, self::product_fields(), $input );
	}

	public function product_columns( array $cols ): array {
		return array_slice( $cols, 0, 2 ) + array( 'tlders_slug' => __( 'Slug', 'tlders-license-manager' ), 'tlders_version' => __( 'Version', 'tlders-license-manager' ), 'tlders_licenses' => __( 'Licenses', 'tlders-license-manager' ) ) + $cols;
	}

	public function product_column( string $col, int $post_id ): void {
		if ( 'tlders_slug' === $col ) {
			echo '<code>' . esc_html( (string) get_post_meta( $post_id, Api::PREFIX . 'slug', true ) ) . '</code>';
		} elseif ( 'tlders_version' === $col ) {
			echo esc_html( (string) get_post_meta( $post_id, Api::PREFIX . 'version', true ) );
		} elseif ( 'tlders_licenses' === $col ) {
			global $wpdb;
			$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Store::licenses() . ' WHERE product_id = %d', $post_id ) ); // phpcs:ignore
			printf( '<a href="%s">%d</a>', esc_url( admin_url( 'admin.php?page=tlders-licenses&product=' . $post_id ) ), (int) $n );
		}
	}

	public static function products(): array {
		$out = array();
		foreach ( get_posts( array( 'post_type' => Api::PRODUCT, 'post_status' => array( 'publish', 'draft', 'private' ), 'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			$out[ $p->ID ] = get_the_title( $p );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ Issuing */

	/**
	 * Create a license with the product's defaults. Used by the admin screen, WooCommerce and other integrations.
	 *
	 * @param string|null $expires 'Y-m-d H:i:s', null for the product default, '' for lifetime.
	 * @return array|null The new license row.
	 */
	public function issue( int $product_id, string $email, string $name = '', ?int $limit = null, ?string $expires = null, string $notes = '', bool $send = true ): ?array {
		if ( Api::PRODUCT !== get_post_type( $product_id ) ) {
			return null;
		}
		if ( null === $limit ) {
			$raw   = get_post_meta( $product_id, Api::PREFIX . 'activation_limit', true );
			$limit = '' === $raw ? 1 : (int) $raw;
		}
		if ( null === $expires ) {
			$raw     = get_post_meta( $product_id, Api::PREFIX . 'duration_days', true );
			$days    = '' === $raw ? 365 : (int) $raw;
			$expires = $days > 0 ? gmdate( 'Y-m-d 23:59:59', time() + $days * DAY_IN_SECONDS ) : null;
		} elseif ( '' === $expires ) {
			$expires = null; // Lifetime.
		}
		$id = Store::create( $product_id, $email, $name, $limit, $expires, $notes );
		if ( ! $id ) {
			return null;
		}
		$license = Store::get( $id );
		do_action( 'tlders_lm_license_created', $license );
		if ( $send && $this->setting( 'email_keys' ) && is_email( $license['email'] ) ) {
			$this->email( $license );
		}
		return $license;
	}

	public function email( array $license ): bool {
		$product = get_the_title( (int) $license['product_id'] );
		/* translators: %s product name */
		$subject = sprintf( __( 'Your %s license key', 'tlders-license-manager' ), $product );
		$lines   = array(
			$license['name'] ? sprintf( /* translators: %s name */ __( 'Hi %s,', 'tlders-license-manager' ), $license['name'] ) : __( 'Hi,', 'tlders-license-manager' ),
			'',
			(string) $this->setting( 'email_intro' ),
			'',
			$product . ': ' . $license['license_key'],
			/* translators: %s number of sites */
			sprintf( __( 'Sites: %s', 'tlders-license-manager' ), (int) $license['activation_limit'] > 0 ? (int) $license['activation_limit'] : __( 'unlimited', 'tlders-license-manager' ) ),
			/* translators: %s date */
			sprintf( __( 'Valid until: %s', 'tlders-license-manager' ), $license['expires_at'] ? date_i18n( get_option( 'date_format' ), strtotime( $license['expires_at'] ) ) : __( 'lifetime', 'tlders-license-manager' ) ),
			'',
			get_bloginfo( 'name' ),
		);
		return wp_mail( $license['email'], $subject, implode( "\n", $lines ) );
	}

	/* ------------------------------------------------------------------ Admin: licenses */

	public function licenses_page(): void {
		add_submenu_page( Plugin::MENU_SLUG, __( 'Licenses', 'tlders-license-manager' ), __( 'Licenses', 'tlders-license-manager' ), 'manage_options', 'tlders-licenses', array( $this, 'render_licenses' ) );
	}

	private function back( array $args = array() ): void {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=tlders-licenses' ) ) );
		exit;
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'tlders-license-manager' ), 403 );
		}
		check_admin_referer( $action );
	}

	/** "" -> lifetime (null); invalid dates are rejected. */
	private static function posted_date( string $value ): array {
		$value = trim( $value );
		if ( '' === $value ) {
			return array( true, null );
		}
		$ok = (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) && checkdate( (int) substr( $value, 5, 2 ), (int) substr( $value, 8, 2 ), (int) substr( $value, 0, 4 ) );
		return array( $ok, $ok ? $value . ' 23:59:59' : null );
	}

	public function handle_create(): void {
		$this->guard( 'tlders_lm_create' );
		// phpcs:disable WordPress.Security.NonceVerification -- checked in guard().
		$product = (int) sanitize_text_field( wp_unslash( $_POST['product'] ?? '0' ) );
		$email   = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$name    = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		$limit   = sanitize_text_field( wp_unslash( $_POST['limit'] ?? '' ) );
		$limit   = '' === $limit ? null : max( 0, (int) $limit );
		$expires = null;
		if ( '' !== sanitize_text_field( wp_unslash( $_POST['expires'] ?? '' ) ) ) {
			[ $ok, $expires ] = self::posted_date( sanitize_text_field( wp_unslash( $_POST['expires'] ) ) );
			if ( ! $ok ) {
				$this->back( array( 'tlders_msg' => 'date' ) );
			}
		}
		$lifetime = ! empty( $_POST['lifetime'] );
		$notes    = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );
		$send     = ! empty( $_POST['send'] );
		// phpcs:enable
		$license = $this->issue( $product, $email, $name, $limit, $lifetime ? '' : $expires, $notes, $send );
		$this->back( $license ? array( 'tlders_msg' => 'created', 'license' => $license['id'] ) : array( 'tlders_msg' => 'error' ) );
	}

	public function handle_edit(): void {
		$this->guard( 'tlders_lm_edit' );
		// phpcs:disable WordPress.Security.NonceVerification -- checked in guard().
		$id = (int) sanitize_text_field( wp_unslash( $_POST['license'] ?? '0' ) );
		if ( ! Store::get( $id ) ) {
			$this->back( array( 'tlders_msg' => 'error' ) );
		}
		[ $ok, $expires ] = self::posted_date( sanitize_text_field( wp_unslash( $_POST['expires'] ?? '' ) ) );
		if ( ! $ok ) {
			$this->back( array( 'license' => $id, 'tlders_msg' => 'date' ) );
		}
		Store::update(
			$id,
			array(
				'status'           => 'disabled' === sanitize_key( wp_unslash( $_POST['status'] ?? '' ) ) ? 'disabled' : 'active',
				'activation_limit' => max( 0, (int) sanitize_text_field( wp_unslash( $_POST['limit'] ?? '1' ) ) ),
				'expires_at'       => $expires,
				'email'            => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
				'name'             => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
				'notes'            => sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ),
			)
		);
		if ( ! empty( $_POST['resend'] ) ) {
			$this->email( Store::get( $id ) );
		}
		// phpcs:enable
		$this->back( array( 'license' => $id, 'tlders_msg' => 'saved' ) );
	}

	public function handle_delete(): void {
		$this->guard( 'tlders_lm_delete' );
		global $wpdb;
		$id = (int) sanitize_text_field( wp_unslash( $_POST['license'] ?? '0' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$wpdb->delete( Store::activations(), array( 'license_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( Store::licenses(), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->back( array( 'tlders_msg' => 'deleted' ) );
	}

	public function handle_unsite(): void {
		$this->guard( 'tlders_lm_unsite' );
		$id = (int) sanitize_text_field( wp_unslash( $_POST['license'] ?? '0' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		Store::remove_site( $id, sanitize_text_field( wp_unslash( $_POST['site'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$this->back( array( 'license' => $id, 'tlders_msg' => 'unsite' ) );
	}

	private static function badge( string $state ): string {
		$c = array( 'active' => '#00a32a', 'expired' => '#dba617', 'disabled' => '#d63638' )[ $state ] ?? '#777';
		$l = array( 'active' => __( 'Active', 'tlders-license-manager' ), 'expired' => __( 'Expired', 'tlders-license-manager' ), 'disabled' => __( 'Disabled', 'tlders-license-manager' ) )[ $state ] ?? $state;
		return '<span style="display:inline-block;padding:1px 8px;border-radius:9px;color:#fff;font-size:12px;background:' . esc_attr( $c ) . '">' . esc_html( $l ) . '</span>';
	}

	public function render_licenses(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		Store::maybe_upgrade();
		// phpcs:disable WordPress.Security.NonceVerification -- read-only screen parameters.
		$msg = sanitize_key( $_GET['tlders_msg'] ?? '' );
		$id  = (int) sanitize_text_field( wp_unslash( $_GET['license'] ?? '0' ) );
		// phpcs:enable
		$notices = array(
			'created' => array( 'success', __( 'License created.', 'tlders-license-manager' ) ),
			'saved'   => array( 'success', __( 'License saved.', 'tlders-license-manager' ) ),
			'deleted' => array( 'success', __( 'License deleted.', 'tlders-license-manager' ) ),
			'unsite'  => array( 'success', __( 'Site deactivated.', 'tlders-license-manager' ) ),
			'date'    => array( 'error', __( 'Please enter the expiry date as YYYY-MM-DD.', 'tlders-license-manager' ) ),
			'error'   => array( 'error', __( 'Could not save the license. Choose a product first.', 'tlders-license-manager' ) ),
		);
		echo '<div class="wrap"><h1>' . esc_html__( 'Licenses', 'tlders-license-manager' ) . '</h1>';
		if ( isset( $notices[ $msg ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notices[ $msg ][0] ), esc_html( $notices[ $msg ][1] ) );
		}
		$license = $id ? Store::get( $id ) : null;
		if ( $license ) {
			$this->render_license( $license );
		} else {
			$this->render_list();
		}
		echo '</div>';
	}

	private function render_list(): void {
		$products = self::products();
		// phpcs:disable WordPress.Security.NonceVerification
		$q       = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$filter  = (int) sanitize_text_field( wp_unslash( $_GET['product'] ?? '0' ) );
		// phpcs:enable
		$rows = Store::search( $q, 200 );
		if ( $filter ) {
			$rows = array_filter( $rows, static fn( $r ) => (int) $r['product_id'] === $filter );
		}

		if ( ! $products ) {
			printf( '<div class="notice notice-info inline"><p>%s <a href="%s">%s</a></p></div>', esc_html__( 'Start by adding the plugin or theme you sell.', 'tlders-license-manager' ), esc_url( admin_url( 'post-new.php?post_type=' . Api::PRODUCT ) ), esc_html__( 'Add licensed product', 'tlders-license-manager' ) );
		}

		echo '<h2>' . esc_html__( 'New license', 'tlders-license-manager' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tlders_lm_create">';
		wp_nonce_field( 'tlders_lm_create' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th><label for="tl-product">' . esc_html__( 'Product', 'tlders-license-manager' ) . '</label></th><td><select id="tl-product" name="product" required>';
		foreach ( $products as $pid => $title ) {
			printf( '<option value="%d" %s>%s</option>', (int) $pid, selected( $filter, $pid, false ), esc_html( $title ) );
		}
		echo '</select></td></tr>';
		echo '<tr><th><label for="tl-email">' . esc_html__( 'Customer email', 'tlders-license-manager' ) . '</label></th><td><input type="email" id="tl-email" name="email" class="regular-text"></td></tr>';
		echo '<tr><th><label for="tl-name">' . esc_html__( 'Customer name', 'tlders-license-manager' ) . '</label></th><td><input type="text" id="tl-name" name="name" class="regular-text"></td></tr>';
		echo '<tr><th><label for="tl-limit">' . esc_html__( 'Sites', 'tlders-license-manager' ) . '</label></th><td><input type="number" min="0" id="tl-limit" name="limit" class="small-text" placeholder="' . esc_attr__( 'default', 'tlders-license-manager' ) . '"> <span class="description">' . esc_html__( 'Leave empty for the product default; 0 = unlimited.', 'tlders-license-manager' ) . '</span></td></tr>';
		echo '<tr><th><label for="tl-exp">' . esc_html__( 'Expires', 'tlders-license-manager' ) . '</label></th><td><input type="date" id="tl-exp" name="expires"> <label><input type="checkbox" name="lifetime" value="1"> ' . esc_html__( 'Lifetime', 'tlders-license-manager' ) . '</label> <span class="description">' . esc_html__( 'Leave empty for the product default.', 'tlders-license-manager' ) . '</span></td></tr>';
		echo '<tr><th><label for="tl-notes">' . esc_html__( 'Notes', 'tlders-license-manager' ) . '</label></th><td><textarea id="tl-notes" name="notes" rows="2" class="large-text"></textarea></td></tr>';
		echo '<tr><th></th><td><label><input type="checkbox" name="send" value="1" ' . checked( (bool) $this->setting( 'email_keys' ), true, false ) . '> ' . esc_html__( 'Email the key to the customer', 'tlders-license-manager' ) . '</label></td></tr>';
		echo '</table>';
		submit_button( __( 'Create license', 'tlders-license-manager' ), 'primary', 'submit', true, $products ? array() : array( 'disabled' => 'disabled' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'All licenses', 'tlders-license-manager' ) . '</h2>';
		echo '<form method="get"><input type="hidden" name="page" value="tlders-licenses"><p class="search-box" style="float:none;margin-bottom:8px"><label class="screen-reader-text" for="tl-s">' . esc_html__( 'Search licenses', 'tlders-license-manager' ) . '</label><input type="search" id="tl-s" name="s" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Key, email or name', 'tlders-license-manager' ) . '"> ';
		submit_button( __( 'Search', 'tlders-license-manager' ), '', '', false );
		echo '</p></form>';

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No licenses yet.', 'tlders-license-manager' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Key', 'tlders-license-manager' ) . '</th><th>' . esc_html__( 'Product', 'tlders-license-manager' ) . '</th><th>' . esc_html__( 'Customer', 'tlders-license-manager' ) . '</th><th>' . esc_html__( 'Sites', 'tlders-license-manager' ) . '</th><th>' . esc_html__( 'Expires', 'tlders-license-manager' ) . '</th><th>' . esc_html__( 'Status', 'tlders-license-manager' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf(
				'<tr><td><a href="%s"><code>%s</code></a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_url( admin_url( 'admin.php?page=tlders-licenses&license=' . (int) $r['id'] ) ),
				esc_html( $r['license_key'] ),
				esc_html( $products[ (int) $r['product_id'] ] ?? '—' ),
				esc_html( trim( $r['name'] . ' ' . ( $r['email'] ? '<' . $r['email'] . '>' : '' ) ) ?: '—' ),
				esc_html( Store::counted( (int) $r['id'] ) . ' / ' . ( (int) $r['activation_limit'] ?: '∞' ) ),
				esc_html( $r['expires_at'] ? substr( $r['expires_at'], 0, 10 ) : __( 'Lifetime', 'tlders-license-manager' ) ),
				self::badge( Store::state( $r ) ) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in badge().
			);
		}
		echo '</tbody></table>';
	}

	private function render_license( array $l ): void {
		$products = self::products();
		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( admin_url( 'admin.php?page=tlders-licenses' ) ), esc_html__( 'All licenses', 'tlders-license-manager' ) );
		printf( '<h2 style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><code style="font-size:1.1em;user-select:all">%s</code> %s</h2>', esc_html( $l['license_key'] ), self::badge( Store::state( $l ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		/* translators: 1 product, 2 date */
		echo '<p>' . esc_html( sprintf( __( '%1$s · created %2$s', 'tlders-license-manager' ), $products[ (int) $l['product_id'] ] ?? '—', substr( $l['created_at'], 0, 10 ) ) ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tlders_lm_edit"><input type="hidden" name="license" value="' . (int) $l['id'] . '">';
		wp_nonce_field( 'tlders_lm_edit' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th><label for="tl-status">' . esc_html__( 'Status', 'tlders-license-manager' ) . '</label></th><td><select id="tl-status" name="status"><option value="active">' . esc_html__( 'Enabled', 'tlders-license-manager' ) . '</option><option value="disabled" ' . selected( $l['status'], 'disabled', false ) . '>' . esc_html__( 'Disabled (refunded, abused…)', 'tlders-license-manager' ) . '</option></select></td></tr>';
		echo '<tr><th><label for="tl-email">' . esc_html__( 'Customer email', 'tlders-license-manager' ) . '</label></th><td><input type="email" id="tl-email" name="email" class="regular-text" value="' . esc_attr( $l['email'] ) . '"></td></tr>';
		echo '<tr><th><label for="tl-name">' . esc_html__( 'Customer name', 'tlders-license-manager' ) . '</label></th><td><input type="text" id="tl-name" name="name" class="regular-text" value="' . esc_attr( $l['name'] ) . '"></td></tr>';
		echo '<tr><th><label for="tl-limit">' . esc_html__( 'Sites', 'tlders-license-manager' ) . '</label></th><td><input type="number" min="0" id="tl-limit" name="limit" class="small-text" value="' . (int) $l['activation_limit'] . '"> <span class="description">' . esc_html__( '0 = unlimited', 'tlders-license-manager' ) . '</span></td></tr>';
		echo '<tr><th><label for="tl-exp">' . esc_html__( 'Expires', 'tlders-license-manager' ) . '</label></th><td><input type="date" id="tl-exp" name="expires" value="' . esc_attr( $l['expires_at'] ? substr( $l['expires_at'], 0, 10 ) : '' ) . '"> <span class="description">' . esc_html__( 'Empty = lifetime', 'tlders-license-manager' ) . '</span></td></tr>';
		echo '<tr><th><label for="tl-notes">' . esc_html__( 'Notes', 'tlders-license-manager' ) . '</label></th><td><textarea id="tl-notes" name="notes" rows="3" class="large-text">' . esc_textarea( (string) $l['notes'] ) . '</textarea></td></tr>';
		echo '<tr><th></th><td><label><input type="checkbox" name="resend" value="1"> ' . esc_html__( 'Email the key to the customer again', 'tlders-license-manager' ) . '</label></td></tr>';
		echo '</table>';
		submit_button( __( 'Save license', 'tlders-license-manager' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Activated sites', 'tlders-license-manager' ) . '</h2>';
		$sites = Store::sites( (int) $l['id'] );
		if ( ! $sites ) {
			echo '<p>' . esc_html__( 'Not activated on any site yet.', 'tlders-license-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__( 'Site', 'tlders-license-manager' ) . '</th><th>' . esc_html__( 'Activated', 'tlders-license-manager' ) . '</th><th>' . esc_html__( 'Last check', 'tlders-license-manager' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $sites as $s ) {
				echo '<tr><td>' . esc_html( $s['site'] ) . ( $s['dev'] ? ' <em>(' . esc_html__( 'development, not counted', 'tlders-license-manager' ) . ')</em>' : '' ) . '</td><td>' . esc_html( substr( $s['activated_at'], 0, 10 ) ) . '</td><td>' . esc_html( substr( $s['last_seen'], 0, 16 ) ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0"><input type="hidden" name="action" value="tlders_lm_unsite"><input type="hidden" name="license" value="' . (int) $l['id'] . '"><input type="hidden" name="site" value="' . esc_attr( $s['site'] ) . '">';
				wp_nonce_field( 'tlders_lm_unsite' );
				echo '<button class="button-link" type="submit">' . esc_html__( 'Deactivate', 'tlders-license-manager' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Delete', 'tlders-license-manager' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Delete this license and all its activations?', 'tlders-license-manager' ) ) . '\')"><input type="hidden" name="action" value="tlders_lm_delete"><input type="hidden" name="license" value="' . (int) $l['id'] . '">';
		wp_nonce_field( 'tlders_lm_delete' );
		submit_button( __( 'Delete license', 'tlders-license-manager' ), 'delete', 'submit', false );
		echo '</form>';		/** TLDers Pro adds per-license tools (beta channel, reminders) here. */
		do_action( 'tlders_lm_license_extra', $l );
	}

	protected function render_settings_extra(): void {
		/** TLDers Pro adds its tools for this plugin here. */
		do_action( 'tlders_lm_settings_extra', $this );
		foreach ( array_keys( $this->pro_features() ) as $id ) {
			if ( ! Features::can_use( $id ) ) {
				echo Features::locked( $id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in locked().
			}
		}
	}
}
