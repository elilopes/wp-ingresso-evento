# Roadmap de implementação

## Fundação e cadastro
- [x] Plugin, eventos e formulário público.
- [x] Configuração de modalidade por evento: ingressos, mesas ou ambos.
- [x] Cadastro de setores por organizador com preço e capacidade.
- [x] Controles de quantidade +/− e resumo do carrinho.

## Compra, estoque e pagamentos
- [x] Pedido pendente e reserva atômica de estoque por setor.
- [x] Expiração de reserva e liberação do estoque.
- [x] Integração inicial Mercado Pago Checkout Pro Marketplace 1:1.
- [x] OAuth individual do organizador e renovação de token.
- [x] Configuração de recebimento global ou por evento, com herança da conta padrão.
- [x] Access Token privado e ID da conta recebedora armazenados de forma protegida.
- [x] Webhook com consulta server-side do pagamento, verificação de pedido/valor/moeda/recebedor.
- [ ] Homologar OAuth, Checkout Pro, PIX/cartão e split com contas de teste.
- [ ] Implementar reembolsos, conciliação e trilha de auditoria.
- [ ] Adaptadores de pagamento para Stripe Connect, Pagar.me, Asaas, PagBank, PicPay e outros gateways, após validar split/marketplace, OAuth/API, webhooks e reembolsos.

## Ingressos e entrada
- [x] Emissão de ingresso por unidade após confirmação de pagamento.
- [x] Número de série e token individual protegido.
- [x] Geração de QR Code com dependência Composer.
- [x] Endpoint de check-in autenticado com prevenção de reutilização.
- [x] Interface de leitura mobile usando BarcodeDetector e entrada manual alternativa.
- [ ] Testar câmera em Android, iOS/Safari e dispositivos de leitura dedicados.
- [ ] Criar permissões granulares e vincular equipe de check-in a eventos específicos.

## Conta do usuário
- [x] Meus dados, Meus eventos e Meus ingressos.
- [x] Conexão Mercado Pago no perfil do organizador.

## Mesas e planta do evento
- [x] Categoria de mesa e venda por unidade de mesa.
- [ ] Editor visual da planta, assentos/cadeiras, numeração de mesas e seleção de lugares específicos.

## Critérios obrigatórios antes de produção
- Testes automatizados PHP/WordPress e revisão estática.
- Testes de integração com contas Mercado Pago de teste e webhooks repetidos.
- Testes concorrentes de estoque, pagamento e check-in.
- Revisão de segurança, LGPD, reembolsos, acessibilidade e compatibilidade.
