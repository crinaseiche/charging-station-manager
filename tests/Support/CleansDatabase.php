<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Empties the application tables of the TEST database in foreign-key order (children first).
 */
trait CleansDatabase
{
    private function cleanDatabase(Connection $connection): void
    {
        foreach (['meter_reading', 'notification_log', 'processed_event', 'station_daily_energy', 'invoice', 'payment', 'charging_session', 'charging_station', 'api_token', 'app_user'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }
        $connection->executeStatement('DELETE FROM messenger_messages');
    }
}
