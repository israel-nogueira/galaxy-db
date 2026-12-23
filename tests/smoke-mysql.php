<?php

declare(strict_types=1);

/**
 * Teste de fumaça do GalaxyDB contra MySQL real.
 *
 * A suite (php tests/run.php) roda sem banco; este script prova os caminhos
 * que só existem com PDO de verdade: execução, transações, OUT params de
 * procedures e a ida/volta de base64/crypt no disco.
 *
 * Uso:
 *   1. Suba um MySQL (docker):
 *      docker run --name galaxy-mysql -e MYSQL_ROOT_PASSWORD=rootcode \
 *        -e MYSQL_DATABASE=galaxy_smoke -p 3306:3306 -d mysql:8.0
 *   2. Rode: php tests/smoke-mysql.php  (ou: composer smoke)
 *
 * Config via ambiente (valores padrão entre parênteses):
 *   GALAXY_SMOKE_HOST (127.0.0.1), GALAXY_SMOKE_PORT (3306),
 *   GALAXY_SMOKE_DB (galaxy_smoke), GALAXY_SMOKE_USER (root),
 *   GALAXY_SMOKE_PASS (rootcode)
 *
 * Saída: 0 = tudo OK; 1 = alguma checagem falhou (tabela/procedure de
 * teste são removidas ao final de qualquer jeito).
 */

error_reporting(E_ALL);

use IsraelNogueira\galaxyDB\Core\GalaxyDB;
use IsraelNogueira\galaxyDB\StoredProcedures\SPExecutor;

require __DIR__ . '/bootstrap.php';

// Chave SOMENTE para este teste. Nunca use este valor em produção.
if (getenv('GALAXY_CRYPT_KEY') === false || getenv('GALAXY_CRYPT_KEY') === '') {
    putenv('GALAXY_CRYPT_KEY=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef');
}

const SMOKE_TABLE = 'smoke_users';
const SMOKE_PROC = 'smoke_add';

final class SmokeUser extends GalaxyDB
{
    protected $table = SMOKE_TABLE;
    protected $base64Columns = ['bio'];
    protected $encryptedColumns = ['password'];

    public function __construct(?array $conn = null)
    {
        parent::__construct($conn);
        // Strict oculta password na leitura SEM barrar a escrita
        // (columnsBlocked barraria o insert — não combina com crypt).
        $this->setSecurityLevel('strict');
    }
}

function smokeEnv(string $name, string $default): string
{
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : (string) $value;
}

function smokeConn(): array
{
    return [
        'DB_TYPE' => 'mysql',
        'DB_HOST' => smokeEnv('GALAXY_SMOKE_HOST', '127.0.0.1'),
        'DB_PORT' => smokeEnv('GALAXY_SMOKE_PORT', '3306'),
        'DB_DATABASE' => smokeEnv('GALAXY_SMOKE_DB', 'galaxy_smoke'),
        'DB_USERNAME' => smokeEnv('GALAXY_SMOKE_USER', 'root'),
        'DB_PASSWORD' => smokeEnv('GALAXY_SMOKE_PASS', 'rootcode'),
        'DB_CHAR' => 'utf8mb4',
    ];
}

function smokePdo(): PDO
{
    $conn = smokeConn();
    return new PDO(
        "mysql:host={$conn['DB_HOST']};port={$conn['DB_PORT']};dbname={$conn['DB_DATABASE']};charset=utf8mb4",
        $conn['DB_USERNAME'],
        $conn['DB_PASSWORD'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

/** Roda uma checagem numerada; qualquer falha aborta com exceção. */
function check(int $n, string $label, callable $fn): void
{
    $fn();
    echo "[OK] {$n}. {$label}\n";
}

function checkThrows(callable $fn, string $oQue): void
{
    try {
        $fn();
    } catch (Throwable) {
        return;
    }
    throw new Exception("Era esperado exceção em: {$oQue}");
}

function cleanup(): void
{
    try {
        $pdo = smokePdo();
        $pdo->exec('DROP PROCEDURE IF EXISTS ' . SMOKE_PROC);
        $pdo->exec('DROP TABLE IF EXISTS ' . SMOKE_TABLE);
    } catch (Throwable) {
        // Limpeza é best-effort; erro aqui não mascara o resultado.
    }
}

function dockerHelp(): string
{
    return <<<'TXT'
        Não conectou no MySQL. Suba um para o teste e rode de novo:

          docker run --name galaxy-mysql -e MYSQL_ROOT_PASSWORD=rootcode -e MYSQL_DATABASE=galaxy_smoke -p 3306:3306 -d mysql:8.0
          php tests/smoke-mysql.php

        TXT;
}

// --------------------------------------------------------------------
// Execução
// --------------------------------------------------------------------

$failed = false;

try {
    // Conexão com retentativas (MySQL em CI/docker pode demorar a subir).
    $connected = false;
    $lastError = '';
    for ($i = 1; $i <= 15; $i++) {
        try {
            new GalaxyDB(smokeConn());
            $connected = true;
            break;
        } catch (Throwable $e) {
            $lastError = $e->getMessage();
            sleep(2);
        }
    }
    if (!$connected) {
        echo dockerHelp();
        throw new Exception('Conexão MySQL: ' . $lastError);
    }
    echo "[OK] 1. conecta no MySQL\n";

    check(2, 'cria tabela e procedure de teste', function () {
        cleanup();
        $pdo = smokePdo();
        $pdo->exec(
            'CREATE TABLE ' . SMOKE_TABLE . ' ('
            . 'id INT AUTO_INCREMENT PRIMARY KEY, '
            . 'name VARCHAR(100) NOT NULL, '
            . 'email VARCHAR(150) NOT NULL, '
            . 'password VARCHAR(255) NOT NULL DEFAULT \'\', '
            . 'bio TEXT NULL, '
            . 'total INT NOT NULL DEFAULT 0'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec(
            'CREATE PROCEDURE ' . SMOKE_PROC . '(IN a INT, IN b INT, OUT s INT) SET s = a + b'
        );
    });

    $adaId = 0;
    check(3, 'insert retorna id', function () use (&$adaId) {
        $db = new GalaxyDB(smokeConn());
        $db->table(SMOKE_TABLE);
        $db->name = 'Ada';
        $db->email = 'ada@example.com';
        $adaId = $db->insert();
        assertTrue(is_int($adaId) && $adaId > 0, 'id do insert');
    });

    check(4, 'select/first/count/where', function () use ($adaId) {
        $db = new GalaxyDB(smokeConn());
        assertSame(1, $db->table(SMOKE_TABLE)->count());

        $row = $db->table(SMOKE_TABLE)->where('id', $adaId)->first();
        assertTrue(is_array($row), 'first retorna linha');
        assertSame('Ada', $row['name']);
        assertSame('ada@example.com', $row['email']);

        $all = $db->table(SMOKE_TABLE)->select();
        assertSame(1, count($all));
    });

    check(5, 'update com WHERE altera a linha', function () use ($adaId) {
        $db = new GalaxyDB(smokeConn());
        $db->table(SMOKE_TABLE)->where('id', $adaId);
        $db->name = 'Ada Lovelace';
        assertSame(1, $db->update());

        $row = $db->table(SMOKE_TABLE)->where('id', $adaId)->first();
        assertSame('Ada Lovelace', $row['name']);
    });

    check(6, 'update/delete exigem WHERE; allowFullTable libera', function () {
        $db = new GalaxyDB(smokeConn());
        $db->table(SMOKE_TABLE);
        $db->name = 'X';
        checkThrows(fn() => $db->update(), 'update sem WHERE');

        $db2 = new GalaxyDB(smokeConn());
        checkThrows(fn() => $db2->table(SMOKE_TABLE)->delete(), 'delete sem WHERE');

        $db3 = new GalaxyDB(smokeConn());
        assertTrue($db3->table(SMOKE_TABLE)->allowFullTable()->delete() >= 1, 'full delete');
        assertSame(0, $db3->table(SMOKE_TABLE)->count());
    });

    check(7, 'transactional: commit persiste, rollback desfaz', function () {
        $db = new GalaxyDB(smokeConn());
        $db->transactional(function (GalaxyDB $tx) {
            $tx->table(SMOKE_TABLE);
            $tx->name = 'Grace';
            $tx->email = 'grace@example.com';
            $tx->insert();
        });
        assertSame(1, $db->table(SMOKE_TABLE)->count());

        checkThrows(function () {
            $db = new GalaxyDB(smokeConn());
            $db->transactional(function (GalaxyDB $tx) {
                $tx->table(SMOKE_TABLE);
                $tx->name = 'Fantasma';
                $tx->email = 'fantasma@example.com';
                $tx->insert();
                throw new Exception('rollback proposital');
            });
        }, 'rollback');
        assertSame(1, $db->table(SMOKE_TABLE)->count(), 'rollback desfez o insert');
    });

    $betoId = 0;
    check(8, 'modelo: base64/crypt ida e volta', function () use (&$betoId) {
        $m = new SmokeUser(smokeConn());
        $m->name = 'Beto';
        $m->email = 'beto@example.com';
        $m->password = 'segredo-123';
        $m->bio = 'texto puro da bio';
        $betoId = $m->insert();
        assertTrue($betoId > 0, 'id do insert no modelo');

        $row = $m->where('id', $betoId)->first();
        assertSame('texto puro da bio', $row['bio'], 'bio decodificada na leitura');
    });

    check(9, 'no disco: bio em base64, senha cifrada (GX1.)', function () use ($betoId) {
        $raw = smokePdo()->query(
            'SELECT bio, password FROM ' . SMOKE_TABLE . ' WHERE id = ' . (int) $betoId
        )->fetch(PDO::FETCH_ASSOC);
        assertSame(base64_encode('texto puro da bio'), $raw['bio']);
        assertTrue($raw['password'] !== 'segredo-123', 'senha não está em texto puro');
        assertTrue(str_starts_with((string) $raw['password'], 'GX1.'), 'envelope da senha');
    });

    check(10, 'coluna bloqueada some da leitura; withBlocked mostra', function () use ($betoId) {
        $row = (new SmokeUser(smokeConn()))->where('id', $betoId)->first();
        assertTrue(!array_key_exists('password', $row), 'password oculto');

        $full = (new SmokeUser(smokeConn()))->withBlocked()->where('id', $betoId)->first();
        assertTrue(array_key_exists('password', $full), 'withBlocked expõe');
        assertSame('segredo-123', $full['password'], 'senha descriptografada');
    });

    check(11, "command('total + 1') incrementa no banco", function () use ($betoId) {
        $db = new GalaxyDB(smokeConn());
        $db->table(SMOKE_TABLE)->where('id', $betoId);
        $db->total = $db->command('total + 1');
        assertSame(1, $db->update());

        $row = $db->table(SMOKE_TABLE)->where('id', $betoId)->first();
        assertSame(1, (int) $row['total']);
    });

    check(12, 'paginate pagina de verdade', function () {
        $page = (new GalaxyDB(smokeConn()))->table(SMOKE_TABLE)->paginate(1, 2);
        assertSame(2, $page['total']);
        assertSame(1, count($page['data']));
        assertSame(2, $page['current_page']);
        assertSame(2, $page['last_page']);
    });

    check(13, 'procedure com OUT retorna a soma', function () {
        $sp = new SPExecutor(smokePdo());
        $res = $sp->executeWithOutput(SMOKE_PROC, [20, 22], ['s' => 'int']);
        assertSame(42, (int) $res['outputs']['s']);
    });

    check(14, 'queryLog registra redigido com debug ligado', function () {
        $db = new GalaxyDB(smokeConn());
        $db->setDebug(true);
        $db->table(SMOKE_TABLE)->where('total', 999)->count();
        assertTrue($db->getQueryCount() >= 1, 'log não vazio');
        $last = $db->getLastExecutedQuery();
        assertStringContains((string) ($last['sql'] ?? ''), 'SELECT');
        assertTrue(!in_array(999, $last['bindings'], true), 'valor redigido');
        foreach ($last['bindings'] as $v) {
            assertTrue((bool) preg_match('/^\[.+\]$/', (string) $v), 'só marcadores de tipo');
        }
    });

    echo "\nFUMAÇA OK — 14/14 checagens passaram\n";
} catch (Throwable $e) {
    $failed = true;
    echo '[FALHOU] ' . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    cleanup();
}

exit($failed ? 1 : 0);
