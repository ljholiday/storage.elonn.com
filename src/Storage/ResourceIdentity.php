<?php

declare(strict_types=1);

namespace App\Storage;

final class ResourceIdentity
{
    public static function generate(): string
    {
        return 'resource:' . bin2hex(random_bytes(16));
    }
}
