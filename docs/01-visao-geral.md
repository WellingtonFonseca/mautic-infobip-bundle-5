---
id: visao-geral
titulo: Infobip
grupo: Visão geral
---

## 1. O que é o plugin {#o-que-e}

- Plugin do Mautic 5 para usar a Infobip, só para SMS.
- A versão atual (0.3.0) instala, aparece em Configurações > Plugins com o ícone, registra a integração Infobip e traz a tela de números de SMS.
- O envio de SMS pela API da Infobip ainda não está disponível; chega em uma versão futura.

## 2. Instalação {#instalacao}

- Copie a pasta para `plugins/MauticInfobipBundle`.
- Rode `php bin/console mautic:plugins:reload`.
- Abra Configurações > Plugins e confirme que Infobip aparece na lista.

## 3. Números de SMS (Infobip > Numbers) {#numeros}

- No menu lateral, o item Infobip (com o logotipo da Infobip) abre Numbers: a lista dos números de SMS.
- Cada número tem a própria conta: nome, remetente, Base URL e chave de API. Assim você usa várias contas da Infobip no mesmo Mautic.
- O remetente é opcional: é o nome (ou número) que aparece nas mensagens. Sem ele, a Infobip usa o padrão da conta.
- Na edição do número, o botão Testar HSM envia uma mensagem de teste para um telefone à sua escolha e mostra o resultado.
- O Base URL é o endereço da conta, como aparece na página de API da Infobip (https://xxxxx.api.infobip.com). Precisa ser https, sem usuário e senha, e o endereço tem de ser da Infobip (api.infobip.com ou subdomínio). Trocar o Base URL de um número apaga a chave salva e despublica o número: digite a chave de novo e publique. Se vier com caminho, o teste usa só o endereço da conta.
- A chave de API é enviada no cabeçalho Authorization: App chave. Ela é guardada criptografada; o olho mostra a chave salva. Para trocar, digite outra; em branco, mantém a atual.
- Na lista, a coluna Status ativa ou desativa o número.
- Botão Test connection: faz consultas e um POST vazio ao endpoint de envio (nenhum SMS é enviado) com o Base URL e a chave salvos e mostra as permissões da chave: um aviso verde com o que está liberado (enviar SMS, relatórios, logs; o saldo é opcional) e um aviso vermelho com o que falta. O resultado fica salvo no número como emblemas Send, Reports, Logs e Balance (verde = liberado, vermelho = sem permissão, cinza = nunca testado). Salve antes de testar uma mudança.
- Resultados do teste: conectado (inclui 403: a chave é válida, só não lê o saldo); chave recusada (401); Base URL errado (404); conta inalcançável; ou outro erro da Infobip.
- Permissões: em Configurações > Funções há a seção Infobip, com ver, criar, editar e excluir números (próprios e de outros).

## 3.1 Templates SMS e envio por campanha {#templates}

- Em Infobip > Templates SMS você cria o template: nome, descrição, número (Router, só números ativos), texto e publicado.
- O texto usa variáveis numéricas {{1}}, {{2}}... em sequência, sem {{0}} e até 50; cada uma tem uma origem: texto fixo ou campo do contato.
- Nos detalhes do template, a aba Campanhas lista as campanhas que o usam.
- Na campanha, use a ação Enviar SMS (Infobip) e escolha o template e o status: Teste só registra o que seria enviado, Produção envia pelo número do template, Pausado não envia. Contatos Não contatar (SMS) ou sem celular não recebem.
- Permissão: seção Templates SMS em Configurações > Funções.

## 3.2 Disparos SMS {#disparos}

- Em Infobip > Disparos SMS você vê os SMS enviados pela ação de campanha Enviar SMS (Infobip).
- Colunas: data, contato, telefone, campanha, template, número, status e erro. Status: Pendente, Enviado, Entregue (relatório da Infobip), Falhou e Não enviado.
- Filtros: contato ou telefone, campanha, tipo (Campanha, Segmento ou Direto), status, template, número e período (De/Até). A lista tem 30 por página, com seletor. As datas De/Até usam o seletor de data do Mautic, no formato do idioma (dd/mm/aaaa em português).
- O botão Exportar, ao lado de Filtrar, baixa um CSV com todos os disparos que combinam com os filtros (sem paginação), com as mesmas colunas da tela.
- Com filtro de status, a tela olha os 5.000 disparos mais recentes que combinam; se houver mais, um aviso pede para reduzir o período.
- O botão Detalhes abre o disparo: mensagem, ID da mensagem na Infobip, relatório de entrega, erro e a aba Histórico de status.
- Permissão: seção Disparos SMS em Configurações > Funções (só ver é usado).

## 3.3 Aba Log {#log}

- Na configuração do plugin Infobip há a aba Log (Step-by-step log). Ela registra cada passo do SMS: envio, relatórios de entrega, respostas e descadastro, cron de recuperação, ignorados e erros, na ordem em que aconteceram, com as respostas da Infobip. Dados pessoais são mascarados. Os registros ficam 30 dias.
- Não há tabela na tela: escolha o período (From e To, datas no formato do idioma do sistema) e clique em Download CSV ou Download Excel para enviar o arquivo no chat. Sem datas, baixa tudo (no máximo as 50.000 linhas mais novas no CSV e 5.000 no Excel; uma linha avisa quando as mais antigas ficaram de fora). Horários no fuso do sistema.
- O download exige a permissão de gerenciar plugins, a mesma da tela de configuração.

## 4. Descadastro por resposta de SMS {#descadastro}

- Se o contato responder o SMS só com uma palavra de descadastro (a resposta inteira, sem diferenciar maiúsculas e acentos), ele é marcado como Não contatar no canal SMS.
- Palavras padrão: SAIR, PARAR, STOP, CANCELAR, DESCADASTRAR. No cadastro do número, o campo Palavras de descadastro troca a lista (digite a palavra e tecle Enter; em branco usa a padrão).
- Na Infobip, abra o número > encaminhamento (SMS recebidos) e cole a URL das respostas, mostrada nos detalhes do número. É o mesmo segredo da URL dos relatórios: não compartilhe.
- O contato é achado pelo celular (campo mobile), com ou sem +55, espaços e traços.

## 5. API REST {#api}

- As rotas ficam em /api/infobip, com a autenticação da API do Mautic. As permissões são as mesmas das telas.
- GET /api/infobip/sms-sends/{id}: status de um disparo, pelo id do disparo ou pelo id da mensagem na Infobip.
- GET /api/infobip/contacts/{contactId}/sms-sends: disparos de um contato, paginados com start e limit.
- POST /api/infobip/sms-sends: envia um SMS. Campos: number (id do número), contactId, origin (obrigatório: campaign ou segment), templateId ou text, source (opcional: api, padrão, ou n8n), phone (opcional, troca o celular do contato) e dryRun.
- dryRun vale true por padrão: mostra o que seria enviado, sem enviar nem gravar nada. Só dryRun=false envia de verdade.
- POST /api/infobip/sms-sends/recover: pede à Infobip o status dos disparos cujo relatório de entrega não chegou (como o comando infobip:sms:recover). Campos: maxAgeHours (1 a 48, padrão 48), dryRun (padrão true: só conta os candidatos, sem chamar a Infobip) e afterId (0 ou mais). Exige a permissão de recuperar disparos. Cada chamada consulta a Infobip no máximo 10 vezes; se truncated vier true, repita com afterId igual ao nextAfterId da resposta até acabar. afterId negativo ou não inteiro dá erro 422.
- GET /api/infobip/numbers: lista os números de SMS. Filtros: search, published (0 ou 1), orderBy (name, id, sender, published), orderByDir (asc ou desc), page e limit (máximo 100). A resposta traz total, page, limit e numbers.
- GET /api/infobip/numbers/{id}: um número, com permissões (ver, editar, excluir), endereços de webhook com o token mascarado e hasApiKey. Nunca devolve a chave da API nem o token do webhook.
- POST /api/infobip/numbers: cria um número. Campos: name, baseUrl, sender, optOutKeywords e isPublished; aceita dryRun. Recusa apiKey (422): a chave só se digita na tela Números. O número nasce sem chave (hasApiKey false) e despublicado; publicar exige a chave. Responde 201.
- PATCH /api/infobip/numbers/{id}: edita só os campos enviados e devolve changes (de/para). Enviar só isPublished publica ou despublica (recusa 422 se não houver chave). Trocar baseUrl limpa as permissões testadas, apaga a chave salva e despublica o número (hasApiKey false); o endereço tem de ser da Infobip (api.infobip.com). Aceita dryRun.
- POST /api/infobip/numbers/{id}/clone: cria uma cópia despublicada; a cópia mantém baseUrl e sender, ganha novo token de webhook e não leva a chave de API (hasApiKey false): o dono digita a própria chave na tela Números antes de publicar. Aceita dryRun.
- DELETE /api/infobip/numbers/{id}: exclui o número. Se templates o usam, responde 409 com a lista deles; a resposta traz templateCount e sendCount. Com dryRun=true só mostra o que seria excluído.
- POST /api/infobip/numbers/{id}/test: testa as permissões da conta Infobip do número (acesso de ver). Só grava os resultados com acesso de editar. Responde ok, message, passed, failed, badges e saved. Nunca devolve a chave da API.
- POST /api/infobip/numbers/{id}/send-test: envia um SMS de teste (corpo {phone}; acesso de editar). O número precisa estar publicado. O celular aceita + e 8 a 15 dígitos (espaços, parênteses, ponto e hífen são ignorados). Responde 422 se o número está inativo, o celular não é texto ou é inválido. Responde ok, message e messageId.
- GET /api/infobip/sms-templates: lista os templates de SMS. Filtros: search, numberId, published (0 ou 1), orderBy (name, id, numberId, published), orderByDir, page e limit (máximo 100).
- GET /api/infobip/sms-templates/{id}: um template, com variáveis, nome do número e campaignUsages (campanhas que o usam). campaignUsages pode vir null.
- POST /api/infobip/sms-templates: cria um template. Campos: name, infobipNumberId, text, description, variablesJson e isPublished. Aceita dryRun (mostra o resultado sem gravar). Responde 201; erros de validação voltam em 422, com mensagens traduzidas.
- PATCH /api/infobip/sms-templates/{id}: edita só os campos enviados e devolve changes (de/para). Enviar só isPublished publica ou despublica. Aceita dryRun.
- POST /api/infobip/sms-templates/{id}/clone: cria uma cópia despublicada do template. Aceita dryRun.
- DELETE /api/infobip/sms-templates/{id}: exclui o template. Se uma campanha o usa, responde 409 com a lista de usos. Com dryRun=true só mostra o que seria excluído.
- GET /api/infobip/sms-sends: lista os disparos, paginados com page e limit. Filtros: campaign, template, number, source, origin (campaign, segment ou direct), status, search, from e to (AAAA-MM-DD, no fuso do sistema).
- GET /api/infobip/sms-sends/filter-options: opções dos filtros (campanhas, templates, números, origens e status) que o usuário pode ver.
- GET /api/infobip/sms-sends/export: baixa os disparos em CSV, com os mesmos filtros da lista.
