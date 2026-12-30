# Re Almeida Kits — projeto e histórico

## Importação de números de peito e liberação de kits

**Plugin 1.18.2 / esquema 6.** Em **Conferir retirada**, envie o XLSX de uma aba devolvido pela organização. O sistema identifica as colunas por cabeçalho e permite mapeamento manual. Corrida, CPF e número de peito são obrigatórios. Matrícula ou inscrição auxilia a conferência. O nome informado na planilha pode ser mapeado por letra e amostra, inclusive quando a coluna estiver sem cabeçalho. A correção exibe os dados originais na linha expandida e aplica alterações apenas à preparação. Registros sem inscrição localizada podem ser ignorados individualmente ou em lote. A decisão pode ser desfeita até a confirmação e os ignorados ficam separados no histórico. A busca associa CPF válido ao identificador da corrida e usa o título exato normalizado da planilha para resolver a corrida. Confira as linhas, corrija os conflitos no painel ou cancele e envie outra planilha. A numeração é única por corrida e a apresentação conserva os zeros iniciais fornecidos pelo Excel.

A confirmação informa quantos kits válidos entram no lote e quantas linhas ficam pendentes. Após o processamento, a mesma preparação conserva essas linhas e eventuais falhas, com mais um dia para a revisão. As linhas liberadas e as que já estavam sem alterações saem da preparação. O servidor volta a validar a identificação, pagamento, documentos e numeração antes de gravar. O histórico registra falhas por linha e o estado das notificações. A preparação é privada, vinculada ao operador e expira após um dia. O limite por planilha é de mil inscrições e 5 MB. O PHP precisa das extensões ZIP e DOM. Em homologação, confira também o processamento do WP-Cron e a proteção do arquivo temporário pelo PHP.

Em **Solicitações**, edite o número de peito e a situação na própria linha. **Salvar** grava o número. Ao selecionar **Kit liberado**, confirme a liberação individual com as mesmas regras da importação. Voltar a **Pendente** suspende o acesso ao voucher até nova liberação. A correção posterior do número em um kit já liberado conserva o voucher e a notificação existentes. O kit liberado fica disponível para consulta por nome ou número de peito. O voucher individual pode ser aberto em **Meus pedidos**. O resumo com os vouchers liberados é enfileirado por pedido e destinatário. A fila mantém o registro de aceite pelo transporte, falha conhecida ou resultado incerto. A confirmação financeira continua nas mensagens do WooCommerce. Os avisos ao cliente sobre número de peito e pendência documental saem do fluxo automático. A equipe consulta a documentação na Central e mantém os alertas administrativos pertinentes.

A entrega física acontece mediante identificação pelo nome ou número de peito. A configuração interna `KitRelease::PHYSICAL_PICKUP` mantém desativadas as ações legadas de baixa e câmera. Os registros de entregas e os vouchers históricos são preservados. A atualização não agenda reenvios retroativos. A Central mantém suas exportações e mecanismos documentais e financeiros.

### Conferência de vínculos antigos

Na réplica isolada, a solicitação 19 apresentou reembolso integral de R$ 26,00 registrado pelo meio de pagamento, saldo reembolsável zero e voucher invalidado. As solicitações 11–16 ficaram na lixeira sem pagamento, método, transação ou pendência operacional aberta. O encerramento operacional desses sete casos conserva pedido, status financeiro, documentos, titularidade e histórico. A solicitação 9 tem tentativa Pix registrada e exige conferência no Mercado Pago. A solicitação 8 aponta para o pedido pago 78, que tem cliente WooCommerce zero enquanto a conta WordPress original da solicitação está ausente. O backup identifica essa ruptura do vínculo, mas não registra como ocorreu a alteração.

Execute a revisão na hospedagem somente após a aprovação e a instalação do plugin. No diretório WordPress de `/app`, use WP-CLI com um administrador autorizado. Primeiro confira a simulação, que mostra os casos aptos e o número de inscrições. O método valida novamente o vínculo, o estado WooCommerce e as pendências antes de cada gravação. A segunda execução sobre um caso já encerrado registra zero alterações.

```sh
wp --user=LOGIN_ADMIN eval 'foreach ([11,12,13,14,15,16,19] as $id) { $r = \ReAlmeida\Kits\OrderRetention::closeReviewed($id); echo wp_json_encode(is_wp_error($r) ? ["id" => $id, "erro" => $r->get_error_message()] : $r) . PHP_EOL; }'
```

Para aplicar após a conferência, passe `true` como segundo argumento de `closeReviewed` no mesmo comando. O procedimento não executa reembolsos, cobranças, exclusões ou alterações de titularidade. Se uma das condições tiver mudado, revise a respectiva solicitação no WooCommerce. Novos vínculos ausentes ou divergentes continuam sujeitos a alertas. O procedimento não exige restaurar a réplica na hospedagem.

## Visualização consolidada na Central

Plugin **1.14.4 / esquema 6**. **Visualizar** reúne o pedido completo, a conferência documental e o histórico. Cada participante e corrida tem seus próprios anexos, controles de aprovação e registros operacionais. A análise reutiliza o endpoint da Central, mantém os detalhes abertos e atualiza o estado e a confirmação no diálogo. Ao salvar uma edição administrativa, a listagem é atualizada e os detalhes do mesmo pedido são reabertos. A atualização manual usa somente o ZIP do plugin pelo procedimento abaixo.

## Gestão de solicitações

**Plugin 1.14.5 / esquema 6.** A Central consulta os pedidos pelos IDs no HPOS, mantém uma linha por participante e corrida e exporta todos os registros filtrados, independentemente da página. A preferência de 50, 100 ou 200 registros é individual. O período usa a criação do pedido no fuso do WordPress. O início é inclusivo, o horário final é exclusivo e a data final sem horário inclui o dia inteiro.

A exclusão de contas e o descarte de pedidos vinculados são bloqueados enquanto houver retiradas pendentes ou pagamento em processamento ou conciliação. A proteção registra o responsável quando disponível. As rotinas de privacidade mantêm os identificadores financeiros e operacionais necessários enquanto houver pendências. Alertas distinguem conta ausente, pedido na lixeira, pedido inexistente e titular divergente. Descartes regulares de pedidos não pagos podem seguir o fluxo nativo.

A atualização 1.14.5 exige somente substituir o plugin no WordPress de `/app/`. Faça backup do banco, do plugin instalado e do armazenamento privado. Use **Plugins → Adicionar plugin → Enviar plugin**, envie `re-almeida-kits.zip` e confirme **Substituir o atual pelo enviado**. Confira a versão em **Plugins instalados** e abra **Re Almeida Kits → Solicitações**. Para reverter, reinstale o ZIP anterior no mesmo diretório, preservando o banco e o armazenamento privado.

Plugin **1.14.3 / esquema 6**. Na Central, **Inscrição** exibe o número de inscrição do Kit Oficial ou a matrícula do Kit APPAI, inclusive em pedidos antigos. Campos ausentes ficam vazios na planilha e aparecem com um travessão na tela. **Visualizar** e o nome do participante abrem as etapas e os dados registrados de todo o pedido.

**Editar** requer as permissões administrativas `manage_options` e `manage_rak_requests`. A correção vale para a linha selecionada, inclusive em pedidos pagos. As modalidades e as opções disponíveis vêm da corrida configurada. A troca exige justificativa e a diferença de valor ou a impossibilidade de calculá-la exige confirmação. O histórico operacional registra a correção. A compra original e as informações financeiras permanecem no WooCommerce.

O estado operacional atualizado alimenta a fila, o XLSX de 15 colunas, o acompanhamento, os vouchers e a conferência. A unicidade por CPF e corrida usa o mesmo bloqueio da finalização. Ao trocar modalidade ou CPF, os documentos voltam à conferência conforme as exigências aplicáveis. Arquivos substituídos ou incompatíveis ficam no histórico, e uma retirada já confirmada permanece registrada.

Para gerar a distribuição manual após o fechamento Git autorizado, execute `pnpm release:plugin` na `main` limpa e sincronizada. A pasta da versão em `.local-tools/releases/` recebe o ZIP do plugin, o SHA-256 e o manifesto de origem.

Na HostGator, faça backup do banco, do plugin atual e do armazenamento privado. No WordPress de `/app`, envie o ZIP em **Plugins → Adicionar plugin → Enviar plugin** e confirme a substituição da versão atual. O destino é `/app/wp-content/plugins/re-almeida-kits/`. Em caso de reversão, reinstale o ZIP anterior e preserve o banco e o armazenamento privado. A versão anterior exibe os dados originais do pedido e o histórico de correções fica armazenado para a reinstalação da versão atual.

## Exportação de retiradas — 18/12/2026

Plugin **1.14.1 / esquema 6**. A aba **Retiradas** segue as 15 colunas do modelo aprovado, com uma linha por participante e corrida, somente para solicitações com pagamento confirmado. A exportação respeita os filtros e as permissões do painel, ordena por corrida e nome e preserva os zeros iniciais. Os horários seguem o fuso configurado no WordPress.

A validação pontual usou dados de DEMONSTRAÇÃO para conferir filtros, seleção, múltiplos participantes e corridas, exclusão de não pagos e formatação no Excel. A exportação foi aplicada manualmente e conferida em produção pelo responsável antes da consolidação no Git. A versão 1.14.1 registra esse ajuste no código-fonte do plugin. O frontend e os pacotes de distribuição existentes permanecem na versão 1.14.0.

## Pagamento por modalidade e grupos de WhatsApp

Versão de homologação **1.14.0 / esquema 6**. A revisão compara Pix e cartão sem sair das seis etapas, e os grupos aparecem somente para pedidos com pagamento confirmado. Consulte as regras, procedimentos e limitações da [homologação 1.14.0](pagamentos-e-grupos-1.14.0.md).

## Seleção de participantes e duplicidade — 17/12/2026

Frontend e plugin **1.13.1 / esquema 6**. A etapa de participantes usa um único seletor, e a criação do pedido verifica CPF e corrida em todas as contas. Consulte a [entrega 1.13.1](participantes-1.13.1.md).

## Filtro e conferência de retirada — 17/12/2026

Frontend e plugin **1.13.0 / esquema 6**. O catálogo filtra pelas modalidades cadastradas e mantém a seleção. A função Conferência de retirada mantém acesso operacional restrito e as baixas e exportações registram o responsável autenticado. Consulte a [entrega 1.13.0](conferencia-retirada-1.13.0.md).

## Revisão e pagamento — 16/12/2026

Frontend e plugin **1.12.1 / esquema 6**. A etapa Revisão reúne o resumo, a edição, o cupom e o valor final. O botão abre o pagamento do pedido no WooCommerce. O endereço legado de pagamento e os rascunhos dessa etapa voltam à revisão. Consulte a [entrega 1.12.1](revisao-pagamento-1.12.1.md).

## Ajustes da homologação final — 16/12/2026

Frontend e plugin **1.12.0 / esquema 6**, com o child theme **1.3.0**. As regras de nascimento, cupons WooCommerce, recuperação de rascunhos e procedimentos de atualização e reversão estão na [entrega de homologação](homologacao-final-1.12.0.md).

## Meus Pedidos e identidade compartilhada — 19/11/2026

Frontend **1.11.1** e child theme **1.3.0**. O histórico apresenta corrida, pedido, data, valor e pagamento no acordeão fechado. A expansão agrupa participante, documentação, voucher e retirada. React e WordPress usam `/design/chrome.css` para as dimensões, tipografia, navegação e rodapé. O menu começa em Início e as páginas usam o arquivo existente `/favicon.ico`. O plugin **1.11.1 / esquema 6** atualiza o favicon e a navegação de contingência no HTML público das corridas.

No child theme, as partes com slug `header` ou `footer` são resolvidas pelos arquivos da marca durante a renderização. Uma versão salva no Editor do Site pode substituir o template completo e ainda precisa manter essas referências. A publicação coordenada deve incluir o CSS compartilhado e o favicon na raiz, o ZIP do child theme e o ZIP do plugin. O pacote estático mantém o manifesto Vite e as regras Apache permanecem na hospedagem.

Em Chromium local foram capturadas oito telas ou estados em 320, 375, 768, 1024 e 1440 px. A comparação verificou dimensões e centralização do cabeçalho, item ativo, crédito exato, favicon, ausência de overflow e teclado. O contraste calculado dos indicadores de estado, do item ativo e do foco ficou entre 5,97:1 e 9,18:1 nos fundos previstos. As capturas DEMONSTRAÇÃO estão em `.local-tools/production-qa/`. O checkout foi exercitado com o WooCommerce da réplica, sem gateway.

## Auditoria publicada e refinamentos locais — 19/11/2026

Plugin local **1.11.0 / esquema 6**, frontend HostGator e child theme **1.2.0**. Ordenação pela data do evento, RG/CNH em PDF pelo armazenamento privado, código de conferência no voucher, busca autenticada por CPF e ajustes de conta e confirmação. A auditoria publicada chegou ao rascunho salvo na etapa Documentos com a conta de demonstração. Resultados, limites, instalação, reversão e limpeza em [auditoria E2E de produção](production-e2e-audit.md).

## Correções funcionais e preparação para produção — 18/11/2026

Entrega local **plugin 1.10.0 / esquema 6**, frontend HostGator e child theme **1.1.0**, na branch `feat/hostgator-unified-architecture`. Preservados o trabalho visual anterior, a Home, o armazenamento privado, as contas e os pedidos. Nenhum commit, push, merge ou deploy nesta rodada. A versão 1.9.0 permanece como referência histórica abaixo.

A duplicidade por CPF/corrida agora usa exclusivamente `RequestQueue::paid()`. Pedidos não pagos não reservam o par e não são cancelados automaticamente. Tentativas idênticas retomáveis reutilizam o pedido, mantendo seu snapshot; rascunhos e pedidos continuam vinculados por chave idempotente. Tentativas encerradas saem da fila corrente, com acesso ao histórico por filtro explícito. Corridas anteriores são ocultadas pelo dia do evento no fuso WordPress, incluindo todo o dia atual.

Participantes são persistidos ao continuar, sem botão obrigatório de salvamento. Falhas preservam campos e vínculos já gravados. A conversão em pedido limpa a seleção temporária/retorno antigo e deixa de exibir rascunho ativo na conta. O histórico distingue pagamento, análise documental, voucher e retirada.

A Central reúne exceções financeiras e permite recebimento externo apenas com confirmação, valor integral, método e referência, capacidades administrativas e auditoria nativa WooCommerce. Utiliza `payment_complete`, sem segunda fonte financeira. Confirmações concorrentes detectadas após retorno do gateway geram bloqueio operacional de voucher e alerta; a conciliação financeira permanece no WooCommerce. Não há cancelamento/estorno automático de transações em trânsito.

O mailer WooCommerce é compartilhado por vouchers e nova fila de notificações. Reenvios manuais exigem confirmação, preservam QR e registram operador/destinatário/resultado. Novos avisos abrangem número de peito, rejeição/pendência, reenvio documental à administração e falhas persistentes. A fila tem chave única, tentativas controladas, resultado incerto sem reenvio cego e recuperação pela auditoria. Os e-mails nativos de pedido/pagamento/cancelamento/reembolso continuam exclusivos do WooCommerce. Links de PDF exigem login e titularidade, preservam o destino e não expõem QR. Links de correção documental abrem o participante correto na conta.

O child theme utiliza os assets da raiz com URLs completas, inclusive Montserrat/Nunito Sans, e templates próprios de página/checkout, mantendo o tema-pai intacto. `/app/` sem parâmetros e o catálogo WooCommerce não utilizado retornam ao site; REST, Ajax, ações, login, checkout e callbacks com parâmetros permanecem acessíveis.

Validados typecheck, lint, 51 testes Node, build HostGator, 55 verificações funcionais PHP/HTTP/Chromium e 43 verificações de vouchers. Conta/checkout exercitados em 320/390/768/1440 px com dados sintéticos, sem cobrança ou entrega real de e-mail.

Roteiro, módulos, migração, resultados e limites da homologação em [correções para produção](wordpress-production-readiness.md). Pacotes destinados à instalação manual; frontend em pasta normal, sem substituir `.htaccess`.

## Ciclo de vouchers e retirada — 18/11/2026

Implementação local **1.9.0 / esquema 5**, em `feat/hostgator-unified-architecture`, preservando as alterações visuais ainda não integradas. A arquitetura continua React estático no Apache e WordPress/WooCommerce em `/app/`, com cookies nativos e nonce REST. Esta seção substitui as pendências históricas abaixo quanto à implementação de vouchers, e-mail e conferência; não declara homologação ou publicação em produção.

Vouchers individuais são reconciliados pelos eventos reais de pagamento/estorno, pela análise/substituição documental e por rotina agendada. A regra usa `RequestQueue::paid()` e aprovações vinculadas à versão do arquivo. A Central permite análise antes do pagamento. Apenas participantes elegíveis são liberados. Cancelamentos, reembolsos inclusive parciais e perda de regularidade impedem novas retiradas; entregas concluídas permanecem auditadas e recebem aviso de exceção administrativa.

O esquema acrescenta a tabela de vouchers, capacidade `confirm_rak_pickups` e papel restrito `rak_pickup_staff`. PDFs são produzidos somente no download autenticado e nunca gravados em diretório público. O QR contém uma referência aleatória de 256 bits no fragmento da URL da conferência; não autoriza acesso público nem registra entrega. Consulta e confirmação são POST protegidos. A confirmação grava estado e auditoria em uma atualização condicional por revisão, sob o bloqueio existente da solicitação. O estado utilizado é projetado na Central e no acompanhamento, sem permitir apagá-lo pelo seletor antigo.

A notificação usa o mailer transacional do WooCommerce, com fila WP-Cron, aquisição exclusiva e até cinco tentativas por série. `sent` significa aceite pelo transporte, não prova de chegada à caixa postal. Interrupções com resultado incerto exigem conferir o transporte antes de autorizar reenvio pela Central; a autorização fica auditada. O e-mail não bloqueia o voucher e não leva anexos privados ou token QR. Não existe garantia de entrega exatamente uma vez entre banco e SMTP; o tratamento explícito de resultado incerto evita reenvios automáticos cegos.

Executados: typecheck, lint, 48 testes Node, build HostGator, sintaxe PHP 8.3, 43 verificações locais de vouchers, HTTP real com sessões sintéticas, dois processos PHP concorrentes, regressões de catálogo (50 verificações), rascunhos (10), Central e histórico documental. Chromium decodificou o QR do PDF renderizado e verificou a interface em 320/390/768/1440 px, incluindo confirmação explícita e falha de conexão com API interceptada. E-mails foram interceptados em QA; nenhuma cobrança foi realizada. Câmera física, Safari/iOS, entrega SMTP, webhook do gateway e concorrência no MySQL/MariaDB da HostGator ainda exigem homologação. A réplica usa SQLite e não comprova comportamento do banco de produção.

Consulte [implementação, matriz de QA, instalação e reversão](wordpress-vouchers.md). Nenhum commit, push, PR, merge ou deploy realizado nesta entrega.

## Solicitação operacional e preço único

A integração da versão 1.4.0 usa rascunho versionado por titular, documentos privados, solicitações vinculadas a pedidos WooCommerce, acompanhamento e operação administrativa. Cada corrida tem um único preço-base. O checkout nativo escolhe o meio de pagamento. A ativação em ambiente real depende da configuração e homologação do WooCommerce, do armazenamento privado e do Mercado Pago. Consulte o [procedimento operacional](wordpress-requests.md). As seções abaixo registram decisões anteriores.

## Arquitetura HostGator — 09/11/2026

A raiz serve React estático no Apache. WordPress e WooCommerce em /app/ administram corridas, identidade e participantes. A REST fica em /app/wp-json/re-almeida/v1/. O plugin 1.3.0 conserva o esquema 3 e entrega catálogo, detalhes e sitemap a partir do mesmo modelo público da REST. Os controles React mantêm a seleção e a jornada de solicitação.

A autenticação ativa usa cookies nativos e nonce REST. O servidor conserva o PKCE legado até o aceite da substituição. Checkout integrado, pedidos, pagamentos, uploads privados e vouchers operacionais permanecem pendentes. Consulte a [autenticação](wordpress-authentication.md), a [implantação e reversão](wordpress-deployment.md) e o [QA](qa-hostgator.md). As seções seguintes são históricas.

## Consolidação dos Blocos B e C — 09/11/2026

O Bloco B entrega cadastro administrativo de corridas, catálogo REST consumido pelo React, bibliotecas versionadas de documentos e condições e download de modelos públicos em branco. O Bloco C entrega contas `customer`, CPF único para titulares, recuperação de senha pelo WordPress e até 20 participantes persistidos por titular. O plugin permanece na versão **1.2.0 / esquema 3**, com autenticação por código PKCE de uso único.

A solicitação no React ainda é um rascunho. Upload privado, registro definitivo de solicitações, pedidos, checkout, pagamentos e acompanhamento operacional continuam pendentes. A publicação do frontend e a migração para `/app/` com contas nativas do WooCommerce e páginas de corrida renderizadas no servidor são etapas separadas. Os registros abaixo descrevem as rodadas anteriores de implementação e QA.

> **Escopo vigente — 05/11/2026, Bloco C:** contas customer, autenticação, CPF único e até 20 participantes por titular persistidos no WordPress. Acesso entre domínios por código PKCE de uso único; senhas ficam no fluxo WordPress e o bearer somente na memória do React. Catálogo real com pnpm dev. Checkout, pedidos e uploads privados permanecem futuros. Plugin **1.2.0 / esquema 3**, sem deploy nesta rodada. As notas abaixo preservam o histórico.

> **Escopo vigente — 30/10/2026:** V2 de desenvolvimento consome exclusivamente a API pública https://app.realmeidakits.com.br/wp-json/re-almeida/v1 com `pnpm dev`, sem modos/env de integração, fixtures no aplicativo ou avisos de demonstração. Formulários vazios; sem upload privado, envio de pedido ou pagamento implementado. Plugin **1.1.1** libera leitura local em loopback/portas 5173–5199; atualização no servidor é necessária. Worker publicado e main preservados. Os registros abaixo descrevem etapas históricas e não substituem esta orientação. [Setup](wordpress-setup.md) e [QA atual](qa-block-b.md).

> Atualização de 29/10/2026: refinamento entregue no plugin **1.1.0 / esquema 2**, com oito abas, bibliotecas versionadas de documentos/condições, PDFs públicos em branco e duplicação revisada. API e React integrados, mantendo demo padrão e bloqueio de pedidos/pagamentos operacionais. Consulte [implementação](wordpress-implementation.md), [operação](wordpress-setup.md) e [QA](qa-block-b.md). A descrição histórica da V2 abaixo não limita o backend expressamente solicitado nesta evolução.

> Atualização de escopo em 27/10/2026: o Bloco B autoriza backend de cadastro de corridas e catálogo REST, conforme [especificação autossuficiente](wordpress-block-b.md). As restrições abaixo descrevem a V2 demonstrativa e continuam válidas para pedidos, documentos, autenticação e pagamentos; não impedem o módulo administrativo/API solicitado nesta rodada. Prévia padrão em `demo`; sem commit, push, PR ou deploy nesta rodada.

Atualizado em 21/10/2026, sobre o baseline `e43a57e8f0614a377e6a569778f4ac34c55a63bd`. As decisões desta revisão **substituem expressamente** as regras anteriores de uma participante por pedido e de conta individual impedindo pedidos para terceiros.

## Objetivo e limites

Evoluir a V1 e a V2 existentes, preservando identidade, imagens e componentes. Um responsável organiza um pedido individual ou em grupo, com várias participantes e corridas, e um pagamento consolidado apenas simulado. O serviço apresentado é retirada de kits, sem venda de inscrições. O CTA aprovado “Finalizar inscrição →” identifica a continuidade da solicitação.

Sem backend, autenticação, consulta de CPF, upload remoto, persistência, pagamento, análise de documentos, envio de mensagens, QR operacional ou administração React. Estado apenas na memória; atualizar a página apaga a sessão. Não usar dados, CPFs ou documentos reais. Fatos e regras vêm dos documentos; conceitos visuais não transformam exemplos em fatos reais da Renata.

Branch existente `feat/v2-preview`. O QA foi concluído antes da publicação. Em 21/10/2026, o usuário autorizou expressamente commit, push, PR, merge na main e deploy da V2 no Worker existente https://realmeidakits.smartlocal.workers.dev/, após validações. O domínio definitivo permanece pendente. Repositório https://github.com/dborgesdev/realmeidakits . Futura aplicação https://app.realmeidakits.com.br/ ; hospedagem prevista HostGator Plano M.

## Jornada e páginas

### Ajuste local dos CTAs por modalidade — 21/10/2026

Rodada posterior à publicação da V2, implementada em `feat/v2-preview`. Após avaliação local, o usuário autorizou commit, push, PR, merge na main e deploy no Worker existente em 21/10/2026. Domínio definitivo permanece pendente.

Hero mantém foto, identidade e composição, com os atalhos “Sou associado à APPAI” (primário vermelho) e “Já comprei meu kit com a organização” (secundário branco/outline), nesta ordem. Descrição esclarece que não há venda de inscrições oficiais. Mobile empilha botões com texto flexível e toque de pelo menos 52px.

`Draft.preferredModality` é uma preferência opcional para novas configurações, centralizada nas regras/contexto. Links `?modalidade=appai|oficial` do Hero e da seção Modalidades são consumidos no catálogo e removidos da URL. Novas atribuições participante/corrida usam a preferência se oferecida; caso contrário, usam a primeira modalidade válida. O catálogo direto não define preferência global obrigatória e mantém a seleção normal editável. Cada participante pode alterar sua modalidade sem afetar os demais. Retornar pela home ou escolher outro atalho não sobrescreve campos, documentos ou itens já preenchidos. Nova inscrição, atualização e seleção direta após concluir descartam a preferência anterior; clicar em um atalho após concluir cria rascunho limpo com a nova preferência explícita. Nenhuma nova rota, formulário separado, integração ou regra de elegibilidade.

- Home preserva hero e seções componentizadas, com entrada pelo catálogo ou seleção dos cards.
- `/corridas` e `/corridas/:slug`: seleção global sem duplicação, faixa fixa contextual somente com seleção e antes da finalização. Desktop exibe quantidade e referência mínima ilustrativa para uma pessoa por corrida, claramente diferente do total definitivo; após configurar todos os participantes, mostra o total real da simulação; mobile prioriza quantidade/CTA e expande detalhes. O total definitivo do exemplo depende das atribuições e opções. Espaço inferior observado dinamicamente e safe area evitam ocultar o fim da página.
- Detalhe usa imagem original conceitual em destaque com overlay e conteúdo extenso em superfície sólida.
- `/solicitacao/:stage`: **pedido → responsavel → participantes → documentos → condicoes → revisao → pagamento**. Quantidade individual ou grupo; responsável separado; atribuição explícita das corridas a cada participante; campos pessoais uma vez por pessoa. Sete etapas com indicador. Links antigos de etapas são redirecionados; links V1 com slug levam à corrida.
- `/conclusao`: tela distinta de sucesso “Pedido finalizado!”, identificador fictício, resumo agrupado, vouchers, grupos quando disponíveis, acompanhamento e nova inscrição. Nenhum formulário ou ação comum de edição.
- `/acompanhamento`: responsável e participantes com status por pessoa/corrida; sem login ou consulta de identidade. Sem snapshot apresenta estado vazio.
- `/orientacoes`, `/privacidade` e 404. Sem painel administrativo ou área de conta completa em React.

## Responsável, participantes e inscrições para retirada

Limite inicial centralizado em `src/config/preview.ts`: **20 participantes**. Quantidade inicial de 2 até o limite para grupo; inclusão e remoção posteriores preservam as demais pessoas. Reduzir quantidade remove as últimas pessoas e seus itens; adicionar gera identidade fictícia nova, sem recuperar dados descartados. Nenhum nome de equipe.

Responsável: nome fictício editável, e-mail `responsavel@example.invalid`, telefone e identificação DEMO fixos. Futuro titular da conta e transação. Participante: nome, CPF fictício único `DEMO-CPF-001` etc., nascimento e telefone de exemplo. A ação explícita “Esta pessoa sou eu” copia nome e contato do responsável somente para a pessoa escolhida, mantendo sua identidade demonstrativa. Não há cópia automática entre pessoas.

Cada combinação participante + corrida aparece uma vez. Selecionar corridas no catálogo não as atribui automaticamente ao grupo. Cada pessoa precisa de pelo menos uma atribuição, que mantém modalidade, distância, kit, tamanho condicional, retirada, valor, documentos, condições e estados próprios. Accordion abre uma pessoa por vez, com progresso contextual à etapa: dados/opções completos ou pendentes; na etapa documental, quantidade de documentos pendentes. “Próximo participante” fecha o atual, abre o próximo, rola ao cabeçalho e focaliza seu botão, respeitando scroll-margin e movimento reduzido. Não aparece para uma única pessoa ou no último painel. Adicionar participante abre e focaliza o novo painel.

Ao tentar continuar com pendências, a regra identifica o primeiro campo/grupo relevante, abre o painel correspondente e move o foco até o controle, com mensagem específica, aria-invalid e aria-describedby. O formulário usa validação dirigida para incluir painéis fechados; resumo acessível permite retornar à pendência. Digitar não reposiciona o foco; corrigir o campo remove seu erro visível. Labels visuais não repetem a corrida quando o agrupamento já a identifica; controles mantêm nomes acessíveis completos quando necessário. Remover uma corrida do catálogo remove apenas seus itens de todas as pessoas, mantendo identidades.

## Corridas e modalidades

Fixtures em `src/data/events.ts`; tipos em `src/types/domain.ts`. Preservadas as três provas conceituais e uma edição encerrada. Datas, valores, pontos, condições, tamanhos e eventos são DEMONSTRAÇÃO; não constituem oferta real. Imagens conceituais e `logo-corredor-original.jpg` preservados. Data e prazo opcionais. Disponibilidade depende de status e prazo, incluindo igualdade no encerramento; validação futura autoritativa no WordPress.

- Kit Oficial: número demonstrativo de inscrição/pedido `DEMO-INSCRICAO-001`, distância, tipo de kit e local quando configurados; sem matrícula APPAI.
- APPAI: matrícula APPAI `DEMO-101` editável por inscrição, não matrícula funcional; camiseta com número exige tamanho da grade da corrida; somente número não exige tamanho. Valores e opções não são globais.
- Mudar modalidade reinicia documentos e campos exclusivos daquele item; mantém distância/local se válidos, sem afetar outra pessoa ou prova.
- Circuito e Primavera têm ambas; Desafio somente APPAI. Requisitos distintos: Circuito Oficial identidade/inscrição/autorização; Circuito APPAI identidade/autorização; Primavera Oficial inscrição, APPAI identidade; Desafio identidade/autorização/declaração.

## Documentos e condições

Documento pessoal pertence à participante. A primeira pessoa representa cenário fictício predefinido de documento existente: “Já existe um documento cadastrado para esta participante.” Reuso depende de checkbox explícito de autorização; substituição, atualização e remoção continuam disponíveis. Outras pessoas começam pendentes. Não existe busca de CPF, exposição, visualização ou download de anexos pessoais pelo responsável.

Documentos específicos e autorizações pertencem à inscrição para retirada, sem reaproveitamento automático entre provas ou pessoas. Selecionar exemplo ou arquivo local armazena somente marcador genérico; conteúdo e nome do arquivo não são lidos, enviados ou guardados. PDF/JPG/PNG até 5 MB. Isso não representa validação documental.

A pessoa responsável aceita cada condição **uma única vez por corrida selecionada no contexto do pedido**, independentemente da quantidade de participantes. `Draft.acceptedConditions` e o snapshot final guardam registros por ID da corrida e versão demonstrativa da condição. A versão combina a identificação e o conteúdo exato da minuta: mudar ID ou texto torna o aceite anterior inválido. Adicionar outro participante, mudar opções ou modalidade sem mudar as condições da corrida preserva os aceites válidos. Retirar uma corrida do catálogo remove seus aceites; reinseri-la exige novos aceites. Cada condição da mesma corrida exige sua própria confirmação, sem duplicar checkbox por pessoa.

Esse aceite geral não substitui documentos e autorizações individuais exigidos pela inscrição para retirada. A etapa é organizada por corrida e informa os participantes vinculados. Não permitir finalização com condição obrigatória pendente. Minuta do Circuito sobre até dois meses após não comparecimento e possível doação posterior permanece sujeita à validação jurídica e operacional. A prévia não registra um aceite jurídico real.

## Revisão, simulação e bloqueio

Revisão agrupada por participante. O total soma os serviços selecionados em centavos. Valores ausentes aparecem a confirmar. Edição de participantes, opções, documentos e condições permitida antes da finalização.

“Confirmar pagamento e finalizar” informa expressamente ausência de cobrança. Sem QR Pix, chave, cartão ou confirmação bancária. Cria snapshot local profundamente copiado e congelado `DEMO-PEDIDO-001`; todas as mutações comuns são bloqueadas no contexto e nas regras. Acesso às etapas por URL ou voltar do navegador redireciona para conclusão. Iniciar **Nova inscrição** libera um novo rascunho. Também é possível voltar à home, catálogo ou detalhe e selecionar uma corrida aberta: essa ação cria automaticamente um rascunho limpo, sem reabrir o snapshot anterior. Participantes preenchidos, documentos, opções e aceites do pedido anterior não são herdados. Corridas encerradas continuam indisponíveis, inclusive após concluir. A tela anterior de conclusão deixa de estar disponível ao iniciar outro pedido: não existe histórico persistente nesta prévia. Recarregar também apaga toda a memória, sem recuperar pedido anterior.

## Vouchers, PDF e acompanhamento

Um voucher por participante/corrida: `DEMO-VOUCHER-<participante>-<corrida>`. Exibe marca original, identidade fictícia, modalidade, kit, tamanho quando aplicável, distância, pedido e orientações. Marca d’água e aviso “DEMONSTRAÇÃO — SEM VALIDADE”; sem QR ou prova operacional.

Botões Baixar PDF, Entrar no grupo de WhatsApp e Acompanhar pedido. **Baixar PDF gera e baixa um PDF A4 individual diretamente no navegador**, com a marca JPEG original incorporada, fonte padrão WinAnsi, informações da inscrição e marca d’água. Sem biblioteca adicional, backend ou leitura de anexos privados. O documento não é autorização operacional. A geração é separada em `src/state/voucherPdf.ts`, testada estruturalmente e conferida por extração de texto e renderização.

URL de grupo é opcional e só deve ser configurada quando confirmada; nenhuma URL inventada. Sem URL confirmada, o botão de entrar no grupo não é exibido e uma explicação permanece visível. Links HTTPS WhatsApp válidos abrem em nova aba com proteção de opener. Não há envio de mensagem.

Acompanhamento por pessoa/prova distingue financeiro, documentos, número de peito, kit e retirada. Primeiro item mostra `001 — EXEMPLO`, demais aguardam atribuição. Seletor muda somente cenário ilustrativo de retirada, sem atualizar snapshot ou executar operação. Pagamento não implica número, disponibilidade ou retirada. Documentos do exemplo completos não são documentos analisados/aprovados.

## Qualidade e implantação preservada

React + TypeScript + Vite + Tailwind + pnpm, lockfile preservado; sem novas dependências. Seções e etapas em arquivos próprios; configuração, fixtures e regras separadas da apresentação. Formulários off-white, branco, grafite/ardósia, ajuda areia e conclusão verde discreto; marca vermelha nas ações e erros. Hierarquia título bold, subtítulo semibold, labels medium e ajuda regular. Labels, teclado, foco, erros, estados textuais e reduced motion; responsividade alvo 320–1440px.

Footer mantém “Desenvolvido por Douglas Borges - Smart Local”, https://smartlocal.com.br , nova aba e `noopener noreferrer`.

Wrangler preservado: Worker `realmeidakits`, Static Assets `dist`, fallback SPA, workers.dev e nenhum backend/domínio. Preview com noindex, robots bloqueado e canonical por origem/configuração. Typecheck, lint, testes, build e QA registrados em [qa.md](qa.md).

## Pendências funcionais

Confirmar com Renata eventos reais, preços, distâncias, grades, pontos, datas, documentos, condições e minuta jurídica. WordPress/WooCommerce, conta do responsável, segurança documental, papéis, relatórios, pagamentos e procedimento de edição após pagamento dependem de avaliação futura, conforme [integration.md](integration.md). WhatsApp oficial opcional sujeito à aprovação e custos. Nenhum contrato de API, esquema SQL ou integração criado nesta fase.

## Terminologia e ações aprovadas

“Inscrições abertas/encerradas”, “Finalizar inscrição”, “Escolha suas corridas”, “Dados dos participantes”, “Confira seu pedido”, “Ir para pagamento →”, “Pedido finalizado!”, “Acompanhar pedido”, “Voucher de retirada” e “Nova inscrição”. Linguagem neutra para participantes e pessoa responsável. O serviço continua sendo retirada de kits, não venda de inscrição oficial.

Avançar/concluir: primário vermelho. Voltar, Próximo participante, edição relevante, vouchers e Nova inscrição: secundários neutros com borda. Revisão reúne edição da pessoa responsável, participantes, documentos e condições em grupo único; não repete links equivalentes em cada subtotal. Conclusão mantém Acompanhar pedido como ação principal, com Ver vouchers e grupos e Nova inscrição secundários.
