# Changelog

Um bloco por dia, do mais novo para o mais antigo. Formato fixo: `## AAAA-MM-DD` e uma linha `- ` por mudança (a tela do plugin lê este arquivo).

## 2026-12-18
<!-- v0.40.0 -->
- Nova aba Log na configuração do plugin Infobip: registra cada passo do SMS (envio, relatórios de entrega, respostas e descadastro, cron de recuperação, ignorados e erros) com as respostas da Infobip, dados pessoais mascarados. Fica 30 dias. Escolha o período e baixe em CSV ou Excel (permissão para gerenciar plugins).

## 2026-12-16
<!-- v0.39.0 -->
- Enviar SMS pela API e pelo MCP: novo campo opcional source (api ou n8n; padrão api), gravado no envio. Valor inválido retorna erro e nada é enviado.

## 2026-12-14
<!-- v0.35.0 -->
<!-- v0.36.0 -->
<!-- v0.37.0 -->
<!-- v0.38.0 -->
- Lista e detalhe de envios: nova coluna Tipo (Campanha, Segmento ou Direto), com filtro Tipo; o CSV exportado também traz o Tipo.
- Enviar SMS pela API e pelo MCP agora exige o campo origin (campaign ou segment), gravado como Tipo do envio. O teste de número fica como Direto.
- Configurações do plugin: nova aba Sobre, com a descrição do plugin e o link da documentação online.
- Formulário do número: o texto de ajuda do Remetente agora explica o formato (número internacional só com dígitos ou ID alfanumérico aprovado, registrado na conta Infobip) e avisa que algumas operadoras podem trocar o remetente.
- Formulário do número: os avisos de ajuda ao lado dos campos agora são recolhíveis.

## 2026-12-11
<!-- v0.33.0 -->
<!-- v0.34.0 -->
- Segurança: ao trocar o Base URL de um número, a chave de API salva é apagada e o número fica despublicado. Digite a chave de novo e publique.
- Segurança: o Base URL só aceita endereços da Infobip (api.infobip.com ou subdomínio). Números antigos com outro endereço continuam editáveis.
- Segurança: clonar um número (tela, API e MCP) não copia mais a chave de API. Digite a chave na cópia antes de publicar.
- Segurança: o webhook de um número só atualiza envios daquele número; o token de um número não mexe mais nos envios de outro.
- Segurança: o seletor de número do template e o seletor de template da ação de campanha listam só o que o usuário pode ver.
- Segurança: a URL de entrada/relatório (com o token) no detalhe do número aparece só para quem pode editar o número.

## 2026-12-09
<!-- v0.19.0 -->
<!-- v0.20.0 -->
<!-- v0.21.0 -->
<!-- v0.22.0 -->
<!-- v0.23.0 -->
<!-- v0.24.0 -->
<!-- v0.25.0 -->
<!-- v0.26.0 -->
<!-- v0.27.0 -->
<!-- v0.28.0 -->
<!-- v0.29.0 -->
<!-- v0.30.0 -->
<!-- v0.31.0 -->
<!-- v0.32.0 -->
- API REST: recuperar o status de disparos de SMS sem relatório de entrega (POST /api/infobip/sms-sends/recover, como o comando infobip:sms:recover), com maxAgeHours, dryRun (padrão true) e afterId; se a resposta vier cortada, use nextAfterId como próximo afterId; afterId negativo dá erro 422. Exige a permissão de recuperar disparos
- MCP: nova ferramenta de IA para recuperar o status de disparos de SMS sem relatório de entrega (por padrão só conta os candidatos, dryRun; só consulta a Infobip e atualiza com dryRun=false); exige a permissão de recuperar status de SMS da matriz de permissões
- MCP: novas ferramentas de IA para números de SMS: testar a conexão (por padrão só testa e mostra o que seria salvo; só grava as permissões com dryRun=false e acesso de edição) e enviar o SMS de teste (por padrão só mostra a prévia; só envia de verdade com dryRun=false, para um número publicado)
- API REST: testar as permissões de um número (POST /api/infobip/numbers/{id}/test) e enviar um SMS de teste (POST /api/infobip/numbers/{id}/send-test), como os botões da tela
- API REST: criar (POST), editar (PATCH), clonar (POST /clone) e excluir (DELETE) números de SMS em /api/infobip/numbers, com dryRun e as mesmas permissões das telas; a chave da API nunca é aceita nem devolvida (o número nasce despublicado e só publica depois de a chave ser digitada na tela Números); excluir um número usado por templates responde 409 com a lista deles
- MCP: novas ferramentas de leitura para a IA: ver um número e um template por id, listar números e templates com busca, filtro e paginação, listar disparos de SMS com filtros e ver as opções dos filtros
- MCP: novas ferramentas de escrita para a IA: criar e editar, publicar/despublicar, clonar e excluir templates de SMS, com dryRun ligado por padrão (só grava com dryRun=false) e as mesmas permissões das telas; excluir um template em uso por campanha é recusado e lista as campanhas
- MCP: novas ferramentas de escrita para a IA em números de SMS: criar e editar, publicar/despublicar, clonar e excluir, com dryRun ligado por padrão (só grava com dryRun=false) e as mesmas permissões das telas; a chave da API só pode ser definida pela tela e excluir um número com templates ligados é recusado
- API REST: consultar um número e um template por id (sem chave da API nem token de webhook), com busca, filtro de publicado, ordenação e paginação nas listas de números e templates
- API REST: criar (POST), editar (PATCH), clonar (POST /clone) e excluir (DELETE) templates de SMS em /api/infobip/sms-templates, com dryRun e as mesmas permissões das telas; excluir um template em uso por campanha devolve 409 com a lista de usos
- API REST: erros 422 de validação agora vêm com mensagens traduzidas
- API REST: listar disparos de SMS com filtros (campanha, template, número, origem, status, busca e período), ver as opções dos filtros e exportar os disparos em CSV
- Nova API REST em /api/infobip: consultar disparo de SMS por id, listar disparos de um contato, enviar SMS (por padrão só simula, dryRun), listar números e templates
- Novas ferramentas MCP para agentes de IA: consultar SMS, listar envios de um contato, enviar SMS (por padrão só simula, dryRun) e listar números e templates; se a Infobip recusar o envio, o resultado traz sent=false, o erro e o sendId do registro
- Novas receitas (prompts) MCP da Infobip para agentes de IA: infobip-send-sms (escolher número e template, simular com dryRun, mostrar o texto final e só enviar após o sim) e infobip-sms-troubleshoot (investigar SMS que falhou: ver envios do contato, abrir o status e explicar o erro)

## 2026-12-08
<!-- v0.17.0 -->
<!-- v0.18.0 -->
- Na tela de template de SMS, o texto e a ajuda ficam lado a lado e as variáveis aparecem em linhas Variável/Valor logo abaixo do texto

## 2026-12-07
<!-- v0.14.1 -->
<!-- v0.15.0 -->
<!-- v0.16.0 -->
- Na coluna Origem, os disparos feitos via n8n agora aparecem como N8N Dispatch
- Na tela de Disparos SMS, os campos De/Até usam o seletor de data padrão do Mautic, no formato do idioma
- Novo botão Exportar, ao lado de Filtrar, baixa em CSV todos os disparos que combinam com os filtros
- Em Detalhes > aba Disparo, passa a mostrar o body enviado à Infobip e o body de resposta de cada disparo

## 2026-12-06
<!-- v0.13.0 -->
<!-- v0.14.0 -->
- O plugin passa a registrar todo envio de SMS e seu status na própria tabela de disparos; o n8n só entrega ao plugin e não acompanha mais o status
- O relatório de entrega da Infobip atualiza o status do envio e o histórico (sem duplicar relatórios repetidos) e também o registro da campanha na linha do tempo do contato
- Falha por causa do contato (número inexistente, STOP) marca o contato como Não contatar (SMS); falha por causa da conta registra erro e alerta uma vez por número e erro a cada 6 horas
- Novo comando infobip:sms:recover (agende de hora em hora no cron) que consulta a Infobip pelos envios ainda sem status final, caso o Mautic tenha ficado fora do ar quando o relatório chegou; vale para as últimas 48 horas
- O remetente do número da Infobip passou a ser opcional: sem remetente preenchido, o envio sai sem o campo e a Infobip usa o padrão da conta
- Nova ação Testar HSM na edição do número: abre uma janela pedindo o telefone, mostra a mensagem de teste (somente leitura) e, ao enviar, exibe se o disparo foi aceito ou deu erro

## 2026-12-05
<!-- v0.11.0 -->
<!-- v0.12.0 -->
- Nova tela Infobip > Disparos SMS: lista os SMS da ação de campanha com data, contato, telefone, campanha, template, número, status (Pendente, Enviado, Entregue, Falhou, Não enviado) e erro; filtros por contato, campanha, status, template, número e período; os detalhes mostram a mensagem, o ID na Infobip e o histórico de status; permissão Disparos SMS em Configurações > Funções
- Nova tela Infobip > Templates SMS: cadastre templates de SMS próprios da Infobip, com o número (Router) que envia e texto com variáveis {{1}}, {{2}}... e a origem de cada uma (texto fixo ou campo do contato)
- Na tela do template, a aba Campanhas mostra quais campanhas o usam; também há ativar/desativar na lista e a permissão Templates SMS em Configurações > Funções
- Nova ação de campanha Enviar SMS (Infobip), com status Teste (só registra o que seria enviado), Produção (envia pelo número do template) ou Pausado; contatos Não contatar ou sem celular não recebem, e o relatório da Infobip atualiza o status do envio
<!-- v0.10.0 -->
- Descadastro por resposta de SMS (LGPD): se o contato responder com uma palavra como SAIR, PARAR, STOP, CANCELAR ou DESCADASTRAR, ele é marcado como Não contatar (SMS) automaticamente
- No cadastro do número há o campo Palavras de descadastro (digite e tecle Enter; em branco usa a lista padrão); nos detalhes aparece a URL das respostas, que deve ser colada na Infobip em número > encaminhamento de SMS recebidos

## 2026-12-04
<!-- v0.7.0 -->
<!-- v0.8.0 -->
<!-- v0.9.0 -->
- O Test connection agora mostra as permissões da chave: um aviso verde com o que está liberado (enviar SMS, relatórios de entrega, logs e saldo) e um aviso vermelho com o que falta e qual escopo ativar
- O resultado do teste fica salvo no número: emblemas Send, Reports, Logs e Balance (verde, vermelho ou cinza se nunca testado) aparecem na lista, nos detalhes e na edição do número
<!-- v0.6.0 -->
- O plugin agora envia SMS pelo Infobip usando a conta e o remetente do número escolhido (usado pelos templates de SMS do N8N Dispatch)
<!-- v0.5.0 -->
- Corrigido: ao clicar em Aplicar no cadastro de número, a chave de API não some mais do campo
- Corrigido: o Test connection aceita Base URL com caminho (ex.: o endereço completo de SMS) e trata 403 como conectado, pois a chave é válida e só não lê o saldo
<!-- v0.2.1 -->
<!-- v0.3.0 -->
<!-- v0.4.0 -->
- Nova aba "Change log" na tela do plugin, com as mudanças de cada dia
- Novo menu Infobip, com o logotipo da Infobip, e a tela Infobip > Numbers: lista de números de SMS, cada um com seu próprio Base URL e sua chave de API (várias contas)
- Cadastro de número com nome, remetente, Base URL e chave de API; a chave é guardada criptografada e há um olho para ver a chave salva
- Botão "Test connection" que testa o Base URL e a chave com uma consulta de leitura (saldo da conta) e mostra o resultado
- Coluna de status na lista, com botão para ativar ou desativar o número
- Nova seção Infobip em Configurações > Funções, com permissões de ver, criar, editar e excluir números
- Documentação do plugin publicada em GitHub Pages (guia em português com visão geral e instalação)
