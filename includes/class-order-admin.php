<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

use WC_Order;

final class OrderAdmin {

	private const REFUND_ACTION = 'raims_wc_request_refund';

	public static function register(): void {
		add_action( 'woocommerce_admin_order_data_after_order_details', array( self::class, 'render' ) );
		add_filter( 'woocommerce_order_actions', array( self::class, 'actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_raims_check_payment', array( self::class, 'check' ) );
		add_action( 'woocommerce_order_action_raims_resend_payment', array( self::class, 'resend' ) );
		add_action( 'woocommerce_order_action_raims_check_refund', array( self::class, 'checkRefund' ) );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'emailLink' ), 10, 4 );
		add_action( 'admin_post_' . self::REFUND_ACTION, array( self::class, 'refund' ) );
	}

	public static function render( WC_Order $order ): void {
		$attempt = $order->get_meta( Payment::META_ATTEMPT );
		if ( ! self::canEdit( $order ) || ! Payment::method( $order ) || ! is_array( $attempt ) ) {
			return;
		}
		$request = $order->get_meta( Refunds::META );
		$result = get_transient( self::resultKey( $order->get_id() ) );
		if ( is_string( $result ) ) {
			delete_transient( self::resultKey( $order->get_id() ) );
		}
		$already_requested = is_array( $request ) && in_array( $request['status'], array( 'pending', 'review' ), true );
		$max = $order->get_remaining_refund_amount();
		$can_request = Payment::GATEWAY_ID === $order->get_payment_method() && $order->is_paid() && $max > 0 && ! $already_requested;
		$external_reviews = Refunds::externalReviewIds( $order );
		$reviews = array();
		foreach ( $external_reviews as $id ) {
			if ( $id !== ( $request['id'] ?? null ) ) {
				$reviews[ $id ] = array( 'id' => $id );
			}
		}
		if ( 'review' === ( $request['status'] ?? null ) && ! empty( $request['id'] ) ) {
			$reviews[ $request['id'] ] = $request;
		}
		$review_ids = array();
		$review_refunds = array();
		foreach ( $reviews as $id => $review ) {
			$candidates = Refunds::reviewCandidates( $order, $review );
			if ( $candidates ) {
				$review_ids[] = $id;
				$review_refunds += $candidates;
			}
		}
		$forms = array();
		if ( $can_request ) {
			$forms[] = 'raims-refund-form';
		}
		if ( $review_refunds ) {
			$forms[] = 'raims-refund-link-form';
		}
		if ( $forms ) {
			$order_id = $order->get_id();
			// Submit separately from the order editor, which posts its own action and order fields.
			add_action( 'admin_footer', static function () use ( $order_id, $forms ): void {
				$url = add_query_arg( array( 'action' => self::REFUND_ACTION, 'order_id' => $order_id ), admin_url( 'admin-post.php' ) );
				foreach ( $forms as $form ) {
					echo '<form id="' . esc_attr( $form ) . '" method="post" action="' . esc_url( $url ) . '">';
					echo '<input type="hidden" name="raims_refund_nonce" value="' . esc_attr( wp_create_nonce( self::REFUND_ACTION . '_' . $order_id ) ) . '">';
					echo '</form>';
				}
			} );
		}
		?>
		<div style="clear: both; padding-top: 1em;">
			<h3><?php esc_html_e( 'Pagamento Raims', 'raims-for-woocommerce' ); ?></h3>
			<p><?php esc_html_e( 'Cobrança', 'raims-for-woocommerce' ); ?> <code><?php echo esc_html( $attempt['charge_id'] ?? '' ); ?></code></p>
			<p><?php esc_html_e( 'Ambiente', 'raims-for-woocommerce' ); ?> <strong><?php echo esc_html( 'sandbox' === $attempt['environment'] ? __( 'Sandbox', 'raims-for-woocommerce' ) : __( 'Produção', 'raims-for-woocommerce' ) ); ?></strong></p>
			<?php if ( $order->has_status( 'cancelled' ) && $order->get_meta( Payment::META_LATE_PAYMENT ) ) : ?>
				<p><strong><?php esc_html_e( 'Pagamento confirmado após cancelamento. Revise a cobrança na Raims.', 'raims-for-woocommerce' ); ?></strong></p>
			<?php elseif ( 'issuance_review' === $attempt['view']['status'] ) : ?>
				<p><strong><?php esc_html_e( 'Emissão em revisão. Consulte a referência na Raims antes de cobrar novamente.', 'raims-for-woocommerce' ); ?></strong> <code><?php echo esc_html( $attempt['reference'] ); ?></code></p>
			<?php endif; ?>
			<?php if ( Payment::isFinancialReview( $order ) || $external_reviews ) : ?>
				<p><strong><?php esc_html_e( 'Pagamento ou devolução em revisão. Confira a cobrança e as notas deste pedido.', 'raims-for-woocommerce' ); ?></strong></p>
			<?php endif; ?>
			<?php if ( is_array( $request ) ) : ?>
				<p><?php echo esc_html( self::refundMessage( $request['status'] ) ); ?> <code><?php echo esc_html( $request['id'] ); ?></code></p>
			<?php endif; ?>
			<?php if ( is_string( $result ) ) : ?>
				<p role="status"><strong><?php echo esc_html( self::refundMessage( $result ) ); ?></strong></p>
			<?php endif; ?>
			<?php if ( $can_request ) : ?>
				<p><label for="raims_refund_amount"><?php esc_html_e( 'Valor do estorno Raims em reais', 'raims-for-woocommerce' ); ?></label><br>
				<input form="raims-refund-form" name="raims_refund_amount" id="raims_refund_amount" type="number" min="0.01" step="0.01" max="<?php echo esc_attr( wc_format_decimal( $max, 2 ) ); ?>" required></p>
				<p><label for="raims_refund_reason"><?php esc_html_e( 'Motivo do estorno', 'raims-for-woocommerce' ); ?></label><br>
				<input form="raims-refund-form" name="raims_refund_reason" id="raims_refund_reason" type="text" maxlength="120"></p>
				<p><?php esc_html_e( 'O WooCommerce registra o valor quando a Raims confirmar. O estoque pode ser ajustado separadamente.', 'raims-for-woocommerce' ); ?></p>
				<p><button class="button" type="submit" form="raims-refund-form"><?php esc_html_e( 'Solicitar estorno Raims', 'raims-for-woocommerce' ); ?></button></p>
			<?php endif; ?>
			<?php if ( $review_refunds ) : ?>
				<?php if ( 1 === count( $review_ids ) ) : ?>
					<p><?php esc_html_e( 'Estorno em revisão', 'raims-for-woocommerce' ); ?> <code><?php echo esc_html( $review_ids[0] ); ?></code></p>
					<input form="raims-refund-link-form" name="raims_provider_refund" type="hidden" value="<?php echo esc_attr( $review_ids[0] ); ?>">
				<?php else : ?>
					<p><label for="raims_provider_refund"><?php esc_html_e( 'Estorno em revisão', 'raims-for-woocommerce' ); ?></label><br>
					<select form="raims-refund-link-form" name="raims_provider_refund" id="raims_provider_refund" required>
						<option value=""><?php esc_html_e( 'Selecione o estorno', 'raims-for-woocommerce' ); ?></option>
						<?php foreach ( $review_ids as $id ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $id ); ?></option>
						<?php endforeach; ?>
					</select></p>
				<?php endif; ?>
				<p><label for="raims_local_refund"><?php esc_html_e( 'Reembolso registrado no WooCommerce', 'raims-for-woocommerce' ); ?></label><br>
				<select form="raims-refund-link-form" name="raims_local_refund" id="raims_local_refund" required>
					<option value=""><?php esc_html_e( 'Selecione o lançamento correspondente', 'raims-for-woocommerce' ); ?></option>
					<?php foreach ( $review_refunds as $local ) : ?>
						<?php
						/* translators: 1: local WooCommerce refund ID, 2: refund amount in reais, 3: date. */
						$label = sprintf( __( '#%1$d · R$ %2$s · %3$s', 'raims-for-woocommerce' ), $local->get_id(), wc_format_localized_price( $local->get_amount() ), wc_format_datetime( $local->get_date_created() ) );
						?>
						<option value="<?php echo esc_attr( (string) $local->get_id() ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></p>
				<p><?php esc_html_e( 'Confira se o lançamento corresponde ao estorno confirmado pela Raims. O vínculo usa o reembolso que já consta no pedido.', 'raims-for-woocommerce' ); ?></p>
				<p><button class="button" type="submit" form="raims-refund-link-form" name="raims_refund_command" value="link"><?php esc_html_e( 'Vincular reembolso existente', 'raims-for-woocommerce' ); ?></button></p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function actions( array $actions, $order = null ): array {
		if ( $order instanceof WC_Order && self::canEdit( $order ) && Payment::method( $order ) && is_array( $order->get_meta( Payment::META_ATTEMPT ) ) ) {
			$actions['raims_check_payment'] = __( 'Consultar pagamento Raims', 'raims-for-woocommerce' );
			$view = Payment::getView( $order );
			if ( in_array( $view['status'], array( 'pending', 'ready' ), true ) ) {
				$actions['raims_resend_payment'] = __( 'Reenviar instruções de pagamento Raims', 'raims-for-woocommerce' );
			}
			$request = $order->get_meta( Refunds::META );
			if ( is_array( $request ) && in_array( $request['status'], array( 'pending', 'review' ), true ) ) {
				$actions['raims_check_refund'] = __( 'Consultar estorno Raims', 'raims-for-woocommerce' );
			}
		}
		return $actions;
	}

	public static function check( WC_Order $order ): void {
		if ( ! self::canEdit( $order ) || ! Payment::method( $order ) ) {
			return;
		}
		try {
			Reconciliation::check( $order->get_id() );
			$current = wc_get_order( $order->get_id() );
			if ( $current && $current->has_status( 'cancelled' ) && $current->get_meta( Payment::META_LATE_PAYMENT ) ) {
				return;
			}
			$order->add_order_note( $current && $current->is_paid()
				? __( 'Consulta Raims concluída. Pagamento confirmado.', 'raims-for-woocommerce' )
				: __( 'Consulta Raims concluída. O pedido ainda não tem pagamento confirmado.', 'raims-for-woocommerce' ) );
		} catch ( \RuntimeException | \WC_Data_Exception $error ) {
			Reconciliation::log( 'manual_payment_check', $order->get_id(), $error );
			$order->add_order_note( __( 'A consulta do pagamento na Raims falhou. Confira os logs do WooCommerce.', 'raims-for-woocommerce' ) );
		}
	}

	public static function resend( WC_Order $order ): void {
		if ( ! self::canEdit( $order ) || ! Payment::method( $order ) || ! is_email( $order->get_billing_email() )
			|| ! in_array( Payment::getView( $order )['status'], array( 'pending', 'ready' ), true ) ) {
			return;
		}
		$email = WC()->mailer()->get_emails()['WC_Email_Customer_Invoice'] ?? null;
		if ( $email ) {
			$email->trigger( $order->get_id(), $order );
			$order->add_order_note( __( 'Solicitado o reenvio do e-mail com as instruções de pagamento Raims.', 'raims-for-woocommerce' ) );
		}
	}

	public static function emailLink( WC_Order $order, bool $sent_to_admin, bool $plain_text, $email ): void {
		if ( $sent_to_admin || 'customer_invoice' !== ( $email->id ?? '' ) || ! Payment::method( $order )
			|| ! in_array( Payment::getView( $order )['status'], array( 'pending', 'ready' ), true ) ) {
			return;
		}
		$url = $order->get_checkout_order_received_url();
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Ver instruções de pagamento Raims', 'raims-for-woocommerce' ) . "\n" . esc_url_raw( $url ) . "\n";
		} else {
			printf( '<p><a href="%s">%s</a></p>', esc_url( $url ), esc_html__( 'Ver instruções de pagamento Raims', 'raims-for-woocommerce' ) );
		}
	}

	public static function checkRefund( WC_Order $order ): void {
		if ( self::canEdit( $order ) && Payment::method( $order ) ) {
			Refunds::run( $order->get_id(), 0 );
		}
	}

	public static function refund(): void {
		$order_id = absint( $_GET['order_id'] ?? 0 );
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! self::canEdit( $order ) || ! Payment::method( $order ) ) {
			wp_die( esc_html__( 'Você não pode solicitar este estorno.', 'raims-for-woocommerce' ), '', 403 );
		}
		check_admin_referer( self::REFUND_ACTION . '_' . $order_id, 'raims_refund_nonce' );
		try {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact command dispatch. Every other value follows the original request path.
			if ( is_string( $_POST['raims_refund_command'] ?? null ) && 'link' === wp_unslash( $_POST['raims_refund_command'] ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by the exact identifier format below.
				$provider_id = is_string( $_POST['raims_provider_refund'] ?? null ) ? wp_unslash( $_POST['raims_provider_refund'] ) : '';
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as decimal digits below.
				$local_id = is_string( $_POST['raims_local_refund'] ?? null ) ? wp_unslash( $_POST['raims_local_refund'] ) : '';
				$result = preg_match( '/\A[A-Za-z0-9_]{1,100}\z/', $provider_id ) && ctype_digit( $local_id )
					? Refunds::linkReviewed( $order_id, $provider_id, (int) $local_id ) : 'link_invalid';
			} else {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The amount must match the original submitted decimal format.
				$amount = is_string( $_POST['raims_refund_amount'] ?? null ) ? wp_unslash( $_POST['raims_refund_amount'] ) : '';
				$reason = is_string( $_POST['raims_refund_reason'] ?? null ) ? wp_html_excerpt( sanitize_text_field( wp_unslash( $_POST['raims_refund_reason'] ) ), 120 ) : '';
				$result = preg_match( '/\A[0-9]{1,10}(?:[.,][0-9]{1,2})?\z/', $amount )
					? Refunds::request( $order_id, Payment::decimalCents( str_replace( ',', '.', $amount ) ), $reason ) : 'invalid';
			}
		} catch ( \RuntimeException | \WC_Data_Exception $error ) {
			Reconciliation::log( 'refund_request_error', $order_id, $error );
			$result = 'error';
		}
		set_transient( self::resultKey( $order_id ), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	private static function canEdit( WC_Order $order ): bool {
		return current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_shop_order', $order->get_id() );
	}

	private static function resultKey( int $id ): string {
		return 'raims_wc_refund_' . get_current_user_id() . '_' . $id;
	}

	private static function refundMessage( string $status ): string {
		return match ( $status ) {
			'completed' => __( 'Estorno confirmado pela Raims.', 'raims-for-woocommerce' ),
			'linked' => __( 'Reembolso vinculado ao estorno confirmado pela Raims.', 'raims-for-woocommerce' ),
			'link_invalid' => __( 'O lançamento selecionado não corresponde ao estorno em revisão deste pedido.', 'raims-for-woocommerce' ),
			'link_unconfirmed' => __( 'A Raims ainda não confirmou um estorno com os dados deste lançamento.', 'raims-for-woocommerce' ),
			'pending', 'existing' => __( 'Estorno aguardando confirmação da Raims.', 'raims-for-woocommerce' ),
			'failed' => __( 'A Raims informou que o estorno falhou.', 'raims-for-woocommerce' ),
			'permission_denied' => __( 'A chave da API precisa da permissão Criar estornos na Raims. Depois de corrigir a permissão, solicite o estorno novamente.', 'raims-for-woocommerce' ),
			'access_denied' => __( 'A Raims recusou o acesso ao solicitar o estorno. Confira a chave e suas restrições na Raims antes de tentar novamente.', 'raims-for-woocommerce' ),
			'amount_changed' => __( 'O valor excede o saldo reembolsável na Raims. Confira o saldo atualizado e solicite o estorno com um valor menor.', 'raims-for-woocommerce' ),
			'no_refundable_balance' => __( 'A cobrança está sem valor disponível para estorno. Confira as devoluções no painel da Raims.', 'raims-for-woocommerce' ),
			'charge_ineligible' => __( 'A Raims recusou o estorno. Confira o estado e o meio de pagamento da cobrança no painel da Raims.', 'raims-for-woocommerce' ),
			'insufficient_balance' => __( 'A conta Raims tem saldo disponível insuficiente. Após recompor o saldo, solicite o estorno novamente.', 'raims-for-woocommerce' ),
			'review' => __( 'Confira a situação do estorno no painel da Raims.', 'raims-for-woocommerce' ),
			'ineligible' => __( 'A Raims não permite estornar esse valor.', 'raims-for-woocommerce' ),
			'invalid' => __( 'Informe um valor dentro do saldo reembolsável do pedido.', 'raims-for-woocommerce' ),
			default => __( 'Não foi possível processar o estorno. Consulte o status e os logs do WooCommerce.', 'raims-for-woocommerce' ),
		};
	}
}
