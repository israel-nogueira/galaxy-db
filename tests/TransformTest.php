<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\Core\GalaxyDB;
use IsraelNogueira\galaxyDB\Security\Encryption;

const GX_CRYPT_KEY = '0123456789abcdef0123456789abcdef'; // 32 bytes

function withCryptKey(callable $fn): mixed
{
    $old = getenv('GALAXY_CRYPT_KEY');
    putenv('GALAXY_CRYPT_KEY=' . GX_CRYPT_KEY);
    try {
        return $fn();
    } finally {
        if ($old === false) {
            putenv('GALAXY_CRYPT_KEY');
        } else {
            putenv('GALAXY_CRYPT_KEY=' . $old);
        }
    }
}

/** Simula model com listas (como extended() as deixaria). */
function newTransformDb(): GalaxyDB
{
    $db = newDb();
    $db->table('users');
    setProp($db, 'base64Cols', ['token']);
    setProp($db, 'cryptCols', ['cpf']);
    return $db;
}

class TransformDb extends GalaxyDB
{
    public static function make(): self
    {
        return (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
    }

    public function snap(): array
    {
        return $this->snapshotBuilder();
    }

    public function restore(array $snap): self
    {
        return $this->restoreBuilder($snap);
    }

    public function wipe(): self
    {
        return $this->resetBuilder();
    }
}

class BothListsModel extends GalaxyDB
{
    protected array $base64Columns = ['c'];
    protected array $encryptedColumns = ['c'];
}

class BlockedTransformModel extends GalaxyDB
{
    protected array $columnsBlocked = ['c'];
    protected array $encryptedColumns = ['c'];
}

test('prepare_insert codifica colunas listadas', function () {
    withCryptKey(function () {
        $db = newTransformDb();
        $db->nome = 'João';
        $db->token = 'abc';
        $db->cpf = '123';
        $db->prepare_insert('i');

        $bindings = array_values($db->getPreparedQueries()['i']['bindings']);
        assertSame('João', $bindings[0]);
        assertSame('YWJj', $bindings[1]);
        assertStringContains($bindings[2], 'GX1.');

        $enc = new Encryption(GX_CRYPT_KEY, null, 'GCM');
        assertSame('123', $enc->decrypt($bindings[2]));
    });
});

test('prepare_update codifica SET e WHERE de lista', function () {
    withCryptKey(function () {
        $db = newTransformDb();
        $db->token = 'abc';
        $db->where('id', 1);
        $db->prepare_update('u');

        $bindings = $db->getPreparedQueries()['u']['bindings'];
        assertSame('YWJj', $bindings[':upd_0_0']);
        assertSame(1, $bindings[':w_0']);
    });
});

test('where em coluna base64 tem valor codificado', function () {
    $db = newTransformDb();
    $db->where('token', 'abc');
    $db->prepare_select('s');

    $bindings = $db->getPreparedQueries()['s']['bindings'];
    assertSame('YWJj', $bindings[':w_0']);
});

test('where com valor em coluna crypt é impossível (lança)', function () {
    foreach (['where', 'orWhere', 'whereLike', 'whereIn'] as $method) {
        $db = newTransformDb();
        expectThrowable(function () use ($db, $method) {
            if ($method === 'whereIn') {
                $db->whereIn('cpf', ['123']);
            } elseif ($method === 'whereLike') {
                $db->whereLike('cpf', '%1%');
            } else {
                $db->$method('cpf', '123');
            }
            $db->prepare_select('s');
        }, Exception::class, 'criptografada');
    }

    // whereNull não compara valor: passa
    $db = newTransformDb();
    $db->whereNull('cpf');
    $db->prepare_select('s');
    assertSame(1, $db->getPreparedCount());
});

test('whereLike em coluna base64 também lança', function () {
    $db = newTransformDb();
    $db->whereLike('token', '%a%');
    expectThrowable(function () use ($db) {
        $db->prepare_select('s');
    }, Exception::class, 'LIKE');
});

test('having estruturado segue a mesma regra', function () {
    $db = newTransformDb();
    $db->having('token', 'abc');
    $db->prepare_select('s');
    $bindings = $db->getPreparedQueries()['s']['bindings'];
    assertSame('YWJj', $bindings[':hv_0']);

    $db = newTransformDb();
    $db->having('cpf', '123');
    expectThrowable(function () use ($db) {
        $db->prepare_select('s');
    }, Exception::class, 'criptografada');
});

test('leitura decodifica colunas listadas', function () {
    withCryptKey(function () {
        $enc = new Encryption(GX_CRYPT_KEY, null, 'GCM');
        $db = newTransformDb();

        $rows = $db->applyColumnTransforms([[
            'nome' => 'João',
            'token' => 'YWJj',
            'cpf' => $enc->encrypt('123'),
            'idade' => 30,
        ]]);

        assertSame('João', $rows[0]['nome']);
        assertSame('abc', $rows[0]['token']);
        assertSame('123', $rows[0]['cpf']);
        assertSame(30, $rows[0]['idade']);
    });
});

test('leitura base64 inválida mantém original; cripto adulterada estoura', function () {
    withCryptKey(function () {
        $db = newTransformDb();

        $rows = $db->applyColumnTransforms([['token' => 'não-base64!!!']]);
        assertSame('não-base64!!!', $rows[0]['token']);

        $enc = new Encryption(GX_CRYPT_KEY, null, 'GCM');
        $ct = $enc->encrypt('123');
        $ct[10] = $ct[10] === 'A' ? 'B' : 'A';
        expectThrowable(function () use ($db, $ct) {
            $db->applyColumnTransforms([['cpf' => $ct]]);
        }, RuntimeException::class);
    });
});

test('fluente base64 codifica todas as strings da escrita', function () {
    $db = newDb();
    $db->table('users');
    $db->nome = 'João';
    $db->idade = 30;
    $db->base64();
    $db->prepare_insert('i');

    $bindings = array_values($db->getPreparedQueries()['i']['bindings']);
    assertSame(base64_encode('João'), $bindings[0]);
    assertSame(30, $bindings[1]);
});

test('fluente crypt codifica escrita e veta where com valor', function () {
    withCryptKey(function () {
        $db = newDb();
        $db->table('users');
        $db->nome = 'João';
        $db->isCrypt();
        $db->prepare_insert('i');

        $bindings = array_values($db->getPreparedQueries()['i']['bindings']);
        assertStringContains($bindings[0], 'GX1.');

        $db = newDb();
        $db->table('users');
        $db->isCrypt();
        $db->where('nome', 'João');
        expectThrowable(function () use ($db) {
            $db->prepare_select('s');
        }, Exception::class, 'criptografada');

        // whereNull passa mesmo com fluente
        $db = newDb();
        $db->table('users');
        $db->isCrypt();
        $db->whereNull('nome');
        $db->prepare_select('s');
        assertSame(1, $db->getPreparedCount());
    });
});

test('fluente crypt na leitura exige tudo criptografado', function () {
    withCryptKey(function () {
        $enc = new Encryption(GX_CRYPT_KEY, null, 'GCM');

        $db = newDb();
        $db->isCrypt();
        $rows = $db->applyColumnTransforms([['a' => $enc->encrypt('x')]]);
        assertSame('x', $rows[0]['a']);

        $db = newDb();
        $db->isCrypt();
        expectThrowable(function () use ($db) {
            $db->applyColumnTransforms([['a' => 'claro']]);
        }, RuntimeException::class);
    });
});

test('as duas flags fluentes juntas são rejeitadas', function () {
    $db = newDb();
    $db->table('users');
    $db->nome = 'x';
    $db->base64()->isCrypt();
    expectThrowable(function () use ($db) {
        $db->prepare_insert('i');
    }, Exception::class, 'ambos');
});

test('mesma coluna nas duas listas estoura na construção', function () {
    expectThrowable(function () {
        new BothListsModel();
    }, RuntimeException::class, 'ao mesmo tempo');
});

test('coluna bloqueada com crypt estoura na construção', function () {
    expectThrowable(function () {
        new BlockedTransformModel();
    }, RuntimeException::class, 'bloqueadas e com base64/crypt');
});

test('whereGroup preserva transform da coluna', function () {
    $db = newTransformDb();
    $db->where('id', 1);
    $db->whereGroup(function ($q) {
        $q->where('token', 'abc');
    });
    $db->prepare_select('s');

    $bindings = $db->getPreparedQueries()['s']['bindings'];
    assertTrue(in_array('YWJj', array_values($bindings), true));
});

test('snapshot preserva mapa de transform', function () {
    $db = TransformDb::make();
    setProp($db, 'initialized', true);
    $db->table('users');
    setProp($db, 'base64Cols', ['token']);
    $db->where('token', 'abc');

    $snap = $db->snap();
    $db->wipe();
    $db->restore($snap);
    $db->prepare_select('s');

    $bindings = $db->getPreparedQueries()['s']['bindings'];
    assertSame('YWJj', reset($bindings));
});

test('prepare não consome a flag (batch), reset consome', function () {
    $db = newDb();
    $db->table('users');
    $db->base64();
    $db->nome = 'a';
    $db->prepare_insert('1');
    $db->nome = 'b';
    $db->prepare_insert('2');

    $queries = $db->getPreparedQueries();
    assertSame(base64_encode('a'), array_values($queries['1']['bindings'])[0]);
    assertSame(base64_encode('b'), array_values($queries['2']['bindings'])[0]);

    callMethod($db, 'resetBuilder');
    assertSame(false, getProp($db, 'isEscape'));
});
