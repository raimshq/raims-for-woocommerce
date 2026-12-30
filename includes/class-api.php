<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

use Raims\Exception\ApiErrorException;
use Raims\Exception\ExceptionInterface;
use Raims\RaimsClient;

final class ApiFailure extends \RuntimeException {

	public function __construct(
		public readonly ?int $httpStatus = null,
		public readonly ?string $apiCode = null,
		public readonly ?string $chargeId = null,
		public readonly ?float $retryAfter = null,
		public readonly bool $missingCustomerReference = false,
	) {
		parent::__construct( 'A solicitação à Raims não foi concluída.' );
	}

	public static function fromSdk( ExceptionInterface $error ): self {
		if ( ! $error instanceof ApiErrorException ) {
			return new self();
		}

		$location        = $error->getHttpHeaders()['location'] ?? null;
		$http_status     = $error->getHttpStatus();
		$charge_id       = null;
		$error_code      = $error->getErrorCode();
		$safe_error_code = is_string( $error_code ) && preg_match( '/\A[A-Z0-9_]{1,100}\z/', $error_code ) ? $error_code : null;

		if ( is_string( $location ) && preg_match( '~\A(?:https://api\.raims\.com)?/v1/charges/(ch_[A-Za-z0-9]{1,120})\z~', $location, $match ) ) {
			$charge_id = $match[1];
		}

		$missing_customer_reference = false;
		$details = $error->getError()['details'] ?? null;
		if ( 404 === $http_status && 'NOT_FOUND' === $safe_error_code && is_array( $details ) ) {
			foreach ( $details as $detail ) {
				if ( is_array( $detail ) && 'customer_id' === ( $detail['field'] ?? null )
					&& 'NOT_FOUND' === ( $detail['code'] ?? null ) ) {
					$missing_customer_reference = true;
					break;
				}
			}
		}

		return new self( $http_status, $safe_error_code, $charge_id, $error->getRetryAfter(), $missing_customer_reference );
	}

	public static function throwFromSdk( ExceptionInterface $error ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The adapter creates a fixed message and validated diagnostic fields.
		throw self::fromSdk( $error );
	}
}

final class Api {

	private readonly RaimsClient $client;
	private ?array $account_context = null;
	private static array $boleto_limits = array();

	public function __construct( private readonly string $environment, float $timeout = 15.0 ) {
		if ( ! in_array( $environment, array( 'sandbox', 'production' ), true ) || ( 'production' === $environment && 'local' === wp_get_environment_type() ) ) {
			throw new ApiFailure( apiCode: 'DATA_ENVIRONMENT_NOT_SUPPORTED' );
		}
		$credentials = Credentials::get( $environment );
		if ( ! Credentials::validKey( $credentials['api_key'] ) ) {
			throw new ApiFailure( apiCode: 'RAIMS_CREDENTIALS_MISSING' );
		}

		try {
			$this->client = new RaimsClient(
				array(
					'api_key'             => $credentials['api_key'],
					'http_client'         => new WpHttpClient(),
					'timeout'             => $timeout,
					'max_network_retries' => 0,
				)
			);
		} catch ( ExceptionInterface $error ) {
			ApiFailure::throwFromSdk( $error );
		}
	}

	public static function configured( string $environment ): bool {
		$credentials = Credentials::get( $environment );
		return Credentials::validKey( $credentials['api_key'] ) && Credentials::validSecret( $credentials['webhook_secret'] );
	}

	public static function hasKey( string $environment ): bool {
		return Credentials::validKey( Credentials::get( $environment )['api_key'] );
	}

	/** @return array{remaining:int,monthly_limit:int,period_ends_at:int}|null */
	public static function boletoLimits( string $environment ): ?array {
		if ( 'production' !== $environment || ! self::hasKey( $environment ) ) {
			return null;
		}
		if ( ! array_key_exists( $environment, self::$boleto_limits ) ) {
			try {
				$api = new self( $environment, 2.0 );
				$response = self::request( fn() => $api->client->charges->retrieveBoletoLimits() );
				self::$boleto_limits[ $environment ] = $response['limits'];
			} catch ( ApiFailure ) {
				self::$boleto_limits[ $environment ] = null;
			}
		}
		return self::$boleto_limits[ $environment ];
	}

	public static function getWebhookSecret( string $environment ): string {
		$secret = Credentials::get( $environment )['webhook_secret'];
		return Credentials::validSecret( $secret ) ? $secret : '';
	}

	/** @return array{environment:string, company_id:string} */
	public function context(): array {
		if ( null !== $this->account_context ) {
			return $this->account_context;
		}

		try {
			$context = $this->client->accounts->retrieveContext();
		} catch ( ExceptionInterface $error ) {
			ApiFailure::throwFromSdk( $error );
		}

		// The credential determines the reachable account and environment, regardless of the local configuration.
		if ( $this->environment !== $context->data_environment || 'BRL' !== $context->currency ) {
			throw new ApiFailure( apiCode: 'RAIMS_ACCOUNT_CONTEXT_MISMATCH' );
		}
		if ( ! is_string( $context->company_id ) || ! preg_match( '/\Aco_[A-Za-z0-9]+\z/', $context->company_id ) ) {
			throw new ApiFailure( apiCode: 'RAIMS_ACCOUNT_CONTEXT_INVALID' );
		}

		$this->account_context = array(
			'environment' => $context->data_environment,
			'company_id'  => $context->company_id,
		);

		return $this->account_context;
	}

	public function findCustomer( #[\SensitiveParameter] string $tax_id ): ?array {
		$this->context();
		try {
			$list = $this->client->customers->all( array( 'document' => $tax_id, 'page_size' => 1 ) )->toArray();
		} catch ( ExceptionInterface $error ) {
			ApiFailure::throwFromSdk( $error );
		}

		$customer = $list['list'][0] ?? null;
		return is_array( $customer ) ? $customer : null;
	}

	public function createCustomer( #[\SensitiveParameter] array $payload, string $idempotency_key ): array {
		$this->context();
		try {
			return $this->client->customers->create( $payload, array( 'idempotency_key' => $idempotency_key ) )->toArray();
		} catch ( ExceptionInterface $error ) {
			ApiFailure::throwFromSdk( $error );
		}
	}

	public function createCharge( #[\SensitiveParameter] array $payload, string $idempotency_key ): array {
		$this->context();
		try {
			return $this->client->charges->create( $payload, array( 'idempotency_key' => $idempotency_key ) )->toArray();
		} catch ( ExceptionInterface $error ) {
			ApiFailure::throwFromSdk( $error );
		}
	}

	public function getCharge( string $id ): array {
		$this->context();
		try {
			return $this->client->charges->retrieve( $id )->toArray();
		} catch ( ExceptionInterface $error ) {
			ApiFailure::throwFromSdk( $error );
		}
	}

	public function findChargeIdByReference( string $reference ): ?string {
		$this->context();
		$result = self::request( fn() => $this->client->charges->all( array( 'external_reference' => $reference, 'page_size' => 2 ) ) );
		$matches = $result['list'];
		if ( ! $matches && empty( $result['page']['has_next'] ) ) {
			return null;
		}
		$match = $matches[0] ?? array();
		$id = $match['id'] ?? '';
		if ( 1 !== count( $matches ) || ! empty( $result['page']['has_next'] ) || $reference !== ( $match['external_reference'] ?? null )
			|| ! is_string( $id ) || ! preg_match( '/\Ach_[A-Za-z0-9]{1,120}\z/', $id ) ) {
			throw new ApiFailure( apiCode: 'RAIMS_CHARGE_REFERENCE_UNRESOLVED' );
		}
		return $id;
	}

	public function getPaymentReceipt( string $id ): array {
		return self::request( fn() => $this->client->charges->retrievePayment( $id ) );
	}

	public function updateCustomer( string $id, #[\SensitiveParameter] array $data ): array {
		return self::request( fn() => $this->client->customers->update( $id, $data ) );
	}

	public function createRefund( string $charge_id, int $amount, string $reason, string $key ): array {
		return self::request( fn() => $this->client->charges->createRefund( $charge_id, array( 'amount_cents' => $amount, 'description' => $reason ?: null ), array( 'idempotency_key' => $key ) ) );
	}

	public function getRefund( string $id ): array {
		return self::request( fn() => $this->client->refunds->retrieve( $id ) );
	}

	public function getRefundEligibility( string $charge_id ): array {
		return self::request( fn() => $this->client->charges->retrieveRefundEligibility( $charge_id ) );
	}

	public function checkReadPermissions(): array {
		$this->context();
		$checks = array(
			'customers' => fn() => $this->client->customers->all( array( 'page_size' => 1 ) ),
			'charges'   => fn() => $this->client->charges->all( array( 'page_size' => 1 ) ),
			'webhooks'  => fn() => $this->client->webhooks->all( array( 'page_size' => 1 ) ),
			'refunds'   => fn() => $this->client->refunds->all( array( 'page_size' => 1 ) ),
		);
		$result = array( 'account' => 'ok' );
		foreach ( $checks as $resource => $check ) {
			try {
				self::request( $check );
				$result[ $resource ] = 'ok';
			} catch ( ApiFailure $error ) {
				$result[ $resource ] = in_array( $error->httpStatus, array( 401, 403 ), true ) ? 'denied' : 'unavailable';
			}
		}
		return $result;
	}

	public function findWebhook( string $url ): ?array {
		$after = null;
		for ( $page = 0; $page < 20; ++$page ) {
			$args = null === $after ? array( 'page_size' => 50 ) : array( 'page_size' => 50, 'after' => $after );
			$webhooks = self::request( fn() => $this->client->webhooks->all( $args ) );
			foreach ( $webhooks['list'] as $webhook ) {
				if ( $url === ( $webhook['url'] ?? null ) ) {
					return $webhook;
				}
			}
			$next = $webhooks['page']['next_after'] ?? null;
			if ( ! is_string( $next ) || '' === $next ) {
				return null;
			}
			if ( $after === $next ) {
				throw new ApiFailure();
			}
			$after = $next;
		}
		throw new ApiFailure();
	}

	public function createWebhook( string $url, string $key ): array {
		return self::request( fn() => $this->client->webhooks->create( array( 'name' => 'WooCommerce Raims', 'url' => $url, 'events' => Webhook::EVENTS ), array( 'idempotency_key' => $key ) ) );
	}

	public function addWebhookEvents( string $id, array $events ): void {
		$events = array_values( array_unique( $events ) );
		$key = 'wc-webhook-events-' . wp_generate_uuid4();
		self::request( fn() => $this->client->webhooks->update( $id, array( 'events' => $events ), array( 'idempotency_key' => $key ) ) );
	}

	public function getWebhook( string $id ): array {
		return self::request( fn() => $this->client->webhooks->retrieve( $id ) );
	}

	public function getWebhookHealth( string $id ): array {
		return self::request( fn() => $this->client->webhooks->retrieveHealth( $id ) );
	}

	public function testWebhook( string $id ): array {
		$key = 'wc-webhook-test-' . wp_generate_uuid4();
		return self::request( fn() => $this->client->webhooks->test( $id, array( 'idempotency_key' => $key ) ) );
	}

	private static function request( callable $call ): array {
		try {
			return $call()->toArray();
		} catch ( ExceptionInterface $error ) {
			ApiFailure::throwFromSdk( $error );
		}
	}
}
