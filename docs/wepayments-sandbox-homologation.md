# WEpayments — plano de homologação sandbox

Este roteiro separa **testes determinísticos locais/CI** de **homologação real no ambiente sandbox**. O primeiro não movimenta dinheiro e não prova integração com a WEpayments. O segundo exige conta, credenciais e dados de teste fornecidos pelo parceiro.

## 1. Preparação segura

- Solicitar à WEpayments credenciais de API Key específicas de sandbox e o webhook secret correspondente.
- Confirmar qual Merchant ID sandbox está habilitado para Payin e Payout e quais dados Pix de teste podem receber transferências.
- Usar instalação WordPress de homologação com HTTPS público e certificado válido; não usar produção.
- Configurar ambiente **Sandbox** no plugin. Nunca copiar API Key, segredo HMAC ou dados bancários para issues, commits, logs ou esta documentação.
- Registrar/verificar os webhooks Payin e Payout pelo botão administrativo. Confirmar que a consulta posterior retorna URL, eventos e segredo esperados.
- Manter todos os gates comerciais desligados até a WEpayments confirmar por escrito o modelo de marketplace, submerchants, wallets e liquidação. Um teste técnico isolado em sandbox não concede autorização comercial.

## 2. Sequência Payin

1. Criar pedido de teste com valor baixo e comprador/documento de teste aceito pelo provedor.
2. Criar cobrança Pix e guardar, no ambiente restrito de homologação, ID, invoice, merchant, valor, QR Code e página de pagamento.
3. Pagar somente com o instrumento/conta de teste indicado pela WEpayments.
4. Receber webhook Payin e verificar HMAC-SHA256 sobre corpo bruto concatenado ao timestamp, tolerância de 300 segundos e comparação em tempo constante.
5. Confirmar que o webhook não é tratado como prova suficiente: consultar a cobrança pela API.
6. Validar ID, invoice, merchant, valor integral, moeda BRL e estado final CREDITED (ID 4) antes de confirmar pedido e emitir ingresso.
7. Reenviar a mesma notificação e confirmar idempotência: um pedido pago e uma única emissão.
8. Testar assinatura incorreta, timestamp expirado, invoice/merchant/valor divergentes, estado intermediário, pedido expirado e falha/timeout da consulta. Nenhum desses cenários pode emitir ingresso indevidamente.

## 3. Sequência Payout

1. Usar somente merchant e beneficiário Pix de teste expressamente autorizados pela WEpayments.
2. Confirmar autorização específica de Payout no ambiente sandbox; a opção não deve ser habilitada em produção como consequência dos testes.
3. Criar um único repasse de valor mínimo permitido e guardar invoice/ID.
4. Consultar o Payout pela API até obter estado final. Conferir destinatário, merchant, valor e identificador.
5. Receber webhook Payout, validar HMAC e reconciliar com a consulta autenticada.
6. Repetir a solicitação para o mesmo pedido: deve ser bloqueada localmente. Em timeout/resposta ambígua, consultar a invoice/ID com o parceiro antes de qualquer nova tentativa.
7. Testar rejeição, cancelamento, atraso e webhook duplicado sem criar repasse adicional.

## 4. Evidências obrigatórias

Registrar sem segredos: data/hora, ambiente, IDs de pedido/cobrança/transferência, merchant de teste parcialmente mascarado, valores, estados observados, HTTP status, resultado da validação HMAC, resultado da conciliação e quantidade de ingressos emitidos. Remover CPF, chave Pix, e-mail e tokens dos anexos compartilhados.

## 5. Critério de conclusão

A homologação técnica só passa após Payin e Payout reais no sandbox, webhook assinado, consulta independente, conciliação correta, idempotência e cenários negativos comprovados. A liberação multi-organizador exige ainda aprovação comercial escrita sobre submerchants, titularidade/segregação das wallets, liquidação, taxas, estornos e responsabilidades. **CI verde ou teste simulado não substitui esses critérios.**

## 6. Testes automatizados sem rede

Executar:

```bash
php tests/wepayments-adapter-smoke.php
```

Esse script simula a camada HTTP e verifica assinatura HMAC, criação e payload de Payin/Payout, consulta de Payout e bloqueio de duplicidade. Ele nunca chama a API externa e não deve ser apresentado como homologação real.
