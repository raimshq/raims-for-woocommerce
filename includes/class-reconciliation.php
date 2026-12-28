<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

use WC_Order;

final class Reconciliation {

	private const HOOK = 'raims_wc_reconcile_payment';
	public const GROUP = 'raims-woocommerce';
	private const MAX_PASSES = 230; // Covers a 30-day boleto plus a week of settlement at the longest retry interval.

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
	}

	public static function schedule( int $order_id, int $pass = 0 ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			$delay = min( 6 * HOUR_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** min( max( $pass, 0 ), 8 ) ) );
			as_schedule_single_action( time() + $delay, self::HOOK, array( $order_id, $pass ), self::GROUP, true );
		}
	}

	public static function check( int $order_id ): bool {
		return Payment::withLock( $order_id, static function ( WC_Order $order ): bool {
			$attempt = $order->get_meta( Payment::META_ATTEMPT );
			if ( ! is_array( $attempt ) || Payment::wasRejected( $attempt ) || $order->is_paid()
				|| ( $order->has_status( 'cancelled' ) && $order->get_meta( Payment::META_LATE_PAYMENT ) )
				|| ! $order->has_status( array( 'pending', 'on-hold', 'failed', 'cancelled' ) ) ) {
				return false;
			}
			if ( empty( $attempt['charge_id'] ) ) {
				Payment::refresh( $order, $attempt, true );
			} else {
				Payment::reconcile( $order, new Api( $attempt['environment'] ), false, true );
			}
			$updated = $order->get_meta( Payment::META_ATTEMPT );
			$boleto = 2 === ( $updated['method'] ?? 1 );
			return ! $order->is_paid() && time() < self::deadline( $updated )
				&& ! ( $order->has_status( 'cancelled' ) && $order->get_meta( Payment::META_LATE_PAYMENT ) )
				&& ! Payment::isFinancialReview( $order )
				&& ! in_array( $updated['view']['status'], $boleto ? array( 'failed' ) : array( 'failed', 'expired' ), true );
		} );
	}

	public static function deadline( array $attempt ): int {
		return $attempt['due_date'] + ( 2 === ( $attempt['method'] ?? 1 ) ? WEEK_IN_SECONDS : DAY_IN_SECONDS );
	}

	public static function run( int $order_id, int $pass ): void {
		try {
			$retry = self::check( $order_id );
		} catch ( \RuntimeException | \WC_Data_Exception $error ) {
			$order = wc_get_order( $order_id );
			$attempt = $order ? $order->get_meta( Payment::META_ATTEMPT ) : null;
			$retry = is_array( $attempt ) && time() < self::deadline( $attempt );
			self::log( 'reconciliation_retry', $order_id, $error );
		}
		if ( $retry && $pass < self::MAX_PASSES ) {
			self::schedule( $order_id, $pass + 1 );
		}
	}

	public static function log( string $event, int $order_id, ?\Throwable $error = null ): void {
		wc_get_logger()->warning( $event, array(
			'source' => self::GROUP, 'order_id' => $order_id,
			'http_status' => $error instanceof ApiFailure ? $error->httpStatus : null,
			'api_code' => $error instanceof ApiFailure ? $error->apiCode : null,
		) );
	}
}
