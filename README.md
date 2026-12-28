# WP Ingresso Eventos

Plugin WordPress para gerenciamento de eventos, venda de ingressos e mesas, cobrança de taxa de serviço e check-in por QR Code.

## Compra e modalidades
O organizador configura cada evento para vender **somente ingressos**, **somente mesas** ou **ambos**. Cada setor é cadastrado no editor do evento em uma linha:
`identificador | nome | ingresso/mesa | preço em reais | quantidade`

Setores sugeridos: Popular, Pista, VIP, Elite, Front-stage, Camarote avulso e Camarote grupo. A quantidade 0 representa estoque ilimitado. O visitante seleciona quantidades nos controles − / +; o carrinho apresenta preço unitário com taxa de serviço e total antes de ir ao checkout.

## Recebimentos do organizador e sistemas de pagamento
Na área **Recebimentos** (menu da área do usuário), o organizador pode cadastrar/identificar suas contas recebedoras e escolher uma conta padrão para todos os eventos ou definir provedor e identificador de conta por evento. O Mercado Pago pode ser conectado por OAuth usando as credenciais da plataforma; a autorização retorna diretamente do provedor e grava os tokens criptografados no perfil do organizador (ou no evento, quando a conexão é específica). Os campos de ID/recipient ID identificam contas, mas não substituem o onboarding, a autorização OAuth ou a aprovação KYC do provedor.

Na área **Meus dados**, o organizador também mantém as configurações legadas de recebimento para compatibilidade. As opções de conta por evento aparecem em **Meus eventos** e na nova aba **Recebimentos**.

Na administração, abra **Eventos → Gateways e recebimentos** para configurar Client ID, Client Secret, API Key, segredo de webhook, ID da conta principal, ambiente sandbox/produção, aprovação comercial, homologação técnica, habilitação do gateway e taxa de serviço. Segredos são criptografados no servidor com AES-256-GCM e não são exibidos novamente. O administrador deve marcar a aprovação comercial e a homologação técnica e habilitar explicitamente o gateway; somente provedores com adaptador de checkout presente podem ser habilitados.

O estado atual dos adaptadores é deliberadamente restritivo: Mercado Pago possui checkout Marketplace implementado; Asaas, PagBank e Pagar.me podem ter seus dados de credenciamento registrados no painel, mas permanecem indisponíveis no checkout até que cobrança, split, webhooks, idempotência, validação de pagamento, estornos e conciliação sejam implementados e homologados. Não selecione esses provedores como se já recebessem pagamentos.

Na área **Meus dados**, o organizador pode configurar o recebimento para:
- **Todos os eventos:** usar uma única conta/credencial Mercado Pago como padrão.
- **Cada evento:** abrir **Meus eventos** e configurar a conta recebedora separadamente para cada evento, ou herdar a configuração geral.

O Mercado Pago pode ser conectado por **OAuth** (recomendado para Marketplace) ou configurado com um **Access Token privado** da API. O campo de ID identifica a conta recebedora e ajuda a validar o destinatário; o ID sozinho não autentica nem permite receber pagamentos. Não cole códigos OAuth temporários, senha da conta ou Public Key no campo de Access Token. O token privado é criptografado no servidor com AES-256-GCM e nunca é exibido novamente.

Para OAuth, cadastre o Client ID e Client Secret do aplicativo Mercado Pago em **Eventos → Gateways e recebimentos** e cadastre o redirect URI `https://SEU-DOMINIO/wp-admin/admin-post.php?action=wpie_admin_mp_callback` no aplicativo Mercado Pago. Como compatibilidade, `WPIE_MP_CLIENT_ID` e `WPIE_MP_CLIENT_SECRET` definidos no `wp-config.php` têm precedência. A renovação de tokens OAuth é feita pelo servidor usando as credenciais da plataforma. O modo Access Token manual só deve ser usado com credencial de vendedor vinculada à aplicação Marketplace e autorizada a operar o split; um token de API comum de outra aplicação não garante o repasse da taxa da plataforma.

**Gateway efetivamente integrado nesta versão: Mercado Pago Checkout Pro Marketplace 1:1.** O checkout do Mercado Pago pode exibir PIX, cartões e outros meios habilitados para a conta e para a transação, conforme disponibilidade do próprio Mercado Pago. Isso não significa que outros gateways estejam integrados. Stripe Connect, Pagar.me, Asaas, PagBank, PicPay e outros provedores ainda precisam de adaptadores próprios, credenciais, webhooks, regras de split e homologação; não devem ser selecionados como se já estivessem operacionais.

Exemplo de configuração das credenciais da aplicação no `wp-config.php` (use credenciais de teste durante homologação):

```php
define('WPIE_MP_CLIENT_ID', 'SEU_CLIENT_ID');
define('WPIE_MP_CLIENT_SECRET', 'SEU_CLIENT_SECRET');
```

O comprador paga o preço-base mais a taxa de serviço. A preferência envia `marketplace_fee` para o split, de acordo com as regras e habilitação Marketplace do Mercado Pago. O organizador precisa autorizar a plataforma e cumprir os requisitos da conta vendedora. Não coloque credenciais no JavaScript, páginas públicas ou repositório.

## Códigos de desconto
Na aba **Meus eventos**, o organizador pode cadastrar códigos exclusivos por evento, escolhendo desconto percentual ou valor fixo por unidade, quantidade máxima de ingressos/mesas contemplados e se o código vale para ingressos, mesas ou ambos. A quantidade promocional é controlada no banco com reserva atômica: unidades ficam reservadas durante o checkout, são contabilizadas após a confirmação do pagamento e retornam à disponibilidade quando o pedido expira ou falha. Se o limite do código for menor que a quantidade comprada, somente as unidades promocionais recebem desconto; as demais são cobradas pelo preço normal. O comprador informa o código no formulário de compra. O servidor valida o código e recalcula os valores antes de criar o checkout; não confie em valores enviados pelo navegador.

- Pedidos pendentes reservam estoque de forma atômica no banco de dados.
- Reservas expiram após 30 minutos e são liberadas por tarefa agendada.
- Webhook consulta o pagamento diretamente na API Mercado Pago e valida status aprovado, pedido, valor, moeda e conta recebedora.
- A confirmação é idempotente e emite um ingresso por unidade comprada.
- Cada ingresso tem número de série, token individual criptografado em repouso e QR Code renderizado com `endroid/qr-code`.
- O check-in altera o estado do ingresso atomicamente para impedir reutilização.

## Instalação
1. Copie a pasta para `wp-content/plugins/wp-ingresso-evento`.
2. Execute `composer install --no-dev --optimize-autoloader` dentro da pasta do plugin para instalar a biblioteca QR.
3. Ative/atualize o plugin no WordPress.
4. Configure as credenciais do Mercado Pago no `wp-config.php`.
5. No perfil do organizador, conecte a conta Mercado Pago.
6. Configure setores e modalidade no editor do evento.

Shortcodes:
- `[wpie_eventos]`
- `[wpie_cadastro_evento]`
- `[wpie_area_usuario]`
- `[wpie_checkin]` (restrito a usuários operacionais autenticados)

## Limitações antes de produção
A integração efetiva de split depende da aprovação/configuração da aplicação Marketplace no Mercado Pago e de contas autorizadas. A leitura por câmera usa a API nativa `BarcodeDetector`; navegadores sem suporte exibem validação manual, então homologar em Android e iOS antes da operação. O fluxo ainda precisa de testes ponta a ponta em contas de teste do Mercado Pago, revisão de segurança, política de reembolso, conciliação e teste de carga. Não use credenciais reais até concluir essa homologação.


## Pagamentos sem API e Open Finance

O checkout oferece **Pix direto ao organizador** quando ele cadastra chave Pix, nome do titular e cidade na aba **Recebimentos**. O plugin monta o payload Pix estático (BR Code), QR Code e código copia-e-cola sem exigir chave API/OAuth do administrador do site. O pedido permanece aguardando conferência; o organizador deve verificar o crédito no aplicativo bancário e confirmar manualmente na aba Recebimentos para que os ingressos sejam emitidos. Pedidos Pix manuais expiram pelo processo de reservas. **Limitação financeira:** como o dinheiro entra diretamente na conta do organizador, o plugin não consegue reter automaticamente a taxa da plataforma nem executar split; o organizador deve acertar essa taxa separadamente. O botão de confirmação não consulta o banco e não comprova o crédito: é uma ação manual do organizador.

A opção **Open Finance** foi adicionada à interface e ao painel administrativo para registrar o parceiro iniciador (ITP), identificador comercial, endpoint, aprovação comercial e homologação/certificação. Ela permanece desabilitada no checkout: iniciar pagamentos via Open Finance exige integração com uma instituição iniciadora participante/autorizada pelo Banco Central, certificados, assinatura de mensagens, fluxo de consentimento do pagador, criação e consulta de iniciação, confirmação e tratamento de status. Preencher os dados do parceiro, por si só, não habilita pagamentos.

## Open Finance via Celcoin ITP

O plugin inclui um adaptador para a jornada ITP com redirecionamento da Celcoin:

- autenticação da aplicação via client credentials;
- criação da iniciação Pix e redirecionamento para a instituição financeira do pagador;
- callback do consentimento com correlação por `state`;
- webhook HMAC-SHA256 (`x-celcoin-signature`) e deduplicação por `x-celcoin-event-id`;
- consulta de status e emissão do ingresso somente após `payment.status=ACSC` e validação do valor/moeda;
- rejeição `RJCT` libera reservas de estoque e desconto;
- credenciais da plataforma criptografadas no servidor;
- CPF do pagador e dados de conta/PIX do recebedor coletados para a jornada.

Configuração: em **Eventos → Gateways e recebimentos → Open Finance**, cadastre Client ID, Client Secret, Brand ID e segredo HMAC; selecione o ambiente; conclua o contrato; registre no onboarding Celcoin as URLs de callback e webhook exibidas pelo painel; marque a URL de retorno registrada e habilite a integração. Em produção, marque a homologação/certificação somente após a aprovação real do parceiro. Os organizadores devem preencher os dados da conta recebedora Celcoin na aba **Recebimentos**.

**Limite de distribuição financeira:** a jornada ITP documentada pela Celcoin inicia o pagamento para um único recebedor. O plugin registra o valor da taxa da plataforma e o valor do organizador no pedido, mas esse adaptador não faz split nem retém automaticamente a taxa. O total é direcionado ao recebedor configurado, e a taxa fica contabilizada como valor a receber da plataforma. Para split automático, é necessário contratar e integrar um produto específico de split/liquidação compatível, com endpoints e homologação próprios. Não marque homologação de split com base apenas na API ITP.

**Importante:** credenciais e contrato de produção são fornecidos pela Celcoin após onboarding. A integração no código não equivale a credenciamento comercial, certificação, homologação de produção ou teste de liquidação real. O checkout permanece indisponível até os requisitos administrativos e os dados do recebedor serem preenchidos.
