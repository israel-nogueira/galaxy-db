<?php

declare(strict_types=1);

// --- TABELA ---

test('table aceita nome simples, alias e schema', function () {
    $db = newDb();
    $db->table('users');
    assertStringContains($db->toSql(), 'FROM `users`');

    $db = newDb();
    $db->table('TABELA AS T1');
    assertStringContains($db->toSql(), 'FROM `TABELA` AS T1');

    $db = newDb();
    $db->table('db.users');
    assertStringContains($db->toSql(), 'FROM `db`.`users`');
});

test('table rejeita injeção e subquery implícita', function () {
    foreach (['users; DROP TABLE users', 'users`', '(SELECT 1)', 'users x y'] as $bad) {
        $db = newDb();
        expectThrowable(function () use ($db, $bad) {
            $db->table($bad);
        }, Exception::class, '', );
    }
});

test('tableRaw é a única porta para subquery', function () {
    $db = newDb();
    $db->tableRaw('(SELECT id FROM users) AS u');
    assertStringContains($db->toSql(), 'FROM (SELECT id FROM users) AS u');
});

test('setTable e forTable validam igual ao table', function () {
    $db = newDb();
    expectThrowable(function () use ($db) {
        $db->setTable('users; DROP');
    }, Exception::class);

    $db = newDb();
    expectThrowable(function () use ($db) {
        $db->forTable('(SELECT 1)');
    }, Exception::class);

    $db = newDb();
    $clone = $db->forTable('users');
    assertTrue($clone !== $db);
    assertSame('users', $clone->getTable());
});

// --- COLUNAS DO SELECT ---

test('colum aceita formas simples', function () {
    $db = newDb();
    $db->table('users');
    $db->colum('id');
    $db->colum('T1.*');
    $db->colum(['name', 'email']);
    $db->colum('created_at, updated_at');
    $db->colum('name AS n');
    assertStringContains(
        $db->toSql(),
        'id, T1.*, name, email, created_at, updated_at, name AS n'
    );
});

test('colum rejeita expressão e aponta columRaw', function () {
    foreach (['COUNT(*)', 'a; DROP', '(SELECT 1)', 'a`b', 'a b c'] as $bad) {
        $db = newDb();
        $db->table('users');
        expectThrowable(function () use ($db, $bad) {
            $db->colum($bad);
        }, Exception::class, 'columRaw');
    }
});

test('columRaw passa expressão adiante', function () {
    $db = newDb();
    $db->table('users');
    $db->columRaw('COUNT(*) AS total');
    assertStringContains($db->toSql(), 'COUNT(*) AS total');
});

test('select com string inválida é bloqueado antes da conexão', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->select('id; DROP');
    }, Exception::class);
});

test('select com string válida passa da validação', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->select('id, name');
    }, Error::class);
});

test('selectRaw executa expressão', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->selectRaw('COUNT(*) AS total');
    }, Error::class);
});

test('firstRaw e first com coluna inválida', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->first('id; DROP');
    }, Exception::class);

    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->firstRaw('COUNT(*) AS total');
    }, Error::class);
});

// --- WHERE ---

test('where valida coluna e rejeita curinga', function () {
    $db = newDb();
    $db->table('users');
    $db->where('id', 1);
    $db->where('T1.status', 'a');
    assertStringContains($db->toSql(), '`id` = :w_0');

    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->where('*', 1);
    }, Exception::class);
});

test('where com 1 argumento exige whereRaw', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->where('1 = 1');
    }, Exception::class, 'whereRaw');
});

test('whereRaw aceita expressão com bindings nomeados', function () {
    $db = newDb();
    $db->table('users');
    $db->where('id', 1);
    $db->whereRaw('YEAR(created_at) = :ano', [':ano' => 2024]);
    assertStringContains($db->toSql(), 'YEAR(created_at) = :ano');
    assertSame(2024, $db->getAllBindings()[':ano']);
});

test('whereRaw rejeita nome de binding inválido', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->whereRaw('a = :x', ['x' => 1]);
    }, Exception::class, 'binding');
});

// --- JOIN ---

test('join aceita condição simples e cadeia AND', function () {
    $db = newDb();
    $db->table('T1 AS a');
    $db->join('LEFT', 'TABELA2 AS T2', 'T2.ID = a.FK');
    assertStringContains($db->toSql(), 'LEFT JOIN');

    $db = newDb();
    $db->table('a');
    $db->join('INNER', 'b', 'a.id = b.id AND b.x = a.y');
    assertStringContains($db->toSql(), 'a.id = b.id AND b.x = a.y');
});

test('join rejeita tabela, condição e tipo inválidos', function () {
    $db = newDb();
    $db->table('a');
    expectThrowable(function () use ($db) {
        $db->join('LEFT', 'b; DROP', 'a.id = b.id');
    }, Exception::class);

    $db = newDb();
    $db->table('a');
    expectThrowable(function () use ($db) {
        $db->join('LEFT', 'b', '1 = 1; DROP');
    }, Exception::class);

    $db = newDb();
    $db->table('a');
    expectThrowable(function () use ($db) {
        $db->join('SIDEWAYS', 'b', 'a.id = b.id');
    }, Exception::class);
});

test('joinRaw passa condição complexa adiante', function () {
    $db = newDb();
    $db->table('a');
    $db->joinRaw('LEFT', 'b', 'a.id = b.id OR b.x IS NULL');
    assertStringContains($db->toSql(), 'OR b.x IS NULL');
});

// --- ORDER / GROUP ---

test('orderBy valida e quota alias.coluna', function () {
    $db = newDb();
    $db->table('users');
    $db->orderBy('name', 'ASC');
    $db->orderBy('T1.created_at', 'DESC');
    assertStringContains($db->toSql(), 'ORDER BY `name` ASC, `T1`.`created_at` DESC');
});

test('orderBy rejeita função e aponta orderByRaw', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->orderBy('RAND()');
    }, Exception::class, 'orderByRaw');

    $db = newDb();
    $db->table('users');
    $db->orderByRaw('RAND()');
    assertStringContains($db->toSql(), 'ORDER BY RAND()');
});

test('orderBy rejeita direção inválida', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->orderBy('name', 'SIDEWAYS');
    }, Exception::class);
});

test('groupBy valida e quota alias.coluna', function () {
    $db = newDb();
    $db->table('users');
    $db->groupBy('dep_id');
    $db->groupBy('T1.dep_id');
    assertStringContains($db->toSql(), 'GROUP BY `dep_id`, `T1`.`dep_id`');

    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->groupBy('a; DROP');
    }, Exception::class);
});

// --- HAVING ---

test('having estruturado gera placeholder com binding', function () {
    $db = newDb();
    $db->table('users');
    $db->groupBy('dep_id');
    $db->having('COUNT(*)', 5, '>');
    assertStringContains($db->toSql(), 'HAVING COUNT(*) > :hv_0');
    assertSame(5, $db->getAllBindings()[':hv_0']);
});

test('having rejeita função fora da allowlist', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->having('SLEEP(1)', 1);
    }, Exception::class);
});

test('having com 1 argumento exige havingRaw', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->having('COUNT(*) > 5');
    }, Exception::class, 'havingRaw');

    $db->havingRaw('COUNT(*) > 5');
    assertStringContains($db->toSql(), 'HAVING COUNT(*) > 5');
});

test('prepare_select inclui HAVING e seus bindings', function () {
    $db = newDb();
    $db->table('users');
    $db->groupBy('dep_id');
    $db->having('COUNT(*)', 5, '>');
    $db->prepare_select('h');
    $queries = $db->getPreparedQueries();
    assertStringContains($queries['h']['sql'], 'HAVING COUNT(*) > :hv_0');
    assertSame(5, $queries['h']['bindings'][':hv_0']);
});

test('getAllBindings une where, having e select', function () {
    $db = newDb();
    $db->table('users');
    $db->where('status', 'a');
    $db->having('COUNT(*)', 5, '>');
    $all = $db->getAllBindings();
    assertSame('a', $all[':w_0']);
    assertSame(5, $all[':hv_0']);
});
