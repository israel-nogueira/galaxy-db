<?php

declare(strict_types=1);

namespace IsraelNogueira\galaxyDB\Query;

trait QueryBuilder
{
    protected ?string $where = null;
    protected array $whereBindings = [];
    protected ?string $having = null;
    protected array $havingBindings = [];
    protected array $selectBindings = [];
    protected array $bindingColumns = [];
    protected bool $withBlocked = false;
    protected ?string $order = null;
    protected array $setorder = [];
    protected ?string $limit = null;
    protected array $group = [];
    protected ?string $DISTINCT = null;
    protected array $InsertVars = [];
    protected array $Insert_Update = [];
    protected array $on_duplicate = [];
    protected array $ignore = [];
    protected array $selectColumns = [];
    protected array $joins = [];
    protected array $jsonDecodeColumns = [];
    protected ?string $lockMode = null;
    protected array $unions = [];
    protected bool $allowFullTable = false;

    public function getSelectColumns(): array
    {
        return $this->selectColumns;
    }

    public function getHaving(): ?string
    {
        return $this->having;
    }

    /**
     * HAVING estruturado: coluna (ou agregado) + valor ligado por placeholder.
     * Agregados permitidos: COUNT, SUM, AVG, MIN, MAX. Para o resto, havingRaw().
     */
    public function having(string $column, mixed $value = null, string $operator = '='): self
    {
        if (func_num_args() === 1) {
            throw new \InvalidArgumentException(
                'Cláusula HAVING crua não é aceita em having(). Use ->havingRaw() para SQL explícito.'
            );
        }

        $validOperators = ['=', '!=', '<>', '<', '>', '<=', '>='];
        if (!in_array(strtoupper($operator), $validOperators, true)) {
            throw new \InvalidArgumentException("Operador inválido: {$operator}");
        }

        $pure = $this->havingPlainColumn($column);
        $column = $this->validateHavingColumn($column);

        if ($value instanceof RawValue) {
            $condition = "{$column} {$operator} {$value->sql}";
        } else {
            $placeholder = $this->uniquePlaceholder('hv', count($this->havingBindings));
            $this->havingBindings[$placeholder] = $value;
            $this->recordBinding($placeholder, $pure);
            $condition = "{$column} {$operator} {$placeholder}";
        }
        $this->having = $this->having === null ? $condition : $this->having . ' AND ' . $condition;

        return $this;
    }

    /**
     * HAVING com SQL explícito (uso do desenvolvedor) e bindings opcionais.
     */
    public function havingRaw(string $expression, array $bindings = []): self
    {
        $expression = trim($expression);

        if ($expression === '' || str_contains($expression, ';')) {
            throw new \InvalidArgumentException("Cláusula HAVING inválida");
        }

        $this->mergeRawBindings($bindings, 'having');
        $this->having = ($this->having ? $this->having . ' AND ' : '') . $expression;

        return $this;
    }

    public function appendHaving(string $clause): void
    {
        $this->havingRaw($clause);
    }

    /**
     * Extrai coluna pura do HAVING (null para agregados, sem transform).
     */
    protected function havingPlainColumn(string $column): ?string
    {
        if (preg_match('/^[A-Za-z_]+\s*\(/', trim($column))) {
            return null;
        }

        return $column;
    }

    /**
     * Valida coluna do HAVING: "col", "t.col", "COUNT(*)" ou "FUNC(col)".
     */
    protected function validateHavingColumn(string $column): string
    {
        $column = trim($column);

        if (preg_match('/^([A-Za-z_]+)\(\s*(\*|[a-zA-Z0-9_]+(\.[a-zA-Z0-9_]+)?)\s*\)$/', $column, $m)) {
            $fn = strtoupper($m[1]);

            if (!in_array($fn, ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) {
                throw new \InvalidArgumentException("Função não permitida em having(): {$m[1]}. Use ->havingRaw().");
            }

            if ($m[2] === '*' && $fn !== 'COUNT') {
                throw new \InvalidArgumentException("Curinga só é permitido em COUNT(*).");
            }

            return "{$fn}({$m[2]})";
        }

        return $this->wrapColumn($this->validateColumnStrict($column));
    }

    public function table(string $table): self
    {
        $this->tableClass = $this->validateTable($table);
        $this->tableIsRaw = false;
        return $this;
    }

    /**
     * FROM com SQL explícito, ex.: subquery "(SELECT ...) AS x".
     * Única porta para tabela não validada como identificador.
     */
    public function tableRaw(string $expression): self
    {
        $expression = trim($expression);

        if ($expression === '' || str_contains($expression, ';')) {
            throw new \InvalidArgumentException("Expressão de tabela inválida.");
        }

        $this->tableClass = $expression;
        $this->tableIsRaw = true;
        return $this;
    }

    public function colum(string|array $column, bool $decode = false): self
    {
        $items = is_array($column) ? $column : explode(',', (string) $column);

        foreach ($items as $item) {
            $item = trim((string) $item);

            if ($item === '') {
                continue;
            }

            $validated = $this->validateSelectItem($item);
            $this->selectColumns[] = $validated;

            if ($decode) {
                // Extrai nome real da coluna (ignora alias AS xxx e prefixo TABELA.)
                preg_match('/(?:[\w]+\.)?([\w]+)(?:\s+AS\s+[\w]+)?$/i', $validated, $m);
                $this->jsonDecodeColumns[] = $m[1] ?? $validated;
            }
        }

        return $this;
    }

    /**
     * Coluna com SQL explícito, ex.: "COUNT(*) AS total".
     */
    public function columRaw(string $expression, bool $decode = false): self
    {
        $expression = trim($expression);

        if ($expression === '' || str_contains($expression, ';')) {
            throw new \InvalidArgumentException("Expressão de coluna inválida.");
        }

        $this->selectColumns[] = $expression;

        if ($decode) {
            preg_match('/(?:[\w]+\.)?([\w]+)(?:\s+AS\s+[\w]+)?$/i', $expression, $m);
            $this->jsonDecodeColumns[] = $m[1] ?? $expression;
        }

        return $this;
    }

    /**
     * Monta a lista de colunas do SELECT a partir do builder (ou valida
     * a string informada). Ponto único de validação das colunas.
     */
    protected function buildSelectColumns(?string $columns = null): string
    {
        if (!empty($this->selectColumns)) {
            return implode(', ', $this->selectColumns);
        }

        if ($columns === null || trim($columns) === '' || trim($columns) === '*') {
            return '*';
        }

        $valid = [];

        foreach (explode(',', $columns) as $item) {
            $item = trim($item);

            if ($item === '') {
                continue;
            }

            $valid[] = $this->validateSelectItem($item);
        }

        return $valid === [] ? '*' : implode(', ', $valid);
    }

    /**
     * Lista de tipos de JOIN aceitos.
     */
    protected function validJoinTypes(): array
    {
        return ['LEFT', 'RIGHT', 'INNER', 'CROSS', 'LEFT OUTER', 'RIGHT OUTER'];
    }

    public function join(string $type, string $table, string $condition): self
    {
        $type = strtoupper(trim($type));

        if (!in_array($type, $this->validJoinTypes(), true)) {
            throw new \InvalidArgumentException("Tipo de JOIN inválido: {$type}");
        }

        $table = $this->formatTableName($table);
        $condition = $this->validateJoinCondition($condition);

        $this->joins[] = "{$type} JOIN {$table} ON {$condition}";
        return $this;
    }

    /**
     * JOIN com condição em SQL explícito (uso do desenvolvedor) e bindings opcionais.
     */
    public function joinRaw(string $type, string $table, string $condition, array $bindings = []): self
    {
        $type = strtoupper(trim($type));

        if (!in_array($type, $this->validJoinTypes(), true)) {
            throw new \InvalidArgumentException("Tipo de JOIN inválido: {$type}");
        }

        $table = $this->formatTableName($table);
        $condition = trim($condition);

        if ($condition === '' || str_contains($condition, ';')) {
            throw new \InvalidArgumentException("Condição de JOIN inválida.");
        }

        $this->mergeRawBindings($bindings);
        $this->joins[] = "{$type} JOIN {$table} ON ({$condition})";

        return $this;
    }

    public function where(string $column, mixed $value = null, string $operator = '='): self
    {
        if (func_num_args() === 1) {
            throw new \InvalidArgumentException(
                'Expressão WHERE crua não é aceita em where(). Use ->whereRaw() para SQL explícito.'
            );
        }

        // Valida operador
        $validOperators = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE', 'RLIKE', 'REGEXP'];
        if (!in_array(strtoupper($operator), $validOperators)) {
            throw new \InvalidArgumentException("Operador inválido: {$operator}");
        }

        $column = $this->validateIdentifier($column);

        if ($value instanceof RawValue) {
            $condition = $this->wrapColumn($column) . " {$operator} {$value->sql}";
        } else {
            $placeholder = $this->uniquePlaceholder('w', count($this->whereBindings));
            $this->recordBinding($placeholder, $column);
            $this->whereBindings[$placeholder] = $value;
            $condition   = $this->wrapColumn($column) . " {$operator} {$placeholder}";
        }

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " AND {$condition}";
        }

        return $this;
    }

    /**
     * WHERE com SQL explícito (uso do desenvolvedor) e bindings opcionais.
     */
    public function whereRaw(string $expression, array $bindings = []): self
    {
        $expression = trim($expression);

        if ($expression === '' || str_contains($expression, ';')) {
            throw new \InvalidArgumentException("Expressão WHERE inválida.");
        }

        $this->mergeRawBindings($bindings);

        if ($this->where === null) {
            $this->where = "({$expression})";
        } else {
            $this->where .= " AND ({$expression})";
        }

        return $this;
    }

    /**
     * Mescla bindings de métodos *Raw com nomes validados e únicos
     * em todos os conjuntos (where, having e select).
     *
     * @throws \InvalidArgumentException Se algum nome for inválido ou duplicado.
     */
    protected function mergeRawBindings(array $bindings, string $target = 'where'): void
    {
        $prop = match ($target) {
            'having' => 'havingBindings',
            'select' => 'selectBindings',
            default => 'whereBindings',
        };

        foreach ($bindings as $name => $value) {
            if (!is_string($name) || !preg_match('/^:[A-Za-z0-9_]+$/', $name)) {
                throw new \InvalidArgumentException(
                    "Nome de binding inválido: {$name}. Use o formato ':nome'."
                );
            }

            if ($value instanceof RawValue) {
                throw new \InvalidArgumentException(
                    "Binding '{$name}' não aceita RawValue: interpole a expressão direto no SQL."
                );
            }

            if ($this->placeholderTaken($name)) {
                throw new \InvalidArgumentException("Binding duplicado: {$name}");
            }

            $this->{$prop}[$name] = $value;
        }
    }

    /**
     * Gera placeholder único (pula nomes já tomados por bindings Raw).
     */
    protected function uniquePlaceholder(string $prefix, int $seed): string
    {
        $i = $seed;

        do {
            $candidate = ':' . $prefix . '_' . $i;
            $i++;
        } while ($this->placeholderTaken($candidate));

        return $candidate;
    }

    protected function placeholderTaken(string $name): bool
    {
        return isset($this->whereBindings[$name])
            || isset($this->havingBindings[$name])
            || isset($this->selectBindings[$name]);
    }

    public function whereIn(string $column, array $values): self
    {
        if (empty($values)) {
            // WHERE IN com array vazio retorna falso
            $this->where('1', 0, '=');
            return $this;
        }

        $column       = $this->validateIdentifier($column);
        $placeholders = [];

        foreach ($values as $value) {
            if ($value instanceof RawValue) {
                $placeholders[] = $value->sql;
                continue;
            }

            $placeholder    = $this->uniquePlaceholder('win', count($this->whereBindings));
            $placeholders[] = $placeholder;
            $this->whereBindings[$placeholder] = $value;
            $this->recordBinding($placeholder, $column);
        }

        $condition = $this->wrapColumn($column) . ' IN (' . implode(', ', $placeholders) . ')';

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " AND {$condition}";
        }

        return $this;
    }

    /**
     * WHERE NOT IN
     */
    public function whereNotIn(string $column, array $values): self
    {
        if (empty($values)) {
            return $this;
        }

        $column       = $this->validateIdentifier($column);
        $placeholders = [];

        foreach ($values as $value) {
            if ($value instanceof RawValue) {
                $placeholders[] = $value->sql;
                continue;
            }

            $placeholder    = $this->uniquePlaceholder('wnin', count($this->whereBindings));
            $placeholders[] = $placeholder;
            $this->whereBindings[$placeholder] = $value;
            $this->recordBinding($placeholder, $column);
        }

        $condition = $this->wrapColumn($column) . ' NOT IN (' . implode(', ', $placeholders) . ')';

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " AND {$condition}";
        }

        return $this;
    }

    public function whereBetween(string $column, mixed $min, mixed $max): self
    {
        $column = $this->validateIdentifier($column);
        $base   = count($this->whereBindings);

        if ($min instanceof RawValue) {
            $placeholderMin = $min->sql;
        } else {
            $placeholderMin = $this->uniquePlaceholder('wbt_min', $base);
            $this->whereBindings[$placeholderMin] = $min;
            $this->recordBinding($placeholderMin, $column);
        }

        if ($max instanceof RawValue) {
            $placeholderMax = $max->sql;
        } else {
            $placeholderMax = $this->uniquePlaceholder('wbt_max', $base + 1);
            $this->whereBindings[$placeholderMax] = $max;
            $this->recordBinding($placeholderMax, $column);
        }

        $condition = $this->wrapColumn($column) . " BETWEEN {$placeholderMin} AND {$placeholderMax}";

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " AND {$condition}";
        }

        return $this;
    }

    /**
     * WHERE NOT BETWEEN
     */
    public function whereNotBetween(string $column, mixed $min, mixed $max): self
    {
        $column = $this->validateIdentifier($column);
        $base   = count($this->whereBindings);

        if ($min instanceof RawValue) {
            $placeholderMin = $min->sql;
        } else {
            $placeholderMin = $this->uniquePlaceholder('wnbt_min', $base);
            $this->whereBindings[$placeholderMin] = $min;
            $this->recordBinding($placeholderMin, $column);
        }

        if ($max instanceof RawValue) {
            $placeholderMax = $max->sql;
        } else {
            $placeholderMax = $this->uniquePlaceholder('wnbt_max', $base + 1);
            $this->whereBindings[$placeholderMax] = $max;
            $this->recordBinding($placeholderMax, $column);
        }

        $condition = $this->wrapColumn($column) . " NOT BETWEEN {$placeholderMin} AND {$placeholderMax}";

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " AND {$condition}";
        }

        return $this;
    }

    public function whereLike(string $column, string $pattern): self
    {
        $column      = $this->validateIdentifier($column);
        $placeholder = $this->uniquePlaceholder('wl', count($this->whereBindings));

        $this->whereBindings[$placeholder] = $pattern;
        $this->recordBinding($placeholder, $column, true);
        $condition = $this->wrapColumn($column) . " LIKE {$placeholder}";

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " AND {$condition}";
        }

        return $this;
    }

    public function whereNull(string $column): self
    {
        $column    = $this->validateIdentifier($column);
        $condition = $this->wrapColumn($column) . ' IS NULL';

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " AND {$condition}";
        }

        return $this;
    }

    public function whereNotNull(string $column): self
    {
        $column    = $this->validateIdentifier($column);
        $condition = $this->wrapColumn($column) . ' IS NOT NULL';

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " AND {$condition}";
        }

        return $this;
    }

    public function orWhere(string $column, mixed $value, string $operator = '='): self
    {
        $validOperators = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE'];
        if (!in_array(strtoupper($operator), $validOperators)) {
            throw new \InvalidArgumentException("Operador inválido: {$operator}");
        }

        $column = $this->validateIdentifier($column);

        if ($value instanceof RawValue) {
            $condition = $this->wrapColumn($column) . " {$operator} {$value->sql}";
        } else {
            $placeholder = $this->uniquePlaceholder('ow', count($this->whereBindings));
            $this->recordBinding($placeholder, $column);
            $this->whereBindings[$placeholder] = $value;
            $condition   = $this->wrapColumn($column) . " {$operator} {$placeholder}";
        }

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " OR {$condition}";
        }

        return $this;
    }

    /**
     * Agrupa condições WHERE com parênteses.
     *
     * Os placeholders gerados dentro do grupo são renomeados na fusão,
     * para nunca colidir com os placeholders externos.
     */
    public function whereGroup(callable $callback, string $boolean = 'AND'): self
    {
        $boolean = strtoupper(trim($boolean));

        if (!in_array($boolean, ['AND', 'OR'], true)) {
            throw new \InvalidArgumentException("Operador inválido para whereGroup(): {$boolean}");
        }

        // Guarda estado atual
        $savedWhere = $this->where;
        $savedBindings = $this->whereBindings;
        $savedMap = $this->bindingColumns;

        // Reseta para construir o grupo
        $this->where = null;
        $this->whereBindings = [];
        $this->bindingColumns = [];

        $callback($this);

        $groupSql = $this->where;
        $groupBindings = $this->whereBindings;
        $groupMap = $this->bindingColumns;

        // Restaura estado
        $this->where = $savedWhere;
        $this->whereBindings = $savedBindings;
        $this->bindingColumns = $savedMap;

        if ($groupSql === null || trim($groupSql) === '') {
            return $this;
        }

        $remapped = $this->remapPlaceholders($groupSql, $groupBindings, $groupMap);

        foreach ($remapped['bindings'] as $name => $value) {
            $this->whereBindings[$name] = $value;
        }

        foreach ($remapped['map'] as $name => $info) {
            $this->bindingColumns[$name] = $info;
        }

        $condition = "({$remapped['sql']})";

        if ($this->where === null) {
            $this->where = $condition;
        } else {
            $this->where .= " {$boolean} {$condition}";
        }

        return $this;
    }

    /**
     * Renomeia placeholders de um fragmento SQL para nomes únicos (:wg_N),
     * preservando o vínculo com seus valores e com o mapa de colunas.
     *
     * @return array{sql: string, bindings: array, map: array}
     */
    protected function remapPlaceholders(string $sql, array $bindings, array $map = []): array
    {
        // Ordem decrescente de tamanho: evita trocar ':w_1' dentro de ':w_10'.
        $names = array_keys($bindings);
        usort($names, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));

        $renamed = [];
        $remappedMap = [];
        $counter = count($this->whereBindings)
            + count($this->havingBindings)
            + count($this->selectBindings);

        foreach ($names as $old) {
            do {
                $new = ':wg_' . $counter;
                $counter++;
            } while ($this->placeholderTaken($new) || isset($renamed[$new]));

            $renamed[$new] = $bindings[$old];
            $sql = str_replace((string) $old, $new, $sql);

            if (isset($map[$old])) {
                $remappedMap[$new] = $map[$old];
            }
        }

        return ['sql' => $sql, 'bindings' => $renamed, 'map' => $remappedMap];
    }

    /**
     * Obtém cláusula WHERE atual (sem "WHERE ")
     */
    public function getWhereClause(): ?string
    {
        return $this->where;
    }

    /**
     * Autoriza uma escrita sem WHERE na tabela inteira (one-shot).
     *
     * Cada UPDATE/DELETE sem WHERE precisa da sua própria confirmação:
     * a flag é consumida no primeiro uso.
     */
    public function allowFullTable(bool $allow = true): self
    {
        $this->allowFullTable = $allow;
        return $this;
    }

    /**
     * Garante que a operação tem WHERE (ou confirmação explícita).
     *
     * @throws \Exception Se não há WHERE nem confirmação via allowFullTable().
     */
    protected function requireWhere(string $operation): void
    {
        if ($this->where !== null && trim($this->where) !== '') {
            return;
        }

        if ($this->allowFullTable) {
            $this->allowFullTable = false;
            return;
        }

        throw new \Exception(
            "{$operation} sem WHERE não é permitido por segurança. " .
            'Use ->allowFullTable() para confirmar escrita na tabela inteira.'
        );
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $direction = strtoupper($direction);

        if (!in_array($direction, ['ASC', 'DESC'])) {
            throw new \InvalidArgumentException("Direção inválida: {$direction}");
        }

        if (preg_match('/^[A-Za-z_]+\s*\(.*\)$/', trim($column))) {
            throw new \InvalidArgumentException(
                "Expressão não é aceita em orderBy(). Use ->orderByRaw() para SQL explícito."
            );
        }

        $column = $this->validateColumnStrict($column);
        $this->setorder[] = $this->quoteIdentifier($column) . " {$direction}";

        return $this;
    }

    /**
     * Order By com expressão raw
     */
    public function orderByRaw(string $expression): self
    {
        if (stripos($expression, ';') !== false) {
            throw new \InvalidArgumentException("Expressão ORDER BY inválida");
        }
        
        $this->setorder[] = $expression;
        return $this;
    }

    public function order(string $column, string $direction = 'ASC'): self
    {
        return $this->orderBy($column, $direction);
    }

    public function limit(int $limit, ?int $offset = null): self
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException("Limit não pode ser negativo");
        }

        $this->limit = $offset !== null
            ? "{$offset}, {$limit}"
            : (string) $limit;

        return $this;
    }

    public function groupBy(string $column): self
    {
        $column = $this->validateColumnStrict($column);
        $this->group[] = $this->quoteIdentifier($column);
        return $this;
    }

    /**
     * GROUP BY com múltiplas colunas
     */
    public function groupByMultiple(array $columns): self
    {
        foreach ($columns as $column) {
            $this->groupBy($column);
        }
        return $this;
    }

    public function distinct(): self
    {
        $this->DISTINCT = 'DISTINCT';
        return $this;
    }

    public function getWhereBindings(): array
    {
        return $this->whereBindings;
    }

    public function getHavingBindings(): array
    {
        return $this->havingBindings;
    }

    public function getSelectBindings(): array
    {
        return $this->selectBindings;
    }

    /**
     * Todos os bindings da query (where + having + select).
     */
    public function getAllBindings(): array
    {
        return array_merge($this->whereBindings, $this->havingBindings, $this->selectBindings);
    }

    /**
     * Inclui colunas bloqueadas no próximo resultado (one-shot).
     * Sem isso, bloqueadas (+ sensíveis em strict) são ocultadas na leitura.
     */
    public function withBlocked(bool $with = true): self
    {
        $this->withBlocked = $with;
        return $this;
    }

    /**
     * Registra a coluna de origem de um placeholder (para transforms).
     */
    protected function recordBinding(string $placeholder, ?string $column, bool $like = false): void
    {
        if ($column === null) {
            return;
        }

        $pure = strtolower((string) preg_replace('/^.*\./', '', trim($column)));
        $this->bindingColumns[$placeholder] = ['column' => $pure, 'like' => $like];
    }

    /**
     * Garante um único modo fluente por operação (crypt ou base64).
     */
    protected function assertSingleTransformMode(): void
    {
        if ($this->isCrypt && $this->isEscape) {
            throw new \InvalidArgumentException(
                'Use ->isCrypt() ou ->base64(), não ambos na mesma operação.'
            );
        }
    }

    /**
     * Transforma valor de escrita (SET) conforme listas do model ou flags.
     * Só strings são transformadas; escalares passam intactos.
     */
    protected function transformSetValue(string $column, mixed $value): mixed
    {
        $this->assertSingleTransformMode();

        if (!is_string($value) || $value === '') {
            return $value;
        }

        $pure = strtolower((string) preg_replace('/^.*\./', '', trim($column)));

        if (in_array($pure, $this->cryptCols, true) || $this->isCrypt) {
            return $this->cryptValue($value);
        }

        if (in_array($pure, $this->base64Cols, true) || $this->isEscape) {
            return base64_encode($value);
        }

        return $value;
    }

    /**
     * Resolve bindings para execução: codifica valores de colunas base64.
     * Busca por valor em coluna criptografada (ou LIKE em codificada)
     * lança exceção: com IV aleatório ela nunca casaria (silêncio seria bug).
     * Passe único: nunca chame duas vezes sobre o mesmo array.
     */
    public function resolveBindings(array $bindings): array
    {
        $this->assertSingleTransformMode();

        foreach ($bindings as $placeholder => $value) {
            $info = is_string($placeholder) ? ($this->bindingColumns[$placeholder] ?? null) : null;

            if ($info === null) {
                continue;
            }

            $column = $info['column'];
            $crypted = in_array($column, $this->cryptCols, true) || $this->isCrypt;
            $coded = !$crypted && (in_array($column, $this->base64Cols, true) || $this->isEscape);

            if ($crypted && is_string($value) && $value !== '') {
                throw new \InvalidArgumentException(
                    "Busca por valor na coluna criptografada '{$column}' é impossível (IV aleatório). Filtre por outra coluna."
                );
            }

            if ($coded && ($info['like'] ?? false)) {
                throw new \InvalidArgumentException(
                    "LIKE na coluna codificada '{$column}' nunca casa. Filtre por outra coluna."
                );
            }

            if ($coded && is_string($value)) {
                $bindings[$placeholder] = base64_encode($value);
            }
        }

        return $bindings;
    }

    /**
     * Aplica transforms de leitura às linhas: oculta bloqueadas (salvo
     * withBlocked), decodifica listas/fluente. Cripto é estrita (falha
     * alto); base64 mantém o original quando inválido (legado em claro).
     */
    public function applyColumnTransforms(array $rows): array
    {
        $this->assertSingleTransformMode();

        $hidden = $this->withBlocked ? [] : $this->getHiddenColumns();
        $crypt = array_flip($this->cryptCols);
        $b64 = array_flip($this->base64Cols);

        foreach ($rows as &$row) {
            if (!is_array($row)) {
                continue;
            }

            foreach ($row as $column => $value) {
                $pure = strtolower((string) $column);

                if (isset($hidden[$pure])) {
                    unset($row[$column]);
                    continue;
                }

                if (!is_string($value) || $value === '') {
                    continue;
                }

                if (isset($crypt[$pure]) || $this->isCrypt) {
                    $row[$column] = $this->decryptValue($value);
                    continue;
                }

                if (isset($b64[$pure]) || $this->isEscape) {
                    $decoded = base64_decode($value, true);

                    if ($decoded !== false) {
                        $row[$column] = $decoded;
                    }
                }
            }
        }

        unset($row);

        return $rows;
    }

    /**
     * Consome flags one-shot (fluentes + withBlocked) ao fim do batch.
     */
    protected function consumeOneShotFlags(): void
    {
        $this->isCrypt = false;
        $this->isEscape = false;
        $this->withBlocked = false;
    }

    /**
     * Lock for update (SELECT ... FOR UPDATE)
     */
    public function lockForUpdate(): self
    {
        $this->lockMode = 'FOR UPDATE';
        return $this;
    }

    /**
     * Lock in share mode (SELECT ... LOCK IN SHARE MODE)
     */
    public function sharedLock(): self
    {
        $this->lockMode = 'LOCK IN SHARE MODE';
        return $this;
    }

    protected function buildWhere(): string
    {
        return $this->where !== null ? " WHERE {$this->where}" : '';
    }

    protected function buildOrderBy(): string
    {
        if (empty($this->setorder)) {
            return '';
        }

        return ' ORDER BY ' . implode(', ', $this->setorder);
    }

    protected function buildLimit(): string
    {
        return $this->limit !== null ? " LIMIT {$this->limit}" : '';
    }

    protected function buildGroupBy(): string
    {
        if (empty($this->group)) {
            return '';
        }

        return ' GROUP BY ' . implode(', ', $this->group);
    }

    protected function buildHaving(): string
    {
        return $this->having !== null ? " HAVING {$this->having}" : '';
    }

    protected function buildJoins(): string
    {
        if (empty($this->joins)) {
            return '';
        }

        return ' ' . implode(' ', $this->joins);
    }

    /**
     * Build das unions
     */
    protected function buildUnions(): string
    {
        if (empty($this->unions)) {
            return '';
        }
        return ' ' . implode(' ', $this->unions);
    }

    /**
     * Build do lock mode
     */
    protected function buildLock(): string
    {
        return $this->lockMode ? ' ' . $this->lockMode : '';
    }

    /**
     * Fotografa o estado do builder (filtros, ordenação, joins etc.).
     * A tabela não entra no snapshot: ela persiste entre execuções.
     */
    protected function snapshotBuilder(): array
    {
        return [
            'where' => $this->where,
            'whereBindings' => $this->whereBindings,
            'having' => $this->having,
            'havingBindings' => $this->havingBindings,
            'selectBindings' => $this->selectBindings,
            'order' => $this->order,
            'setorder' => $this->setorder,
            'limit' => $this->limit,
            'group' => $this->group,
            'DISTINCT' => $this->DISTINCT,
            'InsertVars' => $this->InsertVars,
            'Insert_Update' => $this->Insert_Update,
            'on_duplicate' => $this->on_duplicate,
            'ignore' => $this->ignore,
            'selectColumns' => $this->selectColumns,
            'joins' => $this->joins,
            'jsonDecodeColumns' => $this->jsonDecodeColumns,
            'lockMode' => $this->lockMode,
            'unions' => $this->unions,
            'allowFullTable' => $this->allowFullTable,
            'bindingColumns' => $this->bindingColumns,
            'withBlocked' => $this->withBlocked,
            'isCrypt' => $this->isCrypt,
            'isEscape' => $this->isEscape,
        ];
    }

    /**
     * Restaura um snapshot feito por snapshotBuilder(). Chaves
     * desconhecidas são ignoradas.
     */
    protected function restoreBuilder(array $snapshot): self
    {
        foreach ($snapshot as $prop => $value) {
            if (property_exists($this, $prop)) {
                $this->$prop = $value;
            }
        }

        return $this;
    }

    protected function resetBuilder(bool $consumeFlags = true): self
    {
        $this->where = null;
        $this->whereBindings = [];
        $this->having = null;
        $this->havingBindings = [];
        $this->selectBindings = [];
        $this->order = null;
        $this->limit = null;
        $this->setorder = [];
        $this->group = [];
        $this->DISTINCT = null;
        $this->InsertVars = [];
        $this->Insert_Update = [];
        $this->on_duplicate = [];
        $this->ignore = [];
        $this->selectColumns = [];
        $this->joins = [];
        $this->jsonDecodeColumns = [];
        $this->lockMode = null;
        $this->unions = [];
        $this->allowFullTable = false;
        $this->bindingColumns = [];

        if ($consumeFlags) {
            $this->consumeOneShotFlags();
        }

        return $this;
    }

    public function applyJsonDecode(array $rows): array
    {
        if (empty($this->jsonDecodeColumns)) {
            return $rows;
        }
        foreach ($rows as &$row) {
            foreach ($this->jsonDecodeColumns as $col) {
                if (isset($row[$col]) && is_string($row[$col])) {
                    $decoded = json_decode($row[$col], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $row[$col] = $decoded;
                    }
                }
            }
        }
        return $rows;
    }

    protected function setInsertValue(string $column, mixed $value): void
    {
        $column = $this->validateIdentifier($column);
        $this->InsertVars[$column] = $value;
    }

    protected function setUpdateValue(string $column, mixed $value): void
    {
        $column = $this->validateIdentifier($column);
        $this->Insert_Update[$column] = $value;
    }

    /**
     * Envolve um identificador de coluna com backticks corretamente,
     * respeitando o formato alias.coluna (ex: s.EXCLUIDO → s.`EXCLUIDO`).
     */
    protected function wrapColumn(string $column): string
    {
        if (str_contains($column, '.')) {
            [$alias, $col] = explode('.', $column, 2);
            return "{$alias}.`{$col}`";
        }

        return "`{$column}`";
    }
}