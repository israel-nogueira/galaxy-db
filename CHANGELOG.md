# Changelog

## [2.1.0] - 2026-12-23 — Endurecimento geral + fumaça vivo + CI

Release de maturidade: a lib passou por um pente-fino completo de
segurança e correção, ganhou suite de 124 testes, teste vivo contra
MySQL real e CI rodando tudo a cada push.

### Segurança

- **UPDATE/DELETE exigem WHERE** — sem ele, lançam exceção em vez de
  varrer a tabela; `allowFullTable()` libera full-table de forma
  consciente e descartável.
- **Validação estrita de identificadores** em todo o builder, com as
  variantes Raw (tableRaw, whereRaw, selectRaw, joinRaw, orderByRaw…)
  como única porta pra SQL literal.
- **`command()` redesenhado**: agora fabrica um `RawValue` explícito
  (vale em insert/update/where/having/batch); nunca com entrada do
  usuário.
- **Criptografia real**: envelope versionado `GX1.`, IV único por
  mensagem, AES-256-GCM de verdade, chaves via HKDF e leitura de
  legado mantida.
- **Base64/crypt automáticos por coluna** (no model e fluente); buscar
  valor em coluna crypt ou LIKE em coluna codificada agora **lança
  exceção** em vez de retornar vazio silencioso.
- **Listas Enabled/Blocked afinadas**: bloqueadas não gravam e somem
  da leitura; `strict` oculta sensíveis sem barrar a escrita;
  `withBlocked()` revela pontualmente (login). Combinação
  bloqueada+base64/crypt é rejeitada já na construção do model.
- **queryLog redigido por padrão** (`[string]`, `[int]`…) — senha e
  PII nunca em texto puro; `debugBindings()` libera valores crus só
  pra depuração local.
- Procedures: nome validado, OUT params corrigidos e schema lido
  **da conexão ativa** (antes vinha do ambiente e quebrava com conn
  via array).
- DataTables: LIKE com escape + `ESCAPE`, identificadores validados
  e teto de 5000 linhas.

### Correções

- `count()` agora registra no queryLog como os demais caminhos.
- `whereGroup` sem colisão de placeholders; `paginate`/`chunk` com
  snapshot/restore do builder; cache de resultados unificado com
  teto.
- DSN validado e senha fora da string de conexão; driver por
  instância; causa original preservada nas exceções.

### Testes e CI

- **124 testes sem banco** (`composer test`) — cobrem SQL gerado,
  guards, transforms, cripto e redação.
- **Fumaça contra MySQL real** (`composer smoke`): 14 checagens de
  ponta a ponta (transações, OUT params, crypt no disco, paginação,
  log redigido).
- **GitHub Actions**: lint + suite em PHP 8.1/8.2/8.3 e fumaça com
  serviço MySQL a cada push/PR.

### Docs e licença

- README e GALAXYDB.md reescritos com exemplos verificados; novo
  **`llms.txt`** com a API resumida para assistentes de IA.
- Licença **GPL → MIT** (© Israel Nogueira, arquivo `LICENSE`,
  travada por teste).

### Atenção (mudanças de comportamento)

- `update()`/`delete()` sem `where()` agora lançam exceção — revise
  chamadas full-table (use `allowFullTable()`).
- `getQueryLog()` traz bindings redigidos — use `debugBindings()` só
  em depuração local.
- WHERE por valor em coluna criptografada e LIKE em coluna
  codificada lançam exceção.
