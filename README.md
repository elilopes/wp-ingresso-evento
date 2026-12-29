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
- **Klavi:** publica API de iniciação Pix/Open Finance, mas não será habilitada neste marketplace sem autorização formal específica para intermediação/subiniciação ou white-label. Consulte a seção **Klavi — requisito contratual antes do adaptador**.
- **Iniciador:** oferece infraestrutura ITP gerenciada e licenciamento/white-label, mas a API B2B não está publicada; checkout segue bloqueado até recebimento e validação da especificação privada e do modelo multi-organizador: [produto de iniciação](https://iniciador.com.br/infraestrutura/iniciadora-de-pagamentos).
- **WePayOut e Trio:** constam entre as instituições habilitadas como ITP; a documentação/API comercial e o processo de onboarding precisam ser fornecidos e confirmados por cada parceiro: [referência de mercado](https://finsidersbrasil.com.br/economia-open/klavi-trio-e-wepayout-recebem-sinal-verde-para-operar-como-itp-no-open-finance/).

**Estado atual dos adaptadores:** Celcoin e Efí Bank mantêm seus fluxos Open Finance próprios. A Trio possui adaptador Pix cash-in V2 com split fixo para o organizador, webhook HMAC e confirmação de pedido, sujeito a credenciais, autorização comercial, sandbox e homologação ponta a ponta. Klavi, Iniciador e WePayOut permanecem fora do checkout até que documentação B2B, autorização comercial e fluxos de recebimento sejam comprovados.

### Iniciador — avaliação B2B, licenciamento e bloqueios

A página oficial do Iniciador descreve infraestrutura ITP gerenciada, operação inicial sob a licença do próprio Iniciador, opção de migração posterior para licença própria e interfaces white-label. Também descreve FAPI 1.0 Advanced, OAuth 2.0, mTLS RFC-8705 e JWS como componentes de sua infraestrutura. A página comercial pública, porém, não publica a especificação de endpoints, payloads ou contrato de integração B2B. Referências: [infraestrutura ITP e licenciamento](https://iniciador.com.br/infraestrutura/iniciadora-de-pagamentos) e [termos oficiais](https://iniciador.com.br/legal).

A API padronizada do Open Finance Brasil não substitui a especificação privada do Iniciador. A API pública de pagamentos do Open Finance define, entre outros, criação de consentimento, criação/consulta/cancelamento de iniciação Pix; a jornada depende de consentimento explícito do pagador e dos perfis, certificados e controles regulatórios aplicáveis. Não se deve inferir que o plugin possa consumir diretamente essa API como se fosse o endpoint B2B do Iniciador. Referências: [Open Finance Brasil — API Pagamentos v5](https://openfinancebrasil.atlassian.net/wiki/spaces/OF/pages/1767146135/Informa%2Bes%2BGerais%2B-%2BSV%2BPagamentos%2B-%2Bv5.0.0) e [diagrama de sequência](https://openfinancebrasil.atlassian.net/wiki/spaces/DraftOF/pages/1767637039/Diagrama%2Bde%2BSequ%2Bncia%2B-%2Bv5.0.0%2B-%2BSV%2BPagamentos).

**Decisão técnica:** não criar adaptador nem habilitar checkout até o Iniciador entregar contrato B2B, especificação API/SDK versionada (OpenAPI/Postman), modelo de licenciamento, sandbox e credenciais, fluxo de consentimento/retorno, cadastro/KYC e identificação de cada organizador recebedor, liquidação/split/tarifas/devoluções, callbacks/webhooks autenticados, consulta de estado final e responsabilidades operacionais. O painel agora registra esses sete itens, além da autorização white-label. O checklist é apenas controle de diligência: não habilita checkout. **Não existe adaptador Iniciador nesta versão.**

### Trio — API pública e validação do fluxo multi-organizador

A Trio publica [API V2 e documentação](https://docs.trio.com.br/), [Checkout SDK](https://docs.trio.com.br/v2/trio-sdk/using-the-sdk), [PayIn](https://docs.trio.com.br/v2/trio-sdk/flows/payin), [onboarding de organizações](https://docs.trio.com.br/v2/guides/onboarding-guide), [webhooks HMAC](https://docs.trio.com.br/v2/webhooks/authentication) e [split de recebíveis](https://docs.trio.com.br/v2/guides/receivables/split-payments). O onboarding descreve um distribuidor que cria organizações clientes e opera em nome delas com `Trio-Target-Org-Id`, mediante canal de distribuição habilitado pela Trio.

O plugin usa a API REST V2 cash-in diretamente no backend, sem depender do Checkout SDK V1 nem de virtual accounts. Cada organizador é cadastrado como recebedor de split Pix; a conta `bank_account_id` da cobrança é a conta operacional da plataforma. O checkout exige autorização comercial explícita da Trio para o modelo multi-organizador, credenciais válidas, webhook configurado e homologação real. **Adaptador implementado; produção permanece bloqueada até cumprir esses requisitos.**


O adaptador Trio usa API REST V2 no backend. Configure Client ID, Client Secret, `bank_account_id` da conta operacional da plataforma, `notification_secret` e `notification_key` em Gateways e recebimentos → Open Finance → Trio. Cadastre o webhook ` /wp-json/wpie/v1/trio-webhook ` com payload `v200`; a assinatura é HMAC-SHA256 hexadecimal maiúsculo calculada sobre o corpo bruto. Cada organizador informa chave Pix, nome e CPF/CNPJ em Meus dados → Recebimentos → Trio. O plugin cria o recebedor em `POST /v2/counterparty_recipients` e a cobrança em `POST /v2/in/pix/qrcodes`, com split fixo em centavos para o organizador. A taxa da plataforma permanece na conta operacional. A confirmação exige webhook autenticado e correspondência de QR Code, conta, `external_id` e valor. Eventos `failed` não encerram o QR Code. A implementação ainda requer homologação real com credenciais Trio.

Referências oficiais: [Cash in](https://docs.trio.com.br/v2/guides/receivables/cash-in), [Split payments](https://docs.trio.com.br/v2/guides/receivables/split-payments), [Webhook authentication](https://docs.trio.com.br/v2/webhooks/authentication), [Integration best practices](https://docs.trio.com.br/v2/operations/best-practices).

### Klavi — requisito contratual antes do adaptador

A Klavi publica documentação de API para iniciação de pagamentos Pix e declara atuação como ITP. A API de pagamentos é distinta da solução **Conecte**, que trata de consentimento e agregação de dados financeiros. Referências: [API de pagamento instantâneo](https://docs.klavi.ai/payment/intergration-with-instant-api), [pagamentos via Open Finance](https://klavi.ai/pagamentos-via-open-finance), [Termos de Iniciação de Pagamentos](https://klavi.ai/termos-de-uso-ip).

**Bloqueio contratual identificado:** os Termos oficiais, especialmente itens 4.2 e 8, dizem que os serviços comuns de iniciação são prestados ao usuário pagador; para Pix Automático, o usuário recebedor deve ser o próprio beneficiário. Também vedam oferecer a terceiros intermediação ou subiniciação de pagamentos, revenda ou white-label sem autorização da Klavi. Como o WP Ingresso Eventos é um marketplace multi-organizador, não é seguro integrar a API como se o plugin já estivesse autorizado a iniciar pagamentos em nome dos organizadores.

Antes de implementar o adaptador, a Klavi deverá conceder **autorização formal e específica** para o modelo multi-organizador/subiniciação do plugin e fornecer contrato, escopo permitido, modelo de cadastro/KYC dos recebedores, documentação técnica aplicável a plataformas, credenciais e endpoints de sandbox/produção, callbacks/webhooks, consulta de status e regras de liquidação. A autorização deve esclarecer se cada organizador será cadastrado como usuário recebedor/beneficiário e se a Klavi aceita que o comprador inicie o pagamento em uma jornada de checkout de terceiro.

O painel administrativo possui um campo para registrar que essa autorização foi recebida, mas a marcação é apenas um registro operacional: não valida o documento, não habilita checkout e não substitui revisão jurídica/técnica. **Não existe adaptador Klavi de checkout nesta versão.** A API não será chamada até que a autorização e o fluxo comercial sejam confirmados.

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
