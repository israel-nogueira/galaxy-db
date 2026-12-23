<?php

declare(strict_types=1);

// UPDATE/DELETE sem WHERE varrem a tabela: o modo simples exige WHERE,
// igual ao modo prepare_* já exigia.
test('update sem WHERE é bloqueado', function () {
    $db = newDb();
    $db->table('users');
    $db->nome = 'x';
    expectThrowable(function () use ($db) {
        $db->update();
    }, Exception::class, 'sem WHERE');
});

test('delete sem WHERE é bloqueado', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->delete();
    }, Exception::class, 'sem WHERE');
});

test('update com WHERE passa do guard', function () {
    $db = newDb();
    $db->table('users');
    $db->nome = 'x';
    $db->where('id', 1);
    // Sem conexão, estoura Error no prepare: prova que passou do guard.
    expectThrowable(function () use ($db) {
        $db->update();
    }, Error::class);
});

test('delete com WHERE passa do guard', function () {
    $db = newDb();
    $db->table('users');
    $db->where('id', 1);
    expectThrowable(function () use ($db) {
        $db->delete();
    }, Error::class);
});

test('allowFullTable libera update sem WHERE uma única vez', function () {
    $db = newDb();
    $db->table('users');
    $db->nome = 'x';
    $db->allowFullTable();
    expectThrowable(function () use ($db) {
        $db->update();
    }, Error::class);

    // Flag é one-shot: segunda chamada sem WHERE bloqueia de novo.
    expectThrowable(function () use ($db) {
        $db->update();
    }, Exception::class, 'sem WHERE');
});

test('allowFullTable libera delete sem WHERE', function () {
    $db = newDb();
    $db->table('users');
    $db->allowFullTable();
    expectThrowable(function () use ($db) {
        $db->delete();
    }, Error::class);
});

test('allowFullTable libera prepare_update e prepare_delete', function () {
    $db = newDb();
    $db->table('users');
    $db->nome = 'x';
    $db->allowFullTable();
    $db->prepare_update();
    assertSame(1, $db->getPreparedCount());

    $db2 = newDb();
    $db2->table('users');
    $db2->allowFullTable();
    $db2->prepare_delete();
    assertSame(1, $db2->getPreparedCount());
});
