<?php
namespace TLDers\Licenses;

defined( 'ABSPATH' ) || exit;

/**
 * Optional WooCommerce integration: link a WooCommerce product to a licensed product and
 * a license is created (one per quantity) when the order is completed.
 */
final class WooCommerce {

	private const META      = '_tlders_lm_product';
	private const ITEM_META = '_tlders_license_keys';

	public function __construct( private Module $module ) {}

	public function hooks(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'field' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'issue' ) );
		add_action( 'woocommerce_order_item_meta_end', array( $this, 'show' ), 10, 3 );
		add_filter( 'woocommerce_hidden_order_itemmeta', static fn( $hidden ) => array_merge( (array) $hidden, array( self::ITEM_META ) ) );
	}

	public function field(): void {
		if ( ! function_exists( 'woocommerce_wp_select' ) ) {
			return;
		}
		woocommerce_wp_select(
			array(
				'id'          => self::META,
				'label'       => __( 'License', 'tlders-license-manager' ),
				'options'     => array( '' => __( 'No license', 'tlders-license-manager' ) ) + Module::products(),
				'desc_tip'    => true,
				'description' => __( 'Create a TLDers license key for this product when an order is completed.', 'tlders-license-manager' ),
			)
		);
	}

	public function save( int $post_id ): void {
		// Nonce checked by WooCommerce before this action runs.
		$value = (int) sanitize_text_field( wp_unslash( $_POST[ self::META ] ?? '0' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$value && Api::PRODUCT === get_post_type( $value ) ? update_post_meta( $post_id, self::META, $value ) : delete_post_meta( $post_id, self::META );
	}

	/** Runs once per item: keys already stored on the item are never issued again. */
	public function issue( int $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || $item->get_meta( self::ITEM_META ) ) {
				continue;
			}
			$product    = $item->get_product();
			$parent_id  = $product ? ( $product->get_parent_id() ?: $product->get_id() ) : 0;
			$licensed   = (int) ( $product ? ( $product->get_meta( self::META ) ?: get_post_meta( $parent_id, self::META, true ) ) : 0 );
			if ( ! $licensed ) {
				continue;
			}
			$keys = array();
			for ( $i = 0; $i < max( 1, (int) $item->get_quantity() ); $i++ ) {
				$license = $this->module->issue( $licensed, (string) $order->get_billing_email(), trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ), null, null, sprintf( 'WooCommerce order #%d', $order_id ) );
				if ( $license ) {
					$keys[] = $license['license_key'];
				}
			}
			if ( $keys ) {
				$item->update_meta_data( self::ITEM_META, implode( ', ', $keys ) );
				$item->save();
				/* translators: %s keys */
				$order->add_order_note( sprintf( __( 'License keys created: %s', 'tlders-license-manager' ), implode( ', ', $keys ) ) );
			}
		}
	}

	/** Show keys on the order received page, My Account and order emails. */
	public function show( $item_id, $item, $order ): void {
		$keys = $item instanceof \WC_Order_Item ? (string) $item->get_meta( self::ITEM_META ) : '';
		if ( '' !== $keys ) {
			echo '<div class="tlders-license-keys"><strong>' . esc_html__( 'License key:', 'tlders-license-manager' ) . '</strong> <code>' . esc_html( $keys ) . '</code></div>';
		}
	}
}
