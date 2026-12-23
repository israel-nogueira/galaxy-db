<?php

declare(strict_types=1);

test('composer.json válido e coerente com o código', function () {
    $path = __DIR__ . '/../composer.json';
    $raw = (string) file_get_contents($path);
    $json = json_decode($raw, true);
    assertTrue(is_array($json), 'composer.json inválido');

    // O código usa sintaxe PHP 8.1+ (never, enum-free match, first-class).
    assertStringContains((string) ($json['require']['php'] ?? ''), '8.1');

    // Sem chaves duplicadas.
    assertSame(1, substr_count($raw, '"keywords"'));

    // Autoload só do pacote (sem app/Models externo).
    $psr4 = $json['autoload']['psr-4'] ?? [];
    assertTrue(isset($psr4['IsraelNogueira\\galaxyDB\\']));
    foreach (array_keys($psr4) as $ns) {
        assertStringNotContains((string) $ns, 'Models');
    }

    // Scripts: teste documentado, sem binário fantasma.
    $scripts = $json['scripts'] ?? [];
    assertTrue(isset($scripts['test']), 'script de teste ausente');
    assertTrue(!isset($scripts['galaxy']) || is_file(__DIR__ . '/../src/galaxy'));
});

test('licença MIT com arquivo LICENSE e autoria', function () {
    $json = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
    assertSame('MIT', $json['license'] ?? null);

    $license = (string) file_get_contents(__DIR__ . '/../LICENSE');
    assertStringContains($license, 'MIT License');
    assertStringContains($license, 'Israel Nogueira');
});
