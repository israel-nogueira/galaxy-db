<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\Core\GalaxyDB;

// transaction() é a API do batch (registra callback de erro), documentada
// nos exemplos. Ela não pode ser sombreada pela versão com closure.
test('transaction pertence ao batch e retorna self', function () {
    $rm = new ReflectionMethod(GalaxyDB::class, 'transaction');
    assertStringContains($rm->getFileName(), 'QueryBatch.php');
    assertSame(['errorCallback'], array_map(
        fn ($p) => $p->getName(),
        $rm->getParameters()
    ));

    $db = newDb();
    $result = $db->transaction(function ($e) {});
    assertTrue($result === $db);
});

// A versão com closure vive em transactional() e abre/committa de verdade.
test('transactional existe com assinatura de closure', function () {
    $rm = new ReflectionMethod(GalaxyDB::class, 'transactional');
    assertStringContains($rm->getFileName(), 'GalaxyDB.php');
    $params = $rm->getParameters();
    assertSame('callback', $params[0]->getName());
    assertSame('errorCallback', $params[1]->getName());
    assertTrue($params[1]->isDefaultValueAvailable());
});

test('transactional sem conexão falha ao abrir transação (prova que executa)', function () {
    $db = newDb();
    // Sem conexão, beginTransaction() estoura Error: prova que o método
    // executa a lógica transacional (e não só registra callback).
    expectThrowable(function () use ($db) {
        $db->transactional(function ($db) {});
    }, Error::class);
});

test('execQuery sem prepared lança exceção clara', function () {
    $db = newDb();
    expectThrowable(function () use ($db) {
        $db->execQuery();
    }, Exception::class, 'Nenhuma query preparada');
});

test('fluxo batch chega até a conexão', function () {
    $db = newDb();
    $db->table('users');
    $db->nome = 'João';
    $db->prepare_insert();
    $db->transaction(function ($e) {});
    assertSame(1, $db->getPreparedCount());
    // Sem PDO, prepare() estoura Error: prova que a fila montou certo.
    expectThrowable(function () use ($db) {
        $db->execQuery();
    }, Error::class);
});

test('prepare_update e prepare_delete exigem WHERE', function () {
    $db = newDb();
    $db->table('users');
    $db->nome = 'x';
    expectThrowable(function () use ($db) {
        $db->prepare_update();
    }, Exception::class, 'sem WHERE');

    $db2 = newDb();
    $db2->table('users');
    expectThrowable(function () use ($db2) {
        $db2->prepare_delete();
    }, Exception::class, 'sem WHERE');
});

test('insertBatch respeita setMaxBatchSize', function () {
    $rows = [];
    for ($i = 0; $i < 1001; $i++) {
        $rows[] = ['nome' => 'u' . $i];
    }

    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db, $rows) {
        $db->insertBatch($rows);
    }, Exception::class, 'limite');

    $db = newDb();
    $db->table('users');
    $db->setMaxBatchSize(2000);
    expectThrowable(function () use ($db, $rows) {
        $db->insertBatch($rows);
    }, Error::class);
});

test('prepare_raw classifica o tipo pela primeira palavra', function () {
    $db = newDb();
    $db->prepare_raw('SELECT 1', [], 's');
    $db->prepare_raw('UPDATE t SET a = 1', [], 'u');
    $queries = $db->getPreparedQueries();
    assertSame('select', $queries['s']['type']);
    assertSame('update', $queries['u']['type']);
});
