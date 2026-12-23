<?php

declare(strict_types=1);

/** Redação de valores nos logs de debug (GalaxyDB + SPExecutor). */

/**
 * Arquivo temporário para capturar o error_log. Prefere o temp do
 * sistema, com fallback para a pasta da suite (alguns ambientes
 * bloqueiam a criação em TEMP).
 */
function gxTempFile(): string
{
    $tmp = @tempnam(sys_get_temp_dir(), 'gx-');
    if (is_string($tmp) && $tmp !== '') {
        return $tmp;
    }

    return __DIR__ . '/.gx-tmp-' . getmypid() . '-' . uniqid('', true) . '.log';
}

test('queryLog redige valores por padrão', function () {
    $db = newDb();
    $db->setDebug(true);
    callMethod($db, 'logQuery', 'UPDATE users SET pass = :upd_0', [
        ':upd_0' => 'segredo-123',
        ':w0' => 42,
        ':w1' => null,
        ':w2' => true,
        ':w3' => 4.5,
    ]);

    $entry = $db->getLastExecutedQuery();
    assertSame('UPDATE users SET pass = :upd_0', $entry['sql']);
    assertSame(
        [':upd_0' => '[string]', ':w0' => '[int]', ':w1' => '[null]', ':w2' => '[bool]', ':w3' => '[float]'],
        $entry['bindings']
    );
    assertStringNotContains(json_encode($entry), 'segredo-123');
});

test('queryLog preserva chaves e marca array/objeto', function () {
    $db = newDb();
    $db->setDebug(true);
    callMethod($db, 'logQuery', 'SELECT 1', [
        'a' => [1, 2],
        'o' => new stdClass(),
    ]);

    $bindings = $db->getLastExecutedQuery()['bindings'];
    assertSame(['a' => '[array]', 'o' => '[object:stdClass]'], $bindings);
});

test('debugBindings libera e trava valores crus', function () {
    $db = newDb();
    $db->setDebug(true)->debugBindings();
    callMethod($db, 'logQuery', 'SELECT 1', [':w0' => 'visivel']);
    assertSame([':w0' => 'visivel'], $db->getLastExecutedQuery()['bindings']);

    $db->debugBindings(false);
    callMethod($db, 'logQuery', 'SELECT 1', [':w0' => 'visivel']);
    assertSame([':w0' => '[string]'], $db->getLastExecutedQuery()['bindings']);
});

test('sem debug nada é logado', function () {
    $db = newDb();
    callMethod($db, 'logQuery', 'SELECT 1', [':w0' => 'x']);
    assertSame(0, $db->getQueryCount());
});

test('SPExecutor redige params no error_log por padrão', function () {
    $tmp = gxTempFile();
    $prevLog = ini_get('error_log');
    $prevOn = ini_get('log_errors');
    ini_set('log_errors', '1');
    ini_set('error_log', (string) $tmp);

    try {
        callMethod(newSP(), 'logQuery', 'CALL sp_login(?)', ['segredo-456']);
        $out = (string) file_get_contents((string) $tmp);
        assertStringContains($out, 'CALL sp_login(?)');
        assertStringContains($out, '[string]');
        assertStringNotContains($out, 'segredo-456');
    } finally {
        ini_set('error_log', (string) $prevLog);
        ini_set('log_errors', (string) $prevOn);
        @unlink((string) $tmp);
    }
});

test('SPExecutor debugBindings libera params crus', function () {
    $tmp = gxTempFile();
    $prevLog = ini_get('error_log');
    $prevOn = ini_get('log_errors');
    ini_set('log_errors', '1');
    ini_set('error_log', (string) $tmp);

    try {
        $sp = newSP();
        $sp->debugBindings();
        callMethod($sp, 'logQuery', 'CALL sp_login(?)', ['aberto']);
        $out = (string) file_get_contents((string) $tmp);
        assertStringContains($out, 'aberto');
    } finally {
        ini_set('error_log', (string) $prevLog);
        ini_set('log_errors', (string) $prevOn);
        @unlink((string) $tmp);
    }
});
