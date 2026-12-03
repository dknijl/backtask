<?php

namespace App\Webhooks;

final class WebhookPayload
{
    /** Preserve json.dumps separators and ASCII escaping used by existing signature consumers. */
    public static function encode(mixed $value): string
    {
        if (is_array($value) && array_is_list($value)) {
            return '['.implode(', ', array_map(self::encode(...), $value)).']';
        }
        if (is_object($value) || is_array($value)) {
            $fields = [];
            foreach ($value as $key => $item) {
                $fields[] = self::encode((string) $key).': '.self::encode($item);
            }
            return '{'.implode(', ', $fields).'}';
        }
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
