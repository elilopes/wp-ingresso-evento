# WP Ingresso Eventos

Plugin WordPress para gerenciamento de eventos, venda de ingressos e mesas, cobrança de taxa de serviço e check-in por QR Code.

## Compra e modalidades
O organizador configura cada evento para vender **somente ingressos**, **somente mesas** ou **ambos**. Cada setor é cadastrado no editor do evento em uma linha:
`identificador | nome | ingresso/mesa | preço em reais | quantidade`

Setores sugeridos: Popular, Pista, VIP, Elite, Front-stage, Camarote avulso e Camarote grupo. A quantidade 0 representa estoque ilimitado. O visitante seleciona quantidades nos controles − / +; o carrinho apresenta preço unitário com taxa de serviço e total antes de ir ao checkout.

## Regra financeira e Mercado Pago
O comprador paga preço-base + taxa de serviço. A taxa é informada como `marketplace_fee` na preferência Checkout Pro; o organizador recebe a parte restante diretamente na própria conta Mercado Pago, de acordo com as regras do Split 1:1. Cada organizador precisa autorizar a plataforma via OAuth. É necessário configurar `WPIE_MP_CLIENT_ID` e `WPIE_MP_CLIENT_SECRET` no `wp-config.php`, e cadastrar no painel do aplicativo Mercado Pago o redirect URI `https://SEU-DOMINIO/wp-admin/admin-post.php?action=wpie_mp_oauth_callback`. A conta do marketplace e as contas vendedoras precisam atender aos pré-requisitos do Mercado Pago, incluindo KYC e habilitação do modelo marketplace. Verifique os requisitos e condições na documentação oficial antes de ativar pagamentos reais.

Exemplo de configuração no `wp-config.php` (use credenciais de teste durante homologação):

```php
define('WPIE_MP_CLIENT_ID', 'SEU_CLIENT_ID');
define('WPIE_MP_CLIENT_SECRET', 'SEU_CLIENT_SECRET');
```

O plugin usa o access token OAuth individual do organizador no backend, renova-o usando refresh token e envia a comissão da plataforma no checkout. Não coloque credenciais no JavaScript, páginas públicas ou repositório.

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
