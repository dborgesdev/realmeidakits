# Participantes e duplicidade 1.13.1

A etapa de participantes começa com **Selecione um cadastro**. É possível cadastrar uma pessoa, usar os dados do titular ou escolher pelo nome completo um cadastro vinculado. Os campos aparecem após a escolha. Dados obrigatórios ausentes precisam ser preenchidos. O CPF existente permite reaproveitar o cadastro ao salvar. O rascunho guarda a origem da seleção e os valores preenchidos. Rascunhos anteriores recuperam o cadastro vinculado ou os dados já digitados.

A duplicidade é verificada por CPF e corrida, independentemente de conta e modalidade. A consulta considera cadastros vinculados ao rascunho autenticado e devolve somente o participante e a corrida do rascunho atual. O checkout repete a consulta sob a trava existente, antes de criar o pedido. Pedidos pagos e pedidos pendentes ou em espera para corridas abertas impedem duplicidade. A retomada da própria tentativa usa o pedido existente. Rascunhos, pedidos cancelados ou recusados e pedidos pendentes cuja corrida encerrou deixam a contratação livre quando não existe outro pedido impeditivo.

## Instalação e reversão

Atualize em conjunto o ZIP do plugin e a pasta dist. Preserve o banco e os arquivos privados. O esquema continua em 6. Para reverter, restaure os arquivos estáticos e o plugin da mesma versão anterior. Consulte as [instruções de atualização e reversão](homologacao-final-1.12.0.md#atualização).

## Validação

O Chromium verificou os três caminhos, a obrigatoriedade da data de nascimento ausente, a recuperação e a manutenção das opções da corrida em 320 e 1440 px. Foram usadas respostas de demonstração. A réplica WooCommerce verificou duplicidade entre contas e modalidades, pedido pendente, em espera, pago, recusado e cancelado, além da exclusão do próprio pedido na retomada. Dois processos da réplica exercitaram a contenção da trava de checkout. Passaram typecheck, lint direcionado, 54 testes Node, sintaxe PHP e build HostGator. A Fábrica QA registrou os mesmos oito alertas de fonte já presentes na entrega anterior. A homologação integrada com Mercado Pago segue pendente, conforme a entrega 1.12.1.
