<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\StoredProcedures\SPExecutor;

test('validateName aceita nome simples e com schema', function () {
    assertSame('minha_proc', SPExecutor::validateName('minha_proc'));
    assertSame('db.minha_proc', SPExecutor::validateName('db.minha_proc'));
});

test('validateName rejeita em vez de mutilar', function () {
    foreach (['bad;name', 'a`b', '', 'db.proc.x'] as $bad) {
        expectThrowable(function () use ($bad) {
            SPExecutor::validateName($bad);
        }, Exception::class, 'inválido');
    }
});

test('execute valida o nome antes de tocar na conexão', function () {
    $sp = newSP();
    expectThrowable(function () use ($sp) {
        $sp->execute('bad;name');
    }, Exception::class, 'inválido');

    // Nome válido passa da validação e só para na conexão ausente.
    expectThrowable(function () use ($sp) {
        $sp->execute('valid_name');
    }, Error::class);
});

test('atalho sp_ valida o nome antes de construir o executor', function () {
    $db = newDb();
    $call = 'sp_bad!name';
    expectThrowable(function () use ($db, $call) {
        $db->$call();
    }, Exception::class, 'inválido');

    $db = newDb();
    $call = 'sp_valid';
    expectThrowable(function () use ($db, $call) {
        $db->$call();
    }, TypeError::class);
});

test('currentSchema usa env só como fallback (driver desconhecido)', function () {
    $old = getenv('DB_DATABASE');
    putenv('DB_DATABASE=banco_env');

    try {
        $sp = newSP();
        setProp($sp, 'driver', 'sqlite'); // sem consulta conhecida: não toca na conexão
        assertSame('banco_env', callMethod($sp, 'currentSchema'));
    } finally {
        if ($old === false) {
            putenv('DB_DATABASE');
        } else {
            putenv('DB_DATABASE=' . $old);
        }
    }
});

test('currentSchema mysql pergunta à conexão, não ao ambiente', function () {
    $old = getenv('DB_DATABASE');
    putenv('DB_DATABASE=banco_env');

    try {
        $sp = newSP();
        setProp($sp, 'driver', 'mysql');
        // Sem conexão real, tem que falhar AO CONSULTAR o PDO (Error),
        // nunca retornar silenciosamente o valor do ambiente.
        expectThrowable(function () use ($sp) {
            callMethod($sp, 'currentSchema');
        }, Error::class);
    } finally {
        if ($old === false) {
            putenv('DB_DATABASE');
        } else {
            putenv('DB_DATABASE=' . $old);
        }
    }
});
