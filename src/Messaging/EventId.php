<?php

declare(strict_types=1);

namespace App\Messaging;

/**
 * Random UUID (version 4) for integration events. A few lines instead of a new dependency (symfony/uid).
 */
final class EventId
{
    public static function generate(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40); // version 4
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80); // RFC 4122 variant

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function isValid(string $id): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
    }
}
