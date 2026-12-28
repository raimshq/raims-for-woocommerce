<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

use WC_Order;

final class Refunds {
	public const META = '_raims_wc_refund_request';
	public const META_EXTERNAL_REVIEW = '_raims_wc_refund_review';
	private const HOOK = 'raims_wc_reconcile_refund';
	private const PROVIDER_ID = '_raims_wc_refund_id';
	private const MAX_PASSES = 60;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
	}

	public static function request( int $order_id, int $amount, string $reason ): string {
		return Payment::withLock( $order_id, static function ( WC_Order $order ) use ( $amount, $reason ): string {
			$charge = $order->get_meta( Payment::META_ATTEMPT );
			$pending = $order->get_meta( self::META );
			if ( is_array( $pending ) && in_array( $pending['status'], array( 'pending', 'review' ), true ) ) {
				return 'existing';
			}
			if ( Payment::GATEWAY_ID !== $order->get_payment_method() || ! is_array( $charge ) || empty( $charge['charge_id'] ) || ! $order->is_paid() || $order->get_transaction_id() !== $charge['charge_id']
				|| $amount < 1 || $amount > Payment::decimalCents( $order->get_remaining_refund_amount() ) ) {
				return 'invalid';
			}
			$api = Payment::apiFor( $order, $charge );
			$eligibility = $api->getRefundEligibility( $charge['charge_id'] );
			if ( $charge['charge_id'] !== ( $eligibility['charge_id'] ?? null ) || empty( $eligibility['eligible'] )
				|| $amount > min( $eligibility['refundable_amount_cents'] ?? 0, $eligibility['max_refund_amount_cents'] ?? 0 ) ) {
				return 'ineligible';
			}
			$request = array(
				'id' => '', 'key' => 'wc-refund-' . wp_generate_uuid4(), 'status' => 'pending',
				'amount' => $amount, 'reason' => $reason, 'started_at' => time(),
			);
			self::save( $order, $request );
			self::schedule( $order->get_id(), 0 );
			return self::advance( $order, $api, $charge, $request, true );
		} );
	}

	/** @return array<int, \WC_Order_Refund> */
	public static function reviewCandidates( WC_Order $order, array $request ): array {
		$id = $request['id'] ?? '';
		$amount = $request['amount'] ?? null;
		if ( Payment::GATEWAY_ID !== $order->get_payment_method() || ! $order->get_date_paid()
			|| '' === $id || ( null !== $amount && $amount < 1 ) ) {
			return array();
		}

		$candidates = array();
		foreach ( $order->get_refunds() as $local ) {
			$linked = $local->get_meta( self::PROVIDER_ID );
			$local_amount = Payment::decimalCents( $local->get_amount() );
			$matches = $order->get_id() === $local->get_parent_id()
				&& $local_amount > 0 && ( null === $amount || $amount === $local_amount );
			if ( $id === $linked ) {
				return $matches ? array( $local->get_id() => $local ) : array();
			}
			if ( '' === $linked && $matches ) {
				$candidates[ $local->get_id() ] = $local;
			}
		}
		return $candidates;
	}

	/** @return list<string> */
	public static function externalReviewIds( WC_Order $order ): array {
		return array_values( array_filter(
			(array) $order->get_meta( self::META_EXTERNAL_REVIEW ),
			static fn( $id ): bool => is_string( $id ) && '' !== $id
		) );
	}

	public static function linkReviewed( int $order_id, string $id, int $local_id ): string {
		return Payment::withLock( $order_id, static function ( WC_Order $order ) use ( $id, $local_id ): string {
			$request = $order->get_meta( self::META );
			$charge = $order->get_meta( Payment::META_ATTEMPT );
			if ( '' === $id || ! is_array( $charge ) || empty( $charge['charge_id'] ) || $order->get_transaction_id() !== $charge['charge_id'] ) {
				return 'link_invalid';
			}
			$own = is_array( $request ) && $id === ( $request['id'] ?? null );
			$external = in_array( $id, self::externalReviewIds( $order ), true );
			$match = array( 'id' => $id, 'amount' => $own ? ( $request['amount'] ?? 0 ) : null );
			$local = self::reviewCandidates( $order, $match )[ $local_id ] ?? null;
			if ( null === $local ) {
				return 'link_invalid';
			}
			$in_review = $own ? 'review' === $request['status'] : $external;
			if ( ! $in_review && $id === $local->get_meta( self::PROVIDER_ID )
				&& ( ! $own || 'completed' === $request['status'] ) ) {
				self::clearExternalReview( $order, $id );
				return 'linked';
			}
			if ( ! $in_review ) {
				return 'link_invalid';
			}

			$refund = Payment::apiFor( $order, $charge )->getRefund( $id );
			if ( ! self::matchesCompleted( $refund, $charge['charge_id'], $id, Payment::decimalCents( $local->get_amount() ) ) ) {
				return 'link_unconfirmed';
			}

			$local->update_meta_data( self::PROVIDER_ID, $id );
			$local->save_meta_data();
			$local->read_meta_data( true );
			if ( $id !== $local->get_meta( self::PROVIDER_ID ) ) {
				throw new \RuntimeException( 'Could not link the WooCommerce refund.' );
			}
			if ( $own ) {
				$request['status'] = 'completed';
				self::save( $order, $request );
			}
			self::clearExternalReview( $order, $id );
			/* translators: 1: public Raims refund identifier, 2: local WooCommerce refund ID. */
			$order->add_order_note( sprintf( __( 'Estorno %1$s vinculado ao reembolso #%2$d deste pedido.', 'raims-for-woocommerce' ), $id, $local_id ), false, true );
			return 'linked';
		} );
	}

	public static function run( int $order_id, int $pass ): void {
		try {
			$status = Payment::withLock( $order_id, static function ( WC_Order $order ) use ( $pass ): string {
				$request = $order->get_meta( self::META );
				$charge = $order->get_meta( Payment::META_ATTEMPT );
				if ( ! is_array( $charge ) || ! is_array( $request ) || ! in_array( $request['status'], array( 'pending', 'review' ), true ) ) {
					return 'done';
				}
				try {
					$status = self::advance( $order, Payment::apiFor( $order, $charge ), $charge, $request );
				} catch ( \RuntimeException | \WC_Data_Exception $error ) {
					Reconciliation::log( 'refund_retry', $order->get_id(), $error );
					$status = 'pending';
				}
				if ( 'pending' === $status && ( $pass >= self::MAX_PASSES || 'review' === $request['status'] ) ) {
					return self::review( $order, $order->get_meta( self::META ) );
				}
				return $status;
			} );
		} catch ( \RuntimeException | \WC_Data_Exception $error ) {
			Reconciliation::log( 'refund_retry', $order_id, $error );
			$status = 'pending';
		}
		if ( 'pending' === $status && $pass < self::MAX_PASSES ) {
			self::schedule( $order_id, $pass + 1 );
		}
	}

	private static function advance( WC_Order $order, Api $api, array $charge, array $request, bool $first_submission = false ): string {
		if ( '' === $request['id'] && time() - $request['started_at'] >= HOUR_IN_SECONDS ) {
			return self::review( $order, $request );
		}
		try {
			$refund = '' === $request['id'] ? $api->createRefund( $charge['charge_id'], $request['amount'], $request['reason'], $request['key'] ) : $api->getRefund( $request['id'] );
		} catch ( ApiFailure $error ) {
			Reconciliation::log( 'refund_api_error', $order->get_id(), $error );
			// A refusal on a retry does not establish the outcome of an earlier request.
			if ( $first_submission && 409 === $error->httpStatus ) {
				$refusal = match ( $error->apiCode ) {
					'PIX_REFUND_NOT_AVAILABLE' => 'charge_ineligible',
					'PIX_REFUND_ALREADY_COMPLETED' => 'no_refundable_balance',
					'PIX_REFUND_AMOUNT_EXCEEDS_REMAINING' => 'amount_changed',
					'PIX_REFUND_INSUFFICIENT_BALANCE' => 'insufficient_balance',
					default => null,
				};
				if ( null !== $refusal ) {
					$request['status'] = $refusal;
					self::save( $order, $request );
					return $refusal;
				}
			}
			if ( $first_submission && in_array( $error->httpStatus, array( 401, 403 ), true ) && null !== $error->apiCode ) {
				$request['status'] = 'API_KEY_PERMISSION_DENIED' === $error->apiCode ? 'permission_denied' : 'access_denied';
				self::save( $order, $request );
				return $request['status'];
			}
			return 'pending';
		}
		$id = $refund['id'] ?? '';
		if ( ! is_string( $id ) || ! preg_match( '/\A[A-Za-z0-9_]{1,100}\z/', $id ) || ( '' !== $request['id'] && $request['id'] !== $id )
			|| $charge['charge_id'] !== ( $refund['charge_id'] ?? null ) || $request['amount'] !== ( $refund['amount_cents'] ?? null ) ) {
			return self::review( $order, $request );
		}
		$request['id'] = $id;
		self::save( $order, $request );
		$status = $refund['status'] ?? '';
		if ( 'failed' === $status ) {
			$request['status'] = 'failed';
			self::save( $order, $request );
			$order->add_order_note( __( 'A Raims informou que o estorno falhou.', 'raims-for-woocommerce' ) );
			return 'failed';
		}
		if ( 'completed' !== $status ) {
			return 'pending';
		}

		if ( ! self::record( $order, $id, $request['amount'], $request['reason'] ) ) {
			return self::review( $order, $request );
		}
		$request['status'] = 'completed';
		self::save( $order, $request );
		return 'completed';
	}

	public static function syncCompleted( WC_Order $order, Api $api, string $charge_id, string $id, int $amount ): void {
		$refund = $api->getRefund( $id );
		if ( ! self::matchesCompleted( $refund, $charge_id, $id, $amount ) ) {
			throw new \RuntimeException( 'The completed refund could not be confirmed.' );
		}
		$request = $order->get_meta( self::META );
		$own_request = is_array( $request ) && $request['id'] === $id;
		if ( ! $order->get_date_paid() || $order->get_transaction_id() !== $charge_id
			|| ( $own_request && $request['amount'] !== $amount )
			|| ! self::record( $order, $id, $amount, $own_request ? $request['reason'] : __( 'Estorno confirmado pela Raims.', 'raims-for-woocommerce' ) ) ) {
			if ( $own_request ) {
				self::review( $order, $request );
				return;
			}
			$review = self::externalReviewIds( $order );
			if ( ! in_array( $id, $review, true ) ) {
				/* translators: %s: public refund identifier. */
				$order->add_order_note( sprintf( __( 'A Raims confirmou o estorno %s. Confira o pagamento ou os reembolsos já registrados no pedido.', 'raims-for-woocommerce' ), $id ) );
				$review[] = $id;
				$order->update_meta_data( self::META_EXTERNAL_REVIEW, $review );
				$order->save_meta_data();
			}
			return;
		}
		if ( $own_request && 'completed' !== $request['status'] ) {
			$request['status'] = 'completed';
			self::save( $order, $request );
		}
		self::clearExternalReview( $order, $id );
	}

	private static function clearExternalReview( WC_Order $order, string $id ): void {
		$review = self::externalReviewIds( $order );
		if ( ! in_array( $id, $review, true ) ) {
			return;
		}
		$remaining = array_values( array_diff( $review, array( $id ) ) );
		if ( $remaining ) {
			$order->update_meta_data( self::META_EXTERNAL_REVIEW, $remaining );
		} else {
			$order->delete_meta_data( self::META_EXTERNAL_REVIEW );
		}
		$order->save_meta_data();
	}

	private static function matchesCompleted( array $refund, string $charge_id, string $id, int $amount ): bool {
		return $id === ( $refund['id'] ?? null ) && $charge_id === ( $refund['charge_id'] ?? null )
			&& $amount === ( $refund['amount_cents'] ?? null ) && 'completed' === ( $refund['status'] ?? null );
	}

	private static function record( WC_Order $order, string $id, int $amount, string $reason ): bool {
		$has_unlinked_refund = false;
		foreach ( $order->get_refunds() as $local ) {
			$provider_id = $local->get_meta( self::PROVIDER_ID );
			if ( $id === $provider_id ) {
				return true;
			}
			$has_unlinked_refund = $has_unlinked_refund || '' === $provider_id;
		}
		if ( $has_unlinked_refund || $amount > Payment::decimalCents( $order->get_remaining_refund_amount() ) ) {
			return false;
		}
		$store_id = static function ( $local, array $args ) use ( $id, $order ): void {
			if ( (int) $args['order_id'] === $order->get_id() ) {
				$local->add_meta_data( self::PROVIDER_ID, $id, true );
				$local->set_refunded_payment( true );
			}
		};
		add_action( 'woocommerce_create_refund', $store_id, 10, 2 );
		try {
			$local = wc_create_refund( array(
				'order_id' => $order->get_id(), 'amount' => $amount / 100,
				'reason' => $reason, 'refund_payment' => false, 'restock_items' => false,
			) );
		} finally {
			remove_action( 'woocommerce_create_refund', $store_id, 10 );
		}
		if ( is_wp_error( $local ) || ! $local->get_id() ) {
			throw new \RuntimeException( 'Could not record the confirmed refund in WooCommerce.' );
		}
		/* translators: %s: public refund identifier. */
		$order->add_order_note( sprintf( __( 'Estorno confirmado pela Raims. Referência %s.', 'raims-for-woocommerce' ), $id ) );
		return true;
	}

	private static function save( WC_Order $order, array $request ): void {
		$order->update_meta_data( self::META, $request );
		$order->save_meta_data();
	}

	private static function review( WC_Order $order, array $request ): string {
		if ( 'review' !== $request['status'] ) {
			$order->add_order_note( __( 'Confira a situação do estorno no painel da Raims antes de solicitar outro.', 'raims-for-woocommerce' ) );
		}
		$request['status'] = 'review';
		self::save( $order, $request );
		return 'review';
	}

	private static function schedule( int $order_id, int $pass ): void {
		as_schedule_single_action( time() + min( HOUR_IN_SECONDS, 60 * ( 1 + $pass ) ), self::HOOK, array( $order_id, $pass ), Reconciliation::GROUP, true );
	}
}
