<?php

declare(strict_types=1);

namespace Componenta\Session\Serializer;

use Componenta\Session\Exception\SerializationException;

/** JSON-compatible values only; no object callbacks or PHP object hydration. */
final readonly class JsonSerializer implements SessionSerializerInterface
{
    /** @var int<1, 512> */
    private int $maxDepth;

    public function __construct(int $maxDepth = 128, private int $maxBytes = 1048576)
    {
        if ($maxDepth < 1 || $maxDepth > 512) {
            throw new \InvalidArgumentException('JSON session depth must be between 1 and 512.');
        }
        $this->maxDepth = $maxDepth;
        if ($maxBytes < 2) {
            throw new \InvalidArgumentException('JSON session size limit must be at least two bytes.');
        }
    }

    public function serialize(#[\SensitiveParameter] array $data): string
    {
        try {
            $remaining = $this->maxBytes;
            $this->validate($data, 1, $remaining);
            $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, $this->maxDepth);
            $this->assertSize($encoded);
            return $encoded;
        } catch (\JsonException | \UnexpectedValueException $failure) {
            throw SerializationException::encodeFailed('Invalid or unsupported JSON session data.', $failure);
        }
    }

    public function unserialize(#[\SensitiveParameter] string $data): array
    {
        try {
            $this->assertSize($data);
            // PHP's decoder needs one more depth level than its encoder.
            $result = json_decode($data, true, $this->maxDepth + 1, JSON_THROW_ON_ERROR);
            if (!is_array($result)) {
                throw new \UnexpectedValueException('Expected a JSON array or object.');
            }
            $remaining = $this->maxBytes;
            $this->validate($result, 1, $remaining);
            return $result;
        } catch (\JsonException | \UnexpectedValueException $failure) {
            throw SerializationException::decodeFailed('Invalid or unsupported JSON session data.', $failure);
        }
    }

    /**
     * Charge a lower bound on the wire size before expanding shared array graphs.
     * @param array<array-key, mixed> $data
     */
    private function validate(#[\SensitiveParameter] array $data, int $depth, int &$remaining): void
    {
        if ($depth > $this->maxDepth) {
            throw new \UnexpectedValueException('JSON session nesting limit exceeded.');
        }
        self::charge($remaining, 2);
        $count = count($data);
        if ($count > 0) {
            self::charge($remaining, $count - 1);
        }
        $list = array_is_list($data);
        foreach ($data as $key => $value) {
            if (!$list) {
                self::charge($remaining, strlen((string) $key));
                self::charge($remaining, 3);
            }
            if (is_array($value)) {
                $this->validate($value, $depth + 1, $remaining);
            } elseif (is_string($value)) {
                self::charge($remaining, strlen($value));
                self::charge($remaining, 2);
            } elseif (is_int($value)) {
                self::charge($remaining, strlen((string) $value));
            } elseif (is_null($value) || is_bool($value)) {
                self::charge($remaining, $value === false ? 5 : 4);
            } elseif (is_float($value) && is_finite($value)) {
                self::charge($remaining, 1);
            } else {
                throw new \UnexpectedValueException('Unsupported JSON session value.');
            }
        }
    }

    private static function charge(int &$remaining, int $amount): void
    {
        if ($amount > $remaining) {
            throw new \UnexpectedValueException('JSON session size limit exceeded.');
        }
        $remaining -= $amount;
    }

    private function assertSize(#[\SensitiveParameter] string $data): void
    {
        if (strlen($data) > $this->maxBytes) {
            throw new \UnexpectedValueException('JSON session size limit exceeded.');
        }
    }
}
