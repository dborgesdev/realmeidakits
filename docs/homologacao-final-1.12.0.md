# Homologação final 1.12.0

Frontend e plugin 1.12.0. Esquema do plugin 6. O child theme 1.3.0 é compatível com esta atualização.

## Alterações

- Cards da Home e do catálogo público em PHP exibem a corrida, a disponibilidade e os controles existentes. A jornada usa **Kit Oficial** e **Kit APPAI**.
- A solicitação reutiliza o nascimento salvo. O cliente preenche datas ausentes em DD/MM/AAAA e o WordPress grava o valor em AAAA-MM-DD. O preenchimento de participantes fica no cadastro do titular.
- A projeção pública do plugin decodifica entidades HTML uma vez em campos editoriais de texto simples. React renderiza esses valores como texto. As páginas PHP continuam aplicando escape na saída. URLs, códigos e IDs seguem o contrato original.
- O cadastro usa /conta/ como destino padrão. O campo de retorno validado continua disponível para etapas legítimas.
- O salvamento e a retomada filtram referências documentais que perderam a associação ou o arquivo. A ação de descarte exige confirmação e a versão do rascunho, preserva o cadastro e os pedidos e retorna ao catálogo.
- Na Central de retirada, **Cupons de desconto** exige acesso à Central e a capacidade de gerenciar WooCommerce. Configure cupons percentuais ou fixos para o produto de serviço. Validade e quantidade são independentes. O código pode ser alterado enquanto o cupom estiver sem pedido. Desative cupons com histórico para preservar os vínculos.
- O resumo consulta o servidor e permite retirar o cupom. O WooCommerce aplica o desconto por pedido e grava uma linha de cupom. A confirmação recalcula os valores. Para pedidos de valor zero, o WooCommerce conclui o pedido e as regras existentes continuam decidindo a liberação do voucher.

## Atualização

1. Faça backup da raiz estática, de /app/wp-content/plugins/re-almeida-kits, do banco e do armazenamento privado.
2. Valide a atualização em uma réplica. Habilite cupons em **WooCommerce → Configurações → Geral** e confira o produto de retirada, a moeda BRL e o checkout. Configure um cupom de homologação no painel.
3. Instale o [ZIP do plugin](../wordpress/releases/re-almeida-kits.zip) pelo WordPress, substituindo a versão anterior. Use a pasta dist como raiz estática da entrega HostGator. Preserve as regras Apache do ambiente e a subpasta /app. Mantenha ativos os assets referenciados pelo manifesto Vite até trocar o HTML e o manifesto.
4. Antes da publicação, confira o checkout e o valor recebido no gateway de teste. Exercite pagamento síncrono e assíncrono, retomada, abandono, expiração, cancelamento, estorno, webhooks duplicados e duas compras disputando a última utilização. Confira a compatibilidade da janela de reserva do WooCommerce com a validade da tentativa assíncrona no Mercado Pago.

## Reversão

Suspenda a criação de novas solicitações durante a troca dos arquivos. Restaure o frontend e o plugin da mesma versão anterior e preserve o banco, os uploads e os registros de pagamentos. Se cupons já estiverem em uso, concilie seus pedidos pendentes e confirme o total no WooCommerce antes de permitir a retomada na versão anterior. Use o backup do banco como recuperação separada e preserve pedidos e alterações posteriores à cópia.

## Resultado da homologação local

- Typecheck, ESLint, 53 testes Node, sintaxe PHP e build HostGator executados. O teste de empacotamento compara o ZIP com os arquivos do plugin.
- Na réplica, as suítes de conta, cadastro de corridas, integração, rascunhos e homologação final passaram. A suíte nova verificou o desconto fixo e percentual, a aplicação em dois serviços, a última reserva, a retomada da mesma reserva, a liberação em caso de recusa, a confirmação repetida e o pedido de valor zero.
- Chromium em 320 e 1440 px verificou o card, a aplicação e remoção do cupom, foco, tecla Escape e confirmação do descarte. O navegador usou respostas de demonstração e os arquivos da build. A CLI Fábrica QA encontrou bloqueio de navegação para o servidor local.
- As suítes PHP de produção, operações e vouchers pararam na análise de documentos na réplica. As mesmas falhas ocorreram com o pacote anterior 1.11.1 na mesma réplica. A validação ponta a ponta de análise, e-mail, voucher e retirada permanece pendente.
- Pagamento e reembolso no Mercado Pago, chegadas simultâneas de webhooks e a janela de reserva frente ao pagamento assíncrono continuam pendentes no ambiente integrado. A disputa pela última reserva foi exercitada em sequência na réplica. Para executar o WooCommerce local em Windows, a réplica usou um ajuste temporário nas verificações de leitura do autoloader. O ajuste fica fora dos artefatos de entrega. Se o gateway puder aprovar uma tentativa depois de expirar a reserva nativa, o limite pode ser ultrapassado. Confirme essa janela antes de habilitar cupons limitados em produção.
