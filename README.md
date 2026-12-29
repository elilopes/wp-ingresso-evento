# WP Ingresso Eventos

Plugin WordPress para gestão de eventos, venda de ingressos e mesas, gateways de pagamento, taxa de serviço e check-in por QR Code.

## Formulário configurável de cadastro de eventos

O administrador configura os campos do formulário em **Eventos → Configurações**. O construtor permite criar campos personalizados, agrupá-los em seções, ordenar, definir obrigatoriedade e escolher tipos de entrada. O shortcode `[wpie_cadastro_evento]` renderiza a configuração ativa.

No campo padrão **Endereço**, o organizador pode abrir o mapa, selecionar um ponto e preencher o endereço em texto por geocodificação reversa. O mapa usa Leaflet, os tiles do OpenStreetMap e o serviço Nominatim; latitude/longitude são usadas somente na consulta e não são gravadas no campo de endereço. A localização do dispositivo é opcional e só é solicitada quando a pessoa aciona **Minha localização**. Os dados do endereço retornado dependem da cobertura cartográfica disponível no ponto selecionado.

## Eventos, ingressos e pedidos

- O organizador configura cada evento para vender ingressos, mesas ou ambos.
- Setores configuráveis: Popular, Pista, VIP, Elite, Front-stage, Camarote avulso e Camarote grupo.
- Descontos fixos ou percentuais com limite promocional e reserva atômica.
- Pedidos reservam estoque; reservas pendentes expiram e liberam estoque.
- Cada ingresso recebe serial, token de validação e QR Code individual.
- Check-in valida o token no servidor e bloqueia reutilização.
- Área do usuário com Meus dados, Meus eventos, Meus ingressos e Recebimentos.

## Configuração de gateways

O administrador acessa **Eventos → Gateways e recebimentos** para cadastrar credenciais da plataforma, registrar aprovação comercial, marcar homologação técnica, habilitar provedores e definir a taxa de serviço. Credenciais são criptografadas no servidor com AES-256-GCM e não são exibidas novamente.

O organizador acessa **Recebimentos** para cadastrar credenciais/contas próprias, definir uma conta padrão para todos os eventos ou sobrescrever credenciais por evento. A integração só aparece no checkout quando o administrador habilita o provedor e o organizador fornece os dados exigidos. A habilitação administrativa não substitui onboarding, KYC, contrato, certificação ou homologação do provedor.

### Mercado Pago

- Checkout Pro Marketplace com OAuth do organizador.
- Validação de pagamento consultando a API, com pedido, status, valor, moeda e conta recebedora.
- Split Marketplace 1:1 pela configuração Marketplace da conta.
- Tokens OAuth e credenciais são armazenados criptografados.
- A disponibilidade de Pix, cartão e demais meios depende da habilitação da conta Mercado Pago.

### PicPay Empresas / carteira PicPay

- Integração com API E-commerce V2 oficial: OAuth client_credentials, criação do pedido em POST /ecommerce/v2/payments, redirecionamento para paymentUrl, callback autenticado pelo x-seller-token e consulta independente em GET /payments/{referenceId}/status.
- O callback não libera ingresso sozinho: o servidor consulta o status no PicPay e valida referência, estado pago e valor integral.
- O organizador cadastra Client ID, Client Secret e x-seller-token na aba Recebimentos; pode cadastrar credenciais diferentes por evento.
- A API pública V2 documenta ambiente de produção, sem sandbox de integração. Testes devem seguir o procedimento do PicPay, com compras controladas e estorno.
- Este adaptador não implementa split PicPay. O valor total vai para a conta do comerciante; a taxa da plataforma fica registrada como valor a receber e precisa ser conciliada separadamente.

### InfinitePay

- Checkout Integrado oficial: cria link em POST https://api.checkout.infinitepay.io/links, redireciona o comprador e recebe eventos por webhook.
- Cada webhook é validado com POST /payment_check; a notificação sem assinatura nunca é considerada prova suficiente.
- O organizador cadastra a API Key (obrigatória para esta integração) e, opcionalmente, a InfiniteTag. A chave fica somente no servidor; ela permite criar links de uso único com expiração de 30 minutos.
- Aceita Pix e cartão conforme a configuração da conta InfinitePay. O checkout exige valor mínimo de R$ 1,00.
- Não há sandbox: a documentação orienta teste com pagamento real de baixo valor e estorno manual pelo App/Conta Web.
- A API Checkout Integrado não oferece split, subcontas, cancelamento ou estorno por API. O valor é creditado na conta vinculada à handle/API Key; a taxa da plataforma não é retida automaticamente.

### Stone / Pagar.me v5

- Integração Pix pela API Stone v5: criação de pedido POST /core/v5/orders, geração de QR Code dinâmico, consulta do pedido na API e emissão do ingresso somente após confirmação do estado pago e validação de referência/valor.
- O organizador cadastra a Secret Key da própria conta; credenciais sk_test_ usam o endpoint de testes https://sdx.api.stone.com.br/core/v5, e chaves de produção usam https://api.stone.com.br/core/v5.
- O webhook apenas aciona a consulta autenticada à API Stone; não é aceito como confirmação isolada.
- Esta implementação cobre Pix. Não habilita ainda cartão, Google Pay ou Apple Pay; esses meios exigem tokenização de pagamento e configuração de comerciante/certificados específicos.
- Split Stone/Pagar.me depende do modelo PSP/marketplace, cadastro de recebedores e regras de divisão do contrato. O adaptador atual não executa split; a taxa fica contabilizada como valor a receber.

### PayPal Checkout

- Integração com PayPal Orders v2: OAuth Client Credentials, criação de pedido em BRL com idempotência, redirecionamento para aprovação, captura server-side após aprovação e validação de status, custom_id, moeda e valor antes da emissão do ingresso.
- O organizador cadastra Client ID, Secret e Webhook ID da aplicação PayPal própria. O administrador controla sandbox/produção, aprovação comercial, homologação e habilitação global.
- O webhook exige validação da assinatura no endpoint oficial verify-webhook-signature do PayPal. Cadastre CHECKOUT.ORDER.APPROVED e PAYMENT.CAPTURE.COMPLETED no painel de desenvolvedor da aplicação.
- URL de webhook: `/wp-json/wpie/v1/paypal-webhook`.
- Esta integração recebe na conta PayPal vinculada às credenciais do organizador. Não implementa split/partner fee nem onboarding PayPal Complete Payments; esses recursos exigem aprovação de plataforma/partner, onboarding de vendedores e contrato próprio.

### Efí Bank — Pix imediato (SDK oficial)

- Dependência oficial `efipay/sdk-php-apis-efi` instalada via Composer (`^1.19.1`); o plugin não copia nem mantém um fork da SDK.
- O organizador cadastra Client ID, Client Secret, chave Pix e certificado PEM (com chave privada) em **Meus dados → Recebimentos**. Os segredos e o certificado são criptografados no servidor com AES-256-GCM; os campos não são exibidos novamente.
- A cobrança imediata é criada pela SDK com TXID vinculado ao pedido, valor total em BRL e expiração limitada à reserva do estoque. O QR Code e o Pix Copia e Cola são exibidos ao comprador.
- O plugin configura o webhook Pix na Efí para a chave cadastrada. O endpoint do plugin só aceita notificações quando o servidor web confirma mTLS por meio de `SSL_CLIENT_VERIFY=SUCCESS`. Configure a validação do certificado cliente Efí no Nginx/Apache ou proxy TLS e encaminhe esse estado ao PHP; não exponha a rota sem essa validação.
- O webhook não é prova isolada de pagamento: o servidor consulta a cobrança diretamente na Efí e só emite os ingressos quando a cobrança estiver `CONCLUIDA` e o valor recebido corresponder ao pedido. Notificações repetidas são idempotentes; pagamentos após expiração vão para revisão e não emitem ingressos automaticamente.
- Esta primeira etapa cobre Pix imediato. O valor é liquidado na conta Efí do organizador; não há split automático nesta etapa. Pix Automático, Open Finance/biometria, boleto/carnê, cartão/3DS, links, assinaturas e split permanecem como módulos subsequentes e não são apresentados como métodos disponíveis.
- A habilitação exige aprovação comercial e homologação técnica do administrador, credenciais do organizador e SDK instalada. O campo de homologação é uma declaração operacional: não substitui teste ponta a ponta real com credenciais sandbox/produção e infraestrutura mTLS validada.

### Ton, Samsung Pay, Google Pay e Apple Pay

- **Ton:** permanece desabilitado porque não há integração pública oficial de checkout online com confirmação de liquidação validada para este produto. Ton não é a mesma API que Stone/Pagar.me.
- **Google Pay:** a API Web exige tokenização configurada para um gateway/adquirente. O adaptador Stone Pix atual não recebe tokens de cartão Google Pay; portanto, o método não é exibido nem habilitado.
- **Apple Pay:** exige Merchant ID, certificados de Merchant Identity e Payment Processing, validação do domínio e sessão de comerciante por mTLS no servidor. O plugin ainda não implementa o processamento/tokenização Apple Pay; não é habilitado no checkout.
- **Samsung Pay:** o Web Checkout exige parceria Samsung, Service ID e adquirente que processe pagamentos tokenizados. O plugin ainda não tem o adaptador de tokenização e captura do adquirente; permanece desabilitado.
- Não são exibidos botões de carteiras que não tenham fluxo completo de tokenização, cobrança e confirmação pelo processador.

### Outros gateways configuráveis no painel

Asaas, PagBank e Pagar.me legado continuam apenas como registros de credenciamento no painel; não são apresentados no checkout como métodos funcionais. Não se deve marcar esses provedores como homologados antes de existir adaptador de cobrança, webhook, validação, estorno, conciliação e split quando aplicável.

## Taxa de serviço e distribuição financeira

O comprador visualiza o preço do ingresso/mesa acrescido da taxa configurada. A taxa fica registrada separadamente por pedido e provedor.

- Mercado Pago Marketplace: split automático 1:1 conforme contrato e autorização Marketplace.
- PicPay, InfinitePay, Stone Pix, PayPal Checkout e Celcoin ITP: o adaptador atual não executa split automático. O pagamento é direcionado ao recebedor configurado; a taxa da plataforma fica registrada como valor a receber para conciliação/repasse.
- InfinitePay informa expressamente que seu Checkout Integrado não oferece split ou subcontas.
- A existência de um campo de recipient ID ou conta principal no painel não cria capacidade de split. Essa capacidade depende de produto contratado e API específica do provedor.

## Pix manual

O organizador pode cadastrar chave Pix, nome do titular e cidade. O plugin monta BR Code estático, QR Code e código copia-e-cola. O pedido só é confirmado após o organizador conferir o crédito no banco e confirmar manualmente. O sistema não consulta o banco e não confirma liquidação automaticamente; a taxa da plataforma não é retida automaticamente nesse fluxo.

## Open Finance — Celcoin ITP

O plugin contém adaptador para iniciação de pagamento via Celcoin ITP: autenticação da aplicação, iniciação Pix, redirecionamento ao banco, callback correlacionado, webhook HMAC, consulta de status e emissão do ingresso após liquidação ACSC. Rejeições RJCT liberam reservas. A habilitação exige credenciais, contrato, Brand ID, callback/webhook registrados e homologação/certificação reais.

A API ITP inicia o pagamento para um único recebedor. O adaptador não realiza split; a taxa da plataforma é registrada para conciliação posterior. Não marque homologação de split sem contratar e validar um produto de divisão/liquidação separado.

## Instalação

1. Copie a pasta para wp-content/plugins/wp-ingresso-evento.
2. Execute composer install --no-dev --optimize-autoloader dentro da pasta do plugin.
3. Ative/atualize o plugin no WordPress.
4. Cadastre as credenciais da plataforma no painel administrativo.
5. Cada organizador cadastra suas próprias credenciais na aba Recebimentos e escolhe a conta padrão ou por evento.
6. Conclua testes de homologação com contas do provedor antes de habilitar vendas em produção.

Shortcodes:
- [wpie_eventos]
- [wpie_cadastro_evento]
- [wpie_area_usuario]
- [wpie_checkin]

## Segurança e homologação

- Segredos não são enviados ao navegador.
- Webhooks PicPay e Celcoin têm autenticação; InfinitePay e Stone são confirmados por consulta servidor-a-servidor à API oficial.
- Referência do pedido, valor e estado de pagamento são validados antes da emissão.
- Callbacks duplicados são tratados de forma idempotente.
- Pagamentos que cheguem após expiração são encaminhados para revisão e não emitem ingresso automaticamente.
- PicPay e InfinitePay não oferecem sandbox público para esta integração; não faça testes reais sem autorização e procedimento do provedor.
- A integração em código não comprova credenciamento, aprovação comercial, certificação, split ou homologação real. Antes da operação, valide credenciais, webhooks, estornos, conciliação, política de reembolso, LGPD e testes ponta a ponta com cada provedor.

## Documentação oficial utilizada

- [PicPay E-commerce API V2](https://developers-business.picpay.com/wallet/swagger/ecommerce.json)
- [InfinitePay Checkout Integrado](https://www.infinitepay.io/checkout-documentacao)
- [Stone Dev Center — Pix](https://devcenter.stone.com.br/stone-v5-pix)
- [Stone Dev Center — Split](https://devcenter.stone.com.br/stone-v5-split-pagamentos)
- [Stone Dev Center — Google Pay](https://devcenter.stone.com.br/stone-v5-google-pay)
- [Stone Dev Center — Apple Pay](https://devcenter.stone.com.br/stone-v5-apple-pay)
- [PayPal Orders v2](https://developer.paypal.com/api/orders/v2)
- [PayPal webhook signature verification](https://developer.paypal.com/api/webhooks/v1/definitions/verify_webhook_signature)
- [Efí SDK PHP oficial](https://github.com/efipay/sdk-php-apis-efi)
- [Documentação Efí](https://dev.efipay.com.br/)
- [Google Pay Web API](https://developers.google.com/pay/api/web/guides/tutorial)
- [Apple Pay on the Web — merchant validation](https://developer.apple.com/documentation/applepayontheweb/providing-merchant-validation)
- [Samsung Pay Web Checkout](https://developer.samsung.com/pay/merchant/web-checkout-sdk/overview.html)


## OpenPix / Woovi — Pix imediato

O plugin inclui um adaptador de cobrança Pix OpenPix/Woovi no backend. O organizador cadastra o App ID/API Key e o segredo de autorização do webhook em **Meus dados → Recebimentos**; ambos são criptografados no servidor. O administrador precisa habilitar o provedor e marcar credenciamento comercial e homologação técnica concluídos em **Eventos → Gateways e recebimentos**. O site deve operar em HTTPS.

O checkout cria uma cobrança Pix com `correlationID` vinculado ao pedido, valor em centavos e expiração. O plugin registra o webhook `OPENPIX:CHARGE_COMPLETED`, autentica a notificação pelo cabeçalho `Authorization` e consulta a cobrança na API oficial antes de confirmar o pedido. A consulta valida `correlationID`, status `COMPLETED` e valor exato. Notificações repetidas são idempotentes pelo fluxo central de emissão de ingressos. Os recursos são liquidados na conta OpenPix/Woovi do organizador; este adaptador não executa split da taxa da plataforma.

Ambiente sandbox e produção são selecionados pelo administrador. A integração ainda requer homologação com credenciais reais do provedor antes de ser considerada operacional em produção.

## Integração com editores visuais

O formulário tem uma única configuração central em **Eventos → Configurações → Construtor do formulário**. Os editores inserem/renderizam essa mesma configuração; não criam cópias independentes. Campos, obrigatoriedade, validação, uploads, nonce e seletor de endereço continuam sendo processados pelo plugin.

- **Gutenberg:** adicione o bloco **Formulário de cadastro de evento** (categoria Widgets). No painel lateral, configure título, texto introdutório e visibilidade do título. A prévia é renderizada pelo servidor.
- **Elementor:** arraste o widget **Cadastro de evento** para a página e configure título e texto introdutório.
- **Beaver Builder:** adicione o módulo **Cadastro de evento**, na categoria **WP Ingresso Eventos**, e ajuste os campos de apresentação.
- **Divi:** adicione o módulo **Cadastro de evento** no Divi Builder e ajuste os campos de apresentação.
- **SeedProd:** adicione o bloco **Shortcode** e informe `[wpie_cadastro_evento]`. Para configurar apresentação, use por exemplo `[wpie_cadastro_evento heading="Divulgue seu evento" intro="Preencha os dados abaixo." show_heading="yes"]`. A disponibilidade e o nome do bloco podem variar conforme a versão do SeedProd.
- **Outros editores:** use o shortcode `[wpie_cadastro_evento]`.

Antes de publicar, habilite **Cadastro de eventos** e **Formulário personalizado** em Eventos → Configurações. Os widgets e módulos só são registrados quando o respectivo construtor está ativo. O SeedProd utiliza o suporte nativo a shortcodes do WordPress; não há um widget SeedProd proprietário nesta versão.


### Diretório reutilizável de locais

No campo **Local do evento**, o organizador pode pesquisar locais já cadastrados e abrir **Salvar local** para registrar o nome e o endereço. Novos locais entram como pendentes de aprovação; depois de publicados pela administração, ficam disponíveis na pesquisa pública dos formulários. Locais pendentes podem ser reutilizados pelo organizador que os cadastrou quando estiver autenticado. A administração gerencia os registros em **Eventos → Locais cadastrados**.

### Visibilidade e formulário retrátil nos editores

Gutenberg, Elementor, Beaver Builder e Divi oferecem controles para exibir/ocultar o formulário completo, torná-lo retrátil e definir se começa recolhido. No SeedProd, use os mesmos atributos no bloco Shortcode:

- Ocultar o formulário: `[wpie_cadastro_evento show_form="no"]`
- Formulário retrátil inicialmente expandido: `[wpie_cadastro_evento heading="Cadastrar evento" collapsible="yes"]`
- Formulário retrátil inicialmente recolhido: `[wpie_cadastro_evento heading="Cadastrar evento" collapsible="yes" collapsed="yes"]`

## Open Finance — múltiplos parceiros ITP

Em **Eventos → Gateways e recebimentos → Open Finance — iniciação de pagamentos**, o administrador pode manter configurações separadas para Celcoin, Efí Bank, Klavi, Iniciador, WePayOut e Trio. Cada parceiro possui uma seção retrátil com controle **Exibir/Ocultar**. As credenciais secretas são criptografadas no servidor com AES-256-GCM; os campos de segredo nunca são reapresentados após salvar e podem ser mantidos deixando-os vazios.

- **Celcoin:** mantém o adaptador ITP já existente e sua configuração legada independente.
- **Efí Bank:** a documentação oficial confirma API Open Finance para iniciação Pix, OAuth2, certificado mTLS e ambientes de homologação/produção: [credenciais e autorização](https://dev.efipay.com.br/docs/api-open-finance/credenciais/) e [pagamentos imediatos](https://dev.efipay.com.br/docs/api-open-finance/pagamentos-imediatos/).
- **Klavi:** possui API pública de iniciação Pix instantânea (separada da API Conecte), com autenticação JWT, instituição pagadora, criação de iniciação e consulta de status. Os Termos proíbem intermediação/subiniciação ou revenda/white-label sem autorização expressa; checkout multi-organizador segue bloqueado até essa autorização e validação do recebedor/liquidação. Consulte **Klavi — avaliação técnica e bloqueio contratual**.
- **Iniciador:** oferece infraestrutura ITP gerenciada e licenciamento/white-label, mas a API B2B não está publicada; checkout segue bloqueado até recebimento e validação da especificação privada e do modelo multi-organizador: [produto de iniciação](https://iniciador.com.br/infraestrutura/iniciadora-de-pagamentos).
- **WePayOut / WEpayments:** documentação atual de Payin Pix/Boleto/Automático, Payout Pix/TED, onboarding empresarial e merchants: [documentação API](https://docs.wepayout.co/). O Payin aceita `merchant_id` para múltiplas contas sob a mesma estrutura, mas a documentação consultada não apresenta endpoint específico de iniciação Open Finance ITP nem comprova split automático. Consulte **WEpayments — avaliação de Payin/Payout e bloqueios de Open Finance**.

**Estado atual dos adaptadores:** Celcoin e Efí Bank mantêm seus fluxos Open Finance próprios. A Trio possui adaptador Pix cash-in V2 com split fixo para o organizador, webhook HMAC e confirmação de pedido, sujeito a credenciais, autorização comercial, sandbox e homologação ponta a ponta. Klavi, Iniciador e WePayOut permanecem fora do checkout até que autorização comercial, fluxo de recebedores/liquidação, implementação do adaptador e homologação sejam comprovados. Para WEpayments, o Payin/Payout documentado não deve ser confundido com iniciação Open Finance.

### Iniciador — avaliação B2B, licenciamento e bloqueios

A página oficial do Iniciador descreve infraestrutura ITP gerenciada, operação inicial sob a licença do próprio Iniciador, opção de migração posterior para licença própria e interfaces white-label. Também descreve FAPI 1.0 Advanced, OAuth 2.0, mTLS RFC-8705 e JWS como componentes de sua infraestrutura. A página comercial pública, porém, não publica a especificação de endpoints, payloads ou contrato de integração B2B. Referências: [infraestrutura ITP e licenciamento](https://iniciador.com.br/infraestrutura/iniciadora-de-pagamentos) e [termos oficiais](https://iniciador.com.br/legal).

A API padronizada do Open Finance Brasil não substitui a especificação privada do Iniciador. A API pública de pagamentos do Open Finance define, entre outros, criação de consentimento, criação/consulta/cancelamento de iniciação Pix; a jornada depende de consentimento explícito do pagador e dos perfis, certificados e controles regulatórios aplicáveis. Não se deve inferir que o plugin possa consumir diretamente essa API como se fosse o endpoint B2B do Iniciador. Referências: [Open Finance Brasil — API Pagamentos v5](https://openfinancebrasil.atlassian.net/wiki/spaces/OF/pages/1767146135/Informa%2Bes%2BGerais%2B-%2BSV%2BPagamentos%2B-%2Bv5.0.0) e [diagrama de sequência](https://openfinancebrasil.atlassian.net/wiki/spaces/DraftOF/pages/1767637039/Diagrama%2Bde%2BSequ%2Bncia%2B-%2Bv5.0.0%2B-%2BSV%2BPagamentos).

**Decisão técnica:** não criar adaptador nem habilitar checkout até o Iniciador entregar contrato B2B, especificação API/SDK versionada (OpenAPI/Postman), modelo de licenciamento, sandbox e credenciais, fluxo de consentimento/retorno, cadastro/KYC e identificação de cada organizador recebedor, liquidação/split/tarifas/devoluções, callbacks/webhooks autenticados, consulta de estado final e responsabilidades operacionais. O painel agora registra esses sete itens, além da autorização white-label. O checklist é apenas controle de diligência: não habilita checkout. **Não existe adaptador Iniciador nesta versão.**

### Trio — API pública e validação do fluxo multi-organizador

A Trio publica [API V2 e documentação](https://docs.trio.com.br/), [Checkout SDK](https://docs.trio.com.br/v2/trio-sdk/using-the-sdk), [PayIn](https://docs.trio.com.br/v2/trio-sdk/flows/payin), [onboarding de organizações](https://docs.trio.com.br/v2/guides/onboarding-guide), [webhooks HMAC](https://docs.trio.com.br/v2/webhooks/authentication) e [split de recebíveis](https://docs.trio.com.br/v2/guides/receivables/split-payments). O onboarding descreve um distribuidor que cria organizações clientes e opera em nome delas com `Trio-Target-Org-Id`, mediante canal de distribuição habilitado pela Trio.

O plugin usa a API REST V2 cash-in diretamente no backend, sem depender do Checkout SDK V1 nem de virtual accounts. Cada organizador é cadastrado como recebedor de split Pix; a conta `bank_account_id` da cobrança é a conta operacional da plataforma. O checkout exige autorização comercial explícita da Trio para o modelo multi-organizador, credenciais válidas, webhook configurado e homologação real. **Adaptador implementado; produção permanece bloqueada até cumprir esses requisitos.**


O adaptador Trio usa API REST V2 no backend. Configure Client ID, Client Secret, `bank_account_id` da conta operacional da plataforma, `notification_secret` e `notification_key` em Gateways e recebimentos → Open Finance → Trio. Cadastre o webhook ` /wp-json/wpie/v1/trio-webhook ` com payload `v200`; a assinatura é HMAC-SHA256 hexadecimal maiúsculo calculada sobre o corpo bruto. Cada organizador informa chave Pix, nome e CPF/CNPJ em Meus dados → Recebimentos → Trio. O plugin cria o recebedor em `POST /v2/counterparty_recipients` e a cobrança em `POST /v2/in/pix/qrcodes`, com split fixo em centavos para o organizador. A taxa da plataforma permanece na conta operacional. A confirmação exige webhook autenticado e correspondência de QR Code, conta, `external_id` e valor. Eventos `failed` não encerram o QR Code. A implementação ainda requer homologação real com credenciais Trio.

Referências oficiais: [Cash in](https://docs.trio.com.br/v2/guides/receivables/cash-in), [Split payments](https://docs.trio.com.br/v2/guides/receivables/split-payments), [Webhook authentication](https://docs.trio.com.br/v2/webhooks/authentication), [Integration best practices](https://docs.trio.com.br/v2/operations/best-practices).

### Klavi — avaliação técnica e bloqueio contratual

A Klavi mantém dois produtos distintos: **Conecte**, para consentimento e agregação de dados, e a **API Payment**, para iniciação de Pix instantâneo. A documentação Payment descreve hosts separados por ambiente (sandbox `api-sandbox.klavi.ai`, testing `api-testing.klavi.ai`, produção `api.klavi.ai`), autenticação JWT com Access Key/Secret Key, seleção de instituição, envio de pagamento e consulta de status. A criação de pagamento instantâneo usa `POST /payment/customer/v1/instant/payments`; o exemplo de Pix por chave envia a chave do recebedor, valor, CPF do pagador, instituição e URL de retorno. A consulta é feita por `GET /payment/customer/v1/instant/payments/{id}/status`. Referências: [API instantânea](https://docs.klavi.ai/payment/intergration-with-instant-api), [Payment API overview](https://docs.klavi.ai/payment/overview), [Conecte (produto distinto)](https://docs.klavi.ai/connect).

**Bloqueio contratual:** os Termos oficiais (itens 4.2 e 8) definem os serviços comuns de iniciação como prestados ao usuário pagador; no Pix Automático, o recebedor deve ser o próprio beneficiário. O item 8 também proíbe oferecer a terceiros intermediação/subiniciação, revenda ou white-label sem autorização expressa da Klavi. Portanto, a existência de API técnica não autoriza automaticamente o WP Ingresso Eventos a operar como marketplace/subiniciador. Referência: [Termos de Iniciação de Pagamentos](https://klavi.ai/termos-de-uso-ip).

**Possibilidade técnica:** a API instantânea aceita uma chave Pix como destino do pagamento, mas a documentação pública consultada não descreve split de uma transação entre plataforma e organizador. O modelo inicial a validar seria o comprador iniciar o pagamento para a chave Pix do organizador, com a taxa da plataforma tratada separadamente — somente se a Klavi aprovar expressamente esse fluxo e a forma de cobrança da taxa. Não assumir split, repasse ou recebimento em nome de terceiro.

Antes do adaptador, exigir autorização escrita para marketplace multi-organizador/subiniciação, contrato e escopo de uso, cadastro/KYC de cada organizador, confirmação de que o comprador pode iniciar em checkout de terceiro e o organizador pode ser o recebedor, credenciais sandbox, callbacks/eventos e consulta de estado final, regras de tarifas/devolução e responsabilidade por pagamentos. Validar também a jornada de redirecionamento e limites específicos da jornada sem redirecionamento (JSR). O painel registra esses requisitos, mas não habilita checkout. **Não existe adaptador Klavi nesta versão.**

### WEpayments (WePayOut) — avaliação de Payin/Payout e bloqueios de Open Finance

A documentação pública atual da WEpayments descreve APIs distintas de Payin e Payout. O Payin aceita Pix QR Code, Pix Automático e boleto; o fluxo Pix gera QR Code/Copia e Cola e credita a wallet do merchant. A criação usa `POST /v2/payin/payments` e retorna ID, merchant, invoice, valor, QR Code e status. O campo `merchant_id` é obrigatório quando há mais de uma conta/merchant sob a estrutura da plataforma, permitindo selecionar a conta do vendedor para a cobrança. Referências: [About Charges](https://docs.wepayout.co/cash-in/about-charges), [Create Charge](https://docs.wepayout.co/api-reference/cash-in/payin/create-charge), [Payin status e webhooks](https://docs.wepayout.co/cash-in/payin-webhook).

A API de Payout permite transferências Pix/TED, consulta de pagamentos, saldo e extrato; a documentação apresenta casos de marketplace payout. O onboarding empresarial usa `POST /v2/register/companies`, com `parent_id` para criar uma solicitação sob um merchant pai, além de KYC/documentos e webhooks de onboarding. A API usa Bearer API Key. Para webhooks registrados com secret, a assinatura recomendada é HMAC-SHA256 sobre `raw_body + timestamp`, enviada em `x-webhook-wp-signature`; validar tolerância temporal e comparação em tempo constante. Referências: [About Payments](https://docs.wepayout.co/cash-out/about-payments), [Account Opening](https://docs.wepayout.co/api-reference/account/create), [Authentication](https://docs.wepayout.co/authentication), [Webhook Signature](https://docs.wepayout.co/concepts/webhooks).

**O que ainda não está comprovado:** a lista pública atual de APIs consultada não expõe endpoint específico de iniciação Pix via Open Finance/ITP. A presença da WE Pay Out IP como ITP habilitada não prova que essa API esteja incluída no produto/contrato oferecido ao marketplace. Também não foi encontrada, nos endpoints de Payin consultados, uma operação de split inline; `merchant_id` seleciona a conta que cria a cobrança, mas não deve ser interpretado como split. O dinheiro Payin é creditado na wallet do merchant. O repasse posterior depende de Payout e do modelo de contas/contrato.

**Decisão técnica:** a WEpayments é candidata viável para um adaptador separado de Payin/Payout convencional, caso a plataforma queira esse fluxo e o parceiro confirme merchant/submerchant, titularidade das wallets, segregação de saldo e liquidação por vendedor. Esse adaptador seria um produto de recebimento Pix tradicional, separado do adaptador Open Finance ITP. Para o adaptador Open Finance ITP, exigir API/SDK específica, jornada de consentimento e autorização, sandbox, identificação do organizador/merchant recebedor, destino da liquidação, split/markup e taxas, payout/devoluções, webhooks autenticados e homologação. O painel registra esses requisitos. **Não existe adaptador WEpayments nesta versão e o checkout Open Finance permanece bloqueado.** Não reutilizar a coleção Postman antiga de 2021 como contrato da API atual.

### Efí Bank — adaptador Open Finance

O adaptador usa as credenciais da aplicação Efí cadastradas pelo administrador em **Gateways e recebimentos → Open Finance → Efí Bank** e os dados do recebedor cadastrados pelo organizador em **Meus dados → Recebimentos → Efí Bank — Open Finance**. O organizador informa chave Pix, nome e CPF/CNPJ do titular; o comprador informa CPF e seleciona a instituição pagadora carregada pelo endpoint oficial de participantes.

Na aplicação Efí, habilite os escopos:

- `gn.opb.participants.read` — listar instituições pagadoras;
- `gn.opb.payment.pix.send` — iniciar Pix;
- `gn.opb.payment.pix.read` — consultar pagamentos para conciliação;
- `gn.opb.config.write` — registrar URLs de retorno e webhook.

O administrador deve cadastrar Client ID, Client Secret, certificado PEM público, chave privada PEM correspondente, senha do certificado (se houver) e segredo HMAC. O plugin usa OAuth2 Client Credentials e mTLS em todas as chamadas, com verificação TLS habilitada. O certificado e a chave são descriptografados apenas durante a requisição e gravados temporariamente com permissão restrita; o transporte usa cURL ou streams HTTPS com certificado cliente.

Antes da primeira iniciação, o adaptador configura a URL de retorno `/wp-json/wpie/v1/efi-of-return` e o webhook `/wp-json/wpie/v1/efi-of-webhook` por `PUT /v1/config`, usando proteção HMAC. A iniciação `POST /v1/pagamentos/pix` envia `x-idempotency-key`, CPF do pagador, identificador do participante, chave Pix do favorecido, valor e referência única do pedido. O comprador é redirecionado ao `redirectURI` devolvido pela Efí.

O retorno do navegador e o webhook **não confirmam o pedido por si só**. O webhook valida HMAC e agenda conciliação; o plugin consulta `GET /v1/pagamentos/pix` e confere identificador de pagamento, referência própria, valor exato e status `aceito` antes de emitir ingressos. Status rejeitado/cancelado/expirado libera a reserva; pagamentos aceitos após expiração ficam para revisão administrativa, sem emissão automática.

**Recebimento e taxa:** a iniciação direciona o valor integral à chave Pix do organizador. A API ITP não executa split neste fluxo; a taxa da plataforma fica registrada para conciliação/repasse posterior. Não há retenção automática da taxa.

**Homologação:** a Efí informa que o sandbox de iniciação Pix por chave aceita somente a chave de teste `[email protected]`; outros valores podem resultar em HTTP 422. É necessário cadastrar credenciais e certificado reais de homologação e testar autorização, retorno, webhook HMAC, consulta, rejeição, expiração, duplicidade e conciliação antes de marcar a homologação técnica como concluída. O adaptador está implementado no código, mas não foi possível executar uma transação real neste ambiente sem as credenciais e o certificado da conta Efí.


## Gateways — blocos recolhidos

Na tela **Eventos → Gateways e recebimentos**, cada provedor possui um bloco independente **Exibir/Ocultar**. Todos os blocos começam recolhidos, inclusive os parceiros Open Finance. Abrir ou recolher um bloco não altera credenciais nem habilitação.

## WEpayments — Payin/Payout convencional

O adaptador convencional WEpayments é independente dos adaptadores Open Finance/ITP. O Payin Pix usa `POST /v2/payin/payments`, `merchant_id`, invoice vinculada ao pedido, valor em centavos e página de pagamento hospedada. O webhook usa HMAC-SHA256 sobre corpo bruto + timestamp, tolerância de cinco minutos e comparação em tempo constante; após validar a assinatura, o plugin consulta `GET /v2/payin/payments/{id}` e só confirma o pedido em status **CREDITED (4)** com invoice, merchant e valor integral correspondentes. PAID (3) é intermediário e não emite ingresso.

O adaptador disponibiliza a operação explícita de Payout Pix via `POST /v2/payout/transfers`, consulta via `GET /v2/payout/payments/{id}` e conciliação de webhook `payout-pix` em status final Paid (3). Ela não é disparada automaticamente pela venda de ingressos e exige autorização contratual específica; cada pedido aceita uma única invoice de Payout para evitar duplicidade, e falhas ambíguas exigem conciliação manual antes de nova tentativa.

**Bloqueios intencionais:** checkout permanece desabilitado até confirmação formal de autorização multi-organizador, modelo de merchants/submerchants, titularidade das wallets e regras de liquidação, além de credenciais, webhook e homologação. Cada organizador informa o Merchant ID aprovado em **Meus dados → Recebimentos**. `merchant_id` seleciona a conta da transação; não é split. A taxa de serviço não é considerada retida ou dividida automaticamente.

Documentação: [WEpayments API](https://docs.wepayout.co/), [Create Charge](https://docs.wepayout.co/api-reference/cash-in/payin/create-charge), [Get Unique Charge](https://docs.wepayout.co/api-reference/cash-in/payin/get-unique-charge), [Payin Status Flow](https://docs.wepayout.co/cash-in/status-flow), [Create Transfer](https://docs.wepayout.co/api-reference/cash-out/payout/create-transfer), [Webhook Signature](https://docs.wepayout.co/concepts/webhooks).


### WEpayments — pré-requisitos de webhook e conciliação (auditoria)

A API distingue callbacks `notification_url` (assinatura legada por API Key) de webhooks registrados por evento com segredo HMAC. Para usar o HMAC-SHA256 recomendado, registre os eventos `payin` e `payout` para `/wp-json/wpie/v1/wepayments-webhook` na conta WEpayments e configure o mesmo segredo no plugin. Quando um webhook de conta está registrado, a WEpayments ignora a `notification_url` enviada em cada transação. O checkout agora exige a confirmação explícita desse registro, além da credencial e do segredo. Consulte [Webhook Signature](https://docs.wepayout.co/concepts/webhooks) e [Webhook Setup](https://docs.wepayout.co/api-reference/account/webhook/webhook-setup).

A conciliação Payin agora também exige moeda BRL, ID de cobrança igual ao evento, invoice, merchant, valor e crédito integral em status 4. Eventos duplicados são idempotentes; créditos após expiração são encaminhados para revisão e não emitem ingressos. O Payout utiliza valor decimal na criação conforme contrato da API; a consulta retorna valor em centavos e status final Paid (3). A confirmação do Payout depende de consulta independente e correspondência de ID, invoice, merchant, valor e status final. Se a chamada de criação retornar erro ou resposta inconclusiva, a invoice permanece vinculada ao pedido com estado de conciliação manual; uma nova tentativa automática é bloqueada para evitar transferência duplicada. Antes de qualquer reenvio, consulte a transferência pela invoice/identificador no painel/API da WEpayments e resolva o estado da primeira solicitação.


### Conciliação administrativa de Payouts WEpayments

A tela Gateways e recebimentos lista pedidos com Payout não confirmado como pago, exibindo invoice, valor, merchant, status local e ID da transferência quando disponível. Para resultado incerto sem ID, localize a invoice `WPIE-PAYOUT-{ID do pedido}` no painel/API WEpayments e informe o ID encontrado. A conciliação consulta somente a transferência existente, valida os dados contra o pedido e nunca cria ou repete um Payout. Divergências não alteram o estado persistido.

### Registro automatizado de webhooks WEpayments

Na tela de gateways, salve primeiro API Key e segredo HMAC e use **Registrar / verificar webhooks WEpayments**. O plugin consulta `GET /v2/register/companies/webhooks`, registra ou atualiza a URL com os eventos `payin` e `payout` e o segredo HMAC, consulta novamente e só libera o gate de webhook se URL, eventos e segredo retornarem iguais. A API usa `events` (array), `url`, `secret` e, opcionalmente, `account_id`; subcontas sem webhook próprio podem usar o webhook da conta principal. Fonte: [Webhook Setup](https://docs.wepayout.co/api-reference/account/webhook/webhook-setup) e [Webhook Query](https://docs.wepayout.co/api-reference/account/webhook/webhook-query).

**Ambiente local:** o provedor exige URL HTTPS pública. Um endereço `http://localhost` não pode receber webhooks do parceiro e o botão recusa o registro sem HTTPS. Use um domínio de homologação com TLS ou um túnel HTTPS temporário controlado para testar a entrega.
