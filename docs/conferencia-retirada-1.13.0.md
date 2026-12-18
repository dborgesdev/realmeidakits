# Corridas e conferência 1.13.0

A Home passa a abrir o filtro correspondente ao Kit Oficial ou Kit APPAI. O menu Solicitar kit e o rodapé Corridas abrem Todas. A página usa as modalidades publicadas pelo plugin, mantém as corridas selecionadas durante a troca do filtro e mostra quando a lista está vazia. O endereço registra o filtro para recarga e navegação pelo histórico.

A função existente **Conferência de retirada** ganha a exportação operacional. A instalação atualiza a função automaticamente com a versão. O acesso administrativo fica limitado à conferência, exportação e ao próprio perfil, com alteração e recuperação de senha e saída. As verificações do servidor restringem também URLs diretas, REST, AJAX e formulários. A planilha operacional mantém o formato XLSX e as colunas existentes, com campos financeiros, documentais e demais campos restritos em branco. A planilha administrativa mantém seus dados habituais.

Na **Central de retirada de kits**, abra o detalhe da inscrição para ver o responsável e o horário da baixa, além das alterações registradas no voucher. A mesma Central mostra o **Histórico de exportações**. As planilhas têm **Retirado por** e **Data e hora da retirada**. A data adicional usa o fuso do WordPress. Registros históricos preservam o identificador existente e informam quando o nome ou o responsável não está registrado. A conferência não permite reverter uma baixa.

## Cadastrar Sofia Bastos e Karyna Lima

1. Confirme o e-mail individual de cada colaboradora.
2. No WordPress, acesse **Usuários → Adicionar usuário**. Informe o nome, o e-mail confirmado e selecione apenas **Conferência de retirada**.
3. Marque a opção para enviar a notificação à usuária. Cada uma usa o link do WordPress para definir sua senha. Se necessário, reenvie o link de redefinição em **Usuários** ou oriente a usar **Perdeu a senha?** na tela de login.
4. Depois de entrar na tela de login do WordPress, a colaboradora é encaminhada à conferência. O próprio perfil e a saída também estão disponíveis na página.

## Instalação e reversão

Atualize juntos o ZIP do plugin e a pasta dist. Preserve a configuração do Apache e os dados do WordPress. O esquema continua na versão 6 e o child theme 1.3.0 segue compatível. Para reverter, restaure o plugin e os arquivos estáticos da mesma versão anterior. Preserve o banco e os metadados de auditoria. Consulte também as [instruções de atualização e reversão](homologacao-final-1.12.0.md#atualização).

A consulta pública a produção encontrou a estrutura anterior sem seletor e o bundle index-DslyrOsL.js, correspondente ao frontend 1.12.1 local. A versão interna do plugin em produção não foi inferida pelo HTML público.

## Validação

- Chromium em 320 e 1440 px com HTML gerado pelo template PHP local e dados de demonstração. Foram exercitados os filtros Oficial, APPAI e Todas, corrida de dupla modalidade, ausência de resultados, acesso direto, recarga, retorno pelo navegador e manutenção da seleção.
- Duas contas sintéticas autenticadas nativamente no WordPress verificaram capacidades, menu, consulta, baixa, bloqueio de repetição, nonce, URLs administrativas, operações REST, troca e redefinição de senha e preservação da identidade no histórico. O handler administrativo gerou e retornou um XLSX válido na réplica. O e-mail de redefinição foi interceptado no ambiente de teste.
- Passaram typecheck, ESLint, 53 testes Node, sintaxe PHP, build HostGator e as suítes PHP direcionadas de conferência, cupons, rascunhos, inscrições e integração. O check de fonte da Fábrica QA concluiu com dois itens aprovados e oito alertas de composição ou CSS autoral. A navegação responsiva foi exercitada no Chromium.
- As pendências anteriores de homologação do Mercado Pago e da regressão ponta a ponta de documentos e vouchers continuam registradas na entrega 1.12.1.
