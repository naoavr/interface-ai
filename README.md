# IDDMask v2.0.0 — plataforma intermediária e confidencial entre utilizadores e IA

Deteta e mascara dados confidenciais antes de qualquer envio à IA. Organiza documentos por projetos e pastas, pesquisa localmente com vetores e reidentifica as respostas só para o dono. É multi-utilizador, com isolamento total entre contas, e cada utilizador pode usar a sua própria chave da API Anthropic.

```
interface-ai/
├── install.sh                     instalação/atualização nativa (sem Docker)
├── update.sh                      atualizações a partir das tags do GitHub (corre como root, via systemd)
├── backup.sh                      cópias de segurança diárias e restauro (corre como root, via systemd)
├── rotate-key.sh                  rotação da chave-mestra (corre como root, à mão)
├── config/
│   ├── nlp.env.example            modelo de /etc/iddmask/nlp.env
│   ├── nginx-iddmask.conf         site nginx (só local, atrás do túnel Cloudflare)
│   └── php-fpm-iddmask.conf       pool PHP-FPM dedicado (utilizador iddmask)
├── systemd/
│   ├── iddmask-nlp.service        serviço NLP (Python)
│   ├── iddmask-worker.service     fila de trabalho (PHP)
│   ├── iddmask-update.path/.service        pedidos de atualização feitos na Administração
│   └── iddmask-update-check.timer/.service verificação periódica e atualização automática
├── sql/
│   ├── schema.sql                 esquema completo (MariaDB 11.7+)
│   └── migrations/                atualizações do esquema (1.2.0, 1.5.0, 1.6.0)
├── app/                           aplicação PHP (sem frameworks) -> /var/www/iddmask (raiz web)
│   ├── index.php                  ponto de entrada web
│   ├── assets/                    CSS, JS, ícone e fontes (sem recursos externos)
│   ├── views/                     páginas
│   ├── lib/                       núcleo (classes) e lib/Web (sessão, páginas)
│   └── cli/iddmask.php            linha de comandos
├── nlp-service/                   API interna em Python (extração, OCR, deteção, blocos, embeddings)
└── tests/
    ├── e2e/                       teste de ponta a ponta + servidores falsos (Ollama, Anthropic)
    ├── ui/                        testes da interface no browser + servidor SMTP falso
    ├── update/                    teste do atualizador (repositório e instalador falsos)
    ├── backup/                    teste das cópias de segurança
    └── rotate/                    teste da rotação da chave-mestra
```

## Alterações na v2.9.0

Rasura no documento original.

- No menu **Exportar**, há duas opções novas:
  - **Original rasurado (PDF)**: o próprio documento, com o aspeto original e barras pretas por cima dos dados mascarados;
  - **Original com marcadores (PDF)**: igual, com o marcador escrito em cada barra.
- **Formatos aceites**:
  - PDF: procura cada valor na camada de texto;
  - páginas digitalizadas: OCR com caixas por palavra;
  - imagens: tratadas como páginas digitalizadas;
  - Word, Excel, PowerPoint, OpenDocument e RTF: convertidos em PDF pelo LibreOffice primeiro.
- **A rasura é real**: o texto e os píxeis por baixo das barras são apagados, não ficam só tapados. Também são limpos os metadados (autor, título), anexos, ligações, JavaScript e texto escondido.
- **Verificação**: no fim, confirma que nenhum valor ficou no texto do PDF. Se algum não for encontrado (por exemplo, dentro de uma imagem num PDF com texto, ou partido entre linhas), acrescenta uma página final de aviso, sem os valores. Verifique sempre o documento antes de o partilhar.
- **Valores rasurados**: todas as formas vistas de cada entidade do documento. Os tipos com política «remover» ou «bloquear» levam `[REMOVIDO]` na barra.
- **Auditoria**: fica `export_masked` com formato `original`, encontrados e em falta. Não conta como descarga do original.
- **Serviço NLP**: rota nova `/redact`. Os valores reais chegam do PHP só para esta operação e não são guardados.

## Alterações na v2.8.0

Servidor MCP (Model Context Protocol), para agentes de IA (Claude Code, Claude Desktop, outros clientes MCP) consultarem os documentos de um projeto, sempre mascarados.

- **Endereço**: `POST /mcp` (transporte Streamable HTTP, JSON-RPC 2.0, respostas em JSON). Usa as mesmas chaves de acesso `idm_…` do modo API; cada chave dá acesso a um projeto.
- **Ferramentas**, todas só de leitura:
  - `project_info`;
  - `list_documents`: `DOC_<n>`, nome mascarado, pasta, páginas;
  - `search_documents`: pesquisa semântica local, com a pergunta mascarada antes;
  - `read_document`: texto mascarado, por intervalo de páginas.
- **Sempre mascarado**: tudo o que as ferramentas devolvem está mascarado, incluindo os nomes de ficheiros e pastas, e as políticas do projeto aplicam-se. Não há ferramenta para repor valores reais, porque o resultado vai para a IA.
- O acesso ao projeto é verificado em cada pedido. As chamadas ficam na auditoria (`mcp_call`) e contam para o alerta de pedidos pela API.
- **Claude Code**: `claude mcp add --transport http iddmask https://<endereço>/mcp --header "Authorization: Bearer idm_…"`.
- **Claude Desktop**: através de `npx mcp-remote https://<endereço>/mcp --header "Authorization: Bearer idm_…"`. As instruções estão em Acesso e segurança › Acesso pela API.
- Testado com o cliente MCP oficial de Python (SDK 1.x e 2.x) e através de nginx real.

## Alterações na v2.7.0

Extensão do browser (Chrome e Edge) para o ChatGPT, Claude, Gemini, Copilot e Le Chat (Mistral).

- **Colar** numa caixa de pergunta: o texto entra já mascarado. Pode desligar nas opções.
- **Ctrl+Shift+M**, ou o botão **Mascarar** no canto inferior direito, mascara o que já está escrito na caixa.
- **Ver valores reais** troca os marcadores das respostas pelos valores reais, só no ecrã de quem os pediu.
- **Políticas** do projeto:
  - «remover» e «bloquear» saem como `[REMOVIDO]`;
  - com «bloquear», o texto não é inserido;
  - «avisar» pede confirmação antes de inserir.
- **Ligação**: usa uma chave de acesso do modo API (Acesso e segurança › Acesso pela API).
  - A chave fica guardada na extensão e só é enviada ao servidor IDDMask indicado. O browser pede permissão só para esse endereço.
  - A página da IA nunca vê a chave.
  - O texto vai apenas para o servidor IDDMask; a extensão não envia nada para nenhuma IA por si.
- **Pedidos novos na API**, usados pela extensão (auditoria `api_mask` e `api_unmask`, que contam para o alerta de pedidos pela API):
  - `POST /v1/iddmask/mask`: mascara sem enviar a nenhuma IA;
  - `POST /v1/iddmask/unmask`: repõe os valores reais dos marcadores do projeto.
- **Instalação**: o instalador gera `/assets/iddmask-extension.zip`, com o link em Acesso e segurança. Para instalar no browser:
  1. Abra `chrome://extensions` (ou `edge://extensions`) e ligue o «Modo de programador».
  2. Descompacte o ficheiro e escolha «Carregar descompactada».
  3. Nas opções da extensão, indique o endereço do IDDMask e a chave de acesso.
- O código está em `extension/` (Manifest V3).

## Alterações na v2.6.0

Auditoria, alertas e entrada única.

- **Auditoria** (Administração › Auditoria e alertas): o registo de tudo o que acontece na plataforma, com filtros por pessoa, projeto, ação e datas, paginação e **exportação em CSV** com os mesmos filtros (separador `;`, UTF-8, até 100 000 linhas). Mostra só metadados, nunca o conteúdo dos documentos nem os valores mascarados. A exportação fica ela própria registada.
- **Alertas**: dispara um alerta quando a mesma pessoa chega a um limite numa hora. Os limites configuram-se por tipo (0 = desligado):
  - descargas de originais;
  - exportações;
  - pedidos pela API;
  - entradas falhadas (sem conta, conta por IP);
  - dados vigiados pelas políticas.
  O alerta é enviado por email aos destinatários configurados (ou a todos os administradores) e fica listado na página. Há no máximo um alerta por tipo e pessoa por hora, e nunca impede a ação.
- **Entrada única (SSO)** por OpenID Connect, com Microsoft 365 / Entra ID, Google ou outro fornecedor (Keycloak, Authentik, Okta…). Configura-se em `app.ini`, nas secções `[sso_microsoft]`, `[sso_google]` e `[sso_oidc]`, com `issuer`, `client_id`, `client_secret`, `allowed_domains`, `auto_create` e `skip_2fa`.
  - O endereço de retorno a registar no fornecedor é `<base_url>/login/sso/<nome>/callback`. É preciso ter `[web] base_url` configurado.
  - Usa código de autorização com PKCE, `state` e `nonce`, e valida `iss`, `aud`, `exp` e `nonce`.
  - A conta é encontrada pelo email verificado e fica ligada ao `sub` com que entrou.
  - Com `auto_create = 1`, a conta é criada na primeira entrada, só para os domínios em `allowed_domains` (se a lista existir).
  - Com `skip_2fa = 1` (por omissão), a verificação em dois passos fica a cargo do fornecedor.
  - Para a Microsoft, use o issuer do seu tenant: `https://login.microsoftonline.com/<id do tenant>/v2.0`.
- Migração 2.6.0: tabela `alerts`, `users.sso_provider` e `users.sso_subject`, limites por omissão. O instalador acrescenta as secções `[sso_*]` vazias.

## Alterações na v2.5.0

Políticas por tipo de dado, por projeto: em **Definições › O que mascarar e o que pode sair**, cada tipo tem uma ação.

- **Mascarar** (por omissão): sai como marcador reversível, como até agora.
- **Remover**: sai como `[REMOVIDO]`. A IA não sabe o valor nem se dois valores são o mesmo. Serve para dados que a IA não precisa de distinguir (segredos, cartões).
- **Avisar**: se aparecer na pergunta, pede confirmação antes de enviar («Enviar mesmo assim»). O valor sai mascarado e a confirmação fica na auditoria. No modo API não há confirmação: o pedido segue e fica registado.
- **Bloquear**: uma pergunta ou um pedido à API com este tipo é recusado. Nos documentos, o valor sai como `[REMOVIDO]`.
- As políticas aplicam-se a tudo o que sai do servidor: perguntas, documentos e excertos, histórico, resumos, análise em massa e modo API. O que fica guardado localmente não muda.
- Linha de comandos: `ask … --confirm`.
- `update.sh`: corrido à mão num terminal, mostra o progresso. O registo continua em `/var/lib/iddmask-update/update.log`.
- Migração 2.5.0: `projects.policies`.

## Alterações na v2.4.1

- A barra lateral fica sempre aberta, também na página das conversas (antes encolhia para só ícones).

## Alterações na v2.4.0

Modo API compatível com OpenAI: outros programas (n8n, scripts, aplicações internas) podem usar o IDDMask como gateway, com qualquer biblioteca compatível com OpenAI.

- **Pedidos**:
  - `GET /v1/models`: os modelos de Modelos e preços, mais `auto`;
  - `POST /v1/chat/completions`: com `messages`, `model`, `stream`, `stream_options.include_usage` e `max_tokens` (ou `max_completion_tokens`).
- **Chaves de acesso** (`idm_…`): criam-se em **Acesso e segurança › Acesso pela API**, cada uma ligada a uma pessoa e a um projeto.
  - A chave só é mostrada uma vez; o servidor guarda apenas a impressão digital (SHA-256).
  - Fica registado o último uso, e a chave pode ser revogada.
  - O acesso ao projeto volta a ser verificado em cada pedido: quem perde o acesso recebe 403.
- **Mascaramento**: cada mensagem é mascarada com os marcadores e as regras do projeto antes de sair do servidor, e a resposta volta com os valores reais, também em streaming.
  - Só é aceite texto. Imagens e ficheiros são recusados, porque não passariam pelo mascaramento.
  - Os documentos do projeto **não** entram nos pedidos: o modo API é só a camada de mascaramento à frente do modelo.
- **Consumo**: conta como da pessoa dona da chave de acesso. Usa a chave dela do fornecedor do modelo (ou a da plataforma, se autorizada) e respeita o seu limite de gasto. Fica registado como `api` no consumo, com `api_request` na auditoria.
- **Exemplo** com a biblioteca Python `openai`:
  ```python
  from openai import OpenAI
  cl = OpenAI(base_url="https://<endereço do IDDMask>/v1", api_key="idm_…")
  cl.chat.completions.create(model="auto", messages=[{"role": "user", "content": "…"}])
  ```
- Migração 2.4.0: tabela `api_tokens` e tipo `api` no consumo.

## Alterações na v2.3.0

Vários fornecedores de IA: **Anthropic**, **OpenAI**, **Google Gemini**, **Mistral** e **servidor local** compatível com OpenAI (Ollama, vLLM, LM Studio).

- **Modelos**: a lista vive em **Administração › Modelos e preços**, com o fornecedor e o preço de cada modelo. O que lá estiver aparece nas definições do projeto, agrupado por fornecedor. O ID do modelo é exatamente o que a API do fornecedor espera (no servidor local, o nome de `ollama list`).
- **Chaves**: em **Acesso e segurança**, cada pessoa guarda uma chave por fornecedor, cifrada e validada na API antes de ser gravada. Sem chave própria, usa a chave da plataforma desse fornecedor, se existir no `app.ini` e o administrador o tiver autorizado.
- **Servidor local**: sem chave, sem custo e sem contar para os limites de gasto. O consumo mostra «servidor local». O mascaramento aplica-se na mesma.
- **Mascaramento igual em todos os fornecedores**: só saem marcadores e a resposta é reposta com os valores reais, também em streaming.
- **Diferenças entre fornecedores**:
  - O prompt caching explícito só existe na Anthropic. Nos outros, a cache é automática do fornecedor e os tokens lidos da cache entram no custo pelo multiplicador «Leitura cache».
  - A análise em massa (Batch API) só aceita modelos da Anthropic.
  - O modelo «auto» escolhe entre os modelos da Anthropic.
  - Numa conversa com outro fornecedor, o resumo das mensagens antigas é feito com o modelo da conversa.
- **Configuração** (`app.ini`): secções `[openai]`, `[gemini]` e `[mistral]` com `api_url` e `platform_key`, e `[local]` com `api_url` (ex.: `http://127.0.0.1:11434/v1` para o Ollama) e `api_key` opcional. O atualizador acrescenta as secções em falta, vazias.
- Linha de comandos: `user:key <email> --provider=openai|gemini|mistral`.
- Migração 2.3.0: `model_prices.provider`, tabela `user_keys` (chaves por fornecedor, incluídas na rotação da chave-mestra) e origem `local` no consumo.

## Alterações na v2.2.2

Deteção de segredos (tipo novo **Segredo**, ativo por omissão).

- **Formatos conhecidos**: chaves da Anthropic, OpenAI, AWS, GitHub, GitLab, Google, Slack, Stripe, SendGrid e Hugging Face, além de tokens JWT.
- **Chaves privadas**: blocos `-----BEGIN … PRIVATE KEY-----` inteiros.
- **Credenciais em URL**: a palavra-passe em `postgres://utilizador:SEGREDO@servidor` e o token em `Authorization: Bearer …`.
- **Valores com etiqueta**: `password:`, `senha:`, `palavra-passe:`, `api_key =`, `token:`, `client_secret:`, etc. Nas palavras-passe, qualquer valor conta. Nas chaves e tokens, só valores com aspeto aleatório.
- **Sequências longas e aleatórias** sem etiqueta: 32 ou mais caracteres, com maiúsculas, minúsculas e dígitos.
- Não são mascarados: hashes hexadecimais (commits, sha256), variáveis como `${API_TOKEN}`, valores como `******` e texto comum.
- Ao contrário dos outros tipos, dois segredos que só diferem nas maiúsculas recebem marcadores diferentes.
- Migração 2.2.2: os projetos com lista de tipos gravada passam a incluir Segredo. O instalador atualiza `DEFAULT_TYPES` se ainda for uma das predefinições.

## Alterações na v2.2.1

- Dentro de um projeto, a barra lateral mostra só esse projeto (Documentos, Conversas, Análise e metadados, Acesso, Definições) e uma ligação «Todos os projetos» para voltar. Projetos e Equipas aparecem fora dos projetos.

## Alterações na v2.2.0

Equipas, projetos partilhados e nova disposição da interface.

**Equipas e partilha**
- **Equipas** (barra lateral): quem cria uma equipa é o dono. Os membros têm um papel que vale em todos os projetos da equipa.
- **Partilha avulsa**: no projeto, **Acesso** permite dar acesso a uma conta, com papel, sem ser por equipa. Quem tem acesso pelas duas vias fica com o papel mais alto.
- **Papéis**:
  - **Leitor**: vê os documentos e os valores reais, pergunta, exporta e descarrega o original.
  - **Editor**: o mesmo que o leitor, e ainda carrega, revê, apaga e reprocessa documentos, cria pastas e gere as regras do projeto.
  - **Gestor**: o mesmo que o editor, e ainda muda as definições do projeto e gere quem tem acesso. Numa equipa, o gestor também cria projetos e gere membros, mas só o dono nomeia gestores.
  - **Dono**: tudo, mais apagar o projeto e mudá-lo de ou para uma equipa.
- **Consumo**: quem pergunta paga, com a sua chave ou com a chave da plataforma, se a tiver autorizada. O limite mensal aplicado é o de quem pergunta.
- **Conversas**: são privadas. O autor pode **partilhá-la com o projeto**; os outros membros leem-na (com os valores reais), mas não a continuam nem a apagam.
- **Dados e cifra**:
  - Os projetos de uma equipa pertencem ao dono da equipa. A chave, os ficheiros e as regras ficam ligados a ele, por isso sair ou apagar a conta de um membro não apaga nada.
  - Apagar a equipa devolve os projetos ao dono, como projetos pessoais.
  - As regras de um projeto e as regras gerais do dono aplicam-se a todos os membros, para que o mesmo valor dê sempre o mesmo marcador.
- Sem acesso, um projeto, documento ou conversa de outra pessoa dá o mesmo erro que um inexistente. Uma ação acima do papel dá 403 com a explicação.
- Na linha de comandos: `project:share`, `team:add`, `team:member` e `project:add --team=<id>`.

**Interface**
- **Conta e consumo**, **Acesso e segurança** e **Regras de mascaramento** saíram da barra lateral para o menu da conta, no canto superior direito, que tem também **Sair**. A chave da API, a verificação em dois passos e a palavra-passe passaram para a página nova **Acesso e segurança**.
- As listas de projetos, equipas e regras ocupam a largura toda. O novo projeto tem página própria (botão «Novo projeto») e a nova regra é um formulário numa linha, por cima da lista.

**Base de dados**
- Migração 2.2.0 (aplicada pelo atualizador): tabelas `teams`, `team_members` e `project_members`, e colunas `projects.team_id` e `conversations.shared`.

## Alterações na v2.1.0

Exportação do documento mascarado.

- Em cada documento pronto há um menu **Exportar** com cinco opções: PDF com marcadores, PDF rasurado, Word com marcadores, Word rasurado e texto (.txt).
- **Com marcadores**: os dados pessoais aparecem como `[PESSOA_1]`, `[NIF_1]`, … Pode enviar o documento a terceiros e continuar a falar das mesmas pessoas sem as identificar.
- **Rasurado**: cada dado pessoal é substituído por uma barra preta de tamanho fixo, que não revela o tamanho do valor original.
- O ficheiro é gerado só a partir do texto mascarado guardado na plataforma. Os valores reais nunca entram no ficheiro, nem no serviço que o gera.
- A exportação não preserva o layout original (tabelas, imagens, colunas). Contém o texto do documento, página a página.
- Cada exportação fica registada na auditoria (`export_masked`, com formato e modo). Só o dono do projeto pode exportar.
- Não há alterações à base de dados.

## Alterações na v2.0.0

Deteção mais completa.

- **Verificação adicional com um modelo de linguagem local** (opcional, por projeto, em **Definições**).
  - Um modelo no próprio servidor, no Ollama, relê cada página e aponta o que as regras e o NER falharam: nomes em minúsculas sem tratamento, empresas sem forma jurídica, referências indiretas.
  - Nada sai do servidor.
  - Só entra o que existe mesmo no texto: um valor «inventado» pelo modelo é ignorado.
  - Na revisão, estas deteções aparecem como «modelo local», com confiança baixa, para confirmar.
  - Instala-se com `install.sh --llm-model qwen2.5:7b` (cerca de 5 GB). Torna o processamento bastante mais lento em CPU; recomenda-se 16 GB de RAM.
- **Tipos novos, ativos por omissão:**
  - **Data de nascimento**, só com a etiqueta («nascido em», «data de nascimento», «DOB»). Uma data sozinha não é mascarada.
  - **N.º de processo** judicial no formato CITIUS, por exemplo `1234/20.5T8LSB`.
- **N.º de cliente/conta** passa a incluir passaporte, carta de condução e cartão de utente.
- Correção: as **Definições do projeto** gravavam a lista antiga de tipos e desligavam sem aviso os tipos novos da v1.9. A migração repõe-nos.
- Esquema 2.0.0 (migração `sql/migrations/2.0.0.sql`).

## Alterações na v1.9.1

- A **administração** passou a ser uma área à parte, em `/admin`.
  - Não aparece na área de trabalho de ninguém, nem na dos administradores. Para entrar, escreve-se `/admin` no endereço.
  - Tem a sua própria barra lateral: Contas e limites, Preços, Cópias de segurança e Atualizações, com uma ligação de volta à área de trabalho.
  - As contas sem papel de administrador continuam a receber «não encontrado» em `/admin`.

## Alterações na v1.9.0

Melhor deteção em faturas e documentos comerciais.

- **Empresas** (tipo novo `EMPRESA`, ativo por omissão): nomes com forma jurídica, por exemplo «Hetzner Online GmbH», «Alfa Soluções, Lda.» ou «Banco Exemplo, S.A.».
  - Reconhece Lda., S.A., Unipessoal, SGPS, GmbH, AG, Ltd., LLC, Inc., S.L., SARL, B.V., S.p.A., entre outras.
  - É independente de `ORGANIZACAO`, que continua desligado por omissão porque apanha também entidades públicas.
- **Números de cliente, conta, contrato, apólice e utente** (tipo novo `IDENTIFICADOR`, ativo por omissão): o valor a seguir à etiqueta, em português ou inglês, por exemplo «Customer ID: K1176832423» ou «Contrato n.º CT-2026/0042».
- **Nomes em minúsculas** a seguir a um tratamento: «Ms. maria cardoso», «Sra. ana silva».
- **Moradas em minúsculas** com vírgula ou «n.º» antes do número («rua fernando pessoa, 28») e moradas estrangeiras comuns em faturas («Industriestr. 25», «12 Baker Street»). Texto corrido como «na rua de baixo havia 3 casas» não conta.
- Projetos com uma lista de tipos gravada passam a incluir os dois tipos novos (migração `sql/migrations/1.9.0.sql`). Podem ser desligados em **Definições do projeto**.
- Na atualização, o `/etc/iddmask/nlp.env` recebe os tipos novos, se ainda tiver a lista predefinida antiga.
- Para aplicar isto a documentos já carregados, use **Definições do projeto › Reprocessar documentos**.

## Alterações na v1.8.0

Interface redesenhada e reorganizada. As funcionalidades e os endereços mantêm-se.

- **Barra lateral fixa** com a área de trabalho (Projetos, Regras de mascaramento, Conta e consumo, Administração).
  - Dentro de um projeto, mostra o projeto e as suas secções: Documentos, Conversas, Análise e metadados, Definições.
  - Na Administração, mostra as subpáginas: Contas e limites, Preços, Cópias de segurança, Atualizações.
  - Na conversa, encolhe para ícones, para dar espaço ao texto.
- **Projeto**: números numa faixa única; pastas e documentos lado a lado; a pasta de cada documento aparece por baixo do nome; envio de ficheiros mais compacto.
- **Projetos**: lista com o número de documentos de cada projeto e o formulário de criação ao lado.
- **Conta e consumo**: primeiro o consumo do mês, depois o acesso e a segurança (chave, 2FA, palavra-passe).
- **Administração**: a tabela de contas vem primeiro; a autorização da chave da plataforma passa para «Mais».
- **Entrada**: página em duas colunas, com um exemplo de texto mascarado.
- Os marcadores (`[PESSOA_1]`) aparecem sempre da mesma forma, como fita de ocultação escura, em toda a plataforma.
- Tipografia Public Sans (texto) e IBM Plex Mono (marcadores), alojadas na própria plataforma (licença OFL), sem pedidos a serviços externos.
- Adapta-se a ecrãs pequenos: a barra lateral passa para o topo e as pastas para baixo dos documentos.

## Alterações na v1.7.0

- **Resposta da IA em tempo real**: o texto aparece enquanto a IA escreve, como no Claude.
  - Os valores reais aparecem logo durante a escrita. Um marcador que chegue partido a meio (`[PES` + `SOA_1]`) só é mostrado quando está completo, por isso nunca se vê um marcador.
  - Funciona através do túnel Cloudflare (streaming SSE com `X-Accel-Buffering: no`).
  - As respostas da cache local também aparecem no mesmo sítio.
- **Limites de gasto mensal** (em USD, mês civil):
  - por conta, em **Administração** (coluna «Gasto do mês / limite»), ou com `iddmask user:limit`;
  - para a chave da plataforma, somando todas as contas que a usam, em **Administração › Limites de gasto**;
  - ao atingir o limite, os pedidos à IA são recusados com uma mensagem clara, mas as respostas já guardadas em cache continuam a funcionar;
  - aviso na conversa e barra em **Conta e consumo**;
  - email ao utilizador (ou aos administradores, no caso da chave da plataforma) aos 80% (configurável) e aos 100%, uma vez por mês;
  - consultar e importar um lote já enviado nunca é bloqueado (já está pago).
- **nginx independente do IP**: com `--trust-proxy`, o nginx escuta em `0.0.0.0` e só aceita ligações do próprio servidor, do cloudflared e de `--web-allow`. Os outros recebem 403, e falsificar o `CF-Connecting-IP` não contorna o controlo. Se o IP do contentor mudar, o nginx continua a arrancar. O túnel aponta para um IP, por isso o IP fixo continua recomendado.
  - Instalações com `--web-listen <IP>:8080 --trust-proxy …` passam automaticamente a este modo na atualização.
  - Opção nova `--web-allow <IP ou rede>` para acesso direto na rede local (além do túnel).
- Uma pergunta nova que falhe (limite atingido, chave recusada, falha da API) já não deixa uma conversa vazia na lista.
- Esquema 1.7.0, aplicado automaticamente pela migração `sql/migrations/1.7.0.sql`.

## Alterações na v1.6.1

- Correção: com o nginx, a página aparecia sem estilos, porque `/assets/app.css`, `app.js` e o ícone davam 404. O nginx (`www-data`) não conseguia ler `/var/www/iddmask`, que tinha permissões 0750. O instalador passa a deixar a raiz com 0751 (atravessável, mas não listável) e `assets/` legível. `lib/`, `views/`, `cli/` e o `index.php` continuam fechados.
- O teste final do instalador verifica agora que `/assets/app.css` responde 200.

## Alterações na v1.6.0

Resolve as limitações conhecidas da v1.5.0.

- **Formatos antigos e abertos**: `.doc`, `.xls`, `.ppt`, `.odt`, `.ods`, `.odp` e `.rtf` são convertidos pelo LibreOffice sem interface, no servidor, antes da extração. O instalador instala o LibreOffice (writer, calc e impress, sem interface gráfica).
- **Reprocessar o projeto** (em **Definições do projeto**): volta a extrair, detetar e indexar todos os documentos com os tipos, as regras e a pontuação atuais.
  - Os marcadores mantêm-se, por isso as conversas anteriores continuam válidas.
  - Não gasta tokens da Anthropic.
  - Em projetos com revisão, pode-se indexar logo sem nova revisão.
- **Perguntar sobre documentos escolhidos**: caixas de seleção na lista do projeto e o botão «Perguntar sobre os selecionados». Só esses documentos seguem para a IA, e a conversa mostra o âmbito.
- **Rotação da chave-mestra**: `sudo /opt/iddmask/rotate-key.sh`.
  - Recifra, numa só transação, as chaves dos projetos, as chaves API, os segredos 2FA e as regras.
  - Os documentos não precisam de ser recifrados.
  - As chaves antigas ficam no `app.ini`, porque são precisas para restaurar cópias anteriores.
- **Recuperação da palavra-passe por email** («Esqueci-me da palavra-passe» no login).
  - Aparece só com `[mail]` e `[web] base_url` configurados.
  - A ligação vale 1 hora e serve uma só vez.
  - A resposta é igual quer o email exista quer não.
  - Há limite de pedidos (3 por conta e 10 por IP, por hora).
  - Mudar a palavra-passe, por este meio ou na conta, termina as outras sessões abertas. O 2FA continua a ser pedido.
- **Melhor deteção de nomes**:
  - nomes escritos todos em maiúsculas («RUI MANUEL TAVARES»);
  - apelidos usados sozinhos («o Tavares», «TAVARES»), com o mesmo marcador do nome completo;
  - um apelido partilhado por duas pessoas do mesmo texto não é atribuído a nenhuma;
  - títulos de documentos («Relatório Girassol») deixam de ser tomados por pessoas.
- Esquema 1.6.0, aplicado automaticamente pela migração `sql/migrations/1.6.0.sql`.

## Alterações na v1.5.0

- **Análise em massa pela Batch API** (50% mais barato), em **Projeto › Análise e metadados**.
  - A IA lê cada documento (só o texto mascarado) e extrai tipo, resumo, partes, datas, prazos e valores.
  - Os resultados ficam na base de dados e podem ser filtrados por pasta, tipo, intervalo de datas/prazos, valor mínimo e texto, **sem gastar tokens**.
  - O worker acompanha o lote sozinho e importa os resultados quando termina.
  - A instrução fica em cache de 1 h e é partilhada por todos os pedidos do lote.
- **Preços dos modelos** em **Administração › Preços**, pré-preenchidos com a tabela oficial de dezembro de 2026 e editáveis. O custo já entra em «Conta e consumo», incluindo:
  - o desconto do Batch;
  - a leitura de cache a 0,05× no Opus 5.5 e no Sonnet 5.5;
  - o preço mais alto do Haiku 5.5 acima de 100 000 tokens.
- **Modelo automático**: com o modelo `auto` num projeto, cada conversa nova escolhe o modelo pela pergunta.
  - Haiku para perguntas diretas, Sonnet no geral, Opus para análise exigente.
  - A conversa mantém o mesmo modelo até ao fim, para não perder a cache.
  - A análise em massa tem o seu próprio modelo (Haiku por omissão).
- **Resumo do histórico**: em conversas longas, as mensagens antigas são resumidas pelo modelo rápido, em blocos, para a cache se manter estável. A IA recebe o resumo e as 12 mensagens mais recentes.
- **Verificação em dois passos (TOTP)** em **Conta e consumo**:
  - código QR gerado localmente, sem serviços externos;
  - 10 códigos de recuperação;
  - um código já usado não volta a servir;
  - limite de tentativas;
  - o administrador pode desligar o 2FA de uma conta (por exemplo, se o utilizador perdeu o telemóvel).
- **Cópias de segurança diárias** (01h30) em **Administração › Cópias de segurança**.
  - Incluem a base de dados, os ficheiros (já cifrados) e a configuração **sem a chave-mestra**.
  - Retenção de 7 diárias + 4 semanais, manifesto com SHA-256 e botão «Fazer cópia agora».
  - O restauro faz-se no servidor: `backup.sh restore`.
- Esquema 1.5.0, aplicado automaticamente pela migração `sql/migrations/1.5.0.sql`.

## Alterações na v1.4.0

- **Atualizações pelo GitHub**, só a partir de versões marcadas (tags `vX.Y.Z`):
  - em **Administração › Atualizações**: versão instalada, versões novas com as notas da tag, botão «Atualizar», «Verificar agora» e registo;
  - **atualização automática** opcional, só de madrugada (entre as 2h e as 6h).
- **Segurança na atualização**:
  - cópia da base de dados antes de atualizar (ficam as 5 mais recentes);
  - instalação com `--strict`: qualquer teste final que falhe conta como falha;
  - se falhar, **reverte automaticamente** para a versão anterior e repõe a base de dados se o esquema tiver mudado;
  - o automático não volta a tentar uma versão que já falhou.
- **Acesso ao repositório privado** com uma **chave de deploy só de leitura**, gerada pelo `install.sh`. A chave do GitHub está fixada (`StrictHostKeyChecking=yes`), por isso não se aceita outro servidor.
- **A interface web não executa nada como root.**
  - Deixa um pedido de texto (`check` ou `apply vX.Y.Z`) numa pasta sua. O systemd entrega-o ao `update.sh`.
  - O `update.sh` só aceita tags que existam no repositório, recusa ligações simbólicas e escreve o estado numa pasta de root, só legível pela aplicação.
- O `install.sh` guarda as opções usadas em `/etc/iddmask/install.conf` (sem o token do túnel) para as reaplicar nas atualizações, e grava a versão instalada em `/opt/iddmask/VERSION`.

## Alterações na v1.3.0

- **Interface web** em largura total, servida a partir da raiz do projeto (`/var/www/iddmask`, sem `public/`). Inclui:
  - login e projetos;
  - envio de ficheiros e de **pastas inteiras** com subpastas (arrastar ou escolher);
  - revisão das entidades (clicar num destaque liga ou desliga; termos manuais);
  - conversa com âmbito por pasta, com o painel «O que foi enviado à IA»;
  - regras, conta (chave Anthropic, palavra-passe, consumo) e administração de contas.
- **nginx + PHP-FPM** instalados pelo `install.sh`:
  - pool dedicado a correr como `iddmask`;
  - o nginx só escuta em `127.0.0.1:8080` por omissão e serve apenas `/assets` e o `index.php`.
- **Túnel Cloudflare**: `--cloudflare-token` instala o `cloudflared` como serviço. O IP real do visitante vem de `CF-Connecting-IP`, aceite só de quem encaminha o túnel.
- **Respostas longas da IA**: a Cloudflare corta pedidos sem resposta ao fim de 100 s. O pedido envia um espaço logo no início e outro a cada 10 s enquanto a IA responde (testado com 25 s de espera).
- **Segurança web**:
  - sessões `__Host-` com `HttpOnly`/`Secure`/`SameSite=Lax`, que expiram após 2 h sem uso e 12 h após o login;
  - CSRF em todos os formulários;
  - limite de tentativas de login (10 por IP / 5 por email em 15 min);
  - CSP estrita sem scripts nem estilos inline, `X-Frame-Options: DENY`.
- O esquema da base de dados não mudou (continua 1.2.0) e o serviço NLP também não.

## Alterações na v1.2.0

- **Multi-utilizador com isolamento total.**
  - Cada projeto pertence a um único utilizador e já não há partilha (`project_members` foi removida).
  - Tudo passa pela classe `Workspace`, criada com o id do utilizador autenticado.
  - Um recurso de outra conta dá o mesmo erro que um recurso inexistente.
- **Chave Anthropic própria por utilizador.**
  - Fica guardada cifrada e é validada na Anthropic antes de ser aceite, sem gastar tokens.
  - A chave da plataforma (opcional, no `app.ini`) só é usada por quem não tem chave própria e foi autorizado pelo administrador.
  - Cada pedido regista qual das chaves foi usada.
- **Motor PHP (passo 2):**
  - cifra (libsodium);
  - mascaramento determinístico e reidentificação;
  - indexação com revisão;
  - pesquisa vetorial;
  - perguntas à IA com prompt caching e cache local;
  - registo de consumo;
  - worker systemd;
  - linha de comandos.
- **Regras de mascaramento** (sempre/nunca) passam a ser por utilizador, gerais ou por projeto, e ficam cifradas.
- **Dados em revisão** (texto real e entidades) ficam cifrados em `document_staging` e são apagados quando o documento é confirmado.
- O serviço NLP não mudou e continua na versão 1.1.0.

## Isolamento entre utilizadores

| Camada | Como isola |
|---|---|
| Aplicação | Todas as consultas a projetos, pastas, documentos, regras, conversas e consumo filtram pelo dono (`Workspace`). |
| Cifra | Cada projeto tem uma chave própria, cifrada com a chave-mestra e ligada ao dono (dados associados `pkey|<user_id>`). Se alguém mudasse um projeto de dono diretamente na BD, a decifra falharia. O mesmo vale para a chave API (`akey|<user_id>`). |
| Cache | A cache local de respostas é por projeto, logo por utilizador. A prompt cache da Anthropic é por chave/organização e só reaproveita prefixos exatamente iguais. |
| Ficheiros | `/var/lib/iddmask/storage/u<utilizador>/p<projeto>/`, sempre cifrados. |
| Administrador | O papel `admin` gere contas (criar, desativar, apagar, autorizar a chave da plataforma). Não tem acesso a projetos nem documentos de ninguém. |

Limite honesto: quem tiver root na VM tem a chave-mestra (`/etc/iddmask/app.ini`) e consegue, em teoria, decifrar tudo. O isolamento protege os utilizadores uns dos outros e contra fugas da base de dados ou dos ficheiros, não contra o administrador do servidor.

## Como a plataforma poupa tokens

1. **Cache local** (`response_cache`). Um pedido idêntico (mesmo modelo, instruções, contexto e pergunta) recebe a resposta guardada e gasta 0 tokens.
2. **Prompt caching da Anthropic.** Há até 3 pontos de cache por pedido:
   - as instruções;
   - os documentos inteiros, quando o âmbito é pequeno (até `full_doc_words`, por omissão 30 000 palavras, configurável por projeto), sempre na mesma ordem;
   - o histórico da conversa.
   
   O TTL é de 5 minutos ou 1 hora, por projeto.
3. **Pesquisa local** quando o âmbito é grande: só seguem os blocos mais relevantes (8 por omissão). Os embeddings são feitos no Ollama local.
4. **Deduplicação** de ficheiros e **remoção de cabeçalhos e rodapés** repetidos na extração.
5. **Histórico limitado** às últimas 12 mensagens.

Cada pedido grava em `api_usage` os tokens de entrada, saída, cache escrita e cache lida, a origem da chave e o custo. O custo só é calculado se o modelo existir em `model_prices`, onde os preços são preenchidos pelo administrador.

## Requisitos

- VM dedicada (por exemplo, no Proxmox) com **Debian 12/13** ou **Ubuntu 22.04/24.04**, x86_64. Não instalar num nó ISPmanager.
- RAM: cerca de 1 GB por worker NLP (spaCy `lg`), mais cerca de 2 GB para o Ollama com o `bge-m3`, mais o MariaDB e o PHP. Recomendados 6 a 8 GB.
- Disco: cerca de 6 GB para dependências e modelos, mais os documentos.
- Acesso à Internet durante a instalação: apt, PyPI, GitHub, ollama.com e, se preciso, o repositório MariaDB.

## Instalação

```bash
git clone https://github.com/naoavr/interface-ai.git && cd interface-ai
sudo ./install.sh
```

O script faz, por ordem:

1. Instala os pacotes do sistema: Python, Tesseract (`por` e `eng`), PHP 8.1+ (cli, mysql, curl, mbstring, intl), curl, zstd, rsync.
2. Cria o utilizador de sistema `iddmask` e instala o serviço NLP em `/opt/iddmask/nlp-service`, com o venv e o modelo spaCy `pt_core_news_lg`.
3. Instala o Ollama e o `bge-m3` (embeddings locais).
4. Instala o MariaDB 11.8, a base de dados `iddmask` e o utilizador (credenciais em `/etc/iddmask/db.env`).
5. Copia a aplicação PHP para `/var/www/iddmask` e o SQL para `/opt/iddmask/sql`, e cria `/var/lib/iddmask/storage`.
6. Cria `/etc/iddmask/app.ini` (só na primeira vez) com uma **chave-mestra aleatória**.
7. Cria ou atualiza o esquema (`migrate`) e arranca o `iddmask-worker`.
8. Corre os testes finais: OCR, deteção, embeddings, `VECTOR` e worker.

> ⚠️ **Faça uma cópia de segurança de `/etc/iddmask/app.ini` fora do servidor.** A chave-mestra cifra todos os documentos, valores e chaves API. Sem ela, os dados não se recuperam.

Opções: `--no-mariadb` (BD noutra máquina; preencher `[db]` no `app.ini`), `--bind <ip>` (serviço NLP acessível pela rede privada), `--skip-tests`, `--trust-proxy <ip>` e `--web-allow <ip ou rede>` (ver o túnel abaixo).

Para **atualizar**, use **Administração › Atualizações** (ver abaixo). Configuração, chaves e dados mantêm-se, e o esquema é migrado automaticamente.

## Acesso pelo túnel Cloudflare

1. Em **Cloudflare Zero Trust → Networks → Tunnels**, crie um túnel (tipo *Cloudflared*) e copie o token.
2. Na VM, instale ou atualize com o token. Este comando **altera** o sistema: instala o cloudflared como serviço.
   ```bash
   sudo ./install.sh --cloudflare-token <token>
   ```
3. No túnel, em **Public hostname**, crie o subdomínio (por exemplo `ia.naoavr.top`) com *Service* `HTTP` → `localhost:8080`.
4. Crie o primeiro administrador. Este comando **altera** dados: cria a conta e pede a palavra-passe.
   ```bash
   sudo runuser -u iddmask -- env IDDMASK_CONFIG=/etc/iddmask/app.ini php /var/www/iddmask/cli/iddmask.php user:add <email> "<nome>" --admin
   ```
   Depois, entre pelo browser e crie as outras contas em **Administração**.

Se o `cloudflared` correr **noutra máquina** da rede (por exemplo, um LXC com vários túneis), instale com `--trust-proxy <IP-do-cloudflared>` e aponte o *Service* para `http://<IP-da-VM>:8080`.
- O nginx passa a escutar em todos os IPs da máquina, na porta 8080 (outra porta: `--web-listen 0.0.0.0:<porta>`), e só aceita o próprio servidor e o cloudflared; o resto recebe 403.
- Para entrar também diretamente na rede local, sem passar pelo túnel, acrescente `--web-allow 10.0.1.0/24` (IP ou rede).
- Dê um IP fixo à VM/contentor (ou uma reserva no DHCP): o *Service* do túnel aponta para esse IP.

Recomendado: uma política **Cloudflare Access** para o subdomínio (por exemplo, código por email só para os vossos endereços). Fica como segunda camada antes do login da plataforma.

Limites da Cloudflare a ter em conta:
- O plano Free aceita pedidos até **100 MB**, por isso cada ficheiro tem de ficar abaixo disso (`max_upload_mb` no `app.ini`, por omissão 100).
- As respostas longas da IA funcionam graças ao keepalive descrito acima.

## Cópias de segurança

As cópias correm todos os dias às 01h30 e também se podem pedir em **Administração › Cópias de segurança**. A configuração está em `/etc/iddmask/backup.conf`:

```bash
BACKUP_DIR=/var/backups/iddmask   # pode ser um disco ou uma partilha montada (NFS/SMB, ex.: o QNAP)
KEEP_DAILY=7
KEEP_WEEKLY=4
INCLUDE_MASTER_KEY=0              # 1 = incluir o app.ini (NÃO recomendado)
```

Para restaurar é preciso a cópia **e** o `/etc/iddmask/app.ini` (a chave-mestra), que deve guardar à parte:

```bash
sudo /opt/iddmask/backup.sh list                                        #   só leitura
sudo /opt/iddmask/backup.sh run                                         # ✎ faz uma cópia agora
sudo /opt/iddmask/backup.sh restore /var/backups/iddmask/iddmask-…      # ✎ substitui BD e ficheiros (pede confirmação)
```

O restauro verifica a integridade (SHA-256), para o worker, repõe a base de dados e os ficheiros (os atuais ficam numa pasta à parte) e volta a arrancar o worker.

## Rotação da chave-mestra

Convém rodar a chave-mestra se houver suspeita de que o `app.ini` foi copiado, ou por política (por exemplo, uma vez por ano):

```bash
sudo /opt/iddmask/backup.sh list               #   só leitura
sudo /opt/iddmask/rotate-key.sh                # ✎ cria master_key_N, recifra e ativa (pede confirmação)
sudo -u iddmask env IDDMASK_CONFIG=/etc/iddmask/app.ini php /var/www/iddmask/cli/iddmask.php key:check   #   só leitura
```

O `rotate-key.sh` faz, por esta ordem:

1. uma cópia de segurança e uma cópia do `app.ini` atual (`app.ini.antes-rotacao-…`);
2. acrescenta `master_key_N` a `[crypto]`;
3. para o worker e o PHP-FPM (a plataforma fica parada uns segundos);
4. recifra numa transação: se algo falhar, nada muda;
5. muda `current_version`, volta a arrancar os serviços e verifica que tudo decifra.

Depois, guarde o `app.ini` novo fora do servidor. **Não apague as chaves antigas**: são precisas para restaurar cópias de segurança anteriores à rotação. As cópias de segurança nunca incluem o `app.ini` nem as cópias `app.ini.antes-rotacao-…`.

## Recuperação da palavra-passe por email

Em `/etc/iddmask/app.ini`:

```ini
[web]
base_url = https://iddmask.exemplo.pt      ; o endereço público do túnel

[mail]
host = smtp.exemplo.pt
port = 587
encryption = starttls                      ; starttls | ssl | none
user = plataforma@exemplo.pt
pass = "…"
from = plataforma@exemplo.pt
from_name = IDDMask
```

O endereço das ligações vem só do `base_url`, nunca do pedido, para que ninguém consiga gerar um email com uma ligação para outro site. Sem email configurado, a ligação «Esqueci-me da palavra-passe» não aparece e o administrador redefine a palavra-passe em **Administração**.

## Atualizações pelo GitHub

### Na primeira instalação (ou ao passar da v1.3.0 para a v1.4.0)

1. Corra o instalador uma vez. Este comando **altera** o sistema: instala as unidades de atualização e cria a chave de deploy.
   ```bash
   cd interface-ai && git pull && sudo ./install.sh
   ```
   No fim, o instalador mostra uma **chave pública** (`ssh-ed25519 …`). Também a pode ver em **Administração › Atualizações**.
2. No GitHub, em **naoavr/interface-ai › Settings › Deploy keys › Add deploy key**, cole essa chave e deixe «Allow write access» **desligado**.
3. Em **Administração › Atualizações**, clique em «Verificar agora».

A partir daqui, as atualizações chegam pela interface. O clone usado nas atualizações fica em `/opt/iddmask/src`; a pasta onde correu o primeiro `install.sh` deixa de ser necessária.

### Publicar uma versão nova

As releases são publicadas por uma ação do GitHub (`.github/workflows/release.yml`). Para lançar uma versão:

1. Mude a versão em `install.sh` (`IDD_VERSION`) e em `app/lib/bootstrap.php` (`IDDMASK_VERSION`). As duas têm de coincidir.
2. Acrescente ao README uma secção `## Alterações na vX.Y.Z`. É daí que saem as notas mostradas na Administração.
3. Faça push para o `main`.

A ação verifica o código (sintaxe PHP, shellcheck, Python e o teste do atualizador), cria a tag `vX.Y.Z` e publica a release com o ZIP `iddmask-vX.Y.Z.zip`. Se a tag já existir, não faz nada. Também se pode correr à mão em **Actions › Release › Run workflow**.

Só as versões com tag contam: commits no `main` sem mudança de versão não são instalados.

### Comandos no servidor

```bash
sudo /opt/iddmask/update.sh check            # ✎ consulta o GitHub (grava o estado)
sudo /opt/iddmask/update.sh apply v1.5.0     # ✎ atualiza (com cópia da BD e reversão automática)
systemctl list-timers iddmask-update-check   #   só leitura: próxima verificação
cat /var/lib/iddmask-update/update.log       #   só leitura: registo
```

As cópias da base de dados ficam em `/var/lib/iddmask-update/backups/`. As horas da atualização automática e o repositório estão em `/etc/iddmask/update.conf`.

## Linha de comandos

Tudo o que está aqui também se faz pela interface web; a linha de comandos serve para automatizar e diagnosticar. Os comandos que **alteram** dados estão assinalados com ✎.

```bash
alias iddmask='sudo runuser -u iddmask -- env IDDMASK_CONFIG=/etc/iddmask/app.ini IDDMASK_SQL_DIR=/opt/iddmask/sql php /var/www/iddmask/cli/iddmask.php'

# contas (administração)
iddmask user:add admin@exemplo.pt "Administrador" --admin   # ✎ pede a palavra-passe
iddmask user:add ana@exemplo.pt "Ana"                       # ✎
iddmask user:list                                           #   só leitura
iddmask user:key ana@exemplo.pt                             # ✎ pede e valida a chave sk-ant-…
iddmask user:key ana@exemplo.pt --remove                    # ✎
iddmask user:platform ana@exemplo.pt on|off                 # ✎ autoriza a chave da plataforma
iddmask user:limit ana@exemplo.pt 25|off                    # ✎ limite de gasto mensal em USD
iddmask user:disable|user:enable ana@exemplo.pt             # ✎
iddmask user:delete ana@exemplo.pt --yes                    # ✎ apaga a conta e TODOS os dados dela

# área de um utilizador (sempre isolada)
iddmask project:add ana@exemplo.pt "Processo X" [--no-review]       # ✎
iddmask project:reprocess ana@exemplo.pt 1 [--no-review]            # ✎ reaplica tipos e regras aos documentos existentes
iddmask doc:add ana@exemplo.pt 1 /caminho/pasta [--folder=Base]     # ✎ importa a pasta com subpastas
iddmask doc:list ana@exemplo.pt 1                                   #   só leitura
iddmask doc:review ana@exemplo.pt 5                                 #   só leitura (mostra valores reais)
iddmask doc:confirm ana@exemplo.pt 5 [--exclude=3,7]                # ✎
iddmask ask ana@exemplo.pt 1 "pergunta" [--folder=<id>] [--conv=<id>]   # ✎ envia à IA (texto mascarado)
iddmask usage ana@exemplo.pt                                        #   só leitura

# chave-mestra (normalmente via rotate-key.sh)
iddmask key:check                                                   #   só leitura
iddmask key:rotate --to=N                                           # ✎ recifra para master_key_N
```

## Fluxo de um documento

1. `addDocument`:
   - o ficheiro é guardado cifrado (secretstream) e é calculado o SHA-256;
   - se o mesmo ficheiro já existir no projeto, é ignorado;
   - entra na fila.
2. O worker executa `/extract`, seguido de `/detect` com as regras do utilizador. O resultado fica cifrado em `document_staging`. Se o projeto exigir revisão, o documento passa ao estado `review`.
3. Na revisão, o dono vê os valores reais. Pode excluir entidades, acrescentar termos e, opcionalmente, gravar essas escolhas como regras.
4. Mascaramento:
   - `HMAC(tipo|valor normalizado)` com a chave do projeto dá sempre o mesmo `[TIPO_N]`;
   - os valores reais ficam só cifrados em `entities` e `entity_variants`;
   - o staging é apagado.
5. `/chunk` e depois `/embed` preenchem `chunks` com `VECTOR(1024)`.
6. Pergunta:
   - a pergunta é mascarada (valores já conhecidos, deteção e regras);
   - o âmbito é definido (projeto, pasta com subpastas, ou documentos);
   - o contexto é escolhido: documentos inteiros em cache ou blocos pesquisados;
   - segue a chamada à API com a chave do utilizador;
   - a resposta é reidentificada localmente. `DOC_n` passa ao nome do ficheiro e `[TIPO_N]` ao valor real.

## API do serviço NLP (só rede interna)

Todas as rotas, exceto `/health`, exigem o cabeçalho `X-Service-Token`.

### POST /extract

Recebe o ficheiro e devolve o texto por página.

```bash
curl -s -H "X-Service-Token: $T" -F "file=@contrato.pdf" -F "ocr=auto" \
  http://127.0.0.1:8090/extract
```

- `ocr`: `auto` (só faz OCR a páginas sem texto), `force` ou `off`.
- `strip_repeated` (por omissão `true`) remove cabeçalhos e rodapés repetidos, incluindo "Página X de Y". Poupa tokens em todos os pedidos seguintes.
- Devolve `pages[]`, `sha256` (para deduplicação), `ocr_used`, `removed_repeated_lines`, `chars`.
- Formatos: pdf, docx, xlsx, pptx, html, txt, md, csv, png, jpg, tif, webp, bmp e, convertidos pelo LibreOffice sem interface, doc, xls, ppt, odt, ods, odp e rtf (cada conversão usa um perfil temporário próprio; limite `CONVERT_TIMEOUT`, 180 s por omissão).

### POST /detect

Recebe texto e devolve entidades com posição.

```json
{
  "texts": ["texto da página 1", "texto da página 2"],
  "types": ["PESSOA","NIF","IBAN"],
  "always": [{"term": "Projeto Atlântida", "type": null}],
  "never": ["Autoridade Tributária"],
  "min_score": 0.0
}
```

Resposta: `results[i]` é uma lista de entidades, com o formato `{start, end, text, type, score, source, normalized}`.

- `normalized` é o valor que o PHP usa no HMAC. Assim, "JOÃO SILVA" e "João Silva" dão o mesmo marcador, tal como `912 345 678` e `+351912345678`, ou um NIB e o IBAN PT correspondente.
- `source`: `always`, `pattern`, `ner` ou `propagated`. Quando o NER encontra um nome, `propagated` garante que todas as outras ocorrências desse nome também são apanhadas.
- Tipos disponíveis: `PESSOA, ORGANIZACAO, LOCAL, MORADA, CODIGO_POSTAL, NIF, NISS, CC, IBAN, CARTAO_PAGAMENTO, TELEFONE, EMAIL, MATRICULA, IP, TERMO`.
- NIF, NISS, Cartão de Cidadão, IBAN/NIB e cartões de pagamento só são aceites se o dígito de controlo for válido. Isto reduz muito os falsos positivos.
- Um número de 9 dígitos pode ser NIF ou telefone. O contexto decide ("contribuinte", "telemóvel", "+351", espaçamento). Em qualquer caso é mascarado.

### POST /chunk

Recebe páginas já mascaradas e devolve blocos.

```json
{ "pages": [{"page": 1, "text": "..."}], "target_words": 500, "overlap_words": 50 }
```

Corta por parágrafo, depois por frase e só em último caso por palavra. Os marcadores `[TIPO_N]` nunca são partidos. Cada bloco traz `page_from` e `page_to`, que servem para as referências às fontes.

### POST /embed

Recebe textos já mascarados e devolve vetores.

```json
{ "texts": ["bloco 1", "bloco 2"] }
```

O PHP grava cada vetor com `VEC_FromText(json_encode($vetor))`. O serviço recusa vetores cuja dimensão não coincida com `EMBED_DIMS`, para proteger a coluna `VECTOR(1024)`.

## Segurança

- A base de dados nunca guarda texto real dos documentos.
  - Os valores reais estão só em `entities` e `entity_variants`, cifrados com a chave do projeto.
  - O texto em revisão está em `document_staging`, também cifrado.
- As chaves API dos utilizadores e os termos das regras estão cifrados e ligados ao dono.
- As palavras-passe usam Argon2id. O login demora o mesmo tempo quer o email exista ou não.
- A recuperação por email guarda só o SHA-256 do código (validade de 1 h, uso único). Mudar a palavra-passe termina as outras sessões.
- O serviço NLP, o Ollama e o MariaDB escutam só em `127.0.0.1`. Nunca os expor à Internet.
- O nginx serve só `/assets` e o `index.php`; `lib/`, `cli/`, `views/` e ficheiros ocultos dão 404. Além disso, cada ficheiro de `lib/` e `views/` termina se for chamado diretamente, e o `cli/` só corre em linha de comandos.
- A interface não carrega nada de fora (sem Google Fonts nem CDNs), e a CSP bloqueia scripts e estilos inline.
- O pool PHP-FPM corre como `iddmask`, com `exec`/`system`/`proc_open` desativados e ficheiros temporários em `/var/lib/iddmask/tmp`.
- `audit_log` regista login, upload, abertura de revisão, envio à IA (modo, cache, origem da chave), alterações de chave e apagamentos.

## Limitações conhecidas

- O NER do spaCy em português é razoável mas não perfeito. Desde a v1.6.0 apanha nomes em maiúsculas e apelidos sozinhos de pessoas já detetadas, mas pode falhar nomes raros ou um apelido que só aparece sozinho. O ecrã de revisão e as regras `always` compensam.
- `ORGANIZACAO` e `LOCAL` estão desligados por omissão porque mascaram contexto útil ("Autoridade Tributária", "Aveiro"). Podem ser ativados por projeto (`projects.mask_types`).
- Assinaturas, carimbos e fotografias em PDFs não são tratados. O texto extraído é a única coisa que alguma vez segue para a IA.
- Durante o reprocessamento, os documentos ficam fora das conversas até estarem prontos de novo.
- A conversão de formatos antigos depende do LibreOffice: ficheiros muito complexos podem perder formatação (só o texto interessa) e cada conversão tem um limite de 180 s (`CONVERT_TIMEOUT`).

## Testes

Serviço NLP (19 testes; o dos formatos antigos precisa do LibreOffice):

```bash
cd /opt/iddmask/nlp-service
/opt/iddmask/venv/bin/pip install pytest
/opt/iddmask/venv/bin/python -m spacy download pt_core_news_sm
SPACY_MODEL=pt_core_news_sm SERVICE_TOKEN=teste /opt/iddmask/venv/bin/python -m pytest -q -p no:cacheprovider
```

Plataforma completa (23 verificações): contas, chaves, pastas, deduplicação, isolamento, revisão, mascaramento, cache local, prompt cache, chave da plataforma, ausência de dados reais nos pedidos e apagamento de conta. Usa um Ollama e uma API Anthropic falsos (`tests/e2e/fakes.py`) e **uma base de dados de teste vazia** (nunca a de produção):

```bash
python3 tests/e2e/fakes.py /tmp/anthropic.log &      # Ollama falso em 11434 (parar o verdadeiro antes)
IDDMASK_CONFIG=/caminho/teste.ini FAKE_LOG=/tmp/anthropic.log tests/e2e/run.sh
```

Interface web no browser (29 verificações): login, criação de projeto, envio de uma pasta com subpastas, revisão (desligar entidades e acrescentar termos), conversa com reidentificação e painel do que foi enviado, largura de telemóvel, isolamento por HTTP (um segundo utilizador recebe 404 em tudo o que é do primeiro), CSRF e ausência de erros de CSP. Precisa do Playwright (`pip install playwright && playwright install chromium`):

```bash
FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_test.py
```

Atualizador (11 verificações), sem tocar no sistema. Cria um repositório com três versões, uma delas partida, e testa: verificação, pedidos da web, pedido em ligação simbólica, pedido com injeção de comandos, atualização, falha com reversão e automático.

```bash
tests/update/run.sh
```

Funcionalidades da v1.5.0 no browser (23 verificações): análise em massa e filtros, preços, página de cópias, 2FA (QR local, código errado, anti-repetição, códigos de recuperação) e isolamento:

```bash
FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v15_test.py
```

Cópias de segurança (8 verificações, sem tocar no sistema): `tests/backup/run.sh`.

O teste de ponta a ponta (`tests/e2e/run.sh`) tem agora 40 verificações, incluindo análise em massa, modelo automático, resumo do histórico, nomes em maiúsculas, apelidos, `.doc` e reprocessamento. Precisa de `[app] batch_poll_delay = 0` no `app.ini` de teste.

Funcionalidades da v1.6.0 no browser (23 verificações): recuperação da palavra-passe (resposta igual para emails desconhecidos, ligação de uso único, fim das sessões antigas), perguntas sobre documentos selecionados, reprocessar e isolamento. Precisa do SMTP falso e de `[mail]`/`[web]` no `app.ini` de teste (ver o cabeçalho do ficheiro):

```bash
python3 tests/ui/fake_smtp.py /tmp/mails.jsonl 2525 &
MAIL_LOG=/tmp/mails.jsonl FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v16_test.py
```

Rotação da chave-mestra (15 verificações), sobre a BD deixada pelo teste de ponta a ponta e com uma cópia do `app.ini`: `IDDMASK_CONFIG=/caminho/teste.ini tests/rotate/run.sh`. No fim, essa BD fica cifrada com chaves que só existem na cópia (já apagada): recrie-a antes de outros testes.

Funcionalidades da v1.7.0 no browser (17 verificações): resposta em streaming (aparece aos poucos, com valores reais e sem nenhum marcador visível, nem partido), cache local, limites de gasto (administração, conta, aviso e recusa na conversa, chave da plataforma) e isolamento. Foi corrido também através de nginx e PHP-FPM reais, o que confirma que o streaming não fica retido pelo nginx:

```bash
FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v17_test.py
BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v21_test.py
BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v22_test.py
BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v24_test.py
FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v25_test.py
MAIL_LOG=/tmp/mails.jsonl BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v26_test.py
BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/extension/ext_test.py   # extensão carregada no Chromium
BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v29_test.py   # rasura no original (PDF e imagem com OCR)
BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/mcp/mcp_test.py   # servidor MCP (HTTP direto e cliente oficial, se instalado)   # precisa de [sso_oidc] a apontar para http://127.0.0.1:9913
FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/api/api_test.py   # modo API (HTTP direto e biblioteca openai, se instalada)
FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 IDDMASK_CONFIG=/caminho/teste.ini python3 tests/ui/ui_v23_test.py   # precisa de [openai] e [local] a apontar para http://127.0.0.1:9912/v1
```

O teste de ponta a ponta tem agora 49 verificações, incluindo os limites (recusa, cache local, chave da plataforma, sem conversas vazias).

