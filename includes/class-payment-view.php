<?php

namespace Raims\WooCommerce;

use WC_Order;

defined( 'ABSPATH' ) || exit;

final class PaymentView {
	private static array $rendered = array();

	public static function register(): void {
		add_action( 'woocommerce_thankyou_raims_pix', array( self::class, 'render_thank_you' ) );
		add_action( 'woocommerce_thankyou_raims_boleto', array( self::class, 'render_thank_you' ) );
		add_action( 'woocommerce_order_details_before_order_table', array( self::class, 'render' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'render' ) );
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				if ( is_order_received_page() || is_wc_endpoint_url( 'view-order' ) ) {
					self::enqueue_styles();
				}
			}
		);
	}

	private static function enqueue_styles(): void {
		$plugin_file = dirname( __DIR__ ) . '/raims-woocommerce.php';
		$style       = 'assets/css/payment.css';
		wp_enqueue_style(
			'raims-wc-payment',
			plugins_url( $style, $plugin_file ),
			array(),
			(string) filemtime( dirname( $plugin_file ) . '/' . $style )
		);
	}

	public static function render_thank_you( $order_id ): void {
		self::render( wc_get_order( $order_id ) );
	}

	public static function render( $order ): void {
		if ( ! ( $order instanceof WC_Order ) || ! Payment::method( $order )
			|| ! self::can_view_order( $order ) || isset( self::$rendered[ $order->get_id() ] ) ) {
			return;
		}

		self::$rendered[ $order->get_id() ] = true;
		self::enqueue_styles();

		$view = Payment::getView( $order );
		$uses_raims_style = Gateway::usesRaimsAppearance();
		$appearance = $uses_raims_style ? 'raims' : 'theme';
		$copy_class = 'raims-wc-payment__copy-button' . ( $uses_raims_style ? '' : ' wp-element-button button' );
		$attempt = $order->get_meta( Payment::META_ATTEMPT );
		$is_hosted = ! empty( $attempt['hosted_checkout'] );
		$is_sandbox = is_array( $attempt ) && 'sandbox' === ( $attempt['environment'] ?? null );
		$is_boleto = 2 === Payment::method( $order );
		$title = $is_boleto ? __( 'Boleto Raims', 'raims-for-woocommerce' ) : __( 'Pix Raims', 'raims-for-woocommerce' );
		$ready_title = $is_boleto ? __( 'Pague com boleto', 'raims-for-woocommerce' ) : __( 'Pague com Pix', 'raims-for-woocommerce' );
		$expiry_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$messages = array(
			'title'                 => $title,
			'ready_title'           => $ready_title,
			'expiry_format'         => $expiry_format,
			'pending'               => __( 'Estamos gerando o Pix.', 'raims-for-woocommerce' ),
			'ready'                 => __( 'Escaneie o QR Code ou use o Pix Copia e Cola no aplicativo do seu banco.', 'raims-for-woocommerce' ),
			'awaiting_confirmation' => __( 'Estamos confirmando o pagamento deste pedido.', 'raims-for-woocommerce' ),
			'issuance_review'       => __( 'A emissão está em revisão. Fale com a loja antes de tentar pagar novamente.', 'raims-for-woocommerce' ),
			'financial_review'      => __( 'O pagamento está em revisão pela loja. Fale com a loja para acompanhar.', 'raims-for-woocommerce' ),
			'paid'                  => __( 'Pagamento confirmado.', 'raims-for-woocommerce' ),
			'refunded'              => __( 'Pedido reembolsado.', 'raims-for-woocommerce' ),
			'failed'                => __( 'Não foi possível concluir o pagamento deste pedido.', 'raims-for-woocommerce' ),
			'quota_exhausted'        => Gateway::boletoUnavailableMessage(),
			'expired'               => __( 'O prazo para pagar este Pix terminou.', 'raims-for-woocommerce' ),
			'unauthorized'          => __( 'Abra os detalhes do pedido novamente para consultar o pagamento.', 'raims-for-woocommerce' ),
			'copied'                => __( 'Código Pix copiado.', 'raims-for-woocommerce' ),
			'copy_fallback'         => __( 'Código selecionado. Use a opção de copiar do seu dispositivo.', 'raims-for-woocommerce' ),
		);
		if ( $is_boleto ) {
			$messages['pending'] = __( 'Estamos emitindo o boleto.', 'raims-for-woocommerce' );
			$messages['ready'] = __( 'Copie a linha digitável para pagar o boleto no aplicativo do seu banco.', 'raims-for-woocommerce' );
			$messages['expired'] = __( 'O prazo para pagar este boleto terminou.', 'raims-for-woocommerce' );
			$messages['copied'] = __( 'Linha digitável copiada.', 'raims-for-woocommerce' );
		}
		if ( $is_hosted ) {
			$ready_title = $title;
			$messages['ready_title'] = $title;
			$messages['ready'] = __( 'O pedido aguarda pagamento no checkout da Raims.', 'raims-for-woocommerce' );
		}
		$status = $view['status'] ?? 'pending';
		$can_choose_another_method = $is_boleto && in_array( $status, array( 'pending', 'quota_exhausted' ), true ) && Gateway::hasBoletoAlternative();
		$ready  = 'ready' === $status;
		$copy   = $ready ? (string) ( $view['copy_paste'] ?? '' ) : '';
		$image  = $ready ? self::image_url( $view['qr_code_base64'] ?? '' ) : '';
		$expiry = $ready ? (int) ( $view['expires_at'] ?? 0 ) : 0;
		$title_id = 'raims-wc-payment-title-' . $order->get_id();
		$code_id  = 'raims-wc-payment-code-' . $order->get_id();
		$reconcile_until = is_int( $attempt['due_date'] ?? null ) ? Reconciliation::deadline( $attempt ) : 0;

		wp_enqueue_script(
			'raims-wc-payment',
			plugins_url( 'assets/js/payment.js', dirname( __DIR__ ) . '/raims-woocommerce.php' ),
			array( 'wp-date' ),
			(string) filemtime( dirname( __DIR__ ) . '/assets/js/payment.js' ),
			true
		);
		wp_localize_script( 'raims-wc-payment', 'raimsWcPayment', $messages );
		?>
		<section class="raims-wc-payment raims-wc-payment--<?php echo esc_attr( $appearance ); ?>"
			aria-labelledby="<?php echo esc_attr( $title_id ); ?>"
			data-endpoint="<?php echo esc_url( rest_url( 'raims-woocommerce/v1/orders/' . $order->get_id() . '/payment' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
			data-order-key="<?php echo esc_attr( $order->get_customer_id() ? '' : $order->get_order_key() ); ?>"
			data-reconcile-until="<?php echo esc_attr( $reconcile_until ); ?>"
			data-status="<?php echo esc_attr( $status ); ?>">
			<h2 id="<?php echo esc_attr( $title_id ); ?>" data-raims-title><?php echo esc_html( $ready ? $ready_title : $title ); ?></h2>
			<p role="status" data-raims-message><?php echo esc_html( $messages[ $status ] ?? $messages['pending'] ); ?></p>
			<?php if ( $can_choose_another_method ) : ?>
				<p data-raims-retry<?php echo 'quota_exhausted' === $status ? '' : ' hidden'; ?>>
					<a href="<?php echo esc_url( $order->get_checkout_payment_url() ); ?>"><?php esc_html_e( 'Escolher outra forma de pagamento', 'raims-for-woocommerce' ); ?></a>
				</p>
			<?php endif; ?>
			<?php if ( $is_sandbox ) : ?>
				<p class="raims-wc-payment__test-note"><?php esc_html_e( 'Modo de teste. Nenhum valor será movimentado.', 'raims-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<div data-raims-details<?php echo $ready ? '' : ' hidden'; ?>>
				<dl class="raims-wc-payment__facts">
					<div>
						<dt><?php esc_html_e( 'Valor a pagar', 'raims-for-woocommerce' ); ?></dt>
						<dd class="raims-wc-payment__amount"><?php echo wp_kses_post( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ); ?></dd>
					</div>
					<div data-raims-expiry<?php echo $expiry ? '' : ' hidden'; ?>>
						<dt><?php esc_html_e( 'Pague até', 'raims-for-woocommerce' ); ?></dt>
						<dd>
							<time<?php if ( $expiry ) : ?> datetime="<?php echo esc_attr( gmdate( DATE_ATOM, $expiry ) ); ?>"<?php endif; ?>><?php
								if ( $expiry ) {
									echo esc_html( wp_date( $expiry_format, $expiry ) );
								}
							?></time>
						</dd>
					</div>
				</dl>
				<div class="raims-wc-payment__options">
					<p data-raims-image<?php echo '' !== $image ? '' : ' hidden'; ?>>
						<img width="192" height="192" alt="<?php esc_attr_e( 'QR Code Pix deste pedido', 'raims-for-woocommerce' ); ?>"
							<?php if ( '' !== $image ) : ?>src="<?php echo esc_attr( $image ); ?>"<?php endif; ?> />
					</p>
					<div data-raims-copy<?php echo '' !== $copy ? '' : ' hidden'; ?>>
						<button type="button" class="<?php echo esc_attr( $copy_class ); ?>" hidden>
							<span class="raims-wc-payment__copy-labels">
								<span class="raims-wc-payment__copy-label"><?php echo esc_html( $is_boleto ? __( 'Copiar linha digitável', 'raims-for-woocommerce' ) : __( 'Copiar código Pix', 'raims-for-woocommerce' ) ); ?></span>
								<span class="raims-wc-payment__copied-label"><?php esc_html_e( 'Copiado', 'raims-for-woocommerce' ); ?></span>
							</span>
						</button>
						<p role="status" data-raims-copy-feedback></p>
						<details data-raims-code>
							<summary><?php echo esc_html( $is_boleto ? __( 'Ver linha digitável', 'raims-for-woocommerce' ) : __( 'Ver código Pix', 'raims-for-woocommerce' ) ); ?></summary>
							<p role="status" data-raims-copy-manual></p>
							<label class="screen-reader-text" for="<?php echo esc_attr( $code_id ); ?>"><?php echo esc_html( $is_boleto ? __( 'Linha digitável', 'raims-for-woocommerce' ) : __( 'Pix Copia e Cola', 'raims-for-woocommerce' ) ); ?></label>
							<textarea id="<?php echo esc_attr( $code_id ); ?>" rows="3" readonly spellcheck="false"><?php echo esc_textarea( $copy ); ?></textarea>
						</details>
					</div>
				</div>
			</div>
		</section>
		<?php
	}

	private static function can_view_order( WC_Order $order ): bool {
		$customer_id = $order->get_customer_id();
		if ( $customer_id ) {
			return get_current_user_id() === $customer_id;
		}

		// WooCommerce reaches the order-received hook after checking guest access.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve the exact order key for the authorization comparison.
		$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? wp_unslash( $_GET['key'] ) : '';
		return is_wc_endpoint_url( 'order-received' ) && '' !== $key && hash_equals( $order->get_order_key(), $key );
	}

	private static function image_url( $image ): string {
		if ( ! is_string( $image ) || strlen( $image ) > 500000 ) {
			return '';
		}

		$bytes = base64_decode( $image, true );
		return is_string( $bytes ) && str_starts_with( $bytes, "\x89PNG\r\n\x1a\n" ) ? 'data:image/png;base64,' . $image : '';
	}
}
