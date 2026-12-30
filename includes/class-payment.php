<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

use RuntimeException;
use WC_Order;

final class Payment {
	public const GATEWAY_ID   = 'raims_pix';
	public const BOLETO_ID    = 'raims_boleto';
	public const META_ATTEMPT = '_raims_pix_attempt';
	public const META_LATE_PAYMENT = '_raims_wc_payment_after_cancellation';
	public const MAX_BOLETO_NUMBER_LENGTH = 10;
	private const BOLETO_NUMBER_SEPARATOR = '(?:,\s*(?:n\.?[º°]\s*)?|\s+n\.?[º°]\s*)';
	public const BOLETO_NUMBER_SUFFIX_PATTERN = self::BOLETO_NUMBER_SEPARATOR . '([0-9]+[a-z]?(?:[-/][a-z0-9]+)?|s/n)';

	private const OPEN_STATUSES = array( 0, 1, 2, 3 );
	private const PAID          = 4;
	private const EXPIRED       = 8;
	private const FAILED        = 9;
	private const BOLETO_QUOTA_ERROR = 'BOLETO_MONTHLY_LIMIT_REACHED';
	private const MIN_CENTS     = 100;
	private const MAX_CENTS     = 999999999999;

	public static function withLock( int $order_id, callable $callback ): mixed {
		global $wpdb;
		// A site-scoped database lock protects charge creation and order transitions across PHP workers.
		$lock = hash( 'sha256', DB_NAME . '|' . $wpdb->prefix . '|raims-pix|' . $order_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock belongs to the current database connection.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) ) {
			throw new RuntimeException( 'Order lock unavailable.' );
		}

		try {
			try {
				$order = new WC_Order( $order_id );
			} catch ( \Exception $error ) {
				throw new RuntimeException( 'Order could not be loaded.', 0, $error );
			}
			if ( $order_id !== $order->get_id() ) {
				throw new RuntimeException( 'Order could not be loaded.' );
			}
			$order->read_meta_data( true );
			return $callback( $order );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the lock on the same database connection.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function cents( WC_Order $order ): int {
		return 'BRL' === $order->get_currency() ? self::decimalCents( $order->get_total() ) : 0;
	}

	public static function decimalCents( mixed $amount ): int {
		$decimal = wc_format_decimal( $amount, 2 );
		if ( ! preg_match( '/\A([0-9]{1,10})\.([0-9]{2})\z/', $decimal, $parts ) ) {
			return 0;
		}

		return (int) $parts[1] * 100 + (int) $parts[2];
	}

	public static function method( WC_Order $order ): int {
		return match ( $order->get_payment_method() ) {
			self::GATEWAY_ID => 1,
			self::BOLETO_ID  => 2,
			default          => 0,
		};
	}

	public static function isAmountSupported( int $cents ): bool {
		return $cents >= self::MIN_CENTS && $cents <= self::MAX_CENTS;
	}

	public static function wasRejected( array $attempt ): bool {
		return self::quotaRejected( $attempt ) || ( empty( $attempt['charge_id'] ) && 'rejected' === ( $attempt['view']['status'] ?? null ) );
	}

	private static function quotaRejected( array $attempt ): bool {
		return 'quota_exhausted' === ( $attempt['view']['status'] ?? null );
	}

	private static function verifyIssuance( array $attempt ): void {
		if ( self::quotaRejected( $attempt ) ) {
			throw new BoletoQuotaExhausted();
		}
		if ( self::wasRejected( $attempt ) ) {
			throw new IssuanceRejected();
		}
	}

	public static function begin( WC_Order $order, string $environment, #[\SensitiveParameter] string $document, string $number = '', int $boleto_days = 3, bool $hosted_checkout = false, string $return_url = '' ): void {
		$cents = self::cents( $order );
		$method = self::method( $order );
		if ( ! $method || ! $order->has_status( array( 'pending', 'failed', 'on-hold' ) ) || ! self::isAmountSupported( $cents ) ) {
			throw new RuntimeException( 'Order is not eligible for Raims payment.' );
		}

		$attempt = $order->get_meta( self::META_ATTEMPT );
		if ( is_array( $attempt ) && ! self::wasRejected( $attempt ) ) {
			self::refresh( $order, $attempt );
			self::verifyIssuance( $order->get_meta( self::META_ATTEMPT ) );
			return;
		}
		if ( 2 === $method && 0 === ( Api::boletoLimits( $environment )['remaining'] ?? null ) ) {
			throw new BoletoQuotaExhausted();
		}

		$tax_id = TaxId::normalize( $document );
		if ( null === $tax_id ) {
			throw new InvalidTaxId();
		}

		$billing   = 2 === $method ? self::boletoBilling( $order, $number ) : array();
		$api       = new Api( $environment );
		$context   = $api->context();
		$reference = 'wc-' . $order->get_id() . '-' . str_replace( '-', '', wp_generate_uuid4() );
		$customer  = $api->findCustomer( $tax_id );
		if ( null === $customer ) {
			// Reuse the customer's identity across order retries without exposing the document in headers.
			$customer_key = 'wc-customer-' . hash_hmac( 'sha256', $context['company_id'] . '|' . $tax_id . ( $billing ? '|boleto' : '' ), wp_salt( 'auth' ) );
			$customer = $api->createCustomer( array( 'tax_id' => $tax_id ) + $billing, $customer_key );
		} elseif ( $billing && is_string( $customer['id'] ?? null ) ) {
			self::assertBoletoAddress( $customer, $billing );
			$missing = array_filter( $billing, static function ( string $field ) use ( $customer ): bool {
				$provider_field = array( 'full_name' => 'name', 'uf' => 'state' )[ $field ] ?? $field;
				return empty( $customer[ $provider_field ] );
			}, ARRAY_FILTER_USE_KEY );
			if ( $missing ) {
				$customer = $api->updateCustomer( $customer['id'], $missing );
				self::assertBoletoAddress( $customer, $billing );
			}
		}
		if ( ! is_string( $customer['id'] ?? null ) || ! preg_match( '/\A[A-Za-z0-9_]{1,120}\z/', $customer['id'] ) ) {
			throw new RuntimeException( 'Invalid customer identity.' );
		}

		$now     = time();
		$hold    = (int) get_option( 'woocommerce_hold_stock_minutes', 60 );
		$term    = $hold > 0 ? min( DAY_IN_SECONDS, max( 7, $hold - 1 ) * MINUTE_IN_SECONDS ) : DAY_IN_SECONDS;
		if ( 2 === $method ) {
			$term = max( 1, min( 30, $boleto_days ) ) * DAY_IN_SECONDS;
		}
		$attempt = array(
			'reference'    => $reference,
			'environment'  => $context['environment'],
			'company_id'   => $context['company_id'],
			'customer_id'  => $customer['id'],
			'amount_cents' => $cents,
			'method'       => $method,
			'charge_id'    => null,
			'due_date'     => $now + $term,
			'issue_until'  => $now + min( $term, DAY_IN_SECONDS ) - 5 * MINUTE_IN_SECONDS,
			'next_check'   => 0,
			'view'         => array( 'status' => 'pending' ),
		);
		if ( $hosted_checkout ) {
			$attempt['hosted_checkout'] = true;
			$attempt['return_url']      = self::hostedReturnUrl( $return_url );
		}

		// Persist the exact request identity and inputs before an ambiguous network response is possible.
		self::save( $order, $attempt );
		Reconciliation::schedule( $order->get_id() );
		self::issue( $order, $api, $attempt );
		self::verifyIssuance( $order->get_meta( self::META_ATTEMPT ) );
	}

	private static function boletoBilling( WC_Order $order, string $number ): array {
		$street = $order->get_billing_address_1();
		$number = trim( $number );
		if ( '' === $number && preg_match( '~' . self::BOLETO_NUMBER_SUFFIX_PATTERN . '\z~iu', trim( $street ), $parts ) ) {
			$number = $parts[1];
		}
		// The API and the checkout inputs measure the limit in UTF-16 code units.
		$number_for_length = preg_replace( '/[\x{10000}-\x{10FFFF}]/u', '00', $number );
		$length = preg_match_all( '/./us', $number_for_length ?? '' );
		if ( ! $length || $length > self::MAX_BOLETO_NUMBER_LENGTH ) {
			throw new InvalidBoletoNumber();
		}
		$billing = array(
			'full_name'     => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'email'         => $order->get_billing_email(),
			'zip_code'      => preg_replace( '/\D/', '', $order->get_billing_postcode() ),
			'street'        => self::boletoStreet( $street, $number ),
			'street_number' => $number,
			'city'          => $order->get_billing_city(),
			'uf'            => $order->get_billing_state(),
		);
		if ( 'BR' !== $order->get_billing_country() || ! is_email( $billing['email'] ) || 8 !== strlen( $billing['zip_code'] ) || in_array( '', $billing, true ) ) {
			throw new InvalidBoletoBilling();
		}
		$complement = trim( $order->get_billing_address_2() );
		if ( '' !== $complement ) {
			$billing['complement'] = $complement;
		}
		return $billing;
	}

	private static function boletoStreet( string $street, string $number ): string {
		$street = trim( $street );
		$number = trim( $number );
		if ( '' === $number ) {
			return $street;
		}

		// A number without an explicit separator may be part of the street name.
		$suffix = '/' . self::BOLETO_NUMBER_SEPARATOR . preg_quote( $number, '/' ) . '\z/iu';
		return rtrim( preg_replace( $suffix, '', $street ) ?? $street );
	}

	private static function normalizeAddressPart( string $value ): string {
		return strtolower( remove_accents( trim( preg_replace( '/\s+/', ' ', $value ) ) ) );
	}

	private static function complementWithoutNeighborhood( string $complement, string $neighborhood ): string {
		$separator = strrpos( $complement, ',' );
		if ( '' !== $neighborhood && false !== $separator && $neighborhood === trim( substr( $complement, $separator + 1 ) ) ) {
			return rtrim( substr( $complement, 0, $separator ) );
		}
		return $complement;
	}

	private static function assertBoletoAddress( array $customer, array $billing ): void {
		foreach ( array( 'zip_code' => 'zip_code', 'street' => 'street', 'street_number' => 'street_number', 'city' => 'city', 'uf' => 'state', 'complement' => 'complement' ) as $field => $provider_field ) {
			$saved = (string) ( $customer[ $provider_field ] ?? '' );
			$current = (string) ( $billing[ $field ] ?? '' );
			if ( 'zip_code' === $field ) {
				$saved = preg_replace( '/\D/', '', $saved );
				$current = preg_replace( '/\D/', '', $current );
			} elseif ( 'street' === $field ) {
				$saved = self::boletoStreet( $saved, (string) ( $customer['street_number'] ?? '' ) );
			}
			$saved   = self::normalizeAddressPart( $saved );
			$current = self::normalizeAddressPart( $current );
			if ( '' === $saved || $saved === $current ) {
				continue;
			}
			if ( 'complement' === $field ) {
				$neighborhood = self::normalizeAddressPart( (string) ( $customer['neigh'] ?? '' ) );
				if ( '' === $current || self::complementWithoutNeighborhood( $saved, $neighborhood ) === self::complementWithoutNeighborhood( $current, $neighborhood ) ) {
					continue;
				}
			}
			throw new BoletoAddressMismatch();
		}
	}

	public static function refresh( WC_Order $order, ?array $attempt = null, bool $verify_receipt = false ): void {
		$attempt ??= $order->get_meta( self::META_ATTEMPT );
		$payable = $order->has_status( array( 'pending', 'on-hold', 'failed' ) );
		if ( ! is_array( $attempt ) || self::wasRejected( $attempt ) || $order->is_paid()
			|| ( ! $payable && ! ( $verify_receipt && $order->has_status( 'cancelled' ) ) ) || time() < $attempt['next_check'] ) {
			return;
		}

		if ( empty( $attempt['charge_id'] ) ) {
			if ( $payable && 'issuance_review' !== $attempt['view']['status']
				&& ( 'pending' !== $attempt['view']['status'] || time() >= self::issuanceDeadline( $attempt ) ) ) {
				$attempt = self::markIssuanceForReview( $order, $attempt );
			}
			$api = null;
			if ( ! empty( $attempt['next_check'] ) ) {
				$api = new Api( $attempt['environment'] );
				self::assertContext( $order, $api, $attempt );
				$attempt['next_check'] = time() + 15;
				self::save( $order, $attempt );
				$charge_id = $api->findChargeIdByReference( $attempt['reference'] );
				if ( null !== $charge_id ) {
					self::reconcile( $order, $api, false, $verify_receipt, $charge_id );
					return;
				}
			}
			if ( $payable && 'pending' === $attempt['view']['status'] ) {
				self::issue( $order, $api ?? new Api( $attempt['environment'] ), $attempt );
			}
			return;
		}

		if ( ! in_array( $attempt['view']['status'], array( 'expired', 'failed' ), true ) ) {
			self::reconcile( $order, new Api( $attempt['environment'] ), false, $verify_receipt );
		}
	}

	public static function reconcile( WC_Order $order, Api $api, bool $verified_paid = false, bool $verify_receipt = false, ?string $recovered_id = null ): void {
		$attempt = $order->get_meta( self::META_ATTEMPT );
		$charge_id = ( $attempt['charge_id'] ?? '' ) ?: $recovered_id;
		if ( ! is_array( $attempt ) || self::wasRejected( $attempt ) || ! $charge_id ) {
			throw new RuntimeException( 'No charge is linked to the order.' );
		}

		self::assertContext( $order, $api, $attempt );

		// Persist the throttle before the request so a slow provider does not amplify polling retries.
		$attempt['next_check'] = time() + 15;
		self::save( $order, $attempt );

		$charge = $api->getCharge( $charge_id );
		if ( $charge_id !== ( $charge['id'] ?? null ) ) {
			throw new RuntimeException( 'The provider returned an unexpected charge identity.' );
		}
		if ( $verify_receipt && ! $verified_paid && self::PAID === ( $charge['status'] ?? null )
			&& ! self::hasBoletoOverpayment( $attempt, $charge ) ) {
			$receipt = $api->getPaymentReceipt( $charge_id );
			$verified_paid = $charge_id === ( $receipt['charge_id'] ?? null )
				&& $attempt['customer_id'] === ( $receipt['customer_id'] ?? null )
				&& $attempt['amount_cents'] === ( $receipt['amount_cents'] ?? null )
				&& ( $attempt['method'] ?? 1 ) === ( $receipt['payment_method'] ?? null )
				&& ( 'sandbox' === $attempt['environment'] ) === ( $receipt['is_sandbox'] ?? null )
				&& is_int( $receipt['paid_at'] ?? null ) && $receipt['paid_at'] > 0;
			if ( 2 === ( $attempt['method'] ?? 1 ) && 'production' === $attempt['environment'] ) {
				// The payment receipt reports the nominal charge value. Use the settled total for a boleto.
				$verified_paid = $verified_paid
					&& $attempt['amount_cents'] === ( $charge['boleto_settlement']['confirmed_total_cents'] ?? null );
			}
			if ( ! $verified_paid ) {
				Reconciliation::log( 'payment_receipt_mismatch', $order->get_id() );
			}
		}
		self::applyCharge( $order, $attempt, $charge, $verified_paid );
	}

	public static function apiFor( WC_Order $order, array $attempt ): Api {
		$api = new Api( $attempt['environment'] );
		self::assertContext( $order, $api, $attempt );
		return $api;
	}

	public static function getView( WC_Order $order ): array {
		$attempt = $order->get_meta( self::META_ATTEMPT );
		if ( $order->has_status( 'refunded' ) ) {
			return array( 'status' => 'refunded' );
		}
		if ( $order->is_paid() ) {
			return array( 'status' => 'paid' );
		}
		if ( ! is_array( $attempt ) ) {
			return array( 'status' => 'failed' );
		}
		if ( self::isFinancialReview( $order ) ) {
			return array( 'status' => 'financial_review' );
		}
		if ( ! $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
			return array( 'status' => 'expired' === $attempt['view']['status'] ? 'expired' : 'failed' );
		}
		if ( self::cents( $order ) !== $attempt['amount_cents'] ) {
			return array( 'status' => 'failed' );
		}

		$view = $attempt['view'];
		if ( self::quotaRejected( $attempt ) ) {
			return array( 'status' => 'quota_exhausted' );
		}
		if ( self::wasRejected( $attempt ) ) {
			return array( 'status' => 'failed' );
		}
		if ( 'ready' === $view['status'] && time() >= $view['expires_at'] ) {
			return array( 'status' => 'expired' );
		}
		return $view;
	}

	public static function isFinancialReview( WC_Order $order ): bool {
		$attempt = $order->get_meta( self::META_ATTEMPT );
		return 'financial_review' === ( $attempt['view']['status'] ?? null );
	}

	private static function hostedReturnUrl( string $url ): ?string {
		$parts = wp_parse_url( $url );
		$host  = strtolower( $parts['host'] ?? '' );
		$checkout_host = strtolower( wp_parse_url( wc_get_checkout_url(), PHP_URL_HOST ) ?: '' );
		if ( strlen( $url ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) || 'https' !== ( $parts['scheme'] ?? '' )
			|| $host !== $checkout_host || ! preg_match( '/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $host )
			|| 'raims.com' === $host || str_ends_with( $host, '.raims.com' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		return $url;
	}

	private static function issue( WC_Order $order, Api $api, array $attempt ): void {
		if ( time() >= self::issuanceDeadline( $attempt ) ) {
			// Never replay past the provider's retention window or with a recalculated due date.
			self::markIssuanceForReview( $order, $attempt );
			return;
		}

		self::assertContext( $order, $api, $attempt );

		$first_submission = empty( $attempt['next_check'] );
		$attempt['next_check'] = time() + 15;
		self::save( $order, $attempt );

		try {
			$destinations = empty( $attempt['return_url'] ) ? array() : array(
				'success_redirect_url' => $attempt['return_url'],
				'cancel_redirect_url'  => $attempt['return_url'],
			);
			$charge = $api->createCharge(
				array(
					'customer_id'        => $attempt['customer_id'],
					'amount_cents'       => $attempt['amount_cents'],
					'due_date'           => $attempt['due_date'],
					'payment_method'     => $attempt['method'] ?? 1,
					'create_checkout'    => ! empty( $attempt['hosted_checkout'] ),
					'send_email'         => false,
					'external_reference' => $attempt['reference'],
					'metadata'           => array( 'webhook_order_reference' => $attempt['reference'] ),
				) + $destinations,
				$attempt['reference'] . '-charge'
			);
		} catch ( ApiFailure $error ) {
			Reconciliation::log( 'charge_issuance_failed', $order->get_id(), $error );
			if ( null !== $error->chargeId ) {
				$attempt['charge_id'] = $error->chargeId;
				self::save( $order, $attempt );
			} elseif ( $first_submission && 'IDEMPOTENCY_KEY_REUSED' !== $error->apiCode
				&& ( $error->missingCustomerReference || in_array( $error->httpStatus, array( 400, 401, 403, 422 ), true ) ) ) {
				$attempt['view'] = array( 'status' => 'rejected' );
				self::save( $order, $attempt );
			}
			return;
		}

		self::applyCharge( $order, $attempt, $charge, false );
	}

	private static function issuanceDeadline( array $attempt ): int {
		return $attempt['issue_until'] ?? $attempt['due_date'] - 5 * MINUTE_IN_SECONDS;
	}

	private static function markIssuanceForReview( WC_Order $order, array $attempt ): array {
		$attempt['view'] = array( 'status' => 'issuance_review' );
		self::save( $order, $attempt );
		return $attempt;
	}

	private static function assertContext( WC_Order $order, Api $api, array $attempt ): void {
		$context = $api->context();
		if (
			( $attempt['method'] ?? 1 ) !== self::method( $order )
			|| self::cents( $order ) !== $attempt['amount_cents']
			|| $context['environment'] !== $attempt['environment']
			|| $context['company_id'] !== $attempt['company_id']
		) {
			throw new RuntimeException( 'The order and charge context no longer match.' );
		}
	}

	private static function applyCharge( WC_Order $order, array $attempt, array $charge, bool $verified_paid ): void {
		$charge_id = $charge['id'] ?? null;
		$status    = $charge['status'] ?? null;
		$metadata  = (array) ( $charge['metadata'] ?? array() );
		if (
			! is_string( $charge_id ) || ! preg_match( '/\Ach_[A-Za-z0-9]{1,120}\z/', $charge_id )
			|| ( ! empty( $attempt['charge_id'] ) && $attempt['charge_id'] !== $charge_id )
			|| $attempt['amount_cents'] !== ( $charge['amount_cents'] ?? null )
			|| $attempt['customer_id'] !== ( $charge['customer_id'] ?? null )
			|| $attempt['reference'] !== ( $metadata['webhook_order_reference'] ?? null )
			|| ( $attempt['method'] ?? 1 ) !== ( $charge['payment_method'] ?? null )
			|| ! is_int( $status )
		) {
			throw new RuntimeException( 'The provider returned an unexpected charge.' );
		}

		$attempt['charge_id'] = $charge_id;
		if ( self::FAILED === $status && 2 === ( $attempt['method'] ?? 1 )
			&& self::BOLETO_QUOTA_ERROR === ( $charge['payment_information']['boleto_error']['code'] ?? null )
			&& empty( $charge['payment_information']['boleto'] ) ) {
			$attempt['view'] = array( 'status' => 'quota_exhausted' );
			self::save( $order, $attempt );
			return;
		}
		$boleto_overpaid = self::hasBoletoOverpayment( $attempt, $charge );
		if ( ( $boleto_overpaid || in_array( $status, array( 5, 6 ), true ) ) && ! $order->get_date_paid() ) {
			if ( 'financial_review' !== $attempt['view']['status'] ) {
				$order->add_order_note( $boleto_overpaid
					? __( 'A Raims confirmou um pagamento acima do valor do boleto. Revise o valor recebido antes de liberar o pedido.', 'raims-for-woocommerce' )
					: __( 'A cobrança já tinha uma devolução na Raims antes da confirmação do pedido. Revise o pagamento e a devolução antes de liberar o pedido.', 'raims-for-woocommerce' ) );
			}
			$attempt['view'] = array( 'status' => 'financial_review' );
			self::save( $order, $attempt );
			return;
		}
		$view = self::chargeView( $charge, $status, $attempt['method'] ?? 1 );
		if ( ! empty( $attempt['hosted_checkout'] ) && in_array( $view['status'], array( 'pending', 'ready' ), true ) ) {
			$url = $charge['checkout_url'] ?? null;
			$hosted_view = array( 'status' => $view['status'] );
			if ( is_string( $url ) && preg_match( '~\Ahttps://checkout\.raims\.com/[1-9A-HJ-NP-Za-km-z]{1,120}\z~', $url ) ) {
				$hosted_view['checkout_url'] = $url;
			}
			if ( 'ready' === $view['status'] ) {
				$hosted_view['expires_at'] = $view['expires_at'];
			}
			$view = $hosted_view;
		}
		$attempt['view'] = $view;
		self::save( $order, $attempt );

		// Reconciliation requires a matching signed event or verified receipt.
		if ( ! $verified_paid || self::PAID !== $status || $order->is_paid() ) {
			return;
		}
		if ( $order->has_status( 'cancelled' ) ) {
			self::recordPaymentAfterCancellation( $order, $charge_id );
		} elseif ( $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
			$order->payment_complete( $charge_id );
		}
	}

	private static function hasBoletoOverpayment( array $attempt, array $charge ): bool {
		$confirmed_total = $charge['boleto_settlement']['confirmed_total_cents'] ?? null;
		return 2 === ( $attempt['method'] ?? 1 )
			&& 'production' === $attempt['environment']
			&& self::PAID === ( $charge['status'] ?? null )
			&& is_int( $confirmed_total )
			&& $confirmed_total > $attempt['amount_cents'];
	}

	private static function recordPaymentAfterCancellation( WC_Order $order, string $charge_id ): void {
		if ( $charge_id === $order->get_meta( self::META_LATE_PAYMENT ) ) {
			return;
		}
		/* translators: %s: public charge identifier. */
		$note = sprintf( __( 'A Raims confirmou o pagamento após o cancelamento. Revise a cobrança %s antes de alterar o pedido.', 'raims-for-woocommerce' ), $charge_id );
		if ( ! $order->add_order_note( $note ) ) {
			throw new RuntimeException( 'Could not record the payment after cancellation.' );
		}
		$order->update_meta_data( self::META_LATE_PAYMENT, $charge_id );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( $charge_id !== $order->get_meta( self::META_LATE_PAYMENT ) ) {
			throw new RuntimeException( 'Could not save the payment review status.' );
		}
	}

	private static function chargeView( array $charge, int $status, int $method ): array {
		if ( self::PAID === $status ) {
			return array( 'status' => 'awaiting_confirmation' );
		}
		if ( self::EXPIRED === $status ) {
			return array( 'status' => 'expired' );
		}

		$information = $charge['payment_information'] ?? array();
		if ( 2 === $method ) {
			$boleto = $information['boleto'] ?? array();
			if ( ! in_array( $status, self::OPEN_STATUSES, true ) || 'failed' === ( $information['boleto_status'] ?? null ) ) {
				return array( 'status' => 'failed' );
			}
			if ( 'available' !== ( $information['boleto_status'] ?? null ) || ! is_string( $boleto['line_digits'] ?? null ) || '' === $boleto['line_digits'] || ! is_int( $boleto['due_date'] ?? null ) ) {
				return array( 'status' => 'pending' );
			}
			return array( 'status' => 'ready', 'copy_paste' => $boleto['line_digits'], 'expires_at' => $boleto['due_date'] );
		}
		if ( ! in_array( $status, self::OPEN_STATUSES, true ) || 'failed' === ( $information['pix_status'] ?? null ) ) {
			return array( 'status' => 'failed' );
		}

		$pix   = $information['pix'] ?? array();
		$copy  = $pix['copy_paste'] ?? null;
		$image = $pix['qr_code_base64'] ?? null;
		$until = $pix['expires_at'] ?? null;
		if ( 'available' !== ( $information['pix_status'] ?? null ) || ! is_string( $copy ) || '' === $copy || ! is_int( $until ) ) {
			return array( 'status' => 'pending' );
		}
		if ( time() >= $until ) {
			return array( 'status' => 'expired' );
		}

		if ( is_string( $image ) && strlen( $image ) <= 262144 ) {
			$png = base64_decode( $image, true );
		}
		return array(
			'status'         => 'ready',
			'copy_paste'     => $copy,
			'qr_code_base64' => isset( $png ) && is_string( $png ) && str_starts_with( $png, "\x89PNG\r\n\x1a\n" ) ? $image : '',
			'expires_at'    => $until,
		);
	}

	private static function save( WC_Order $order, array $attempt ): void {
		$order->update_meta_data( self::META_ATTEMPT, $attempt );
		$order->save_meta_data();
	}
}

final class InvalidTaxId extends RuntimeException {}
final class BoletoQuotaExhausted extends RuntimeException {}
final class InvalidBoletoNumber extends RuntimeException {}
final class InvalidBoletoBilling extends RuntimeException {}
final class BoletoAddressMismatch extends RuntimeException {}
final class IssuanceRejected extends RuntimeException {}
