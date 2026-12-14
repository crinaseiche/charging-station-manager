<?php

declare(strict_types=1);

namespace App\Messaging\Notification;

/**
 * The notification provider failed in a way that may succeed later: Messenger retries the message.
 */
final class TemporaryNotificationException extends \RuntimeException
{
}
