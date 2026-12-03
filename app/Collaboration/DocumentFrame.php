<?php

namespace App\Collaboration;

use DomainException;

/** lib0 unsigned integers and length-prefixed strings shared by Hocuspocus and Yjs. */
final class DocumentFrame
{
    private int $offset = 0;

    public function __construct(private readonly string $bytes) {}

    public function number(): int
    {
        $value = 0;
        for ($shift = 0; $shift <= 49; $shift += 7) {
            if ($this->offset >= strlen($this->bytes)) {
                break;
            }
            $byte = ord($this->bytes[$this->offset++]);
            $value |= ($byte & 127) << $shift;
            if ($byte < 128) {
                return $value;
            }
        }
        throw new DomainException('Malformed document frame.');
    }

    public function data(): string
    {
        $length = $this->number();
        if ($length > strlen($this->bytes) - $this->offset) {
            throw new DomainException('Truncated document frame.');
        }
        $result = substr($this->bytes, $this->offset, $length);
        $this->offset += $length;
        return $result;
    }

    public static function encode(int|string ...$fields): string
    {
        $message = '';
        foreach ($fields as $field) {
            $number = is_int($field) ? $field : strlen($field);
            while ($number >= 128) {
                $message .= chr(($number & 127) | 128);
                $number >>= 7;
            }
            $message .= chr($number);
            if (is_string($field)) {
                $message .= $field;
            }
        }
        return $message;
    }
}
