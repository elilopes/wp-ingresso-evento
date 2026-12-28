# WP Ingresso Eventos

Plugin WordPress para gerenciamento de eventos, festas, venda de ingressos e reservas de mesas.

## Objetivos

- Cadastro e gerenciamento de eventos, organizadores, locais, datas e galerias.
- Formulário público opcional para submissão de eventos.
- Moderação configurável: publicação automática ou revisão administrativa.
- Ingressos pagos, gratuitos (0800) e mediante doação de alimentos.
- Lotes, capacidade, cupons, pedidos e emissão de ingressos com QR Code.
- Integração extensível com gateways: PIX, cartão, Mercado Pago, PicPay e outros.
- Editor visual de espaços com palco, pista, VIP, camarotes e mesas.
- Mesas numeradas, filas, cadeiras e configurações combinadas (ex.: duas mesas/6 lugares).
- Reserva concorrente e temporária de mesas, com liberação após expiração do checkout.
- Check-in por leitura/validação de QR Code.
- Painéis administrativos e de organizadores, relatórios e API REST.

## Decisões arquiteturais iniciais

- Plugin independente do WooCommerce; integração futura opcional.
- PHP + APIs nativas do WordPress, MySQL e REST API.
- Interface administrativa/publica em JavaScript; editor de planta com interação visual.
- Pagamentos processados exclusivamente no servidor, com confirmação por webhook.
- Não armazenar dados sensíveis de cartão.
- Reservas e pedidos devem usar transações/locks e idempotência para impedir dupla venda.
- Credenciais de gateways armazenadas com proteção adequada e nunca expostas ao frontend.

## Estado do projeto

Este repositório inicia a fundação do plugin. Os módulos de pagamento real, editor visual completo, checkout, QR Code e check-in serão implementados e testados em etapas próprias. Não configure este projeto para receber pagamentos reais antes da integração e validação dos webhooks de cada gateway.

## Instalação (desenvolvimento)

1. Copie a pasta `wp-ingresso-evento` para `wp-content/plugins/`.
2. Ative **WP Ingresso Eventos** no painel do WordPress.
3. Use o shortcode `[wpie_eventos]` para listar eventos.
4. Use `[wpie_cadastro_evento]` para exibir o formulário público de submissão (quando habilitado nas configurações).

Requisitos-alvo: WordPress 6.4+, PHP 8.1+ e MySQL 5.7+/MariaDB 10.4+.

## Segurança e conformidade

Aplicar capacidades específicas, nonces, sanitização/escape, validação de propriedade dos eventos, limitação de tentativas, logs sem dados de cartão e adequação à LGPD. Gateways devem validar assinatura/origem dos webhooks e confirmar o status consultando a API do provedor quando aplicável.
