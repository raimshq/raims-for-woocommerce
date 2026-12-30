# Raims para WooCommerce

Receba Pix e boleto no checkout clássico ou em blocos. Depois de finalizar o pedido, o cliente vê o QR Code e o Pix Copia e Cola ou a linha digitável e o vencimento do boleto. O WooCommerce confirma o pagamento pela API da Raims ao receber um webhook assinado ou durante a conciliação.

## Requisitos

| Componente | Requisito |
| --- | --- |
| WordPress | 6.9 ou superior |
| WooCommerce | 9.9 ou superior, com a moeda da loja em reais (BRL). O plugin é compatível com HPOS. |
| PHP | 8.2 ou superior. Habilite a extensão Sodium para salvar as credenciais no painel. |
| Conta Raims | Conta com acesso aos meios de pagamento escolhidos e uma chave de API do ambiente da loja. |
| Conectividade | A loja precisa acessar `https://api.raims.com` e expor a URL HTTPS pública do webhook para receber atualizações de pagamento. |

## Instalação

1. Baixe o ZIP de instalação na [página de versões do GitHub](https://github.com/raimshq/raims-for-woocommerce/releases).
2. No painel do WordPress, vá a **Plugins → Adicionar novo → Enviar plugin**, selecione o ZIP e ative **Raims para WooCommerce**.
3. Em **WooCommerce → Configurações → Pagamentos**, abra **Pix Raims** ou **Boleto Raims** e selecione **Conta e webhooks**. Selecione **Sandbox**, informe a chave desse ambiente, salve e clique em **Testar conexão**.
4. Clique em **Configurar webhook** ou cadastre manualmente o destino na Raims e salve o segredo em **Conta e webhooks**. Envie um webhook de teste e confira a confirmação assinada nessa mesma tela.
5. Em **Meios de pagamento**, ative Pix, boleto ou ambos. Ajuste o nome e a descrição de cada meio. Para boleto, configure o prazo de vencimento, que é de 3 dias por padrão e aceita de 1 a 30 dias.
6. Finalize um pedido de teste e confira as instruções na página de confirmação. Simule o pagamento no Sandbox e confirme a baixa no WooCommerce. Quando for operar com clientes, selecione **Produção** e configure a chave e o webhook desse ambiente.

Pix e boleto compartilham o ambiente e as credenciais da loja. Cada meio pode ser habilitado ou desabilitado separadamente. Se você instalou um ZIP anterior na pasta `raims-woocommerce`, desative essa cópia antes de ativar o plugin instalado na pasta `raims-for-woocommerce`. O WooCommerce reaproveita as configurações dos meios de pagamento e os pedidos existentes.

### Onde o cliente paga

Na aba **Meios de pagamento**, a opção **Na loja** exibe as instruções de Pix e boleto na página do pedido. Selecione **No checkout da Raims** para enviar o comprador à Raims depois de finalizar o pedido. A escolha vale para Pix e boleto e entra em vigor para novas tentativas.

No modo **No checkout da Raims**, o comprador segue para o link da cobrança assim que a API o devolve, mesmo que a emissão esteja pendente. Se o link estiver indisponível, o checkout informa que não foi possível abri-lo. Ao tentar novamente, a loja reaproveita a mesma cobrança. O retorno à loja usa o endereço HTTPS de confirmação do pedido quando aceito pela API. Um boleto emitido continua aguardando pagamento até a confirmação pela Raims.

Em Produção, a aba **Meios de pagamento** mostra a cota mensal de boletos quando a API devolve o saldo. O checkout oculta boleto para novas emissões quando a cota se esgota. Se nenhum meio estiver disponível, o checkout informa que o boleto está temporariamente indisponível. Se a última vaga for ocupada durante a compra, o comprador pode escolher outro meio disponível depois de encerrada a tentativa anterior.

## Permissões da chave da API

Conceda somente as permissões das operações que a loja usa. O teste de conexão confere o acesso de leitura ao contexto da conta, aos clientes e às cobranças. A emissão, a configuração automática do webhook e o estorno dependem das permissões de escrita correspondentes.

| Operação | Acesso necessário na Raims |
| --- | --- |
| Emitir Pix e boleto | Consultar o contexto da conta, consultar e cadastrar clientes, criar e consultar cobranças e consultar comprovantes. A emissão de boleto também pode precisar completar os dados de cobrança de um cliente já cadastrado. |
| Configurar webhook pelo WordPress | Consultar, criar e atualizar destinos. Para enviar o teste e consultar o status, permita também testar o destino e consultar a saúde do webhook. |
| Estornar Pix pelo WooCommerce | Consultar a elegibilidade da cobrança, solicitar o estorno e consultar o resultado. |

O painel usa a extensão Sodium do PHP para armazenar as credenciais criptografadas. Se os salts de autenticação do WordPress mudarem, cadastre novamente o par. Instalações com `RAIMS_WC_API_KEY` e `RAIMS_WC_WEBHOOK_SECRET` no servidor continuam usando esse par nos ambientes sem credenciais salvas no painel.

## Dados do cliente e privacidade

Pix e boleto exigem CPF numérico ou CNPJ numérico ou alfanumérico. O plugin valida os dígitos verificadores e consulta o cadastro existente antes de criar um cliente. Ele envia o documento à Raims para a emissão e guarda no pedido a referência da cobrança, sem gravar o documento nos metadados do plugin.

Boleto também exige nome, e-mail e endereço de cobrança brasileiro completo, incluindo o número. Se o endereço de cobrança de um cliente já cadastrado divergir do endereço do checkout, confira o cadastro na Raims ou escolha outro meio de pagamento. A emissão do boleto usa o endereço do cadastro.

A integração também troca com a Raims os identificadores de cliente e cobrança, a referência do pedido, o valor, o vencimento e o meio de pagamento. Para configurar o webhook, envia o endereço público da loja e a lista de eventos. Para estorno Pix, envia o valor e o motivo, quando informado. [Termos da Raims](https://raims.com/en/terms) · [Política de privacidade da Raims](https://raims.com/en/privacy)

No modo hospedado, o plugin solicita o link da cobrança e, quando elegível, envia a URL de confirmação do pedido para permitir a volta à loja.

## Idioma

O painel da Raims acompanha o idioma do perfil do WordPress, e o checkout acompanha o idioma da loja. O plugin inclui português do Brasil e inglês dos Estados Unidos. Para outros idiomas, o texto padrão é em português do Brasil. Os nomes e descrições personalizados no checkout são exibidos como foram cadastrados.

## Aparência do pagamento

Em **WooCommerce → Configurações → Pagamentos**, gerencie Pix ou boleto Raims e abra **Aparência do pagamento**. A opção **Adaptar ao tema da loja** é o padrão e usa o estilo de título e botão do tema. Selecione **Estilo Raims** para usar o botão e o título da Raims. A escolha vale para Pix e boleto, nas páginas de confirmação e de detalhes do pedido.

É possível incluir estas variáveis no CSS adicional da loja ou no tema filho.

```css
.raims-wc-payment {
	--raims-wc-payment-background: transparent;
	--raims-wc-payment-border: currentColor;
	--raims-wc-payment-divider: currentColor;
	--raims-wc-payment-radius: .75rem;
	--raims-wc-payment-padding: 1.25rem;
	--raims-wc-payment-qr-size: 13rem;
}
```

O QR Code tem fundo branco nos dois modos. Para personalizar a cor do botão no **Estilo Raims**, use `--raims-wc-payment-action`. No modo adaptado, o botão usa as classes `wp-element-button` e `button`.

## Webhook

Na configuração automática, use uma URL HTTPS pública e uma chave com acesso a consultar e gerenciar webhooks. Para cadastrar o destino manualmente, copie a **URL do webhook** exibida em **Conta e webhooks**. Em uma instalação padrão ela tem o formato `https://loja.example/wp-json/raims-woocommerce/v1/webhook`. A URL exibida já inclui a subpasta quando o WordPress está instalado em uma. Cadastre o destino no mesmo ambiente selecionado na loja e salve o segredo desse webhook no WooCommerce. Selecione os eventos necessários.

- `charge.paid`
- `charge.failed`, `charge.canceled` e `charge.expired`
- `charge.payment_instructions_available` e `charge.payment_instructions_failed`
- `refund.completed`

Use **Enviar webhook de teste** para verificar a chegada de um evento assinado. Consulte o estado das entregas com **Consultar status do webhook**.

Se você recriar o webhook no Dashboard da Raims, salve no WooCommerce o segredo do novo destino. Clique em **Configurar webhook** e faça um teste de entrega.

Se uma credencial estiver configurada no servidor, deixe seu campo em branco para continuar usando o valor do servidor ao salvar a outra credencial pelo painel.

Na atualização do plugin, use **Configurar webhook** para adicionar os eventos que faltam ou selecione-os manualmente na Raims. O receptor grava a entrega antes de responder. O Action Scheduler processa as entregas com o WP-Cron da loja. Consulte a origem `raims-woocommerce` nos logs quando o processamento precisar de nova tentativa.

Se uma entrega esgotar as tentativas, a configuração do ambiente mostra a quantidade de eventos com falha. Use **Reprocessar eventos com falha** para devolvê-los à fila em lotes de até 50.

## Operação de pedidos

O pedido fica pendente durante a emissão e a confirmação do pagamento. Se a emissão demorar, a página e o Action Scheduler consultam a mesma cobrança. A conciliação verifica se o pagamento corresponde ao pedido antes de dar baixa.

Se a Raims confirmar um pagamento acima do valor do boleto, o pedido fica em revisão e recebe uma nota para o lojista conferir o valor recebido.

Uma emissão rejeitada volta ao checkout com uma mensagem de erro. Se a resposta for inconclusiva, a conciliação procura a cobrança pela referência original. Se ainda houver dúvida ao fim do prazo de reenvio, confira a referência na Raims antes de cobrar novamente. Uma confirmação recebida após o cancelamento gera uma nota de revisão e mantém o pedido cancelado.

Na edição do pedido, use **Consultar pagamento Raims** para conciliar na hora e **Reenviar instruções de pagamento Raims** para enviar ao cliente o link do pedido enquanto a cobrança estiver disponível. Os erros de consulta aparecem em **WooCommerce → Status → Logs**, na origem `raims-woocommerce`.

Para devolver parte ou todo o saldo disponível de um Pix, informe o valor em **Pagamento Raims** e clique em **Solicitar estorno Raims**. A chave precisa ter acesso a estornos e a API precisa indicar que a cobrança é elegível. O WooCommerce registra a devolução após a confirmação da Raims. O ajuste de estoque é feito separadamente no pedido.

Se a Raims recusar o acesso no primeiro envio, corrija a credencial ou as permissões indicadas no pedido antes de solicitar o estorno novamente.

Se o saldo reembolsável mudar e a Raims recusar o valor no primeiro envio, confira o saldo atualizado antes de enviar outro valor.

Se a Raims recusar o primeiro envio por falta de saldo disponível na conta, o pedido permite uma nova solicitação depois que o saldo for recomposto.

Devoluções confirmadas na Raims também aparecem no pedido pago após a entrega de `refund.completed`. Se a primeira confirmação já encontrar a cobrança devolvida, o pedido indica revisão. Use **Consultar estorno Raims** para conferir uma solicitação que atingiu o limite de consultas automáticas.

Se já houver um reembolso manual sem vínculo com a Raims no pedido, a confirmação de um novo estorno vai para revisão. Confira os lançamentos no WooCommerce e na Raims antes de fazer outro ajuste.

Se um lançamento do pedido já corresponder ao estorno confirmado, selecione-o em **Pagamento Raims** e clique em **Vincular reembolso existente**. O plugin confere o estorno na API e encerra a revisão usando o lançamento selecionado. A opção também fica disponível para estornos iniciados no Dashboard da Raims.

## Diagnóstico

| Sintoma | O que conferir |
| --- | --- |
| Pix ou boleto ausente no checkout | Confira se o método está ativo, se a moeda é BRL e se há uma chave e um segredo de webhook configurados para o ambiente selecionado. Em **Conta e webhooks**, veja se o teste de conexão apontou acesso negado. |
| Webhook de teste não chega | Confirme a URL pública HTTPS, o ambiente, o destino ativo na Raims e o segredo do webhook salvo no WooCommerce. A rota do webhook precisa receber POST sem passar por uma tela de login. |
| Entrega concluída na Raims, mas pedido ainda pendente | Abra o pedido e use **Consultar pagamento Raims**. Confira a fila de ações agendadas e o log `raims-woocommerce`. O recebimento do webhook e o processamento do pedido são etapas distintas. |
| Estorno solicitado, mas sem lançamento no WooCommerce | Use **Consultar estorno Raims** e confira o estado na Raims antes de tentar outro estorno. O lançamento no WooCommerce só é criado após a confirmação. |

## Desenvolvimento local

Na raiz do código-fonte, instale o SDK PHP e gere o autoload do Composer.

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
```

Para empacotar a instalação, use a pasta `raims-for-woocommerce` como diretório raiz do ZIP. Inclua `vendor`, `assets`, `includes`, `languages`, `raims-woocommerce.php`, `readme.txt`, `composer.json`, `composer.lock` e o arquivo de licença. Os pacotes na página de versões já incluem as dependências. O ZIP automático de código-fonte do GitHub exige a instalação das dependências pelo Composer antes da ativação.

Use uma credencial Sandbox ou um transporte de teste que implemente o contrato da API Pública da Raims. O plugin usa o SDK PHP oficial via HTTP do WordPress e recusa credenciais de Produção quando `WP_ENVIRONMENT_TYPE` está como `local`. Para exercitar a entrega real de webhooks, forneça uma rota HTTPS do ambiente de teste acessível à Raims.

## Suporte e licença

Para dúvidas sobre credenciais, pagamentos ou webhooks, use o [suporte da Raims](https://raims.com/en/help). Ao reportar um erro, informe as versões do WordPress, do WooCommerce, do PHP e do plugin, o ambiente e o código de erro. Remova chaves, segredos e dados dos clientes antes de compartilhar logs.

[Documentação da API](https://docs.raims.com/) · [Chaves de API](https://docs.raims.com/integracoes/chaves-api) · [Webhooks](https://docs.raims.com/integracoes/webhooks) · [SDK PHP da Raims](https://github.com/raimshq/raims-php)

O plugin é distribuído sob a licença [GPL-3.0-or-later](LICENSE.txt).
