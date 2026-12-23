<?php

declare(strict_types=1);

/** Ponto de entrada da suite: php tests/run.php */

require __DIR__ . '/bootstrap.php';

$files = glob(__DIR__ . '/*Test.php');
sort($files);

foreach ($files as $file) {
    echo basename($file) . ":\n";
    require_once $file;
}

$count = $GLOBALS['__gx_count'];
$failures = $GLOBALS['__gx_failures'];
$passed = $count - $failures;

echo "\n{$passed}/{$count} testes passaram";
echo $failures > 0 ? " ({$failures} falharam)\n" : "\n";

exit($failures > 0 ? 1 : 0);
