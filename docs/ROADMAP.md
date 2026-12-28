# Roadmap de implementação

## Fase 1 — Fundação
- [x] Estrutura inicial do plugin e constantes.
- [x] CPT de eventos e tipos de ingresso.
- [x] Shortcode de listagem.
- [x] Formulário público básico.
- [x] Configuração de publicação automática ou revisão.
- [ ] Testes automatizados e compatibilidade com temas.

## Fase 2 — Eventos e organizadores
- [ ] Perfis/capacidades de organizador e propriedade dos eventos.
- [ ] Campos completos: categoria, duração, classificação, lotação, mapa/localização.
- [ ] Upload seguro de capa e galeria.
- [ ] Calendário e filtros.

## Fase 3 — Ingressos e pedidos
- [ ] Tipos: pago, gratuito e doação de alimentos.
- [ ] Lotes, estoque, limites, cupons e taxas.
- [ ] Checkout e confirmação idempotente.
- [ ] Emissão e validação de QR Code.

## Fase 4 — Pagamentos
- [ ] Contrato comum de gateway e registro de transações.
- [ ] Mercado Pago: PIX, cartão e webhooks.
- [ ] PicPay, conforme API e credenciais disponíveis.
- [ ] Adaptadores adicionais e fluxo de reembolso.
- [ ] Testes de sandbox, assinatura e repetição de webhook.
- [ ] Nenhuma credencial ou dado de cartão no navegador.

## Fase 5 — Planta e mesas
- [ ] Editor visual com palco, pista, VIP, camarotes e áreas customizadas.
- [ ] Filas, mesas numeradas e arrastar/soltar.
- [ ] Configuração de 2/4 cadeiras e junção de mesas em 6 lugares.
- [ ] Preço por setor/mesa e bloqueios administrativos.
- [ ] Reserva temporária atômica, expiração e prevenção de dupla reserva.

## Fase 6 — Operação e relatórios
- [ ] Painel do organizador e painel global.
- [ ] Check-in e prevenção de reutilização de ingresso.
- [ ] Vendas, ocupação, taxas, repasses e exportações.
- [ ] Logs, auditoria, privacidade e ferramentas LGPD.

## Critérios obrigatórios antes de produção
- Testes automatizados PHP/WordPress e testes de integração.
- Testes concorrentes de compra/reserva.
- Testes reais em sandbox de cada gateway.
- Validação criptográfica de webhooks e reconciliação de pagamentos.
- Revisão de autorização, CSRF, XSS, SQL injection e exposição de dados.
- Testes de instalação, atualização, desativação e remoção sem perda acidental de pedidos.
