<?php

namespace SabiraKhan\EloquentMcp\Support;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

class ReadOnlyTransaction
{
    private const SESSION_LIMITS = ['mysql' => 'max_execution_time', 'mariadb' => 'max_statement_time'];

    public static function run(ConnectionInterface $connection, Closure $callback, ?int $timeoutMs = null): mixed
    {
        $driver = $connection->getDriverName();
        $outermost = $connection->transactionLevel() === 0;
        $sessionLimit = $timeoutMs !== null ? (self::SESSION_LIMITS[$driver] ?? null) : null;
        $previousLimit = null;

        if ($sessionLimit !== null) {
            $previousLimit = $connection->selectOne("SELECT @@session.{$sessionLimit} AS value")->value;
            $connection->statement("SET SESSION {$sessionLimit} = ".self::sessionValue($driver, $timeoutMs));
        }

        try {
            if ($outermost && isset(self::SESSION_LIMITS[$driver])) {
                $connection->statement('SET TRANSACTION READ ONLY');
            }

            $connection->beginTransaction();

            try {
                if ($driver === 'pgsql') {
                    if ($outermost) {
                        $connection->statement('SET TRANSACTION READ ONLY');
                    }

                    if ($timeoutMs !== null) {
                        $connection->statement('SET LOCAL statement_timeout = '.$timeoutMs);
                    }
                } elseif ($driver === 'sqlite') {
                    $connection->statement('PRAGMA query_only = ON');
                }

                return $callback();
            } catch (QueryException $e) {
                if ($timeoutMs !== null && self::isTimeout($e)) {
                    throw new QueryTimedOut($timeoutMs, $e);
                }

                throw $e;
            } finally {
                $connection->rollBack();

                if ($driver === 'sqlite') {
                    $connection->statement('PRAGMA query_only = OFF');
                }
            }
        } finally {
            if ($sessionLimit !== null) {
                $connection->statement("SET SESSION {$sessionLimit} = ".(is_numeric($previousLimit) ? $previousLimit : 0));
            }
        }
    }

    private static function sessionValue(string $driver, int $timeoutMs): string
    {
        return $driver === 'mariadb' ? number_format($timeoutMs / 1000, 3, '.', '') : (string) $timeoutMs;
    }

    private static function isTimeout(QueryException $e): bool
    {
        $info = $e->errorInfo ?? [];

        return in_array($info[1] ?? null, [3024, 1969], true) || ($info[0] ?? null) === '57014';
    }
}
