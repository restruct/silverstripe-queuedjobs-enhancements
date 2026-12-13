<?php

namespace Restruct\QueuedJobsEnhancements\Services;

use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DB;
use Throwable;

/**
 * The two halves of recovering from a database connection that dropped during a run (for example
 * a MariaDB restart after OS library updates): recognising the error, and reconnecting.
 *
 * Shared by the job-level ReconnectsAfterDbGoneAway trait (#9) and the QueueWorker's own
 * reconnect (#8), so both recognise the same errors and reconnect the same way. Created through
 * the Injector, so a test can swap in a reconnector that does not touch the real connection (see
 * reconnect()).
 *
 * Not a retry loop: how often to try, and how long to wait in between, belongs to the caller.
 *
 * Related, and not the same thing: restruct/silverstripe-admintweaks' RetryingMySQLiConnector
 * retries a connect() while the server is not accepting connections yet (2002/2003/1053). It does
 * not notice a connection that drops later; this class does, and its reconnect() goes through that
 * connector when it is installed, so each reconnect attempt gets that retry window as well.
 */
class DatabaseReconnector
{
    use Injectable;

    /**
     * Is this (or an exception it wraps) a dropped database connection? MariaDB/MySQL say "server
     * has gone away" (2006) on the next query after a restart, and "Lost connection to MySQL
     * server" (2013) when the restart lands during a query.
     */
    public static function isConnectionLost(Throwable $e): bool
    {
        # Walk the chain: a caller may wrap the DatabaseException (or the mysqli_sql_exception) in
        # an exception of its own
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            if (stripos($message, 'gone away') !== false
                || stripos($message, 'Lost connection to MySQL server') !== false
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Open a new connection with the stored connection config, and prove it with a query: the
     * connection object exists even when the server refused it. Throws when the server is not
     * back yet; the caller decides whether to wait and try again.
     *
     * Do not call this inside a SapphireTest: DB::getConfig() still names the project's own
     * database there (the temporary test database is only selected with selectDatabase()), so the
     * rest of the test would run on the real database. Register a stub over this service instead.
     */
    public function reconnect(): void
    {
        # connect() has no default for its parameters: pass the config back in, or it throws
        # ArgumentCountError
        DB::get_conn()->connect(DB::getConfig());
        DB::query('SELECT 1');
    }
}
