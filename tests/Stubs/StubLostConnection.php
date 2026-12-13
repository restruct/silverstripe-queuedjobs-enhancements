<?php

namespace Restruct\QueuedJobsEnhancements\Tests\Stubs;

use SilverStripe\ORM\DB;

/**
 * Simulates a database restart for the worker reconnect tests (#8), without touching the server:
 * kill() swaps the ORM's connection for a StubDeadDatabase, whose every query fails with "MySQL
 * server has gone away", and restore() puts the real (temporary test) connection back. That is what
 * the worker sees after a real restart: every later query of the process fails until it reconnects.
 *
 * A real reconnect cannot be run inside a SapphireTest (DB::getConfig() names the main database,
 * not the temporary one), so StubDatabaseReconnector calls restore() instead.
 */
class StubLostConnection
{
    protected static $real = null;

    public static function connectionName(): string
    {
        # Silverstripe 6 keeps the connection under 'primary' (replica support), 5 under 'default'
        return defined(DB::class . '::CONN_PRIMARY') ? DB::CONN_PRIMARY : 'default';
    }

    public static function kill(): void
    {
        if (static::$real === null) {
            static::$real = DB::get_conn();
        }
        $dead = new StubDeadDatabase();
        # The real helpers, so building SQL still works; only running it fails
        $dead->setConnector(static::$real->getConnector());
        $dead->setSchemaManager(static::$real->getSchemaManager());
        $dead->setQueryBuilder(static::$real->getQueryBuilder());
        DB::set_conn($dead, static::connectionName());
    }

    public static function isDead(): bool
    {
        return DB::get_conn() instanceof StubDeadDatabase;
    }

    public static function restore(): void
    {
        if (static::$real !== null) {
            DB::set_conn(static::$real, static::connectionName());
            # setSchemaManager() points the schema manager back at its database; kill() had pointed
            # the shared one at the dead connection
            static::$real->setSchemaManager(static::$real->getSchemaManager());
            static::$real = null;
        }
    }
}
