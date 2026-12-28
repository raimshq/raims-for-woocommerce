<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class OrderPaymentRoute {
	public static function register(): void {
		register_rest_route(
			'raims-woocommerce/v1',
			'/orders/(?P<id>[1-9][0-9]*)/payment',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( self::class, 'canView' ),
				'callback'            => array( self::class, 'getPayment' ),
			)
		);
	}

	public static function canView( WP_REST_Request $request ): bool|WP_Error {
		$order = wc_get_order( (int) $request['id'] );
		$key   = $request->get_header( 'X-Raims-Order-Key' );
		if ( $order instanceof WC_Order && Payment::method( $order ) ) {
			$customer = $order->get_customer_id();
			$owned = $customer > 0 && $customer === get_current_user_id();
			$guest = 0 === $customer && is_string( $key ) && '' !== $key && hash_equals( $order->get_order_key(), $key );
			if ( $owned || $guest || current_user_can( 'manage_woocommerce' ) ) {
				return true;
			}
		}

		return new WP_Error( 'raims_order_unavailable', __( 'Pedido indisponível.', 'raims-for-woocommerce' ), array( 'status' => 404 ) );
	}

	public static function getPayment( WP_REST_Request $request ): WP_REST_Response {
		$id = (int) $request['id'];

		try {
			$view = Payment::withLock(
				$id,
				static function ( WC_Order $order ): array {
					Payment::refresh( $order );
					return Payment::getView( $order );
				}
			);
		} catch ( \RuntimeException | \WC_Data_Exception ) {
			$order = wc_get_order( $id );
			$view  = $order instanceof WC_Order ? Payment::getView( $order ) : array( 'status' => 'failed' );
		}

		return new WP_REST_Response( $view, 200, array( 'Cache-Control' => 'private, no-store, max-age=0' ) );
	}
}
