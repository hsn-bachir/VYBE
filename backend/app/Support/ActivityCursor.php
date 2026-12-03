<?php

namespace App\Support;

class ActivityCursor
{
    public static function encode(string $id): string
    {
        return rtrim(strtr(base64_encode('v1:'.$id), '+/', '-_'), '=');
    }

    public static function decode(string $cursor): ?string
    {
        if (! preg_match('/^[A-Za-z0-9_-]{6,31}$/D', $cursor)) {
            return null;
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if (! is_string($decoded) || ! preg_match('/^v1:([1-9][0-9]{0,19})$/D', $decoded, $matches)) {
            return null;
        }
        $id = $matches[1];
        if ((strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0) || self::encode($id) !== $cursor) {
            return null;
        }

        return $id;
    }

    public static function beyondSignedRange(string $id): bool
    {
        return strlen($id) > 19 || (strlen($id) === 19 && strcmp($id, '9223372036854775807') > 0);
    }
}
