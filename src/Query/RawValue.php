<?php

declare(strict_types=1);

/**
 * GalaxyDB - ORM Simples para PHP
 *
 * @package IsraelNogueira\galaxyDB\Query
 * @author Israel Nogueira <israel@feats.com.br>
 * @license MIT
 */

namespace IsraelNogueira\galaxyDB\Query;

/**
 * Valor SQL explícito: interpolado literalmente em vez de ligado.
 *
 * Crie via GalaxyDB::command('NOW()'). Use apenas com expressões
 * escritas pelo desenvolvedor — nunca com entrada do usuário.
 * Sem __toString de propósito: RawValue que alcançar um bind
 * estoura alto em vez de virar string silenciosamente.
 */
final class RawValue
{
    public readonly string $sql;

    public function __construct(string $sql)
    {
        $sql = trim($sql);

        if ($sql === '' || str_contains($sql, ';')) {
            throw new \InvalidArgumentException('Expressão SQL inválida para valor raw.');
        }

        $this->sql = $sql;
    }
}
