<?php

declare(strict_types=1);

if (! function_exists('to_numeric_string')) {
    /**
     * @param  numeric-string  $default
     * @return numeric-string
     */
    function to_numeric_string(mixed $value, string $default = '0'): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value) && is_finite($value)) {
            return (string) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return $value;
        }

        return $default;
    }
}
