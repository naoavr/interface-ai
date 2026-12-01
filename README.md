# IDDMask v1.2.0 — plataforma intermediária e confidencial entre utilizadores e IA

Deteta e mascara dados confidenciais antes de qualquer envio à IA. Organiza documentos por projetos e pastas, pesquisa localmente com vetores e reidentifica as respostas só para o dono. É multi-utilizador, com isolamento total entre contas, e cada utilizador pode usar a sua própria chave da API Anthropic.

```
interface-ai/
├── install.sh                     instalação/atualização nativa (sem Docker)
├── config/nlp.env.example         modelo de /etc/iddmask/nlp.env
├── systemd/
│   ├── iddmask-nlp.service        serviço NLP (Python)
│   └── iddmask-worker.service     fila de trabalho (PHP)
├── sql/
│   ├── schema.sql                 esquema completo (MariaDB 11.7+)
│   └── migrations/1.2.0.sql       atualização de instalações 1.0/1.1
├── app/                           aplicação PHP (sem frameworks) -> /var/www/iddmask
│   ├── lib/                       núcleo (classes)
│   └── cli/iddmask.php            linha de comandos
├── nlp-service/                   API interna em Python (extração, OCR, deteção, blocos, embeddings)
└── tests/e2e/                     teste de ponta a ponta + servidores falsos (Ollama, Anthropic)
```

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

Opções: `--no-mariadb` (BD noutra máquina; preencher `[db]` no `app.ini`), `--bind <ip>` (serviço NLP acessível pela rede privada), `--skip-tests`.

Para **atualizar**, basta `git pull && sudo ./install.sh`. Configuração, chaves e dados mantêm-se, e o esquema é migrado automaticamente.

## Linha de comandos

Neste passo ainda não há interface web; ela entra no passo 3. Os comandos que **alteram** dados estão assinalados com ✎.

```bash
alias iddmask='sudo runuser -u iddmask -- env IDDMASK_CONFIG=/etc/iddmask/app.ini IDDMASK_SQL_DIR=/opt/iddmask/sql php /var/www/iddmask/cli/iddmask.php'

# contas (administração)
iddmask user:add admin@exemplo.pt "Administrador" --admin   # ✎ pede a palavra-passe
iddmask user:add ana@exemplo.pt "Ana"                       # ✎
iddmask user:list                                           #   só leitura
iddmask user:key ana@exemplo.pt                             # ✎ pede e valida a chave sk-ant-…
iddmask user:key ana@exemplo.pt --remove                    # ✎
iddmask user:platform ana@exemplo.pt on|off                 # ✎ autoriza a chave da plataforma
iddmask user:disable|user:enable ana@exemplo.pt             # ✎
iddmask user:delete ana@exemplo.pt --yes                    # ✎ apaga a conta e TODOS os dados dela

# área de um utilizador (sempre isolada)
iddmask project:add ana@exemplo.pt "Processo X" [--no-review]       # ✎
iddmask doc:add ana@exemplo.pt 1 /caminho/pasta [--folder=Base]     # ✎ importa a pasta com subpastas
iddmask doc:list ana@exemplo.pt 1                                   #   só leitura
iddmask doc:review ana@exemplo.pt 5                                 #   só leitura (mostra valores reais)
iddmask doc:confirm ana@exemplo.pt 5 [--exclude=3,7]                # ✎
iddmask ask ana@exemplo.pt 1 "pergunta" [--folder=<id>] [--conv=<id>]   # ✎ envia à IA (texto mascarado)
iddmask usage ana@exemplo.pt                                        #   só leitura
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
- Formatos: pdf, docx, xlsx, pptx, html, txt, md, csv, png, jpg, tif, webp, bmp. Os formatos antigos (`.doc`, `.xls`, `.odt`) devolvem 415. A conversão por LibreOffice fica para uma versão seguinte, se for precisa.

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
- O serviço NLP, o Ollama e o MariaDB escutam só em `127.0.0.1`. Nunca os expor à Internet.
- `app/lib` e `app/cli` não devem ser servidos por HTTP: o passo 3 inclui as regras nginx. Cada ficheiro de `lib/` termina se for chamado diretamente, e o `cli/` só corre em linha de comandos.
- `audit_log` regista login, upload, abertura de revisão, envio à IA (modo, cache, origem da chave), alterações de chave e apagamentos.

## Limitações conhecidas

- O NER do spaCy em português é razoável mas não perfeito. Pode falhar nomes raros, apelidos sozinhos ("o Silva disse…") e nomes em maiúsculas. O ecrã de revisão e as regras `always` compensam.
- `ORGANIZACAO` e `LOCAL` estão desligados por omissão porque mascaram contexto útil ("Autoridade Tributária", "Aveiro"). Podem ser ativados por projeto (`projects.mask_types`).
- Assinaturas, carimbos e fotografias em PDFs não são tratados. O texto extraído é a única coisa que alguma vez segue para a IA.
- Rotação da chave-mestra: o esquema suporta várias versões (`master_key_2`…), mas a ferramenta de recifra ainda não existe. Não alterar `current_version` sem ela.
- Batch API e extração de metadados por pasta ficam para o passo 4 (as tabelas já existem).

## Testes

Serviço NLP (12 testes):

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
