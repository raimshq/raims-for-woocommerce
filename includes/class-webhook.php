<?php

declare( strict_types=1 );

namespace Raims\WooCommerce;

use Raims\Exception\SignatureVerificationException;
use Raims\Webhook as Signature;
use RuntimeException;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Webhook {
	public const EVENTS = [
		'charge.paid',
		'charge.failed',
		'charge.canceled',
		'charge.expired',
		'charge.payment_instructions_available',
		'charge.payment_instructions_failed',
		'refund.completed',
	];

	public static function register(): void {
		register_rest_route(
			'raims-woocommerce/v1',
			'/webhook',
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ self::class, 'receive' ],
			]
		);
	}

	public static function receive( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = $request->get_body();
		// The unsigned environment only selects the key. No event data is applied before signature validation.
		$environment_hint = json_decode( $body, true )['environment'] ?? null;
		if ( ! in_array( $environment_hint, Credentials::ENVIRONMENTS, true ) ) {
			return self::invalid_event();
		}
		$secret = Api::getWebhookSecret( $environment_hint );
		if ( '' === $secret ) {
			return self::retry();
		}

		$headers = [];
		foreach ( [ 'webhook-id', 'webhook-timestamp', 'webhook-signature' ] as $name ) {
			$headers[ $name ] = $request->get_header_as_array( $name ) ?? [];
		}

		try {
			$event = Signature::constructEvent( $body, $headers, $secret );
		} catch ( SignatureVerificationException ) {
			return new WP_Error(
				'raims_webhook_invalid_signature',
				__( 'Assinatura do webhook inválida.', 'raims-for-woocommerce' ),
				[ 'status' => 400 ]
			);
		}

		$type = $event['type'] ?? null;
		$id = $event['id'] ?? null;
		$data = $event['data'] ?? null;
		if ( ! is_string( $type ) || ! is_string( $id ) || ! wp_is_uuid( $id ) || ! is_array( $data ) ) {
			return self::invalid_event();
		}
		if ( ! in_array( $type, self::EVENTS, true ) && ! in_array( $type, array( 'webhook.test', 'boleto.compensated' ), true ) ) {
			return self::accepted();
		}

		$work = self::work( $type, $data );
		if ( null === $work ) {
			return self::invalid_event();
		}
		if ( array() === $work ) {
			return self::accepted();
		}
		// Acknowledgement depends only on the durable inbox. Reconciliation is performed by Action Scheduler.
		return WebhookInbox::accept( $environment_hint, strtolower( $id ), $work )
			? new WP_REST_Response( array( 'received' => true ), 202 ) : self::retry();
	}

	private static function work( string $type, array $data ): ?array {
		$id = $data['id'] ?? '';
		$object = $data['object'] ?? '';
		if ( 'webhook.test' === $type ) {
			return 'webhook' === $object && is_string( $id ) && preg_match( '/\Awhk_[A-Za-z0-9]{1,40}\z/', $id )
				? array( 'type' => $type, 'id' => $id ) : null;
		}
		$is_refund = 'refund.completed' === $type;
		$charge = $is_refund ? ( $data['charge_id'] ?? '' ) : $id;
		if ( ! is_string( $charge ) || ! preg_match( '/\Ach_[A-Za-z0-9]{1,22}\z/', $charge )
			|| ( $is_refund ? 'refund' !== $object || ! is_string( $id ) || ! preg_match( '/\Arf_[A-Za-z0-9]{1,22}\z/', $id ) : 'charge' !== $object ) ) {
			return null;
		}
		$reference = $data[ $is_refund ? 'charge_order_reference' : 'order_reference' ] ?? '';
		$reference = is_string( $reference ) && preg_match( '/\Awc-([1-9][0-9]*)-[0-9a-f]{32}\z/', $reference ) ? $reference : '';
		if ( ! $is_refund && '' === $reference ) {
			return array();
		}
		$work = array( 'type' => $type, 'id' => $id, 'charge_id' => $charge, 'reference' => $reference );
		if ( $is_refund || 'charge.paid' === $type ) {
			$amount = $data[ $is_refund ? 'amount_cents' : 'paid_amount_cents' ] ?? null;
			if ( 'BRL' !== ( $data['currency'] ?? null ) || ! is_int( $amount ) || $amount <= 0 ) {
				return null;
			}
			$work['amount_cents'] = $amount;
			$work['payment_method'] = in_array( $data['payment_method'] ?? null, array( 'pix', 'boleto' ), true ) ? $data['payment_method'] : null;
		}
		return $work;
	}

	public static function process( string $environment, string $event_id, array $work ): void {
		$type = $work['type'];
		if ( 'webhook.test' === $type ) {
			WebhookSetup::observeTest( $environment, array( 'data' => array( 'object' => 'webhook', 'id' => $work['id'] ) ) );
			return;
		}
		$is_refund = 'refund.completed' === $type;
		$reference = $work['reference'];
		if ( '' !== $reference ) {
			$parts = explode( '-', $reference, 3 );
			$order_id = (int) $parts[1];
			if ( (string) $order_id !== $parts[1] ) {
				return;
			}
		} else {
			$orders = wc_get_orders( array( 'transaction_id' => $work['charge_id'], 'return' => 'ids', 'limit' => 2 ) );
			if ( 1 !== count( $orders ) ) {
				return;
			}
			$order_id = (int) $orders[0];
		}
		if ( ! wc_get_order( $order_id ) ) {
			return;
		}
		Payment::withLock(
			$order_id,
			static function ( WC_Order $order ) use ( $environment, $event_id, $type, $work, $reference, $is_refund ): void {
				$event_key = '_raims_webhook_event_' . $event_id;
				$attempt = $order->get_meta( Payment::META_ATTEMPT, true, 'edit' );
				if ( ! Payment::method( $order ) || ! is_array( $attempt ) || $order->meta_exists( $event_key )
					|| ( '' !== $reference && $attempt['reference'] !== $reference ) ) {
					return;
				}
				$linked_id = $attempt['charge_id'] ?? '';
				$charge_id = $work['charge_id'];
				$paid_event = 'charge.paid' === $type;
				if ( $attempt['environment'] !== $environment || ( '' !== $linked_id && $linked_id !== $charge_id )
					|| ( $paid_event && ! self::matches_payment( $work, $attempt ) )
					|| ( $is_refund && ( 1 !== Payment::method( $order ) || 'boleto' === $work['payment_method'] ) ) ) {
					Reconciliation::log( 'webhook_order_mismatch', $order->get_id() );
					return;
				}
				$api = new Api( $environment );
				// Recheck an excess against the settled total. A nominal receipt cannot confirm this event.
				$overpayment_event = $paid_event && $work['amount_cents'] > $attempt['amount_cents'];
				Payment::reconcile( $order, $api, $paid_event && ! $overpayment_event,
					2 === ( $attempt['method'] ?? 1 ) && ! $overpayment_event, $charge_id );
				if ( $is_refund ) {
					Refunds::syncCompleted( $order, $api, $charge_id, $work['id'], $work['amount_cents'] );
				} elseif ( $paid_event && $charge_id !== $order->get_meta( Payment::META_LATE_PAYMENT )
					&& ! Payment::isFinancialReview( $order )
					&& ( $order->get_transaction_id() !== $charge_id || ! $order->get_date_paid() ) ) {
					throw new RuntimeException( 'The charge confirmation is not available yet.' );
				}
			}
		);
	}

	private static function matches_payment( array $data, array $attempt ): bool {
		$is_boleto = 2 === ( $attempt['method'] ?? 1 );
		return ( $is_boleto ? 'boleto' : 'pix' ) === ( $data['payment_method'] ?? null )
			&& ( $data['amount_cents'] === ( $attempt['amount_cents'] ?? null )
				|| ( $is_boleto && 'production' === $attempt['environment']
					&& is_int( $attempt['amount_cents'] ?? null ) && $data['amount_cents'] > $attempt['amount_cents'] ) );
	}

	private static function accepted(): WP_REST_Response {
		return new WP_REST_Response( [ 'received' => true ] );
	}

	private static function invalid_event(): WP_Error {
		return new WP_Error(
			'raims_webhook_invalid_event',
			__( 'Evento da Raims inválido.', 'raims-for-woocommerce' ),
			[ 'status' => 400 ]
		);
	}

	private static function retry(): WP_Error {
		return new WP_Error(
			'raims_webhook_unavailable',
			__( 'A conciliação do evento está temporariamente indisponível.', 'raims-for-woocommerce' ),
			[ 'status' => 503 ]
		);
	}
}
