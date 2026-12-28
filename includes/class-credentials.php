<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

final class Credentials {

	private const OPTION = 'raims_wc_credentials';
	public const ENVIRONMENTS = array( 'sandbox', 'production' );

	/** @return array{api_key:string, webhook_secret:string} */
	public static function get( string $environment ): array {
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && isset( $stored[ $environment ] ) ) {
			$pair = self::decrypt( $stored[ $environment ] );
			$pair['api_key'] ??= self::serverValue( 'RAIMS_WC_API_KEY' );
			$pair['webhook_secret'] ??= self::serverValue( 'RAIMS_WC_WEBHOOK_SECRET' );
			return $pair;
		}

		return array(
			'api_key'        => self::serverValue( 'RAIMS_WC_API_KEY' ),
			'webhook_secret' => self::serverValue( 'RAIMS_WC_WEBHOOK_SECRET' ),
		);
	}

	public static function hasSaved( string $environment ): bool {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) && isset( $stored[ $environment ] );
	}

	public static function usesServerKey( string $environment ): bool {
		return self::usesServerCredential( $environment, 'api_key' );
	}

	public static function usesServerSecret( string $environment ): bool {
		return self::usesServerCredential( $environment, 'webhook_secret' );
	}

	private static function usesServerCredential( string $environment, string $field ): bool {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored[ $environment ] ) ) {
			return true;
		}
		return null === self::decrypt( $stored[ $environment ] )[ $field ];
	}

	public static function validKey( #[\SensitiveParameter] string $key ): bool {
		return 1 === preg_match( '/\A[\x21-\x7e]{1,512}\z/', $key );
	}

	public static function validSecret( #[\SensitiveParameter] string $secret ): bool {
		return 1 === preg_match( '/\Awhsec_[0-9A-Za-z]{1,43}\z/', $secret );
	}

	/** @param array<string,array{api_key:string,webhook_secret:string,clear:bool}> $changes */
	public static function save( #[\SensitiveParameter] array $changes ): string {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$next = $stored;
		foreach ( self::ENVIRONMENTS as $environment ) {
			$change = $changes[ $environment ] ?? null;
			if ( null === $change ) {
				continue;
			}
			if ( $change['clear'] ) {
				unset( $next[ $environment ] );
				continue;
			}
			if ( '' === $change['api_key'] && '' === $change['webhook_secret'] ) {
				continue;
			}
			if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
				return 'storage_unavailable';
			}

			// Null leaves a value under server configuration without storing a copy.
			$current = isset( $stored[ $environment ] ) ? self::decrypt( $stored[ $environment ] ) : array( 'api_key' => null, 'webhook_secret' => null );
			$pair = array(
				'api_key'        => '' !== $change['api_key'] ? $change['api_key'] : $current['api_key'],
				'webhook_secret' => '' !== $change['webhook_secret'] ? $change['webhook_secret'] : $current['webhook_secret'],
			);
			if ( ! self::validKey( $pair['api_key'] ?? self::serverValue( 'RAIMS_WC_API_KEY' ) )
				|| ( null !== $pair['webhook_secret'] && '' !== $pair['webhook_secret'] && ! self::validSecret( $pair['webhook_secret'] ) ) ) {
				return 'invalid_' . $environment;
			}
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$next[ $environment ] = base64_encode( $nonce . sodium_crypto_secretbox( wp_json_encode( $pair ), $nonce, self::key() ) );
		}

		return $next === $stored || update_option( self::OPTION, $next, false ) ? '' : 'storage_failed';
	}

	/** @return array{api_key:?string, webhook_secret:?string} */
	private static function decrypt( #[\SensitiveParameter] mixed $value ): array {
		if ( ! is_string( $value ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return self::emptyPair();
		}
		$bytes = base64_decode( $value, true );
		$size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
		if ( false === $bytes || strlen( $bytes ) < $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return self::emptyPair();
		}
		$plain = sodium_crypto_secretbox_open( substr( $bytes, $size ), substr( $bytes, 0, $size ), self::key() );
		$pair = false === $plain ? null : json_decode( $plain, true );
		if ( ! is_array( $pair ) ) {
			return self::emptyPair();
		}
		foreach ( array( 'api_key', 'webhook_secret' ) as $field ) {
			if ( ! array_key_exists( $field, $pair ) || ( null !== $pair[ $field ] && ! is_string( $pair[ $field ] ) ) ) {
				return self::emptyPair();
			}
		}
		return $pair;
	}

	private static function key(): string {
		return hash_hmac( 'sha256', 'raims-woocommerce:credentials:v1', wp_salt( 'auth' ), true );
	}

	private static function emptyPair(): array {
		return array( 'api_key' => '', 'webhook_secret' => '' );
	}

	private static function serverValue( string $name ): string {
		$value = defined( $name ) ? constant( $name ) : getenv( $name );
		return is_string( $value ) ? $value : '';
	}
}
