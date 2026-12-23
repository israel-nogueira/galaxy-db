<?php

declare(strict_types=1);

/**
 * Harness mínimo de testes do GalaxyDB (sem dependências externas).
 *
 * Uso: php tests/run.php
 *
 * Como o ambiente pode não ter um servidor de banco, os testes usam:
 *  - instâncias sem construtor (sem conexão) para validar SQL gerado,
 *    guards e registros de batch;
 *  - unidades puras (Encryption, Validator, ColumnGuard);
 *  - reflexão para inspecionar estado interno quando não há API pública.
 */

error_reporting(E_ALL);

use IsraelNogueira\galaxyDB\Core\GalaxyDB;
use IsraelNogueira\galaxyDB\StoredProcedures\SPExecutor;

require __DIR__ . '/../src/Core/DatabaseInterface.php';
require __DIR__ . '/../src/Security/Encryption.php';
require __DIR__ . '/../src/Security/Validator.php';
require __DIR__ . '/../src/Security/ColumnGuard.php';
require __DIR__ . '/../src/Security/Security.php';
require __DIR__ . '/../src/Core/Connection.php';
require __DIR__ . '/../src/Schema/Inspector.php';
require __DIR__ . '/../src/Backup/Dump.php';
require __DIR__ . '/../src/Schema/GeneralBase.php';
require __DIR__ . '/../src/Query/RawValue.php';
require __DIR__ . '/../src/Query/QueryBuilder.php';
require __DIR__ . '/../src/Query/Actions.php';
require __DIR__ . '/../src/Query/QueryBatch.php';
require __DIR__ . '/../src/Query/DataTableHandler.php';
require __DIR__ . '/../src/Query/DataTableTrait.php';
require __DIR__ . '/../src/Audit/Log.php';
require __DIR__ . '/../src/StoredProcedures/SPExecutor.php';
require __DIR__ . '/../src/Core/GalaxyDB.php';

$GLOBALS['__gx_tests'] = [];
$GLOBALS['__gx_failures'] = 0;
$GLOBALS['__gx_count'] = 0;

function test(string $name, callable $fn): void
{
    $GLOBALS['__gx_count']++;
    try {
        $fn();
        echo "  PASS {$name}\n";
    } catch (Throwable $e) {
        $GLOBALS['__gx_failures']++;
        echo "  FAIL {$name}\n";
        echo '       ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

function assertTrue(mixed $value, string $message = ''): void
{
    if ($value !== true) {
        throw new Exception('assertTrue falhou. ' . $message . ' Valor: ' . var_export($value, true));
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new Exception(
            'assertSame falhou. ' . $message
            . ' Esperado: ' . var_export($expected, true)
            . ' Recebido: ' . var_export($actual, true)
        );
    }
}

function assertStringContains(string $haystack, string $needle, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new Exception(
            'assertStringContains falhou. ' . $message
            . ' Agulha: ' . var_export($needle, true)
            . ' Palheiro: ' . var_export(substr($haystack, 0, 500), true)
        );
    }
}

function assertStringNotContains(string $haystack, string $needle, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        throw new Exception(
            'assertStringNotContains falhou. ' . $message
            . ' Não deveria conter: ' . var_export($needle, true)
            . ' Palheiro: ' . var_export(substr($haystack, 0, 500), true)
        );
    }
}

/**
 * Executa $fn esperando um throwable. Retorna o throwable capturado.
 */
function expectThrowable(callable $fn, string $class = Throwable::class, string $messageContains = ''): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if (!($e instanceof $class)) {
            throw new Exception(
                'Exceção de tipo errado. Esperado: ' . $class
                . ' Recebido: ' . get_class($e) . ': ' . $e->getMessage()
            );
        }
        if ($messageContains !== '' && !str_contains($e->getMessage(), $messageContains)) {
            throw new Exception(
                'Mensagem não contém "' . $messageContains . '". Recebido: ' . $e->getMessage()
            );
        }
        return $e;
    }

    throw new Exception('Nenhuma exceção lançada. Esperado: ' . $class);
}

/**
 * Cria GalaxyDB sem conectar (construtor pulado via reflexão).
 * Marca initialized=true para reproduzir o estado pós-construção real,
 * onde __set() roteia para o builder em vez de criar propriedade dinâmica.
 */
function newDb(): GalaxyDB
{
    $db = (new ReflectionClass(GalaxyDB::class))->newInstanceWithoutConstructor();
    classProp($db, 'initialized')->setValue($db, true);

    return $db;
}

/** Cria SPExecutor sem conexão (construtor pulado via reflexão). */
function newSP(): SPExecutor
{
    return (new ReflectionClass(SPExecutor::class))->newInstanceWithoutConstructor();
}

function classProp(object $object, string $name): ReflectionProperty
{
    $rc = new ReflectionClass($object);
    while (!$rc->hasProperty($name)) {
        $rc = $rc->getParentClass();
        if ($rc === false) {
            throw new Exception("Propriedade inexistente: {$name}");
        }
    }

    return $rc->getProperty($name);
}

function getProp(object $object, string $name): mixed
{
    return classProp($object, $name)->getValue($object);
}

function setProp(object $object, string $name, mixed $value): void
{
    classProp($object, $name)->setValue($object, $value);
}

function callMethod(object $object, string $method, mixed ...$args): mixed
{
    $rm = new ReflectionMethod($object, $method);

    return $rm->invokeArgs($object, $args);
}

function callStaticMethod(string $class, string $method, mixed ...$args): mixed
{
    $rm = new ReflectionMethod($class, $method);

    return $rm->invokeArgs(null, $args);
}
