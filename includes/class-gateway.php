<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

use WC_Data_Exception;
use WC_Order;
use WC_Payment_Gateway;

class Gateway extends WC_Payment_Gateway {
	protected const ID = Payment::GATEWAY_ID;

	public function __construct() {
		$this->id                 = static::ID;
		$this->method_title       = $this->isBoleto() ? __( 'Boleto Raims', 'raims-for-woocommerce' ) : __( 'Pix Raims', 'raims-for-woocommerce' );
		$this->method_description = $this->isBoleto() ? __( 'Emita boleto direto no checkout da loja.', 'raims-for-woocommerce' ) : __( 'Receba Pix direto no checkout da loja.', 'raims-for-woocommerce' );
		$this->supports           = array( 'products' );
		$this->has_fields         = true;

		$this->init_form_fields();
		$this->init_settings();
		$this->enabled     = $this->get_option( 'enabled', 'no' );
		$this->title       = $this->get_option( 'title', $this->method_title );
		$description       = $this->get_option( 'description' );
		$this->description = '' === $description ? $this->defaultDescription() : $description;

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function environment(): string {
		if ( $this->isBoleto() ) {
			$settings = get_option( 'woocommerce_' . Payment::GATEWAY_ID . '_settings', array() );
			return (string) ( $settings['environment'] ?? 'sandbox' );
		}
		return (string) $this->get_option( 'environment', 'sandbox' );
	}

	public static function usesRaimsAppearance(): bool {
		$settings = get_option( 'woocommerce_' . Payment::GATEWAY_ID . '_settings', array() );
		return is_array( $settings ) && 'raims' === ( $settings['payment_appearance'] ?? '' );
	}

	public function validate_payment_appearance_field( $key, $value ): string {
		return 'raims' === $value ? 'raims' : 'theme';
	}

	public static function usesHostedCheckout(): bool {
		$settings = get_option( 'woocommerce_' . Payment::GATEWAY_ID . '_settings', array() );
		return is_array( $settings ) && 'hosted' === ( $settings['checkout_location'] ?? '' );
	}

	public function validate_checkout_location_field( $key, $value ): string {
		return 'hosted' === $value ? 'hosted' : 'store';
	}

	private function isBoleto(): bool {
		return Payment::BOLETO_ID === $this->id;
	}

	private function defaultDescription(): string {
		if ( self::usesHostedCheckout() ) {
			return __( 'Você paga no checkout da Raims após finalizar o pedido.', 'raims-for-woocommerce' );
		}
		return $this->isBoleto() ? __( 'Gere o boleto após finalizar o pedido e pague pela linha digitável.', 'raims-for-woocommerce' ) : __( 'Pague com Pix pelo app do seu banco após finalizar o pedido.', 'raims-for-woocommerce' );
	}

	public function get_option( $key, $empty_value = null ) {
		$value = parent::get_option( $key, $empty_value );
		if ( 'description' !== $key ) {
			return $value;
		}

		// Treat a saved copy of the original default as an unset description.
		$previous_default = $this->isBoleto()
			? 'Gere o boleto após finalizar o pedido e pague pela linha digitável.'
			: 'Pague com Pix pelo app do seu banco após finalizar o pedido.';
		return $previous_default === $value ? ( $empty_value ?? '' ) : $value;
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Ativação', 'raims-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => $this->isBoleto() ? __( 'Oferecer boleto Raims no checkout', 'raims-for-woocommerce' ) : __( 'Oferecer Pix Raims no checkout', 'raims-for-woocommerce' ),
				'default' => 'no',
			),
			'environment' => array(
				'title'       => __( 'Ambiente', 'raims-for-woocommerce' ),
				'type'        => 'select',
				'default'     => 'sandbox',
				'options'     => array(
					'sandbox'    => __( 'Sandbox', 'raims-for-woocommerce' ),
					'production' => __( 'Produção', 'raims-for-woocommerce' ),
				),
				'description' => __( 'Este ambiente vale para Pix e boleto na loja.', 'raims-for-woocommerce' ),
			),
			'title'       => array(
				'title'   => __( 'Nome no checkout', 'raims-for-woocommerce' ),
				'type'    => 'text',
				'default' => $this->method_title,
			),
			'description' => array(
				'title'       => __( 'Descrição no checkout', 'raims-for-woocommerce' ),
				'type'        => 'textarea',
				'placeholder' => $this->defaultDescription(),
				'default'     => '',
			),
		);
		if ( $this->isBoleto() ) {
			unset( $this->form_fields['environment'] );
			$this->form_fields['boleto_days'] = array(
				'title' => __( 'Vencimento do boleto em dias', 'raims-for-woocommerce' ), 'type' => 'number', 'default' => 3,
				'custom_attributes' => array( 'min' => 1, 'max' => 30, 'step' => 1 ),
			);
		} else {
			$this->form_fields['checkout_location'] = array(
				'title'       => __( 'Onde o cliente paga?', 'raims-for-woocommerce' ),
				'type'        => 'select',
				'default'     => 'store',
				'options'     => array(
					'store'  => __( 'Na loja', 'raims-for-woocommerce' ),
					'hosted' => __( 'No checkout da Raims', 'raims-for-woocommerce' ),
				),
				'description' => __( 'Vale para Pix e boleto. O pedido e a confirmação do pagamento continuam no WooCommerce.', 'raims-for-woocommerce' ),
			);
			$this->form_fields['payment_appearance'] = array(
				'title'       => __( 'Estilo do cartão', 'raims-for-woocommerce' ),
				'type'        => 'select',
				'default'     => 'theme',
				'options'     => array(
					'theme' => __( 'Adaptar ao tema da loja', 'raims-for-woocommerce' ),
					'raims' => __( 'Estilo Raims', 'raims-for-woocommerce' ),
				),
				'description' => __( 'Aplica-se ao cartão de Pix e boleto na página do pedido.', 'raims-for-woocommerce' ),
			);
		}
	}

	public function is_available(): bool {
		return $this->isConfiguredForCheckout()
			&& ( ! $this->isBoleto() || ! $this->isBoletoQuotaExhausted() );
	}

	private function isBoletoQuotaExhausted(): bool {
		return ! $this->isExistingBoletoOrderPay() && 0 === ( Api::boletoLimits( $this->environment() )['remaining'] ?? null );
	}

	public static function boletoUnavailableMessage(): string {
		return __( 'O boleto está temporariamente indisponível nesta loja.', 'raims-for-woocommerce' );
	}

	public static function noAvailablePaymentMethodsMessage( string $message ): string {
		$boleto = WC()->payment_gateways()->payment_gateways()[ Payment::BOLETO_ID ] ?? null;
		return $boleto instanceof BoletoGateway && $boleto->isConfiguredForCheckout() && $boleto->isBoletoQuotaExhausted()
			? self::boletoUnavailableMessage()
			: $message;
	}

	public static function hasBoletoAlternative(): bool {
		if ( ! WC()->session ) {
			return false;
		}

		$available = WC()->payment_gateways()->get_available_payment_gateways();
		unset( $available[ Payment::BOLETO_ID ] );
		return ! empty( $available );
	}

	private function isConfiguredForCheckout(): bool {
		$environment = $this->environment();

		return 'BRL' === get_woocommerce_currency()
			&& in_array( $environment, array( 'sandbox', 'production' ), true )
			&& ( 'local' !== wp_get_environment_type() || 'sandbox' === $environment )
			&& Api::configured( $environment )
			&& ! Admin::checkoutBlocked( $environment )
			&& parent::is_available();
	}

	private function isExistingBoletoOrderPay(): bool {
		if ( ! is_checkout_pay_page() ) {
			return false;
		}
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce uses this order key to authorize the payment page.
		$key = is_string( $_GET['key'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! ( $order instanceof WC_Order ) || Payment::BOLETO_ID !== $order->get_payment_method()
			|| '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return false;
		}
		$attempt = $order->get_meta( Payment::META_ATTEMPT );
		return is_array( $attempt ) && ! Payment::wasRejected( $attempt );
	}

	public function admin_options(): void {
		Admin::render();
	}

	public function process_admin_options(): bool {
		// WooCommerce verifies the settings nonce before running the gateway save hook.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ Admin::TAB_FIELD ] ) ) {
			return Admin::savePanel();
		}
		return ( $this->isBoleto() || Admin::save() ) && parent::process_admin_options();
	}

	public function panelFields( string $tab ): array {
		return self::fieldsForTab( $this->get_form_fields(), $tab );
	}

	public function savePanelFields( string $tab ): bool {
		$hook = 'woocommerce_settings_api_form_fields_' . $this->id;
		$filter = static fn( array $fields ): array => self::fieldsForTab( $fields, $tab );
		add_filter( $hook, $filter, PHP_INT_MAX );
		try {
			return parent::process_admin_options();
		} finally {
			remove_filter( $hook, $filter, PHP_INT_MAX );
		}
	}

	private static function fieldsForTab( array $fields, string $tab ): array {
		return match ( $tab ) {
			Admin::ACCOUNT_TAB    => array_intersect_key( $fields, array( 'environment' => true ) ),
			Admin::APPEARANCE_TAB => array_intersect_key( $fields, array( 'payment_appearance' => true ) ),
			default              => array_diff_key( $fields, array( 'environment' => true, 'payment_appearance' => true ) ),
		};
	}

	public function payment_fields(): void {
		parent::payment_fields();

		$is_sandbox = 'sandbox' === $this->environment();
		if ( $is_sandbox ) {
			echo '<p>' . esc_html__( 'Modo de teste. Nenhum valor será movimentado.', 'raims-for-woocommerce' ) . '</p>';
		}

		if ( ! self::billingDocumentFields() ) {
			woocommerce_form_field(
				$this->isBoleto() ? 'raims_boleto_tax_id' : 'raims_tax_id',
				array(
					'type'              => 'text',
					'label'             => __( 'CPF ou CNPJ', 'raims-for-woocommerce' ),
					'required'          => true,
					'autocomplete'      => 'off',
					'custom_attributes' => array( 'maxlength' => '24' ),
				)
			);
		} elseif ( 'BR' !== WC()->customer?->get_billing_country() && isset( get_option( 'wcbcf_settings', array() )['only_brazil'] ) ) {
			echo '<p>' . esc_html__( 'Para pagar com este método, informe o CPF ou CNPJ nos dados de cobrança.', 'raims-for-woocommerce' ) . '</p>';
		}
		if ( $this->isBoleto() ) {
			woocommerce_form_field( 'raims_boleto_number', array( 'type' => 'text', 'label' => __( 'Número do endereço de cobrança', 'raims-for-woocommerce' ), 'required' => true, 'custom_attributes' => array( 'maxlength' => (string) Payment::MAX_BOLETO_NUMBER_LENGTH ) ) );
		}
	}

	/** @return list<string> */
	private static function billingDocumentFields(): array {
		if ( ! class_exists( \Extra_Checkout_Fields_For_Brazil_Front_End::class )
			|| wp_is_serving_rest_request() || is_checkout_pay_page() ) {
			return array();
		}

		$billing = WC()->checkout()->get_checkout_fields( 'billing' );
		return array_keys( array_intersect_key( $billing, array( 'billing_cpf' => true, 'billing_cnpj' => true ) ) );
	}

	private function checkoutDocument(): string {
		$fields = self::billingDocumentFields();
		if ( ! $fields ) {
			return self::postedText( $this->isBoleto() ? 'raims_boleto_tax_id' : 'raims_tax_id' );
		}
		if ( 1 === count( $fields ) ) {
			return self::postedText( $fields[0] );
		}

		return match ( self::postedText( 'billing_persontype' ) ) {
			'1'     => self::postedText( 'billing_cpf' ),
			'2'     => self::postedText( 'billing_cnpj' ),
			default => '',
		};
	}

	private static function postedText( string $field ): string {
		// The WooCommerce checkout, order-pay or Store API handler validates the request first.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return is_string( $_POST[ $field ] ?? null ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
	}

	public function process_payment( $order_id ): array {
		if ( ! $this->isConfiguredForCheckout() ) {
			wc_add_notice( $this->isBoleto() ? __( 'O boleto Raims está indisponível. Selecione outro meio de pagamento.', 'raims-for-woocommerce' ) : __( 'O Pix Raims está indisponível. Selecione outro meio de pagamento.', 'raims-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			return Payment::withLock(
				(int) $order_id,
				function ( WC_Order $order ): array {
					if ( ! Payment::isAmountSupported( Payment::cents( $order ) ) ) {
						wc_add_notice( $this->isBoleto() ? __( 'O valor do pedido está fora do limite para boleto Raims.', 'raims-for-woocommerce' ) : __( 'O valor do pedido em reais está fora do limite para Pix Raims.', 'raims-for-woocommerce' ), 'error' );
						return array( 'result' => 'failure' );
					}

					$hosted = self::usesHostedCheckout();
					Payment::begin( $order, $this->environment(), $this->checkoutDocument(), self::postedText( 'raims_boleto_number' ), (int) $this->get_option( 'boleto_days', 3 ), $hosted, $hosted ? $this->get_return_url( $order ) : '' );
					$attempt = $order->get_meta( Payment::META_ATTEMPT );
					$redirect = $this->get_return_url( $order );
					if ( ! empty( $attempt['hosted_checkout'] ) ) {
						$redirect = Payment::getView( $order )['checkout_url'] ?? null;
						if ( null === $redirect ) {
							wc_add_notice( __( 'Não foi possível abrir o checkout da Raims. Tente novamente.', 'raims-for-woocommerce' ), 'error' );
							return array( 'result' => 'failure' );
						}
					}
					return array(
						'result'   => 'success',
						'redirect' => $redirect,
					);
				}
			);
		} catch ( InvalidTaxId ) {
			wc_add_notice( __( 'Confira o CPF ou CNPJ informado.', 'raims-for-woocommerce' ), 'error' );
		} catch ( InvalidBoletoNumber ) {
			/* translators: %d: maximum number of characters in the billing street number. */
			wc_add_notice( sprintf( __( 'Informe um número de endereço com até %d caracteres.', 'raims-for-woocommerce' ), Payment::MAX_BOLETO_NUMBER_LENGTH ), 'error' );
		} catch ( InvalidBoletoBilling ) {
			wc_add_notice( __( 'Confira o nome, o e-mail e o endereço completo de cobrança para emitir o boleto.', 'raims-for-woocommerce' ), 'error' );
		} catch ( BoletoAddressMismatch ) {
			wc_add_notice( __( 'O endereço de cobrança difere do cadastro usado no boleto. Confira o endereço ou escolha outro meio de pagamento. Se você mudou de endereço, fale com a loja para atualizar o cadastro.', 'raims-for-woocommerce' ), 'error' );
		} catch ( BoletoQuotaExhausted ) {
			wc_add_notice( self::hasBoletoAlternative()
				? __( 'O boleto está temporariamente indisponível nesta loja. Escolha outra forma de pagamento.', 'raims-for-woocommerce' )
				: self::boletoUnavailableMessage(), 'error' );
		} catch ( IssuanceRejected ) {
			wc_add_notice( __( 'A Raims recusou a emissão. Tente novamente ou escolha outra forma de pagamento.', 'raims-for-woocommerce' ), 'error' );
		} catch ( \RuntimeException | \WC_Data_Exception $error ) {
			Reconciliation::log( 'checkout_failed', (int) $order_id, $error );
			wc_add_notice( $this->isBoleto() ? __( 'Não foi possível iniciar o boleto. Atualize o pedido e tente novamente.', 'raims-for-woocommerce' ) : __( 'Não foi possível iniciar o Pix. Atualize o pedido e tente novamente.', 'raims-for-woocommerce' ), 'error' );
		}

		return array( 'result' => 'failure' );
	}

	public static function preventSwitch( $order ): void {
		if (
			$order instanceof WC_Order
			&& $order->get_id()
			&& is_array( $attempt = $order->get_meta( Payment::META_ATTEMPT ) )
			&& ! Payment::wasRejected( $attempt )
			&& ( $attempt['method'] ?? 1 ) !== Payment::method( $order )
		) {
			throw new WC_Data_Exception(
				'raims_pix_order_locked',
				2 === ( $attempt['method'] ?? 1 ) ? esc_html__( 'Este pedido já tem um boleto associado. Consulte os dados do pagamento no pedido.', 'raims-for-woocommerce' ) : esc_html__( 'Este pedido já tem um Pix associado. Consulte os dados do pagamento no pedido.', 'raims-for-woocommerce' )
			);
		}
	}

	public static function canCancelUnpaid( bool $cancel, WC_Order $order ): bool {
		if ( ! $cancel || ! Payment::method( $order ) ) {
			return $cancel;
		}

		$attempt = $order->get_meta( Payment::META_ATTEMPT );
		if ( ! is_array( $attempt ) ) {
			return $cancel;
		}

		// A WooCommerce timeout does not establish that a submitted payment remained unpaid.
		if ( ! Payment::wasRejected( $attempt ) && ( time() < $attempt['due_date'] || empty( $attempt['charge_id'] ) ) ) {
			return false;
		}

		try {
			return Payment::withLock(
				$order->get_id(),
				static function ( WC_Order $current ): bool {
					$attempt = $current->get_meta( Payment::META_ATTEMPT );
					if ( ! $current->has_status( array( 'pending', 'on-hold', 'failed' ) ) || ! is_array( $attempt ) ) {
						return false;
					}
					if ( Payment::wasRejected( $attempt ) ) {
						return true;
					}
					if ( time() < $attempt['due_date'] || empty( $attempt['charge_id'] ) ) {
						return false;
					}
					Payment::refresh( $current );
					$attempt = $current->get_meta( Payment::META_ATTEMPT );
					if ( 2 === ( $attempt['method'] ?? 1 ) && 'expired' === $attempt['view']['status'] && time() < Reconciliation::deadline( $attempt ) ) {
						return false;
					}
					return ! $current->is_paid() && in_array( $attempt['view']['status'], array( 'expired', 'failed' ), true );
				}
			);
		} catch ( \RuntimeException | \WC_Data_Exception ) {
			return false;
		}
	}
}

final class BoletoGateway extends Gateway {
	protected const ID = Payment::BOLETO_ID;
}
