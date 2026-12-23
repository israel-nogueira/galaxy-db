<?php

declare(strict_types=1);

// blockColumns()/allowColumns() em runtime valem para insert/update
// (fonte única com as props do model).
test('blockColumns em runtime bloqueia insert', function () {
    $db = newDb();
    $db->table('users');
    $db->blockColumns(['role']);
    $db->role = 'admin';
    expectThrowable(function () use ($db) {
        $db->prepare_insert('i');
    }, Exception::class, 'bloqueadas');
});

test('allowColumns em runtime restringe insert', function () {
    $db = newDb();
    $db->table('users');
    $db->allowColumns(['name']);
    $db->name = 'a';
    $db->email = 'b';
    expectThrowable(function () use ($db) {
        $db->prepare_insert('i');
    }, Exception::class, 'não permitidas');
});

// Leitura oculta colunas bloqueadas (case-insensitive), salvo withBlocked().
test('leitura oculta bloqueadas; withBlocked revela', function () {
    $db = newDb();
    setProp($db, 'columnsBlock', ['Password']);

    $rows = $db->applyColumnTransforms([['id' => 1, 'password' => 'hash', 'name' => 'a']]);
    assertSame(['id' => 1, 'name' => 'a'], $rows[0]);

    $db->withBlocked();
    $rows = $db->applyColumnTransforms([['id' => 1, 'password' => 'hash']]);
    assertSame(['id' => 1, 'password' => 'hash'], $rows[0]);

    callMethod($db, 'resetBuilder');
    assertSame(false, getProp($db, 'withBlocked'));
});

test('strict oculta sensíveis na leitura sem travar a escrita', function () {
    $db = newDb();
    setProp($db, 'securityLevel', 'strict');

    $rows = $db->applyColumnTransforms([['id' => 1, 'cpf' => '123', 'name' => 'a']]);
    assertSame(['id' => 1, 'name' => 'a'], $rows[0]);

    $db = newDb();
    $rows = $db->applyColumnTransforms([['id' => 1, 'cpf' => '123']]);
    assertSame(['id' => 1, 'cpf' => '123'], $rows[0]);
});

test('strict não veta coluna sensível no validateData', function () {
    $db = newDb();
    $db->table('users');
    setProp($db, 'securityLevel', 'strict');
    assertSame(['password' => 'x'], $db->validateData(['password' => 'x'], true));
});

test('allowlist não filtra leitura (só escrita)', function () {
    $db = newDb();
    setProp($db, 'columnsEnab', ['name']);
    $rows = $db->applyColumnTransforms([['id' => 1, 'name' => 'a']]);
    assertSame(['id' => 1, 'name' => 'a'], $rows[0]);
});

test('functionsBlocked explícita veta; strict veta sensíveis', function () {
    $db = newDb();
    setProp($db, 'mysqlFnBlockClass', ['SLEEP']);
    expectThrowable(function () use ($db) {
        $db->functionVerifyString('SLEEP(1)');
    }, Exception::class, 'bloqueada');

    $db = newDb();
    setProp($db, 'securityLevel', 'strict');
    expectThrowable(function () use ($db) {
        $db->functionVerifyString('SLEEP(1)');
    }, Exception::class);

    $db = newDb();
    assertSame('SLEEP(1)', $db->functionVerifyString('SLEEP(1)'));
});
