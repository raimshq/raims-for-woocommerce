<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

final class WebhookSetup {

	private const ACTION = 'raims_wc_webhook_setup';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'submit' ) );
	}

	public static function render( string $environment ): void {
		$linked = get_option( self::option( $environment ), array() );
		$test = get_option( self::option( $environment ) . '_verified', array() );
		$result = get_transient( self::resultKey( $environment ) );
		if ( is_string( $result ) ) {
			delete_transient( self::resultKey( $environment ) );
			printf( '<p role="status"><strong>%s</strong></p>', esc_html( self::message( $result ) ) );
		}
		if ( ! empty( $linked['id'] ) ) {
			printf( '<p>%s <code>%s</code></p>', esc_html__( 'Último webhook vinculado', 'raims-for-woocommerce' ), esc_html( $linked['id'] ) );
		}
		if ( ! empty( $test['at'] ) && ( $linked['id'] ?? '' ) === ( $test['id'] ?? null ) ) {
			printf( '<p>%s <strong>%s</strong></p>', esc_html__( 'Último teste assinado recebido', 'raims-for-woocommerce' ), esc_html( wp_date( 'd/m/Y H:i', $test['at'] ) ) );
		}
		$url = add_query_arg( array( 'action' => self::ACTION, 'environment' => $environment ), admin_url( 'admin-post.php' ) );
		wp_nonce_field( self::ACTION . '_' . $environment, 'raims_webhook_nonce_' . $environment, false );
		$buttons = array(
			'configure' => __( 'Configurar webhook', 'raims-for-woocommerce' ),
			'test'      => __( 'Enviar webhook de teste', 'raims-for-woocommerce' ),
			'health'    => __( 'Consultar status do webhook', 'raims-for-woocommerce' ),
		);
		foreach ( $buttons as $command => $label ) {
			printf( '<button class="button" type="submit" name="raims_webhook_command" value="%s" formaction="%s" formmethod="post">%s</button> ', esc_attr( $command ), esc_url( $url ), esc_html( $label ) );
		}
		$failed = WebhookInbox::failedCount( $environment );
		if ( $failed > 0 ) {
			/* translators: %s: number of failed webhook events. */
			$message = sprintf( _n( '%s evento com falha no processamento.', '%s eventos com falha no processamento.', $failed, 'raims-for-woocommerce' ), number_format_i18n( $failed ) );
			printf( '<p>%s</p><button class="button" type="submit" name="raims_webhook_command" value="retry_failed" formaction="%s" formmethod="post">%s</button>',
				esc_html( $message ), esc_url( $url ), esc_html__( 'Reprocessar eventos com falha', 'raims-for-woocommerce' ) );
		}
	}

	public static function submit(): void {
		$environment = is_string( $_GET['environment'] ?? null ) ? sanitize_key( wp_unslash( $_GET['environment'] ) ) : '';
		$command = is_string( $_POST['raims_webhook_command'] ?? null ) ? sanitize_key( wp_unslash( $_POST['raims_webhook_command'] ) ) : '';
		if ( ! current_user_can( 'manage_woocommerce' ) || ! in_array( $environment, Credentials::ENVIRONMENTS, true )
			|| ( 'production' === $environment && 'local' === wp_get_environment_type() )
			|| ! in_array( $command, array( 'configure', 'test', 'health', 'retry_failed' ), true ) ) {
			wp_die( esc_html__( 'Você não pode configurar este webhook.', 'raims-for-woocommerce' ), '', 403 );
		}
		check_admin_referer( self::ACTION . '_' . $environment, 'raims_webhook_nonce_' . $environment );
		try {
			$result = self::run( $environment, $command );
		} catch ( ApiFailure $error ) {
			$result = in_array( $error->httpStatus, array( 401, 403 ), true ) ? 'permissions' : 'api_error';
		}
		set_transient( self::resultKey( $environment ), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( Admin::settingsUrl( Admin::ACCOUNT_TAB ) );
		exit;
	}

	public static function run( string $environment, string $command ): string {
		if ( 'retry_failed' === $command ) {
			return match ( WebhookInbox::requeueFailed( $environment ) ) {
				null => 'queue_unavailable',
				0 => 'no_failed_events',
				default => 'events_requeued',
			};
		}
		if ( ! Api::hasKey( $environment ) ) {
			return 'missing_key';
		}
		$url = rest_url( 'raims-woocommerce/v1/webhook' );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! wp_http_validate_url( $url ) ) {
			return 'https_required';
		}
		$api = new Api( $environment );
		$context = $api->context();
		$found = $api->findWebhook( $url );
		$link_option = self::option( $environment );
		$previous = get_option( $link_option, array() );
		$target = hash( 'sha256', $context['company_id'] . '|' . $url );
		$creation_option = $link_option . '_creation_' . $target;
		$key = get_option( $creation_option, '' );
		if ( 'configure' !== $command && '' !== $key ) {
			return 'creation_pending';
		}
		$provisioning = 'configure' === $command && ( null === $found || '' !== $key );
		if ( $provisioning ) {
			$credentials = Credentials::get( $environment );
			if ( '' === $key ) {
				$previous_id = $context['company_id'] === ( $previous['company_id'] ?? null ) ? ( $previous['id'] ?? '' ) : '';
				// Concurrent requests for the same target and predecessor use the same key.
				$key = 'wc-webhook-create-' . hash( 'sha256', $target . '|' . $environment . '|' . $previous_id );
				update_option( $creation_option, $key, false );
				if ( $key !== get_option( $creation_option ) ) {
					return 'creation_storage_failed';
				}
			}
			try {
				$created = $api->createWebhook( $url, $key );
			} catch ( ApiFailure $error ) {
				if ( 409 === $error->httpStatus && 'WEBHOOK_DUPLICATE_ENDPOINT' === $error->apiCode ) {
					delete_option( $creation_option );
					return 'existing_secret_required';
				}
				throw $error;
			}
			$secret = $created['secret_key'] ?? '';
			$created_id = $created['id'] ?? '';
			if ( ! is_string( $created_id ) || ! preg_match( '/\Awhk_[A-Za-z0-9]{1,40}\z/', $created_id )
				|| $url !== ( $created['url'] ?? null ) || ! is_string( $secret ) || ! Credentials::validSecret( $secret ) ) {
				return 'storage_failed';
			}
			try {
				$found = $api->getWebhook( $created_id );
			} catch ( ApiFailure $error ) {
				if ( 404 === $error->httpStatus && 'NOT_FOUND' === $error->apiCode ) {
					// A replay can describe a deleted destination. The next explicit setup can create it again.
					update_option( $creation_option, 'wc-webhook-create-' . hash( 'sha256', $key . '|' . $created_id ), false );
					return 'missing_webhook';
				}
				throw $error;
			}
			if ( $created_id !== ( $found['id'] ?? null ) || $url !== ( $found['url'] ?? null ) ) {
				return 'webhook_needs_review';
			}
			if ( Credentials::get( $environment )['api_key'] !== $credentials['api_key']
				|| '' !== Credentials::save( array( $environment => array( 'api_key' => '', 'webhook_secret' => $secret, 'clear' => false ) ) ) ) {
				return 'storage_failed';
			}
		}
		$id = $found['id'] ?? '';
		if ( ! is_string( $id ) || ! preg_match( '/\Awhk_[A-Za-z0-9]{1,40}\z/', $id ) ) {
			return 'missing_webhook';
		}
		if ( ! Api::configured( $environment ) ) {
			return 'existing_secret_required';
		}
		$fingerprint = self::secretFingerprint( $environment );
		if ( ! $provisioning && ! empty( $previous['id'] )
			&& ( $id !== $previous['id'] || $context['company_id'] !== ( $previous['company_id'] ?? null ) ) ) {
			$previous_fingerprint = $previous['secret_fingerprint'] ?? null;
			if ( ! is_string( $previous_fingerprint ) || hash_equals( $previous_fingerprint, $fingerprint ) ) {
				return self::rememberLinkedSecret( $environment ) ? 'replacement_secret_required' : 'storage_failed';
			}
		}
		$missing_events = array_diff( Webhook::EVENTS, $found['events'] ?? array() );
		if ( 'configure' === $command && $missing_events && ! empty( $found['is_active'] ) && empty( $found['is_paused'] ) ) {
			$api->addWebhookEvents( $id, array_merge( $found['events'], $missing_events ) );
			$found = $api->getWebhook( $id );
			$missing_events = array_diff( Webhook::EVENTS, $found['events'] ?? array() );
		}
		if ( $id !== ( $found['id'] ?? null ) || $url !== ( $found['url'] ?? null )
			|| $missing_events || empty( $found['is_active'] ) || ! empty( $found['is_paused'] ) ) {
			return 'webhook_needs_review';
		}
		$link = array( 'id' => $id, 'company_id' => $context['company_id'], 'secret_fingerprint' => $fingerprint );
		update_option( $link_option, $link, false );
		if ( $link !== get_option( $link_option ) ) {
			return 'storage_failed';
		}
		if ( $provisioning && $key === get_option( $creation_option ) ) {
			delete_option( $creation_option );
		}
		if ( 'test' === $command ) {
			$api->testWebhook( $id );
			return 'test_queued';
		}
		if ( 'health' === $command ) {
			return 'health_' . ( $api->getWebhookHealth( $id )['status'] ?? 'unknown' );
		}
		return 'configured';
	}

	public static function rememberLinkedSecret( string $environment ): bool {
		$option = self::option( $environment );
		$link = get_option( $option, array() );
		if ( empty( $link['id'] ) || is_string( $link['secret_fingerprint'] ?? null ) ) {
			return true;
		}
		// Remember the effective secret of an older installation before the administrator changes it.
		$link['secret_fingerprint'] = self::secretFingerprint( $environment );
		update_option( $option, $link, false );
		return $link === get_option( $option );
	}

	private static function secretFingerprint( string $environment ): string {
		return hash_hmac( 'sha256', Api::getWebhookSecret( $environment ), wp_salt( 'auth' ) );
	}

	public static function observeTest( string $environment, array $event ): void {
		$id = $event['data']['id'] ?? '';
		$linked = get_option( self::option( $environment ), array() );
		if ( is_string( $id ) && '' !== $id && $id === ( $linked['id'] ?? null ) && 'webhook' === ( $event['data']['object'] ?? null ) ) {
			update_option( self::option( $environment ) . '_verified', array( 'id' => $id, 'at' => time() ), false );
		}
	}

	private static function option( string $environment ): string {
		return 'raims_wc_webhook_' . $environment;
	}
	private static function resultKey( string $environment ): string {
		return self::option( $environment ) . '_result_' . get_current_user_id();
	}
	private static function message( string $result ): string {
		return match ( $result ) {
			'configured' => __( 'Webhook vinculado. Envie um evento de teste para verificar a entrega.', 'raims-for-woocommerce' ),
			'test_queued' => __( 'Teste solicitado à Raims. Atualize a página depois que o evento chegar.', 'raims-for-woocommerce' ),
			'health_healthy' => __( 'A Raims informou que o webhook está saudável.', 'raims-for-woocommerce' ),
			'health_failing', 'health_disabled' => __( 'A Raims informou falha no webhook. Confira as entregas no painel da Raims.', 'raims-for-woocommerce' ),
			'health_unknown' => __( 'A Raims ainda não confirmou a saúde do webhook.', 'raims-for-woocommerce' ),
			'permissions' => __( 'A chave precisa de permissões para consultar e gerenciar webhooks.', 'raims-for-woocommerce' ),
			'missing_key' => __( 'Salve a chave da API antes de configurar o webhook.', 'raims-for-woocommerce' ),
			'https_required' => __( 'O cadastro automático exige uma URL HTTPS pública. Nesta loja, use a configuração manual ou um endereço de teste acessível à Raims.', 'raims-for-woocommerce' ),
			'missing_webhook' => __( 'Configure o webhook da loja primeiro.', 'raims-for-woocommerce' ),
			'existing_secret_required' => __( 'Já existe um webhook para esta URL. Informe o segredo do webhook existente.', 'raims-for-woocommerce' ),
			'replacement_secret_required' => __( 'O destino do webhook mudou na Raims. Salve o segredo do webhook atual e configure novamente.', 'raims-for-woocommerce' ),
			'webhook_needs_review' => __( 'Confira se o webhook está ativo e se recebe todos os eventos listados nesta página.', 'raims-for-woocommerce' ),
			'creation_pending' => __( 'Use Configurar webhook para concluir o cadastro antes de testar a entrega.', 'raims-for-woocommerce' ),
			'creation_storage_failed' => __( 'Não foi possível iniciar o cadastro do webhook. Tente configurar novamente.', 'raims-for-woocommerce' ),
			'storage_failed' => __( 'Não foi possível salvar o webhook ou o segredo no WooCommerce. Confira a integração e tente novamente.', 'raims-for-woocommerce' ),
			'events_requeued' => __( 'Os eventos com falha voltaram à fila. Se ainda houver falhas listadas, reprocesse o próximo lote.', 'raims-for-woocommerce' ),
			'no_failed_events' => __( 'Não há eventos com falha para reprocessar neste ambiente.', 'raims-for-woocommerce' ),
			'queue_unavailable' => __( 'Não foi possível reprocessar os eventos. Confira os logs do WooCommerce.', 'raims-for-woocommerce' ),
			default => __( 'Não foi possível concluir a operação do webhook.', 'raims-for-woocommerce' ),
		};
	}
}
