# GalaxyDB

[![CI](https://github.com/israel-nogueira/galaxy-db/actions/workflows/ci.yml/badge.svg)](https://github.com/israel-nogueira/galaxy-db/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%208.1-777BB4.svg)](composer.json)

ORM PHP moderno, type-safe e com suporte nativo a jQuery DataTables.

## Características

- ✅ **Fluent Interface** - Encadeamento de métodos
- ✅ **Prepared Statements** - Segurança automática
- ✅ **Multi-Database** - MySQL, PostgreSQL, SQLite, Oracle, MSSQL, Firebird
- ✅ **Query Builder** - Construtor de queries intuitivo
- ✅ **DataTables Integration** - Suporte nativo para jQuery DataTables
- ✅ **Type Safe** - Strict types e validações
- ✅ **Transaction Support** - Controle transacional
- ✅ **Connection Pool** - Reutilização de conexões

## Instalação

```bash
composer require israel-nogueira/galaxy-db
```

## Uso Básico

```php
use IsraelNogueira\galaxyDB\Core\GalaxyDB;

// Criar instância
$db = new GalaxyDB();

// Select
$users = $db->table('users')
            ->where('status', 'active')
            ->orderBy('name', 'ASC')
            ->limit(10)
            ->select();

// Insert
$db->table('users');
$db->name = 'João';
$db->email = 'joao@email.com';
$userId = $db->insert();

// Update (valores via propriedade dinâmica; exige WHERE)
$db->table('users');
$db->name = 'João Silva';
$db->where('id', 1);
$db->update();

// Delete
$db->table('users')
   ->where('id', 1)
   ->delete();
```

## Query Builder

### Where Clauses

```php
$db->where('status', 'active');
$db->where('age', 18, '>=');
$db->whereIn('department', ['TI', 'RH', 'Vendas']);
$db->whereBetween('salary', 1000, 5000);
$db->whereLike('name', '%João%');
$db->whereNull('deleted_at');
$db->whereNotNull('email');
$db->orWhere('status', 'pending');
```

### Ordering & Grouping

```php
$db->orderBy('name', 'ASC')
   ->orderBy('created_at', 'DESC')
   ->groupBy('department')
   ->distinct();
```

### Limits & Pagination

```php
$db->limit(10);           // LIMIT 10
$db->limit(10, 20);       // LIMIT 20, 10 (offset, limit)
```

## Métodos Úteis

```php
// Encontrar por ID
$user = $db->table('users')->find(1);

// Encontrar ou falhar
$user = $db->table('users')->findOrFail(1);

// Primeiro registro
$user = $db->table('users')
           ->where('email', 'joao@email.com')
           ->first();

// Contar registros
$count = $db->table('users')
            ->where('status', 'active')
            ->count();

// Verificar existência
$exists = $db->table('users')
             ->where('email', 'joao@email.com')
             ->exists();

// Pegar apenas uma coluna
$names = $db->table('users')->pluck('name');

// Processar em chunks
$db->table('users')->chunk(100, function($users) {
    foreach ($users as $user) {
        // Processar usuário
    }
});
```

## Transações

```php
$db->beginTransaction();

try {
    $db->table('users');
    $db->name = 'João';
    $db->insert();
    
    $db->table('logs');
    $db->action = 'user_created';
    $db->insert();
    
    $db->commit();
} catch (Exception $e) {
    $db->rollback();
    throw $e;
}
```

### Com closure (commit/rollback automáticos)

```php
$db->transactional(function ($db) {
    $db->table('users');
    $db->name = 'João';
    $db->insert();
});
```

Com retorno e tratamento de erro — qualquer exceção dentro do
closure desfaz tudo (rollback) e é relançada:

```php
try {
    $userId = $db->transactional(function ($db) {
        $db->table('users');
        $db->name = 'Maria';
        $db->email = 'maria@email.com';
        $userId = $db->insert();

        $db->table('logs');
        $db->action = 'user_created';
        $db->user_id = $userId;
        $db->insert();

        return $userId; // valor repassado pelo transactional()
    }, function ($e) {
        error_log('Rollback: ' . $e->getMessage());
    });

    echo "Usuário criado: $userId";
} catch (Exception $e) {
    echo 'Falha: ' . $e->getMessage();
}
```

## Batch Insert

```php
$users = [
    ['name' => 'João', 'email' => 'joao@email.com'],
    ['name' => 'Maria', 'email' => 'maria@email.com'],
    ['name' => 'Pedro', 'email' => 'pedro@email.com']
];

$db->table('users')->insertBatch($users);
```

## jQuery DataTables Integration

### Uso Básico

```php
// Auto-detecta requisição DataTables e processa
$_EXEMPLO = new GalaxyDB();
$_EXEMPLO->table("users");
$_EXEMPLO->where('status', 'active');
$_EXEMPLO->prepare_dataTable();
$result = $_EXEMPLO->dataTable();

header('Content-Type: application/json');
die(json_encode($result));
```

### Com Colunas Específicas

```php
$db = new GalaxyDB();
$db->table("products");
$db->where('available', 1);
$db->prepare_dataTable(
    ['name', 'sku', 'description'],  // Colunas pesquisáveis
    ['name', 'price', 'created_at']  // Colunas ordenáveis (opcional)
);
$result = $db->dataTable();

echo json_encode($result);
```

### Encadeamento Completo

```php
$response = (new GalaxyDB())
    ->table("orders")
    ->where('status', 'pending')
    ->where('created_at', '2024-01-01', '>=')
    ->prepare_dataTable(['order_number', 'customer', 'total'])
    ->dataTable();

die(json_encode($response));
```

### Resposta DataTables

Quando há requisição DataTables:
```json
{
    "draw": 1,
    "recordsTotal": 1500,
    "recordsFiltered": 45,
    "data": [
        {"id": 1, "name": "João", "email": "joao@example.com"},
        {"id": 2, "name": "Maria", "email": "maria@example.com"}
    ],
    "filter": {"search": "João", "order": [], "columns": []}
}
```

Quando NÃO há requisição DataTables (fallback):
```json
{
    "draw": 1,
    "recordsTotal": 2,
    "recordsFiltered": 2,
    "data": [
        {"id": 1, "name": "João", "email": "joao@example.com"},
        {"id": 2, "name": "Maria", "email": "maria@example.com"}
    ],
    "filter": null
}
```

Respostas são limitadas a 5000 linhas por padrão, inclusive com
`length=-1` (5º parâmetro de `prepare_dataTable()` ajusta o teto).

### HTML Frontend

```html
<table id="usersTable" class="display">
    <thead>
        <tr>
            <th>ID</th>
            <th>Nome</th>
            <th>Email</th>
            <th>Telefone</th>
        </tr>
    </thead>
</table>

<script>
$(document).ready(function() {
    $('#usersTable').DataTable({
        processing: true,
        serverSide: true,
        ajax: {
            url: 'api/users.php',
            type: 'POST'
        },
        columns: [
            { data: 'id' },
            { data: 'name' },
            { data: 'email' },
            { data: 'phone' }
        ],
        language: {
            url: '//cdn.datatables.net/plug-ins/1.13.7/i18n/pt-BR.json'
        }
    });
});
</script>
```

## Classes Estendidas

```php
use IsraelNogueira\galaxyDB\Core\GalaxyDB;

class User extends GalaxyDB
{
    protected string $table = 'users';

    // Nunca entram via insert/update e saem ocultas na leitura
    protected array $columnsBlocked = ['role', 'token'];

    // Allowlist opcional: preenchida, SÓ estas entram no insert/update
    // protected array $columnsEnabled = ['name', 'email', 'status'];

    // Funções SQL vetadas nas expressões verificadas
    protected array $functionsBlocked = ['SLEEP', 'BENCHMARK', 'LOAD_FILE'];

    // Codificação automática (requer GALAXY_CRYPT_KEY p/ cripto GCM)
    protected array $base64Columns = ['api_token'];
    protected array $encryptedColumns = ['cpf'];

    public function __construct(?array $conn = null)
    {
        parent::__construct($conn);
        // Strict: oculta password/cpf/... na leitura + veta funções
        // sensíveis nas verificações (não barra a escrita)
        $this->setSecurityLevel('strict');
    }

    // CREATE: valida colunas, hash na senha (cpf criptografa sozinho)
    public function create(array $input): int|bool
    {
        $data = $this->validateData($input); // 'role'/'token' aqui => exceção

        $data['password'] = password_hash($input['password'], PASSWORD_DEFAULT);

        return $this->set_insert_obj($data)->insert();
    }

    // UPDATE parcial (WHERE é obrigatório)
    public function rename(int $id, string $name): int
    {
        $this->name = $name;
        $this->where('id', $id);
        return $this->update();
    }

    public function deactivate(int $id): int
    {
        $this->status = 'inactive';
        $this->where('id', $id);
        return $this->update();
    }

    // UPDATE em lote com batch + transaction
    public function deactivateMany(array $ids): array
    {
        $this->status = 'inactive';
        $this->whereIn('id', $ids)->prepare_update('off');
        $this->transaction(function ($e) { throw new ErrorException($e); });
        return $this->execQuery();
    }

    // SELECT com expressão verificada contra functionsBlocked
    public function countByStatus(): array
    {
        $expr = 'COUNT(*) AS total';
        $this->functionVerifyString($expr); // SLEEP()/BENCHMARK() => exceção
        return $this->columRaw($expr)->colum('status')->groupBy('status')->select();
    }

    public function findByEmail(string $email): ?array
    {
        return $this->where('email', $email)->first();
    }

    // Login: password sai oculto em strict => withBlocked revela
    public function findForLogin(string $email): ?array
    {
        return $this->withBlocked()->where('email', $email)->first();
    }

    public function getActive(): array
    {
        return $this->where('status', 'active')
                    ->whereNull('deleted_at')
                    ->select();
    }

    public function getActiveDataTable(): array
    {
        return $this->where('status', 'active')
                    ->prepare_dataTable(['name', 'email', 'phone'])
                    ->dataTable();
    }
}

// Uso
$user = new User();
$id = $user->create($_POST); // 'role' em $_POST => exceção, não vira admin
$user->rename($id, 'João Silva');
$user->deactivateMany([1, 2, 3]);

// Leitura já vem sem role/token/password (ocultas); login revela
$row = (new User())->findForLogin($email);
$ok = $row && password_verify($senha, $row['password']);
```

Nível `strict` (opcional): oculta colunas sensíveis (`password`, `token`,
`cpf`, ...) na leitura e veta funções sensíveis (`SLEEP`, ...) nas
verificações. Não barra a escrita: hash de senha e CPF continuam
graváveis normalmente. Defina antes do primeiro uso:

```php
$user->setSecurityLevel('strict');
```

## Configuração de Conexão

### Via Array

```php
$db = new GalaxyDB([
    'DB_TYPE' => 'mysql',
    'DB_HOST' => 'localhost',
    'DB_PORT' => '3306',
    'DB_DATABASE' => 'meu_banco',
    'DB_USERNAME' => 'usuario',
    'DB_PASSWORD' => 'senha',
    'DB_CHAR' => 'utf8mb4'
]);
```

### Via Variáveis de Ambiente

```env
DB_TYPE=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=meu_banco
DB_USERNAME=usuario
DB_PASSWORD=senha
DB_CHAR=utf8mb4
```

```php
$db = new GalaxyDB();
```

### Conexão Customizada em Classe Estendida

```php
class User extends GalaxyDB
{
    protected string $table = 'users';
    protected ?array $customConnectData = [
        'DB_TYPE' => 'mysql',
        'DB_HOST' => 'localhost',
        'DB_DATABASE' => 'usuarios_db'
        // demais chaves (usuário/senha) vêm do ambiente
    ];
}
```

## Bancos de Dados Suportados

- MySQL / MariaDB
- PostgreSQL
- SQLite
- Oracle
- Microsoft SQL Server
- Firebird

## Raw Queries

```php
// Query com retorno
$result = $db->raw('SELECT * FROM users WHERE id = :id', [':id' => 1]);

// Query sem retorno (INSERT, UPDATE, DELETE)
$affected = $db->exec('UPDATE users SET status = :status', [':status' => 'active']);
```

### SQL explícito no builder (métodos `*Raw`)

Os métodos estruturados validam identificadores. Para expressões SQL
escritas pelo desenvolvedor, use as variantes `*Raw`:

```php
$db->whereRaw('YEAR(created_at) = :ano', [':ano' => 2024]);
$db->columRaw('COUNT(*) AS total');
$db->joinRaw('LEFT', 'deps d', 'd.id = u.dep OR d.id IS NULL');
$db->orderByRaw('RAND()');
$db->tableRaw('(SELECT id FROM users) AS u');
```

### Valores raw com `command()`

Para termos nativos do banco em valores (funções, expressões), use
`command()` — o valor vai literal no SQL, sem binding:

```php
// NOW() literal no insert
$db->table('users');
$db->name = 'João';
$db->created_at = $db->command('NOW()');
$db->insert();

// Incremento atômico no update
$db->table('counters');
$db->total = $db->command('total + 1');
$db->where('id', 1);
$db->update();

// Raw no WHERE (sem binding)
$rows = $db->table('users')
    ->where('created_at', $db->command('NOW()'))
    ->select();
```

Só com expressões escritas pelo desenvolvedor — nunca com entrada
do usuário. Vale em `insert`/`update`/`where`/`having` (+ batch).

## Debug

```php
$db->setDebug(true);
$users = $db->table('users')->select();

// Ver última query executada
echo $db->getLastQuery();

// Ver último ID inserido
echo $db->lastInsertId();

// Ver linhas afetadas
echo $db->affectedRows();
```

Por segurança, valores de bindings no `getQueryLog()` vêm redigidos
(`[string]`, `[int]`, ...) — senhas e PII nunca aparecem em texto puro.
Para ver os valores reais durante depuração local:

```php
$db->setDebug(true)->debugBindings(); // NUNCA em produção
```

## Stored Procedures

```php
// Executa stored procedure chamando sp_nome_da_procedure
$result = $db->sp_listar_usuarios(1, 'active');
```

## Testes

```bash
composer test
```

Roda a suite em `tests/` (sem dependências externas e sem banco:
usa SQL gerado, validações e unidades puras).

### Teste de fumaça (MySQL real)

A suite não executa nada no banco; o fumaça prova os caminhos PDO de
verdade (transações, procedures com OUT, ida/volta de base64/crypt):

```bash
docker run --name galaxy-mysql -e MYSQL_ROOT_PASSWORD=rootcode -e MYSQL_DATABASE=galaxy_smoke -p 3306:3306 -d mysql:8.0
composer smoke
```

Config via ambiente: `GALAXY_SMOKE_HOST` (127.0.0.1), `GALAXY_SMOKE_PORT`
(3306), `GALAXY_SMOKE_DB` (galaxy_smoke), `GALAXY_SMOKE_USER` (root),
`GALAXY_SMOKE_PASS` (rootcode). A tabela e a procedure `smoke_*` são
criadas e removidas pelo próprio script.

## Requisitos

- PHP >= 8.1
- ext-pdo
- ext-openssl (só para `Security\Encryption`)

## Para assistentes de IA

O arquivo [llms.txt](llms.txt) resume a API, as regras e as armadilhas
da lib num formato feito para consumo por IAs.

## Licença

MIT — ver arquivo [LICENSE](LICENSE).

## Autor

Israel Nogueira
