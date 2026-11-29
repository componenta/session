<?php

declare(strict_types=1);

namespace Componenta\Session\Serializer;

use Componenta\Session\Exception\SerializationException;

/** JSON-compatible values only; no object callbacks or PHP object hydration. */
final readonly class JsonSerializer implements SessionSerializerInterface
{
    public function __construct(private int $maxDepth = 128)
    {
        if ($maxDepth < 1 || $maxDepth > 512) {
            throw new \InvalidArgumentException('JSON session depth must be between 1 and 512.');
        }
    }

    public function serialize(#[\SensitiveParameter] array $data): string
    {
        try {
            $this->validate($data, 1);
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, $this->maxDepth);
        } catch (\JsonException | \UnexpectedValueException $failure) {
            throw SerializationException::encodeFailed('Invalid or unsupported JSON session data.', $failure);
        }
    }

    public function unserialize(#[\SensitiveParameter] string $data): array
    {
        try {
            $result = json_decode($data, true, $this->maxDepth, JSON_THROW_ON_ERROR);
            if (!is_array($result)) {
                throw new \UnexpectedValueException('Expected a JSON array or object.');
            }
            $this->validate($result, 1);
            return $result;
        } catch (\JsonException | \UnexpectedValueException $failure) {
            throw SerializationException::decodeFailed('Invalid or unsupported JSON session data.', $failure);
        }
    }

    private function validate(#[\SensitiveParameter] array $data, int $depth): void
    {
        if ($depth > $this->maxDepth) {
            throw new \UnexpectedValueException('JSON session nesting limit exceeded.');
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $this->validate($value, $depth + 1);
            } elseif (!(is_null($value) || is_bool($value) || is_int($value) || is_string($value)
                || (is_float($value) && is_finite($value)))) {
                throw new \UnexpectedValueException('Unsupported JSON session value.');
            }
        }
    }
}
