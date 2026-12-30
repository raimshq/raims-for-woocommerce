<?php

namespace Raims\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use WC_Payment_Gateway;

defined( 'ABSPATH' ) || exit;

final class Blocks extends AbstractPaymentMethodType {
	public function __construct( string $name ) {
		$this->name = $name;
	}

	private ?WC_Payment_Gateway $gateway = null;

	public function initialize(): void {
		$gateways      = WC()->payment_gateways()->payment_gateways();
		$this->gateway = $gateways[ $this->name ] ?? null;
	}

	public function is_active(): bool {
		return $this->gateway !== null && $this->gateway->is_available();
	}

	public static function localizeQuotaNotice(): void {
		$message = Gateway::noAvailablePaymentMethodsMessage( '' );
		if ( '' === $message ) {
			return;
		}

		// Blocks renders its own notice instead of calling the classic checkout message filter.
		wp_add_inline_script(
			'wc-checkout-block-frontend',
			'wp.hooks.addFilter( "i18n.gettext_woocommerce", "raims-for-woocommerce/boleto-quota", function ( translated, text ) {
				return text === "There are no payment methods available. Please contact us for help placing your order."
					? ' . wp_json_encode( $message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ' : translated;
			} );',
			'before'
		);
	}

	public function get_payment_method_script_handles(): array {
		wp_register_script(
			'raims-wc-checkout',
			plugins_url( 'assets/js/checkout.js', dirname( __DIR__ ) . '/raims-woocommerce.php' ),
			array( 'wc-blocks-data-store', 'wc-blocks-registry', 'wc-settings', 'wp-data', 'wp-element', 'wp-i18n' ),
			(string) filemtime( dirname( __DIR__ ) . '/assets/js/checkout.js' ),
			true
		);
		wp_set_script_translations( 'raims-wc-checkout', 'raims-for-woocommerce', dirname( __DIR__ ) . '/languages' );

		return array( 'raims-wc-checkout' );
	}

	public function get_payment_method_data(): array {
		if ( $this->gateway === null ) {
			return array();
		}

		return array(
			'title'       => wp_strip_all_tags( $this->gateway->get_title() ),
			'description' => wp_strip_all_tags( $this->gateway->get_description() ),
			'sandbox'     => 'sandbox' === $this->gateway->environment(),
			'available'   => true,
			'boleto_number_max_length' => Payment::MAX_BOLETO_NUMBER_LENGTH,
			'boleto_number_suffix_pattern' => Payment::BOLETO_NUMBER_SUFFIX_PATTERN,
			'supports'    => array_values( array_filter( $this->gateway->supports, array( $this->gateway, 'supports' ) ) ),
		);
	}
}
