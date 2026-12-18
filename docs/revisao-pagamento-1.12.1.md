# Revisão e pagamento 1.12.1

- A etapa 6 mostra os dados da solicitação, os links de edição e o resumo financeiro. A etapa 7 é o pagamento no WooCommerce. URLs e rascunhos legados de pagamento retornam à revisão.
- A validação anterior exigia uma marca interna do plugin, o que excluía cupons criados no painel nativo. Também consultava o saldo antes de procurar um pedido idêntico já reservado. Cupons nativos percentuais e fixos de carrinho são aceitos conforme as regras do WooCommerce. Na Central, os perfis autorizados continuam podendo criar e editar cupons e acessar a lista nativa.
- O WooCommerce calcula os descontos e grava seus valores no pedido. A retomada usa o pedido existente. A reserva nativa controla a disputa pelo limite, e o valor zero usa a confirmação do WooCommerce com as regras vigentes de documentos e vouchers.

## Instalação e reversão

Use o ZIP do plugin e a pasta dist da mesma entrega. Siga as [instruções de atualização e reversão](homologacao-final-1.12.0.md#atualização). Preserve a configuração Apache, o banco e o armazenamento privado. O esquema do plugin permanece na versão 6. O child theme 1.3.0 continua compatível.

## Validação executada

- Typecheck, ESLint, 53 testes Node, sintaxe PHP e build HostGator.
- Na réplica WooCommerce, cupons fixos e percentuais, código inválido, validade, inativação, esgotamento, limite por cliente, retomada, recusa, cancelamento, confirmação repetida, valor zero e leitura de rascunho legado.
- Chromium em 320 e 1440 px confirmou a revisão única, aplicação e remoção do desconto, além do direcionamento ao WooCommerce com e sem cupom. A verificação de navegador usou respostas de demonstração.

## Limites da validação

O ambiente local usa o WooCommerce sem o Mercado Pago. A reserva da última utilização foi exercitada em sequência. Antes de liberar cupons limitados, confirme em um ambiente integrado que o gateway não pode aprovar um pagamento depois que a reserva nativa expira. Valide o valor recebido pelo Mercado Pago, o ciclo assíncrono, a concorrência real, os webhooks e os reembolsos. A regressão ponta a ponta de documentação e vouchers permanece pendente na réplica, como registrado na homologação anterior.
