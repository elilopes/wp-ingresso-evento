# Roadmap de implementação

## Fase 1 — Fundação
- [x] Estrutura inicial, CPT de eventos e formulário público.
- [x] Configuração de revisão ou publicação automática.

## Fase 2 — Eventos e organizadores
- [ ] Perfis/capacidades específicas de organizador e propriedade dos eventos.
- [ ] Campos completos, upload seguro, calendário, mapas e galeria.

## Fase 3 — Ingressos, taxas e pedidos
- [x] Modelo inicial de ingresso emitido com serial único.
- [x] Cálculo separado do preço-base, taxa de serviço, total do comprador e recebíveis contábeis.
- [x] Token secreto com hash armazenado e check-in de uso único.
- [ ] Checkout, pedidos, estoque, lotes, cupons e emissão conectada à confirmação de pagamento.
- [ ] Gerador/renderer de QR Code integrado ao frontend e app de leitura.

## Fase 4 — Pagamentos e repasses
- [ ] Contrato comum de gateway e registro de transações.
- [ ] Mercado Pago: PIX/cartão, webhooks e split/marketplace quando habilitado pela conta.
- [ ] PicPay e outros gateways conforme APIs e recursos de split disponíveis.
- [ ] Reconciliação, reembolso, sandbox, idempotência e comprovantes.
- [ ] Não habilitar pagamentos reais antes dos testes end-to-end.

## Fase 5 — Conta e operação
- [x] Shortcode da área do usuário com Meus dados, Meus eventos e Meus ingressos.
- [ ] Painel do organizador, permissões e edição segura de dados.
- [ ] Scanner mobile/câmera e interface de check-in para equipe autorizada.
- [ ] Relatórios de vendas, taxas, repasses e auditoria.

## Fase 6 — Planta e mesas
- [ ] Editor visual com palco, pista, VIP, camarotes e áreas customizadas.
- [ ] Filas, mesas numeradas, cadeiras e combinação de mesas.
- [ ] Reserva atômica, expiração e prevenção de dupla reserva.

## Critérios antes de produção
- Testes automatizados PHP/WordPress e integração.
- Testes concorrentes de compra e check-in.
- Testes reais em sandbox de cada gateway e split.
- Revisão de autorização, CSRF, XSS, SQL injection, LGPD e logs.
