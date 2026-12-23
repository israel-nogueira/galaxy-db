<?php

declare(strict_types=1);

namespace IsraelNogueira\galaxyDB\Core;

use PDO;
use PDOException;
use Exception;

trait Connection
{
    protected ?PDO $connection = null;
    protected ?string $driverName = null;
    private static array $connectionPool = [];
    private static array $connectionTimestamps = [];
    private static int $maxPoolSize = 10;
    private static int $connectionTTL = 3600; // 1 hora
    public static ?string $dbaseType = null;

    /**
     * Limpa conexões antigas ou excedentes do pool
     */
    private static function cleanupPool(): void
    {
        $now = time();
        
        // Remove conexões expiradas
        foreach (self::$connectionTimestamps as $key => $timestamp) {
            if (($now - $timestamp) > self::$connectionTTL) {
                unset(self::$connectionPool[$key]);
                unset(self::$connectionTimestamps[$key]);
            }
        }
        
        // Limita tamanho do pool
        if (count(self::$connectionPool) > self::$maxPoolSize) {
            $keys = array_keys(self::$connectionPool);
            $toRemove = count(self::$connectionPool) - self::$maxPoolSize;
            
            for ($i = 0; $i < $toRemove; $i++) {
                unset(self::$connectionPool[$keys[$i]]);
                unset(self::$connectionTimestamps[$keys[$i]]);
            }
        }
    }

    public static function errorConnection(PDOException $error): never
    {
        throw new Exception(
            "Erro de conexão com o banco de dados: " . $error->getMessage(),
            (int) $error->getCode(),
            $error
        );
    }

    /**
     * Lê um item de configuração (array ou ambiente). Ausente/vazio => null.
     */
    private static function configValue(array $db, string $key): ?string
    {
        $value = $db[$key] ?? getenv($key);

        if ($value === false || $value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    /**
     * Lê um item obrigatório de configuração.
     *
     * @throws Exception Se ausente.
     */
    private static function requiredConfig(array $db, string $key): string
    {
        $value = self::configValue($db, $key);

        if ($value === null) {
            throw new Exception(
                "Configuração ausente: {$key}. Informe via array ou variável de ambiente."
            );
        }

        return $value;
    }

    /**
     * Valida parte textual do DSN contra allowlist (falha em vez de mutilar).
     *
     * @throws Exception Se o valor não casa com o padrão.
     */
    private static function validateDsnPart(string $value, string $field, string $pattern): string
    {
        if (!preg_match($pattern, $value)) {
            throw new Exception("Valor inválido para {$field}: {$value}");
        }

        return $value;
    }

    public static function connect(array $db = []): PDO
    {
        // Limpa pool antes de criar nova conexão
        self::cleanupPool();
        
        $connectionKey = md5(serialize($db));
        
        // Reutiliza conexão existente
        if (isset(self::$connectionPool[$connectionKey])) {
            // Atualiza timestamp
            self::$connectionTimestamps[$connectionKey] = time();
            
            // Verifica se conexão ainda está ativa
            try {
                self::$connectionPool[$connectionKey]->query('SELECT 1');
                return self::$connectionPool[$connectionKey];
            } catch (PDOException $e) {
                // Conexão morta, remove do pool
                unset(self::$connectionPool[$connectionKey]);
                unset(self::$connectionTimestamps[$connectionKey]);
            }
        }

        $type = self::requiredConfig($db, 'DB_TYPE');

        // Valida tipo de banco
        $supportedTypes = ['pgsql', 'mysql', 'mysqli', 'sqlite', 'ibase', 'fbird', 'oracle', 'mssql', 'dblib', 'sqlsrv'];
        if (!in_array($type, $supportedTypes, true)) {
            throw new Exception("Driver não suportado: {$type}");
        }

        $flow = self::configValue($db, 'DB_FLOW');

        if ($type === 'sqlite') {
            $name = self::requiredConfig($db, 'DB_DATABASE');
            $fkey = self::configValue($db, 'DB_FKEY');
            $conn = self::connectSQLite($name, $fkey);
        } else {
            $user = self::requiredConfig($db, 'DB_USERNAME');
            $name = self::requiredConfig($db, 'DB_DATABASE');
            $host = self::requiredConfig($db, 'DB_HOST');
            $port = self::configValue($db, 'DB_PORT');
            $char = self::configValue($db, 'DB_CHAR');

            // Senha aceita qualquer conteúdo: vai como argumento do PDO, nunca no DSN.
            $pass = $db['DB_PASSWORD'] ?? getenv('DB_PASSWORD');
            $pass = ($pass === false || $pass === null) ? '' : (string) $pass;

            // Valida partes do DSN (falha rápido em vez de corromper silenciosamente)
            $host = self::validateDsnPart($host, 'DB_HOST', '/^[^\s;=\'\"`\x00-\x1F\x7F]+$/');

            // Firebird/Interbase usam path de arquivo como "database"
            $namePattern = in_array($type, ['ibase', 'fbird'], true)
                ? '/^[A-Za-z0-9_\/.\-:]+$/'
                : '/^[A-Za-z0-9_.\-$]+$/';
            $name = self::validateDsnPart($name, 'DB_DATABASE', $namePattern);

            if (str_contains($name, '..')) {
                throw new Exception("Valor inválido para DB_DATABASE: {$name}");
            }

            $user = self::validateDsnPart($user, 'DB_USERNAME', '/^[A-Za-z0-9_.\-$]+$/');

            if ($port !== null) {
                $port = self::validateDsnPart($port, 'DB_PORT', '/^\d+$/');
            }

            if ($char !== null) {
                $char = self::validateDsnPart($char, 'DB_CHAR', '/^[A-Za-z0-9_.\-]+$/');
            }

            $conn = match ($type) {
                'pgsql'  => self::connectPostgreSQL($host, $port, $name, $user, $pass, $char),
                'mysql', 'mysqli' => self::connectMySQL($host, $port, $name, $user, $pass, $char),
                'ibase', 'fbird' => self::connectFirebird($host, $port, $name, $user, $pass, $char),
                'oracle' => self::connectOracle($host, $port, $name, $user, $pass, $char, $db),
                'mssql'  => self::connectMSSQL($host, $port, $name, $user, $pass, $char),
                'dblib'  => self::connectDBLib($host, $port, $name, $user, $pass, $char),
                'sqlsrv' => self::connectSQLServer($host, $port, $name, $user, $pass),
                default  => throw new Exception("Driver não suportado: {$type}")
            };
        }

        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        if ($flow === '1') {
            $conn->setAttribute(PDO::ATTR_CASE, PDO::CASE_LOWER);
        }

        // Armazena no pool
        self::$connectionPool[$connectionKey] = $conn;
        self::$connectionTimestamps[$connectionKey] = time();
        self::$dbaseType = $type;

        return $conn;
    }

    /**
     * Monta o DSN do PostgreSQL (sem credenciais: vão como argumentos do PDO).
     */
    private static function buildPostgresDsn(string $host, ?string $port, string $name): string
    {
        $port = ($port === null || $port === '') ? '5432' : $port;

        return "pgsql:host={$host};port={$port};dbname={$name}";
    }

    private static function connectPostgreSQL(
        string $host,
        ?string $port,
        string $name,
        string $user,
        string $pass,
        ?string $char
    ): PDO {
        try {
            $conn = new PDO(self::buildPostgresDsn($host, $port, $name), $user, $pass);

            if ($char !== null && $char !== '') {
                $conn->exec("SET CLIENT_ENCODING TO '{$char}';");
            }

            return $conn;
        } catch (PDOException $e) {
            self::errorConnection($e);
        }
    }

    private static function connectMySQL(
        string $host,
        ?string $port,
        string $name,
        string $user,
        string $pass,
        ?string $char
    ): PDO {
        $port = ($port === null || $port === '') ? '3306' : $port;

        try {
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ];

            if ($char !== 'ISO' && $char !== null) {
                $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES {$char}";
            }

            return new PDO(
                "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
                $user,
                $pass,
                $options
            );
        } catch (PDOException $e) {
            self::errorConnection($e);
        }
    }

    private static function connectSQLite(string $name, ?string $fkey): PDO
    {
        if (str_contains($name, '..') || str_contains($name, "\0")) {
            throw new Exception("Valor inválido para DB_DATABASE: {$name}");
        }

        self::validateDsnPart($name, 'DB_DATABASE', '/^[A-Za-z0-9_\/.\-:]+$/');

        try {
            $conn = new PDO("sqlite:{$name}");

            if (is_null($fkey) || $fkey === '1') {
                $conn->query('PRAGMA foreign_keys = ON');
            }

            return $conn;
        } catch (PDOException $e) {
            self::errorConnection($e);
        }
    }

    private static function connectFirebird(
        string $host,
        ?string $port,
        string $name,
        string $user,
        string $pass,
        ?string $char
    ): PDO {
        $dbString = empty($port) ? "{$host}:{$name}" : "{$host}/{$port}:{$name}";
        $charset = $char ? ";charset={$char}" : '';

        try {
            return new PDO("firebird:dbname={$dbString}{$charset}", $user, $pass);
        } catch (PDOException $e) {
            self::errorConnection($e);
        }
    }

    private static function connectOracle(
        string $host,
        ?string $port,
        string $name,
        string $user,
        string $pass,
        ?string $char,
        array $db
    ): PDO {
        $port = ($port === null || $port === '') ? '1521' : $port;

        // Extras de sessão: rejeita aspas, ponto-e-vírgula e controles
        // (permite espaços e pontuação de máscaras como 'YYYY-MM-DD').
        $extraPattern = '/^[^\x00-\x1F\x7F\'\";\\\\]+$/';
        $charset = $char ? ";charset={$char}" : '';
        $tns = isset($db['tns'])
            ? self::validateDsnPart((string) $db['tns'], 'tns', $extraPattern)
            : null;

        try {
            $dsn = $tns
                ? "oci:dbname={$tns}{$charset}"
                : "oci:dbname={$host}:{$port}/{$name}{$charset}";

            $conn = new PDO($dsn, $user, $pass);

            if (isset($db['date'])) {
                $safeDate = self::validateDsnPart((string) $db['date'], 'date', $extraPattern);
                $conn->query("ALTER SESSION SET NLS_DATE_FORMAT = '{$safeDate}'");
            }
            if (isset($db['time'])) {
                $safeTime = self::validateDsnPart((string) $db['time'], 'time', $extraPattern);
                $conn->query("ALTER SESSION SET NLS_TIMESTAMP_FORMAT = '{$safeTime}'");
            }
            if (isset($db['nsep'])) {
                $safeNsep = self::validateDsnPart((string) $db['nsep'], 'nsep', $extraPattern);
                $conn->query("ALTER SESSION SET NLS_NUMERIC_CHARACTERS = '{$safeNsep}'");
            }

            return $conn;
        } catch (PDOException $e) {
            self::errorConnection($e);
        }
    }

    private static function connectMSSQL(
        string $host,
        ?string $port,
        string $name,
        string $user,
        string $pass,
        ?string $char
    ): PDO {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $dsn = $port
                    ? "sqlsrv:Server={$host},{$port};Database={$name}"
                    : "sqlsrv:Server={$host};Database={$name}";
            } else {
                $charset = $char ? ";charset={$char}" : '';
                $dsn = $port
                    ? "dblib:host={$host}:{$port};dbname={$name}{$charset}"
                    : "dblib:host={$host};dbname={$name}{$charset}";
            }

            return new PDO($dsn, $user, $pass);
        } catch (PDOException $e) {
            self::errorConnection($e);
        }
    }

    private static function connectDBLib(
        string $host,
        ?string $port,
        string $name,
        string $user,
        string $pass,
        ?string $char
    ): PDO {
        $charset = $char ? ";charset={$char}" : '';

        try {
            $dsn = $port
                ? "dblib:host={$host}:{$port};dbname={$name}{$charset}"
                : "dblib:host={$host};dbname={$name}{$charset}";

            return new PDO($dsn, $user, $pass);
        } catch (PDOException $e) {
            self::errorConnection($e);
        }
    }

    private static function connectSQLServer(
        string $host,
        ?string $port,
        string $name,
        string $user,
        string $pass
    ): PDO {
        try {
            $dsn = $port
                ? "sqlsrv:Server={$host},{$port};Database={$name}"
                : "sqlsrv:Server={$host};Database={$name}";

            return new PDO($dsn, $user, $pass);
        } catch (PDOException $e) {
            self::errorConnection($e);
        }
    }

    /**
     * Valida identificador de coluna/tabela simples.
     *
     * Aceita: "col", "t.col" e alias ("t x", "t AS x"). Curinga e
     * expressões não passam aqui: use os métodos *Raw para SQL explícito.
     */
    protected function validateIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);

        // Permite aliases: "USUARIOS US" ou "USUARIOS AS US"
        if (preg_match('/^([a-zA-Z0-9_]+)\s+(AS\s+)?([a-zA-Z0-9_]+)$/i', $identifier)) {
            return $identifier;
        }

        // Permite coluna com tabela: "US.ID" ou apenas "ID"
        if (preg_match('/^([a-zA-Z0-9_]+\.)?[a-zA-Z0-9_]+$/', $identifier)) {
            return $identifier;
        }

        throw new Exception("Identificador inválido: {$identifier}");
    }

    /**
     * Valida nome de tabela: "t", "db.t", com alias opcional ("t x", "t AS x").
     */
    protected function validateTable(string $table): string
    {
        $table = trim($table);

        if (!preg_match('/^([a-zA-Z0-9_]+\.)?[a-zA-Z0-9_]+(\s+(AS\s+)?[a-zA-Z0-9_]+)?$/i', $table)) {
            throw new Exception("Tabela inválida: {$table}. Use ->tableRaw() para subquery.");
        }

        return $table;
    }

    /**
     * Valida coluna estrita: "col" ou "t.col" (sem alias, sem curinga).
     */
    protected function validateColumnStrict(string $column): string
    {
        $column = trim($column);

        if (!preg_match('/^([a-zA-Z0-9_]+\.)?[a-zA-Z0-9_]+$/', $column)) {
            throw new Exception("Coluna inválida: {$column}");
        }

        return $column;
    }

    /**
     * Valida um item da lista do SELECT: "c", "t.c", "*", "t.*", com alias opcional.
     */
    protected function validateSelectItem(string $item): string
    {
        $item = trim($item);

        if (!preg_match('/^([a-zA-Z0-9_]+\.)?([a-zA-Z0-9_]+|\*)(\s+(AS\s+)?[a-zA-Z0-9_]+)?$/i', $item, $m)) {
            throw new Exception("Coluna de SELECT inválida: {$item}. Use ->columRaw()/->selectRaw() para expressões.");
        }

        if (($m[2] ?? '') === '*' && isset($m[3]) && trim($m[3]) !== '') {
            throw new Exception("Alias em curinga não é permitido: {$item}");
        }

        return $item;
    }

    /**
     * Valida condição de JOIN: igualdades entre identificadores (ou números),
     * encadeadas por AND. Todo o resto vai para ->joinRaw().
     */
    protected function validateJoinCondition(string $condition): string
    {
        $condition = trim($condition);
        $side = '([a-zA-Z0-9_]+(\.[a-zA-Z0-9_]+)?|\d+(\.\d+)?)';
        $op = '(=|!=|<>|<=|>=|<|>)';

        if (!preg_match("/^{$side}\s*{$op}\s*{$side}(\s+AND\s+{$side}\s*{$op}\s*{$side})*$/i", $condition)) {
            throw new Exception("Condição de JOIN inválida: {$condition}. Use ->joinRaw() para condições complexas.");
        }

        return $condition;
    }

    /**
     * Monta o FROM a partir da tabela configurada (ou subquery via tableRaw()).
     */
    protected function buildFrom(): string
    {
        if ($this->tableClass === null || trim($this->tableClass) === '') {
            throw new Exception("Tabela não definida. Use ->table('nome') ou ->tableRaw() para subquery.");
        }

        if ($this->tableIsRaw) {
            return $this->tableClass;
        }

        return $this->formatTableName($this->tableClass);
    }

    /**
     * Valida e quota nome de tabela (cada parte do "db.t" separadamente).
     */
    protected function formatTableName(string $table): string
    {
        $table = $this->validateTable($table);

        // Se tem alias: "USUARIOS US" ou "USUARIOS AS US" (sempre AS explícito)
        if (preg_match('/^(([a-zA-Z0-9_]+\.)?[a-zA-Z0-9_]+)\s+(?:AS\s+)?([a-zA-Z0-9_]+)$/i', $table, $matches)) {
            return $this->quoteIdentifier($matches[1]) . ' AS ' . $matches[3];
        }

        return $this->quoteIdentifier($table);
    }

    /**
     * Quota identificador já validado (cada parte do "a.b" separadamente).
     */
    protected function quoteIdentifier(string $name): string
    {
        $parts = array_map('trim', explode('.', $name));

        return '`' . implode('`.`', $parts) . '`';
    }

    public function getConnection(): PDO
    {
        return $this->connection;
    }

    /**
     * Define tamanho máximo do pool de conexões
     */
    public static function setMaxPoolSize(int $size): void
    {
        self::$maxPoolSize = max(1, $size);
    }

    /**
     * Define TTL das conexões em segundos
     */
    public static function setConnectionTTL(int $seconds): void
    {
        self::$connectionTTL = max(60, $seconds);
    }

    /**
     * Fecha todas as conexões do pool
     */
    public static function closeAllConnections(): void
    {
        foreach (self::$connectionPool as $conn) {
            $conn = null;
        }
        self::$connectionPool = [];
        self::$connectionTimestamps = [];
    }

    /**
     * Obtém estatísticas do pool de conexões
     * 
     * @return array
     */
    public static function getPoolStats(): array
    {
        return [
            'active_connections' => count(self::$connectionPool),
            'max_pool_size' => self::$maxPoolSize,
            'connection_ttl' => self::$connectionTTL,
            'connections' => array_keys(self::$connectionPool)
        ];
    }

    /**
     * Obtém o tipo do banco de dados
     * 
     * @return string|null
     */
    public static function getDatabaseType(): ?string
    {
        return self::$dbaseType;
    }
}