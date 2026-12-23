<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\Core\GalaxyDB;

function withCleanEnv(callable $fn): mixed
{
    $keys = ['DB_TYPE', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_CHAR', 'DB_FLOW', 'DB_FKEY'];
    $old = [];
    foreach ($keys as $k) {
        $old[$k] = getenv($k);
        putenv($k);
    }
    try {
        return $fn();
    } finally {
        foreach ($old as $k => $v) {
            if ($v !== false) {
                putenv($k . '=' . $v);
            }
        }
    }
}

test('driver desconhecido é rejeitado', function () {
    withCleanEnv(function () {
        expectThrowable(function () {
            GalaxyDB::connect(['DB_TYPE' => 'nope']);
        }, Exception::class, 'Driver não suportado');
    });
});

test('config ausente gera erro claro (não TypeError)', function () {
    withCleanEnv(function () {
        expectThrowable(function () {
            GalaxyDB::connect([]);
        }, Exception::class, 'DB_TYPE');
    });
});

test('partes do DSN com metacaractere são rejeitadas', function () {
    withCleanEnv(function () {
        expectThrowable(function () {
            GalaxyDB::connect([
                'DB_TYPE' => 'mysql',
                'DB_HOST' => 'bad;host',
                'DB_DATABASE' => 'd',
                'DB_USERNAME' => 'u',
                'DB_PASSWORD' => '',
            ]);
        }, Exception::class, 'HOST');

        expectThrowable(function () {
            GalaxyDB::connect([
                'DB_TYPE' => 'mysql',
                'DB_HOST' => 'localhost',
                'DB_DATABASE' => 'meu banco',
                'DB_USERNAME' => 'u',
                'DB_PASSWORD' => '',
            ]);
        }, Exception::class, 'DATABASE');
    });
});

test('sqlite rejeita path com .. e aceita path válido', function () {
    withCleanEnv(function () {
        expectThrowable(function () {
            GalaxyDB::connect(['DB_TYPE' => 'sqlite', 'DB_DATABASE' => '../x.sqlite']);
        }, Exception::class, 'DB_DATABASE');

        // Path válido passa da validação e só para na conexão: sem o
        // driver falha com "could not find driver"; com o driver, falha
        // porque o diretório não existe. Ambos viram "Erro de conexão".
        $e = expectThrowable(function () {
            GalaxyDB::connect(['DB_TYPE' => 'sqlite', 'DB_DATABASE' => '/gx_dir_inexistente_xyz/banco.sqlite']);
        }, Exception::class, 'Erro de conexão');
        assertTrue($e->getPrevious() instanceof PDOException);
    });
});

test('falha de conexão preserva a causa original', function () {
    withCleanEnv(function () {
        $e = expectThrowable(function () {
            GalaxyDB::connect([
                'DB_TYPE' => 'mysql',
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '1', // porta fechada: recusa imediata
                'DB_DATABASE' => 'x',
                'DB_USERNAME' => 'u',
                'DB_PASSWORD' => 'p',
            ]);
        }, Exception::class, 'Erro de conexão');
        assertTrue($e->getPrevious() instanceof PDOException);
    });
});

test('DSN do PostgreSQL não embute a senha', function () {
    $rm = new ReflectionMethod(GalaxyDB::class, 'buildPostgresDsn');
    $dsn = $rm->invoke(null, 'localhost', '5432', 'banco');
    assertStringContains($dsn, 'host=localhost');
    assertStringContains($dsn, 'port=5432');
    assertStringContains($dsn, 'dbname=banco');
    assertStringNotContains($dsn, 'password');
});

test('getDriver prefere o driver da instância', function () {
    $db = newDb();
    setProp($db, 'driverName', 'pgsql');
    assertSame('pgsql', $db->getDriver());
    assertTrue($db->isPostgreSQL());
});
