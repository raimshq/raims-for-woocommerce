<?php
/**
 * Plugin Name: Raims for WooCommerce
 * Plugin URI: https://raims.com/
 * Description: Para lojas WooCommerce. Receba Pix e boleto no checkout e confirme os pagamentos nos pedidos.
 * Version: 0.4.0
 * Author: Raims
 * Requires Plugins: woocommerce
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * WC requires at least: 9.9
 * License: GPL-3.0-or-later
 * Text Domain: raims-for-woocommerce
 * Domain Path: /languages
 */

declare(strict_types=1);

namespace Raims\WooCommerce;

defined( 'ABSPATH' ) || exit;

$raims_wc_legacy_plugin = 'raims-woocommerce/raims-woocommerce.php';
if ( plugin_basename( __FILE__ ) !== $raims_wc_legacy_plugin && is_plugin_active( $raims_wc_legacy_plugin ) ) {
	$raims_wc_legacy_notice = static fn(): string => __( 'Desative a versão instalada na pasta antiga do plugin da Raims antes de ativar esta versão.', 'raims-for-woocommerce' );
	register_activation_hook( __FILE__, static function () use ( $raims_wc_legacy_notice ): void {
		wp_die( esc_html( $raims_wc_legacy_notice() ), '', array( 'back_link' => true ) );
	} );
	add_action( 'admin_notices', static function () use ( $raims_wc_legacy_notice ): void {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $raims_wc_legacy_notice() ) . '</p></div>';
		}
	} );
	return;
}

// Older multisite installations may skip Domain Path registration for network plugins.
add_filter(
	'lang_dir_for_domain',
	static fn( $path, string $domain ) => ! $path && 'raims-for-woocommerce' === $domain ? __DIR__ . '/languages/' : $path,
	10,
	2
);

if ( PHP_VERSION_ID < 80200 || ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Raims para WooCommerce requer PHP 8.2 ou superior e as dependências do Composer instaladas.', 'raims-for-woocommerce' ) . '</p></div>';
			}
		}
	);
	return;
}

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/includes/class-credentials.php';
require_once __DIR__ . '/includes/class-tax-id.php';
require_once __DIR__ . '/includes/class-payment.php';
require_once __DIR__ . '/includes/class-reconciliation.php';
require_once __DIR__ . '/includes/class-refunds.php';
require_once __DIR__ . '/includes/class-webhook.php';
require_once __DIR__ . '/includes/class-webhook-inbox.php';
require_once __DIR__ . '/includes/class-webhook-setup.php';
require_once __DIR__ . '/includes/class-order-payment-route.php';

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__ );
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( \WC_Payment_Gateway::class ) ) {
			return;
		}

		require_once __DIR__ . '/includes/class-gateway.php';
		require_once __DIR__ . '/includes/class-admin.php';
		require_once __DIR__ . '/includes/class-order-admin.php';
		require_once __DIR__ . '/includes/class-payment-view.php';

		add_filter(
			'woocommerce_payment_gateways',
			static function ( array $gateways ): array {
				$gateways[] = Gateway::class;
				$gateways[] = BoletoGateway::class;
				return $gateways;
			}
		);
		add_action( 'rest_api_init', array( Webhook::class, 'register' ) );
		add_action( 'rest_api_init', array( OrderPaymentRoute::class, 'register' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( Admin::class, 'pluginActionLinks' ) );
		add_action( 'admin_enqueue_scripts', array( Admin::class, 'enqueueStyles' ) );
		add_action( 'admin_post_raims_wc_test_connection', array( Admin::class, 'testConnection' ) );
		add_action( 'woocommerce_before_order_object_save', array( Gateway::class, 'preventSwitch' ) );
		add_filter( 'woocommerce_cancel_unpaid_order', array( Gateway::class, 'canCancelUnpaid' ), 10, 2 );
		add_filter( 'woocommerce_no_available_payment_methods_message', array( Gateway::class, 'noAvailablePaymentMethodsMessage' ) );
		PaymentView::register();
		Reconciliation::register();
		WebhookInbox::register();
		WebhookSetup::register();
		Refunds::register();
		OrderAdmin::register();
	},
	20
);

add_action(
	'woocommerce_blocks_loaded',
	static function (): void {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}

		require_once __DIR__ . '/includes/class-blocks.php';
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', array( Blocks::class, 'localizeQuotaNotice' ) );
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ): void {
				$registry->register( new Blocks( Payment::GATEWAY_ID ) );
				$registry->register( new Blocks( Payment::BOLETO_ID ) );
			}
		);
	}
);
