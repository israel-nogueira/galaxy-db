<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\Core\GalaxyDB;
use IsraelNogueira\galaxyDB\Query\RawValue;

test('command() fabrica RawValue e valida a expressão', function () {
    $db = newDb();
    $raw = $db->command('NOW()');
    assertTrue($raw instanceof RawValue);
    assertSame('NOW()', $raw->sql);

    expectThrowable(function () use ($db) {
        $db->command('');
    }, InvalidArgumentException::class);

    expectThrowable(function () use ($db) {
        $db->command('a;b');
    }, InvalidArgumentException::class);

    // Assinatura nova exige a expressão (a antiga nada fazia)
    expectThrowable(function () use ($db) {
        $db->command();
    }, ArgumentCountError::class);
});

test('insert interpola RawValue em vez de ligar', function () {
    $db = newDb();
    $db->table('users');
    $db->name = 'João';
    $db->created_at = $db->command('NOW()');
    $db->prepare_insert('i');

    $prepared = $db->getPreparedQueries()['i'];
    assertStringContains($prepared['sql'], 'NOW()');
    assertStringNotContains($prepared['sql'], ':ins_0_1');
    assertSame([':ins_0_0' => 'João'], $prepared['bindings']);
});

test('update com RawValue gera literal no SET', function () {
    $db = newDb();
    $db->table('counters');
    $db->total = $db->command('total + 1');
    $db->where('id', 1);
    expectThrowable(function () use ($db) {
        $db->update();
    }, Error::class);

    assertStringContains($db->getLastQuery(), '`total` = total + 1');
});

test('insertBatch com RawValue gera literal', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->insertBatch([['name' => 'a', 'created_at' => $db->command('NOW()')]]);
    }, Error::class);

    assertStringContains($db->getLastQuery(), 'NOW()');
});

test('where e orWhere aceitam RawValue sem binding', function () {
    $db = newDb();
    $db->table('users');
    $db->where('created_at', $db->command('NOW()'));
    assertStringContains($db->toSql(), '`created_at` = NOW()');
    assertSame([], $db->getWhereBindings());

    $db = newDb();
    $db->table('users');
    $db->where('id', 1);
    $db->orWhere('updated_at', $db->command('NOW()'));
    assertStringContains($db->toSql(), 'OR `updated_at` = NOW()');
    assertSame([':w_0' => 1], $db->getWhereBindings());
});

test('whereIn e whereBetween misturam raw e ligado', function () {
    $db = newDb();
    $db->table('users');
    $db->whereIn('id', [1, $db->command('MAX(id)')]);
    assertStringContains($db->toSql(), 'IN (:win_0, MAX(id))');

    $db = newDb();
    $db->table('users');
    $db->whereBetween('created_at', $db->command('NOW() - INTERVAL 7 DAY'), '2024-01-01');
    assertStringContains($db->toSql(), 'BETWEEN NOW() - INTERVAL 7 DAY AND :wbt_max_1');
});

test('having estruturado aceita RawValue', function () {
    $db = newDb();
    $db->table('users');
    $db->having('COUNT(*)', $db->command('MAX(total)'), '>');
    assertStringContains($db->toSql(), 'HAVING COUNT(*) > MAX(total)');
});

test('bindings Raw rejeitam RawValue com mensagem clara', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->whereRaw('x = :a', [':a' => $db->command('NOW()')]);
    }, InvalidArgumentException::class, 'RawValue');
});

test('flags mortas foram removidas', function () {
    $rc = new ReflectionClass(GalaxyDB::class);
    assertSame(false, $rc->hasProperty('isCommand'));
    assertSame(false, $rc->hasProperty('prepareCrypt'));
    assertSame(false, $rc->hasProperty('prepareDeCrypt'));
});
