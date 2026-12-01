# IDDMask v1.1.0 — Passo 1: base de dados e serviço NLP (instalação nativa)

Intermediário entre o utilizador e a IA. Deteta e mascara dados confidenciais antes de qualquer envio, organiza documentos por projetos e pastas e pesquisa localmente com vetores.

Este pacote contém:

```
iddmask-v1.1.0/
├── install.sh                instalação/atualização nativa (sem Docker)
├── config/nlp.env.example    modelo de /etc/iddmask/nlp.env
├── systemd/iddmask-nlp.service
├── sql/schema.sql            esquema completo (MariaDB 11.7+)
└── nlp-service/              API interna em Python (FastAPI)
    ├── app/
    │   ├── main.py           rotas
    │   ├── extract.py        PDF/DOCX/XLSX/PPTX/HTML/TXT/imagens + OCR
    │   ├── detect.py         deteção de dados sensíveis
    │   ├── validators.py     NIF, NISS, CC, IBAN/NIB, Luhn
    │   ├── chunker.py        divisão em blocos com nº de página
    │   ├── embed.py          embeddings via Ollama local
    │   └── config.py
    ├── tests/test_service.py
    └── requirements.txt
```

## Alterações face à v1.0.0

- Removido o Docker. A instalação passa a ser nativa numa VM, com serviços systemd.
- O spaCy passa de 3.8.3 para 3.8.16, para suportar Python 3.10 a 3.13. O Debian 13 traz o Python 3.13.
- O `OLLAMA_URL` por omissão passa a ser `http://127.0.0.1:11434`.
- O código da aplicação e o esquema SQL não mudaram.

## Requisitos

- VM dedicada (por exemplo, no Proxmox) com **Debian 12/13** ou **Ubuntu 22.04/24.04**, x86_64. Não instalar num nó ISPmanager.
- RAM: cerca de 1 GB por worker do serviço NLP (spaCy `lg`), mais cerca de 2 GB para o Ollama com o `bge-m3`, mais o MariaDB. Recomendados 6 a 8 GB.
- Disco: cerca de 6 GB para dependências e modelos, mais os documentos.
- GPU não é necessária.
- Acesso à Internet durante a instalação: apt, PyPI, GitHub (modelo spaCy), ollama.com e, se preciso, o repositório MariaDB.

## Instalação

```bash
unzip iddmask-v1.1.0.zip && cd iddmask-v1.1.0
sudo ./install.sh
```

O script faz, por ordem:

1. Instala os pacotes do sistema: Python, venv, Tesseract com `por` e `eng`, curl, zstd, rsync.
2. Cria o utilizador de sistema `iddmask` e copia o código para `/opt/iddmask/nlp-service`.
3. Cria o venv em `/opt/iddmask/venv` e instala as dependências e o modelo spaCy `pt_core_news_lg`.
4. Cria `/etc/iddmask/nlp.env` com um `SERVICE_TOKEN` aleatório. Só na primeira vez; reinstalações não alteram este ficheiro.
5. Instala o Ollama (serviço systemd `ollama`, a escutar só em `127.0.0.1:11434`) e descarrega o `bge-m3`.
6. Instala o MariaDB 11.8:
   - no Debian 13 vem da própria distribuição;
   - no Debian 12 e no Ubuntu vem do repositório oficial MariaDB.
   
   Depois cria a base de dados `iddmask`, o utilizador com password aleatória (guardada em `/etc/iddmask/db.env`, permissões 0600) e importa o esquema. Se já existir um MariaDB anterior ao 11.7, o script **para** e não o atualiza sozinho.
7. Instala e arranca o serviço `iddmask-nlp`, com proteções systemd: `ProtectSystem=strict`, `PrivateTmp`, sem capabilities.
8. Testes finais: OCR em português, deteção, embeddings com 1024 dimensões e funções `VECTOR` no MariaDB.

### Opções

| Opção | Efeito |
|---|---|
| `--no-mariadb` | Não instala o MariaDB; o esquema é importado à mão numa BD 11.7+ |
| `--bind 10.0.0.5` | O serviço NLP escuta nesse IP (PHP noutra máquina); restringir na firewall |
| `--skip-tests` | Salta os testes finais |

### Atualizar

Descompactar a nova versão e voltar a correr `sudo ./install.sh`. O script atualiza o código e as dependências, reaplica o esquema (só cria o que falta) e reinicia o serviço. Configuração e passwords mantêm-se.

### Comandos úteis

```bash
systemctl status iddmask-nlp ollama mariadb
journalctl -u iddmask-nlp -f
curl -s http://127.0.0.1:8090/health | python3 -m json.tool
nano /etc/iddmask/nlp.env && systemctl restart iddmask-nlp
```

## API (só rede interna)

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

## Fluxo previsto (a implementar no passo 2, em PHP)

1. Upload: o ficheiro é cifrado em disco e é calculado o `sha256`. Se já existir no projeto, não é processado de novo.
2. `/extract`, seguido de `/detect` com as regras `always`/`never` do projeto.
3. (Opcional) Ecrã de revisão: o utilizador confirma ou corrige as entidades (estado `review` na tabela `documents`).
4. Mascaramento em PHP:
   - `HMAC(normalized)` procura a entidade em `entities`;
   - se não existir, cria `[TIPO_N]` com o valor cifrado;
   - substitui as posições no texto, do fim para o início.
5. A tabela `document_pages` recebe o texto mascarado.
6. `/chunk`, seguido de `/embed`, preenche a tabela `chunks`.
7. Pergunta:
   - a pergunta é mascarada com o mesmo mapa e passa por `/embed`;
   - `VEC_DISTANCE_COSINE` devolve os melhores blocos;
   - os blocos são enviados à Claude com prompt caching e reidentificados na resposta.

## Segurança

- A base de dados nunca contém texto real dos documentos. Os valores reais estão só em `entities.value_enc` e `entity_variants.variant_enc`, cifrados com a chave do projeto, que por sua vez está cifrada com a chave-mestra fora da BD.
- O serviço NLP não grava nada: os ficheiros temporários são apagados no fim de cada pedido.
- Por omissão, o serviço NLP (8090), o Ollama (11434) e o MariaDB (3306) escutam apenas em `127.0.0.1`. Nunca os expor à Internet.
- O `SERVICE_TOKEN` é comparado em tempo constante.

## Limitações conhecidas

- O NER do spaCy em português é razoável mas não perfeito. Pode falhar nomes raros, apelidos sozinhos ("o Silva disse…") e nomes em maiúsculas. O ecrã de revisão e as regras `always` compensam.
- `ORGANIZACAO` e `LOCAL` estão desligados por omissão porque mascaram contexto útil ("Autoridade Tributária", "Aveiro"). Podem ser ativados por projeto (`projects.mask_types`).
- Assinaturas, carimbos e fotografias em PDFs não são tratados. O texto extraído é a única coisa que alguma vez segue para a IA.

## Testes

```bash
cd /opt/iddmask/nlp-service
/opt/iddmask/venv/bin/pip install pytest
/opt/iddmask/venv/bin/python -m spacy download pt_core_news_sm
SPACY_MODEL=pt_core_news_sm SERVICE_TOKEN=teste /opt/iddmask/venv/bin/python -m pytest -q -p no:cacheprovider
```

Os 12 testes cobrem validadores, padrões, desempate NIF/telefone, moradas, NER com propagação, regras `always`/`never`, normalização, blocos, remoção de cabeçalhos em PDF, embeddings e autenticação da API.
