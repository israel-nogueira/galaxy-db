<?php

declare(strict_types=1);

// Valores ligados por placeholder já são seguros: validateData valida
// só o NOME da coluna e nunca altera o valor.
test('validateData preserva valores intactos (strict e normal)', function () {
    $input = [
        'name' => "O'Brien",
        'bio' => '100% @home "ok"',
        'nick' => 'a;b',
    ];

    $db = newDb();
    $db->table('users');
    assertSame($input, $db->validateData($input, true));
    assertSame($input, $db->validateData($input, false));
});

test('validateData rejeita nome de coluna inválido', function () {
    $db = newDb();
    $db->table('users');
    expectThrowable(function () use ($db) {
        $db->validateData(['bad;col' => 'x'], true);
    }, Exception::class);

    // Fora do strict, pula a coluna em vez de estourar.
    $out = $db->validateData(['ok' => '1', 'bad;col' => 'x'], false);
    assertSame(['ok' => '1'], $out);
});

test('validateData respeita colunas bloqueadas do model', function () {
    $db = newDb();
    $db->table('users');
    setProp($db, 'columnsBlock', ['password']);

    expectThrowable(function () use ($db) {
        $db->validateData(['password' => 'x'], true);
    }, Exception::class, 'bloqueada');
});

test('preventMySQLInject segue existindo (BC legado)', function () {
    $db = newDb();
    assertTrue(is_string($db->preventMySQLInject('a;b')));
});

// Mesmo no nível strict, valor ligado não pode ser alterado nem vetado:
// placeholder já neutraliza qualquer conteúdo.
test('nível strict não altera nem veta valores', function () {
    $input = ['msg' => 'say "hi" 100%'];

    $db = newDb();
    $db->table('users');
    setProp($db, 'securityLevel', 'strict');
    assertSame($input, $db->validateData($input, true));
    assertSame($input, $db->validateData($input, false));
});
