<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use RuntimeException;

final class IsolatedDatabase
{
    public static function verify(Connection $connection): void
    {
        if ($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:'
            && ($connection->selectOne('PRAGMA database_list')->file ?? null) === '') {
            return;
        }

        $database = getenv('MICO_TEST_DATABASE');
        $socket = getenv('MICO_TEST_SOCKET');
        if ($connection->getDriverName() !== 'mysql'
            || ! preg_match('/^mico_clinic_test_[a-z0-9_]+$/D', $database ?: '')
            || ! $socket || ! str_starts_with($socket, sys_get_temp_dir().'/')
            || ! is_dir(dirname($socket).'/data')
            || $connection->getDatabaseName() !== $database
            || $connection->getConfig('unix_socket') !== $socket
            || $connection->getConfig('username') !== 'mico_test') {
            throw new RuntimeException('Tests require in-memory SQLite or an explicitly configured isolated MySQL test database.');
        }

        $actual = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@socket AS socket, @@datadir AS datadir, @@skip_networking AS socket_only');
        if ($actual->db !== $database || $actual->account !== 'mico_test@localhost' || $actual->socket !== $socket
            || rtrim($actual->datadir, '/') !== realpath(dirname($socket).'/data') || (int) $actual->socket_only !== 1) {
            throw new RuntimeException('The connected MySQL database, account, or server identity does not match the isolated test configuration.');
        }
    }
}
