<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\Core\GalaxyDB;

// Subclasse só para expor a escrita no cache de resultados.
class CacheDb extends GalaxyDB
{
    public static function make(): self
    {
        return (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
    }

    public function put(string $key, mixed $data): void
    {
        $this->putResultCache($key, $data);
    }
}

test('clearCache limpa os dois caches (select e result)', function () {
    $db = newDb();
    setProp($db, 'selectCache', ['a' => ['data' => [1], 'time' => time()]]);
    setProp($db, 'resultCache', ['b' => ['data' => [2], 'time' => time()]]);

    $db->clearCache();

    assertSame([], getProp($db, 'selectCache'));
    assertSame([], getProp($db, 'resultCache'));
});

test('cache de resultados respeita o teto máximo', function () {
    $db = CacheDb::make();
    $max = GalaxyDB::MAX_RESULT_CACHE;
    assertTrue($max > 10);

    for ($i = 0; $i < $max + 50; $i++) {
        $db->put('k' . $i, [$i]);
    }

    assertTrue(count(getProp($db, 'resultCache')) <= $max);
});
