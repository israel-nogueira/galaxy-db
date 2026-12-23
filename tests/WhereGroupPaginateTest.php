<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\Core\GalaxyDB;

// Subclasse só para expor o snapshot interno do builder.
class SnapshotDb extends GalaxyDB
{
    public static function make(): self
    {
        return (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
    }

    public function snap(): array
    {
        return $this->snapshotBuilder();
    }

    public function restore(array $snap): self
    {
        return $this->restoreBuilder($snap);
    }

    public function wipe(): self
    {
        return $this->resetBuilder();
    }
}

test('whereGroup não colide placeholders com o where externo', function () {
    $db = newDb();
    $db->table('users');
    $db->where('a', 1);
    $db->whereGroup(function ($q) {
        $q->where('b', 2);
        $q->orWhere('c', 3);
    });

    $bindings = $db->getWhereBindings();
    $values = array_values($bindings);
    sort($values);
    assertSame([1, 2, 3], $values);

    // Todo placeholder do SQL precisa existir nos bindings.
    preg_match_all('/:\w+/', $db->toSql(), $m);
    foreach ($m[0] as $ph) {
        assertTrue(isset($bindings[$ph]), "placeholder {$ph} sem binding");
    }
});

test('whereGroup aninhado preserva todos os valores', function () {
    $db = newDb();
    $db->table('users');
    $db->where('a', 1);
    $db->whereGroup(function ($q) {
        $q->where('b', 2);
        $q->whereGroup(function ($q2) {
            $q2->where('c', 3);
            $q2->orWhere('d', 4);
        });
    });

    $values = array_values($db->getWhereBindings());
    sort($values);
    assertSame([1, 2, 3, 4], $values);
});

test('snapshot e restore preservam o builder inteiro', function () {
    $db = SnapshotDb::make();
    $db->table('users');
    $db->colum('id');
    $db->where('status', 'active');
    $db->whereGroup(function ($q) {
        $q->where('a', 1);
    });
    $db->join('LEFT', 'deps AS d', 'd.id = users.dep');
    $db->groupBy('dep');
    $db->having('COUNT(*)', 2, '>');
    $db->orderBy('name');
    $db->limit(10, 5);

    $beforeSql = $db->toSql();
    $beforeBindings = $db->getAllBindings();
    $snap = $db->snap();
    $db->wipe();

    assertTrue($db->toSql() !== $beforeSql);

    $db->restore($snap);
    assertSame($beforeSql, $db->toSql());
    assertSame($beforeBindings, $db->getAllBindings());
});

test('paginate e chunk alcançam a camada de conexão', function () {
    // Sem PDO, count()/select() estouram Error: prova que o fluxo chega lá.
    $db = newDb();
    $db->table('users');
    $db->where('status', 'active');
    expectThrowable(function () use ($db) {
        $db->paginate(10, 1);
    }, Error::class);

    $db = newDb();
    $db->table('users');
    $db->where('status', 'active');
    expectThrowable(function () use ($db) {
        $db->chunk(10, function () {});
    }, Error::class);
});
