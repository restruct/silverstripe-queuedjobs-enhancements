<?php

namespace Restruct\QueuedJobsEnhancements\Tests\Stubs;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\Connect\DatabaseException;
use SilverStripe\ORM\Connect\MySQLDatabase;

/**
 * A connection whose server has gone: every query throws what MySQLiConnector throws for error
 * 2006 after a database restart. See StubLostConnection.
 */
class StubDeadDatabase extends MySQLDatabase implements TestOnly
{
    public function query($sql, $errorLevel = E_USER_ERROR)
    {
        throw static::goneAway($sql);
    }

    public function preparedQuery($sql, $parameters, $errorLevel = E_USER_ERROR)
    {
        throw static::goneAway($sql);
    }

    public static function goneAway(string $sql = 'SELECT 1'): DatabaseException
    {
        return new DatabaseException("Couldn't run query:\n\n{$sql}\n\nMySQL server has gone away", 0, null, $sql);
    }
}
