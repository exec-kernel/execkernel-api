<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class ContextSanitizer
{
    /**
     * @return array<string, mixed>|null
     */
    public static function sanitize(mixed $context): ?array
    {
        if ($context === null) {
            return null;
        }

        $fromObject = $context instanceof \stdClass;
        $normalized = self::normalizeValue($context, true, $fromObject);

        if (!is_array($normalized)) {
            throw new InvalidArgumentException('context must be an object');
        }

        if (array_is_list($normalized)) {
            if ($fromObject && $normalized === []) {
                return $normalized;
            }

            throw new InvalidArgumentException($fromObject
                ? 'context must be an object with string keys'
                : 'context must be an object');
        }

        return $normalized;
    }

    private static function normalizeValue(mixed $value, bool $isRoot = false, bool $fromObject = false): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
            $fromObject = true;
        }

        if (is_array($value)) {
            if (!$isRoot) {
                throw new InvalidArgumentException(array_is_list($value)
                    ? 'context must not contain lists'
                    : 'context must not contain nested objects');
            }

            if (array_is_list($value) && !$fromObject) {
                throw new InvalidArgumentException('context must be an object');
            }

            $normalized = [];
            foreach ($value as $key => $item) {
                if (!is_string($key) || ctype_digit((string) $key)) {
                    throw new InvalidArgumentException('context must be an object with string keys');
                }
                $normalized[$key] = self::normalizeValue($item);
            }

            return $normalized;
        }

        if (!is_scalar($value) || (is_float($value) && !is_finite($value)) || (is_string($value) && preg_match('//u', $value) !== 1)) {
            throw new InvalidArgumentException('context contains unsupported value');
        }

        return $value;
    }
}
