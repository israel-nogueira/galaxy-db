<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\Query\DataTableHandler;

function newHandler(array $request = []): DataTableHandler
{
    return new DataTableHandler(newDb(), $request + ['draw' => 1, 'columns' => []]);
}

test('escapeLike neutraliza %, _ e barra', function () {
    $h = newHandler();
    assertSame('100\\% a\\_b\\\\c', callMethod($h, 'escapeLike', '100% a_b\\c'));
});

test('applyJsonDecode é público e decodifica colunas marcadas', function () {
    $rm = new ReflectionMethod(IsraelNogueira\galaxyDB\Core\GalaxyDB::class, 'applyJsonDecode');
    assertTrue($rm->isPublic());

    $db = newDb();
    $db->table('users');
    $db->colum('meta', true);
    $rows = $db->applyJsonDecode([['meta' => '{"a":1}', 'x' => 'y']]);
    assertSame(['a' => 1], $rows[0]['meta']);
    assertSame('y', $rows[0]['x']);
});

test('condição LIKE usa cláusula ESCAPE', function () {
    $h = newHandler();
    $cond = callMethod($h, 'buildSearchCondition', 'name', "'%x%'");
    assertStringContains($cond, "LIKE '%x%'");
    assertStringContains($cond, 'ESCAPE');
});

test('paginação respeita o teto de registros', function () {
    $h = newHandler(['length' => 99999999, 'start' => 0]);
    assertSame(' LIMIT 0, 5000', callMethod($h, 'buildPagination'));

    // Até o "mostrar tudo" (-1) respeita o teto: resposta ilimitada derruba o servidor.
    $h = newHandler(['length' => -1, 'start' => 0]);
    assertSame(' LIMIT 0, 5000', callMethod($h, 'buildPagination'));

    $h = newHandler(['length' => 10, 'start' => 5]);
    assertSame(' LIMIT 5, 10', callMethod($h, 'buildPagination'));

    $h = newHandler(['length' => 99999999, 'start' => 0]);
    $h->setMaxLength(10);
    assertSame(' LIMIT 0, 10', callMethod($h, 'buildPagination'));
});

test('prepare_dataTable repassa o teto ao handler', function () {
    $db = newDb();
    $db->table('users');
    $db->prepare_dataTable(['name'], ['name'], false, 60, 25);
    $handler = getProp($db, 'dataTableHandler');
    assertSame(25, getProp($handler, 'maxLength'));
    assertTrue($db->isDataTableMode());

    $db = newDb();
    $db->table('users');
    $db->prepare_dataTable(['name']);
    $handler = getProp($db, 'dataTableHandler');
    assertSame(5000, getProp($handler, 'maxLength'));
});

test('colunas pesquisáveis/ordenáveis com identificador inválido são rejeitadas', function () {
    $h = newHandler();
    expectThrowable(function () use ($h) {
        $h->setSearchableColumns(['ok', 'bad`col']);
    }, Exception::class);

    $h = newHandler();
    expectThrowable(function () use ($h) {
        $h->setOrderableColumns(['a;b']);
    }, Exception::class);

    $h = newHandler();
    expectThrowable(function () use ($h) {
        $h->setColumnAliases(['a' => 'x`y']);
    }, Exception::class);
});
