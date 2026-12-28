# WP Ingresso Eventos

Plugin WordPress para gerenciamento de eventos, festas, venda de ingressos e reservas de mesas.

## Funcionalidades em desenvolvimento
- Eventos e submissão pública com revisão ou publicação automática.
- Ingressos pagos, gratuitos e por doação.
- Taxa de serviço configurável (percentual ou valor fixo), adicionada ao preço do ingresso. A contabilização separa o valor-base do organizador e a taxa da plataforma.
- Ingresso com número de série único e token secreto para validação por QR Code.
- Check-in autenticado por endpoint REST, com transição atômica para impedir reutilização.
- Área do usuário pelo shortcode `[wpie_area_usuario]`, com abas **Meus dados**, **Meus eventos** e **Meus ingressos**.
- Próximos módulos: checkout, gateways com divisão/repasse, geração visual do QR, editor de mesas e relatórios.

## Regra financeira
O comprador paga: **preço do ingresso + taxa de serviço**. O organizador tem direito ao preço-base; a plataforma registra a taxa de serviço. O repasse efetivo depende do gateway e de sua API de marketplace/split. Até que um adaptador de pagamento com split seja configurado e testado, os valores são apenas contabilizados e não há transferência automática.

## Segurança
O ingresso armazena somente o hash SHA-256 do token; o token original é entregue no momento da emissão para compor o conteúdo do QR. O check-in exige usuário autenticado com permissão operacional e marca o ingresso como utilizado de forma atômica. Nunca considerar o QR, isoladamente, como prova de pagamento: a emissão deve ocorrer somente após confirmação server-side do pedido.

## Instalação
Copie a pasta para `wp-content/plugins/`, ative o plugin e use:
- `[wpie_eventos]`
- `[wpie_cadastro_evento]` (habilitar nas configurações)
- `[wpie_area_usuario]`

Requisitos-alvo: WordPress 6.4+, PHP 8.1+ e MySQL 5.7+/MariaDB 10.4+.
