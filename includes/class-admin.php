<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

use WC_Admin_Settings;

final class Admin {

	public const METHODS_TAB = 'methods';
	public const ACCOUNT_TAB = 'account';
	public const APPEARANCE_TAB = 'appearance';
	public const TAB_FIELD = 'raims_wc_settings_tab';

	private const SAVE_ACTION = 'raims_wc_save_credentials';
	private const TEST_ACTION = 'raims_wc_test_connection';

	public static function settingsUrl( string $tab = self::METHODS_TAB ): string {
		return add_query_arg(
			array( 'page' => 'wc-settings', 'tab' => 'checkout', 'section' => Payment::GATEWAY_ID, 'raims_view' => $tab ),
			admin_url( 'admin.php' )
		);
	}

	private static function activeTab(): string {
		$tab = self::queryKey( 'raims_view' );
		return in_array( $tab, array( self::ACCOUNT_TAB, self::APPEARANCE_TAB ), true ) ? $tab : self::METHODS_TAB;
	}

	private static function queryKey( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only setting selectors. Actions check their nonce separately.
		return is_string( $_GET[ $key ] ?? null ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	public static function enqueueStyles( string $hook ): void {
		if ( 'woocommerce_page_wc-settings' !== $hook || 'checkout' !== self::queryKey( 'tab' )
			|| ! in_array( self::queryKey( 'section' ), array( Payment::GATEWAY_ID, Payment::BOLETO_ID ), true ) ) {
			return;
		}

		$plugin = dirname( __DIR__ );
		wp_enqueue_style( 'raims-wc-admin', plugins_url( 'assets/css/admin.css', $plugin . '/raims-woocommerce.php' ), array(), (string) filemtime( $plugin . '/assets/css/admin.css' ) );
	}

	/** Settings shortcut adapted from the WooCommerce gateway reference. */
	public static function pluginActionLinks( array $links ): array {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::settingsUrl() ) . '">' . esc_html__( 'Configurações', 'raims-for-woocommerce' ) . '</a>' );
		}
		return $links;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		$pix = $gateways[ Payment::GATEWAY_ID ];
		$boleto = $gateways[ Payment::BOLETO_ID ];
		$tab = self::activeTab();
		$tabs = array(
			self::METHODS_TAB => __( 'Meios de pagamento', 'raims-for-woocommerce' ),
			self::ACCOUNT_TAB => __( 'Conta e webhooks', 'raims-for-woocommerce' ),
			self::APPEARANCE_TAB => __( 'Aparência do pagamento', 'raims-for-woocommerce' ),
		);
		?>
		<div class="raims-wc-settings">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout' ) ); ?>"><?php esc_html_e( 'Voltar para pagamentos', 'raims-for-woocommerce' ); ?></a>
			<h2><?php esc_html_e( 'Raims', 'raims-for-woocommerce' ); ?></h2>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Configurações da Raims', 'raims-for-woocommerce' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::settingsUrl( $key ) ); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<input type="hidden" name="<?php echo esc_attr( self::TAB_FIELD ); ?>" value="<?php echo esc_attr( $tab ); ?>">
			<?php if ( self::ACCOUNT_TAB === $tab ) : ?>
				<?php self::renderAccount( $pix ); ?>
			<?php elseif ( self::APPEARANCE_TAB === $tab ) : ?>
				<div class="raims-wc-settings-card">
					<table class="form-table" role="presentation">
						<tbody><?php $pix->generate_settings_html( $pix->panelFields( $tab ) ); ?></tbody>
					</table>
				</div>
			<?php else : ?>
				<?php $shared_fields = array_intersect_key( $pix->panelFields( $tab ), array( 'checkout_location' => true ) ); ?>
				<div class="raims-wc-settings-card">
					<table class="form-table" role="presentation">
						<tbody><?php $pix->generate_settings_html( $shared_fields ); ?></tbody>
					</table>
					<?php $limits = Api::boletoLimits( $pix->environment() ); ?>
					<?php if ( null !== $limits ) : ?>
						<p><?php
							/* translators: 1: number of remaining boletos, 2: monthly issuance limit. */
							printf( esc_html__( 'Cota mensal de boletos disponível (%1$s de %2$s).', 'raims-for-woocommerce' ), esc_html( number_format_i18n( $limits['remaining'] ) ), esc_html( number_format_i18n( $limits['monthly_limit'] ) ) );
						?></p>
					<?php endif; ?>
				</div>
				<div class="raims-wc-settings-grid">
					<?php foreach ( array( $pix, $boleto ) as $gateway ) : ?>
						<section class="raims-wc-settings-card" aria-labelledby="<?php echo esc_attr( 'raims-settings-' . $gateway->id ); ?>">
							<h3 id="<?php echo esc_attr( 'raims-settings-' . $gateway->id ); ?>"><?php echo esc_html( $gateway->get_method_title() ); ?></h3>
							<table class="form-table" role="presentation">
								<tbody><?php $gateway->generate_settings_html( array_diff_key( $gateway->panelFields( $tab ), $shared_fields ) ); ?></tbody>
							</table>
						</section>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function savePanel(): bool {
		$tab = self::activeTab();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The WooCommerce settings save action already verified its nonce.
		$submitted = is_string( $_POST[ self::TAB_FIELD ] ?? null ) ? sanitize_key( wp_unslash( $_POST[ self::TAB_FIELD ] ) ) : '';
		if ( ! current_user_can( 'manage_woocommerce' ) || $tab !== $submitted ) {
			return false;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();
		$pix = $gateways[ Payment::GATEWAY_ID ];
		if ( self::ACCOUNT_TAB === $tab ) {
			return self::save() && $pix->savePanelFields( $tab );
		}
		if ( self::APPEARANCE_TAB === $tab ) {
			return $pix->savePanelFields( $tab );
		}

		$pix_saved = $pix->savePanelFields( $tab );
		$boleto_saved = $gateways[ Payment::BOLETO_ID ]->savePanelFields( $tab );
		return $pix_saved || $boleto_saved;
	}

	private static function renderAccount( Gateway $gateway ): void {
		$status_key = self::statusKey();
		$result = get_transient( $status_key );
		if ( is_array( $result ) ) {
			delete_transient( $status_key );
		}
		$labels = self::environmentLabels();
		$selected = $gateway->get_option( 'environment', 'sandbox' );
		?>
		<section class="raims-wc-settings-card raims-wc-settings-account" aria-labelledby="raims-settings-connection">
			<h3 id="raims-settings-connection"><?php esc_html_e( 'Conecte sua conta Raims', 'raims-for-woocommerce' ); ?></h3>
			<table class="form-table" role="presentation">
				<tbody><?php $gateway->generate_settings_html( $gateway->panelFields( self::ACCOUNT_TAB ) ); ?></tbody>
			</table>
			<p><?php esc_html_e( 'Salve a chave da API do ambiente desejado. Configure o webhook pelo painel ou informe o segredo de um webhook cadastrado na Raims.', 'raims-for-woocommerce' ); ?></p>
			<p><a href="https://docs.raims.com/integracoes/chaves-api" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Como criar uma chave de API', 'raims-for-woocommerce' ); ?></a></p>
		</section>
		<?php wp_nonce_field( self::SAVE_ACTION, 'raims_wc_credentials_nonce', false ); ?>
		<div class="raims-wc-settings-grid">
		<?php foreach ( $labels as $environment => $label ) : ?>
			<?php
			$ready = Api::configured( $environment );
			$saved = Credentials::hasSaved( $environment );
			$restricted = 'production' === $environment && 'local' === wp_get_environment_type();
			$test_url = wp_nonce_url( add_query_arg( array( 'action' => self::TEST_ACTION, 'environment' => $environment ), admin_url( 'admin-post.php' ) ), self::TEST_ACTION . '_' . $environment );
			?>
			<fieldset class="raims-wc-settings-card raims-wc-settings-credentials">
				<legend><strong><?php echo esc_html( $label ); ?></strong><?php if ( $environment === $selected ) : ?> <span><?php esc_html_e( '(selecionado)', 'raims-for-woocommerce' ); ?></span><?php endif; ?></legend>
				<?php if ( $restricted ) : ?>
					<p><?php esc_html_e( 'A conexão de Produção está indisponível nesta instalação local.', 'raims-for-woocommerce' ); ?></p>
				<?php elseif ( $ready && $saved && Credentials::usesServerKey( $environment ) ) : ?>
					<p><?php esc_html_e( 'Chave da API configurada no servidor. Segredo do webhook salvo no painel.', 'raims-for-woocommerce' ); ?></p>
				<?php elseif ( $ready && $saved && Credentials::usesServerSecret( $environment ) ) : ?>
					<p><?php esc_html_e( 'Chave da API salva no painel. Segredo do webhook configurado no servidor.', 'raims-for-woocommerce' ); ?></p>
				<?php elseif ( $ready ) : ?>
					<p><?php echo esc_html( $saved ? __( 'Credenciais salvas no painel.', 'raims-for-woocommerce' ) : __( 'Credenciais configuradas no servidor.', 'raims-for-woocommerce' ) ); ?></p>
				<?php endif; ?>
				<?php foreach ( array( 'api_key' => __( 'Chave da API', 'raims-for-woocommerce' ), 'webhook_secret' => __( 'Segredo do webhook', 'raims-for-woocommerce' ) ) as $field => $field_label ) : ?>
					<?php $id = 'raims_' . $environment . '_' . $field; ?>
					<p><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field_label ); ?></label><br>
					<input id="<?php echo esc_attr( $id ); ?>" class="regular-text" type="password" autocomplete="new-password" spellcheck="false" maxlength="512" name="raims_credentials[<?php echo esc_attr( $environment ); ?>][<?php echo esc_attr( $field ); ?>]" <?php disabled( $restricted ); ?>></p>
				<?php endforeach; ?>
				<?php if ( $saved ) : ?>
					<p><?php esc_html_e( 'Deixe o campo em branco para manter o valor atual.', 'raims-for-woocommerce' ); ?></p>
					<p><label><input type="checkbox" name="raims_credentials[<?php echo esc_attr( $environment ); ?>][clear]" value="1" <?php disabled( $restricted ); ?>> <?php esc_html_e( 'Remover as credenciais salvas neste ambiente', 'raims-for-woocommerce' ); ?></label></p>
				<?php elseif ( $ready ) : ?>
					<p><?php esc_html_e( 'Deixe o campo em branco para manter o valor atual do servidor.', 'raims-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php if ( ! $restricted ) : ?>
					<p><a class="button" href="<?php echo esc_url( $test_url ); ?>"><?php esc_html_e( 'Testar conexão', 'raims-for-woocommerce' ); ?></a></p>
					<?php self::renderPermissions( $environment ); ?>
					<?php WebhookSetup::render( $environment ); ?>
				<?php endif; ?>
				<?php if ( is_array( $result ) && ( $result['environment'] ?? null ) === $environment ) : ?>
					<p role="status"><strong><?php echo esc_html( self::testMessage( $result['status'] ?? '' ) ); ?></strong></p>
				<?php endif; ?>
			</fieldset>
		<?php endforeach; ?>
		</div>
		<section class="raims-wc-settings-card raims-wc-settings-account" aria-labelledby="raims-settings-webhook">
			<h3 id="raims-settings-webhook"><?php esc_html_e( 'Webhook de pagamento', 'raims-for-woocommerce' ); ?></h3>
			<p><?php esc_html_e( 'Cadastre a URL abaixo na Raims para que o WooCommerce receba as atualizações da cobrança.', 'raims-for-woocommerce' ); ?> <a href="https://docs.raims.com/integracoes/webhooks" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Como configurar o webhook', 'raims-for-woocommerce' ); ?></a></p>
			<p><label for="raims_wc_webhook_url"><?php esc_html_e( 'URL do webhook', 'raims-for-woocommerce' ); ?></label><br>
			<input id="raims_wc_webhook_url" type="url" class="large-text code" readonly value="<?php echo esc_url( rest_url( 'raims-woocommerce/v1/webhook' ) ); ?>"></p>
			<p><?php esc_html_e( 'Eventos da Raims', 'raims-for-woocommerce' ); ?> <code><?php echo esc_html( implode( ', ', Webhook::EVENTS ) ); ?></code></p>
		</section>
		<?php
	}

	public static function save(): bool {
		if ( ! isset( $_POST['raims_wc_credentials_nonce'] ) ) {
			return true;
		}
		$nonce = is_string( $_POST['raims_wc_credentials_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['raims_wc_credentials_nonce'] ) ) : '';
		if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( $nonce, self::SAVE_ACTION ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read each credential as an exact string and validate its format in Credentials::save().
		$input = $_POST['raims_credentials'] ?? array();
		$changes = array();
		foreach ( Credentials::ENVIRONMENTS as $environment ) {
			if ( ( 'production' === $environment && 'local' === wp_get_environment_type() ) || ! is_array( $input[ $environment ] ?? null ) ) {
				continue;
			}
			$fields = $input[ $environment ];
			$changes[ $environment ] = array(
				'api_key'        => self::value( $fields['api_key'] ?? '' ),
				'webhook_secret' => self::value( $fields['webhook_secret'] ?? '' ),
				'clear'          => '1' === ( $fields['clear'] ?? '' ),
			);
			if ( ( $changes[ $environment ]['clear'] || '' !== $changes[ $environment ]['webhook_secret'] )
				&& ! WebhookSetup::rememberLinkedSecret( $environment ) ) {
				WC_Admin_Settings::add_error( __( 'Não foi possível salvar as credenciais da Raims.', 'raims-for-woocommerce' ) );
				return false;
			}
		}

		$error = Credentials::save( $changes );
		if ( '' === $error ) {
			return true;
		}
		if ( str_starts_with( $error, 'invalid_' ) ) {
			$environment = substr( $error, strlen( 'invalid_' ) );
			/* translators: %s: payment environment. */
			WC_Admin_Settings::add_error( sprintf( __( 'Confira a chave da API e, se informado, o segredo do webhook de %s.', 'raims-for-woocommerce' ), self::environmentLabels()[ $environment ] ) );
		} else {
			WC_Admin_Settings::add_error( 'storage_unavailable' === $error ? __( 'O PHP precisa da extensão Sodium para salvar as credenciais pelo painel.', 'raims-for-woocommerce' ) : __( 'Não foi possível salvar as credenciais da Raims.', 'raims-for-woocommerce' ) );
		}
		return false;
	}

	public static function testConnection(): void {
		$environment = self::queryKey( 'environment' );
		if ( ! in_array( $environment, Credentials::ENVIRONMENTS, true ) || ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Você não pode testar esta conexão.', 'raims-for-woocommerce' ), '', 403 );
		}
		check_admin_referer( self::TEST_ACTION . '_' . $environment );
		$status = 'incomplete';
		if ( 'production' === $environment && 'local' === wp_get_environment_type() ) {
			$status = 'local_only';
		} elseif ( Api::hasKey( $environment ) ) {
			$fingerprint = self::credentialFingerprint( $environment );
			try {
				$checks = ( new Api( $environment, 5.0 ) )->checkReadPermissions();
				self::savePermissions( $environment, $fingerprint, $checks );
				$status = 'connected';
			} catch ( ApiFailure $error ) {
				$status = 'RAIMS_ACCOUNT_CONTEXT_MISMATCH' === $error->apiCode ? 'mismatch' : 'failed';
				if ( 'mismatch' === $status || in_array( $error->httpStatus, array( 401, 403 ), true ) ) {
					self::savePermissions( $environment, $fingerprint, array( 'account' => 'denied' ) );
				}
			}
		}
		set_transient( self::statusKey(), array( 'environment' => $environment, 'status' => $status ), MINUTE_IN_SECONDS );
		wp_safe_redirect( self::settingsUrl( self::ACCOUNT_TAB ) );
		exit;
	}

	public static function checkoutBlocked( string $environment ): bool {
		$checks = self::permissions( $environment );
		foreach ( array( 'account', 'customers', 'charges' ) as $resource ) {
			if ( 'denied' === ( $checks[ $resource ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	private static function credentialFingerprint( string $environment ): string {
		return hash_hmac( 'sha256', Credentials::get( $environment )['api_key'], wp_salt( 'auth' ) );
	}

	private static function permissions( string $environment ): array {
		$saved = get_option( 'raims_wc_permissions_' . $environment, array() );
		return is_array( $saved ) && ( $saved['fingerprint'] ?? '' ) === self::credentialFingerprint( $environment )
			&& is_array( $saved['checks'] ?? null ) ? $saved['checks'] : array();
	}

	private static function savePermissions( string $environment, string $fingerprint, array $checks ): void {
		$previous = self::permissions( $environment );
		foreach ( $checks as $resource => $status ) {
			if ( 'unavailable' === $status && 'denied' === ( $previous[ $resource ] ?? null ) ) {
				$checks[ $resource ] = 'denied';
			}
		}
		update_option( 'raims_wc_permissions_' . $environment, array( 'fingerprint' => $fingerprint, 'checks' => $checks ), false );
	}

	private static function renderPermissions( string $environment ): void {
		$checks = self::permissions( $environment );
		if ( $checks ) {
			$labels = array(
				'account' => __( 'Contexto da conta', 'raims-for-woocommerce' ),
				'customers' => __( 'Consulta de clientes', 'raims-for-woocommerce' ),
				'charges' => __( 'Consulta de cobranças e comprovantes', 'raims-for-woocommerce' ),
				'webhooks' => __( 'Consulta de webhooks', 'raims-for-woocommerce' ),
				'refunds' => __( 'Consulta de estornos', 'raims-for-woocommerce' ),
			);
			echo '<ul>';
			foreach ( $labels as $resource => $label ) {
				$result = match ( $checks[ $resource ] ?? '' ) {
					'ok' => __( 'Confirmada', 'raims-for-woocommerce' ),
					'denied' => __( 'Acesso recusado', 'raims-for-woocommerce' ),
					'unavailable' => __( 'Consulta indisponível', 'raims-for-woocommerce' ),
					default => __( 'Pendente de verificação', 'raims-for-woocommerce' ),
				};
				printf( '<li>%s · <strong>%s</strong></li>', esc_html( $label ), esc_html( $result ) );
			}
			echo '</ul>';
			if ( self::checkoutBlocked( $environment ) ) {
				echo '<p><strong>' . esc_html__( 'Confira o acesso à conta, aos clientes ou às cobranças e teste novamente para liberar o checkout.', 'raims-for-woocommerce' ) . '</strong></p>';
			}
		}
		echo '<p>' . esc_html__( 'Confira também as permissões de escrita da chave na Raims. Pix e boleto precisam cadastrar clientes e criar cobranças. Para boleto, permita atualizar os dados do cliente. A configuração automática precisa criar, atualizar e testar webhooks. O estorno Pix precisa criar estornos.', 'raims-for-woocommerce' ) . '</p>';
	}

	private static function testMessage( string $status ): string {
		return match ( $status ) {
			'connected'  => __( 'Conexão confirmada. Confira o resultado de cada consulta abaixo.', 'raims-for-woocommerce' ),
			'incomplete' => __( 'Salve a chave da API para testar a conexão.', 'raims-for-woocommerce' ),
			'mismatch'   => __( 'A chave da API pertence a outro ambiente ou a uma conta que não opera em reais.', 'raims-for-woocommerce' ),
			'local_only' => __( 'A conexão de Produção está indisponível nesta instalação local.', 'raims-for-woocommerce' ),
			default      => __( 'Não foi possível conectar à API. Confira a chave, as permissões e a conexão da loja.', 'raims-for-woocommerce' ),
		};
	}

	private static function statusKey(): string {
		return 'raims_wc_connection_test_' . get_current_user_id();
	}

	private static function value( #[\SensitiveParameter] mixed $value ): string {
		return is_string( $value ) ? trim( wp_unslash( $value ) ) : '';
	}

	private static function environmentLabels(): array {
		return array( 'sandbox' => __( 'Sandbox', 'raims-for-woocommerce' ), 'production' => __( 'Produção', 'raims-for-woocommerce' ) );
	}
}
