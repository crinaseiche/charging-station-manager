<?php

declare(strict_types=1);

namespace App\Messaging\Notification;

use App\Message\Event\SessionCompleted;

/**
 * Sends the customer a receipt for a completed session. The real implementation would call an e-mail or SMS
 * provider and pass the eventId as its idempotency key: an external call cannot join our database transaction.
 */
interface NotificationSender
{
    /**
     * @param string $stationSerial the station's serial number as stored now (not as it was in the event)
     *
     * @return string the message that was sent
     *
     * @throws TemporaryNotificationException
     */
    public function sendReceipt(SessionCompleted $event, string $stationSerial): string;
}
