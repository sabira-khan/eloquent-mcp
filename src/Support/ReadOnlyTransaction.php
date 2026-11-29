<?php

namespace SabiraKhan\EloquentMcp\Support;

use Closure;
use Illuminate\Database\ConnectionInterface;

class ReadOnlyTransaction
{
    public static function run(ConnectionInterface $connection, Closure $callback): mixed
    {
        $driver = $connection->getDriverName();
        $outermost = $connection->transactionLevel() === 0;

        if ($outermost && in_array($driver, ['mysql', 'mariadb'], true)) {
            $connection->statement('SET TRANSACTION READ ONLY');
        }

        $connection->beginTransaction();

        try {
            if ($outermost && $driver === 'pgsql') {
                $connection->statement('SET TRANSACTION READ ONLY');
            } elseif ($driver === 'sqlite') {
                $connection->statement('PRAGMA query_only = ON');
            }

            return $callback();
        } finally {
            $connection->rollBack();

            if ($driver === 'sqlite') {
                $connection->statement('PRAGMA query_only = OFF');
            }
        }
    }
}
