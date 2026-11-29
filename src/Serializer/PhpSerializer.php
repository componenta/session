<?php

declare(strict_types=1);

namespace Componenta\Session\Serializer;

use Componenta\Session\Exception\SerializationException;

/**
 * PHP serialization for trusted server-side data. Object restoration is
 * disabled by default; explicit allowed classes are a trust decision.
 */
final readonly class PhpSerializer implements SessionSerializerInterface
{
    /** @var bool|list<non-empty-string> */
    private bool|array $allowedClasses;

    /**
     * @param bool|array<array-key, mixed> $allowedClasses False by default, or an explicit allowlist.
     */
    public function __construct(bool|array $allowedClasses = false, private int $maxDepth = 512)
    {
        if ($maxDepth < 1) {
            throw new \InvalidArgumentException('Serialization depth must be positive.');
        }
        if (is_array($allowedClasses)) {
            if (!array_is_list($allowedClasses)) {
                throw new \InvalidArgumentException('Allowed classes must be a list.');
            }
            $validated = [];
            foreach ($allowedClasses as $class) {
                if (!is_string($class) || $class === '' || str_contains($class, "\0")) {
                    throw new \InvalidArgumentException('Invalid allowed class name.');
                }
                $validated[] = $class;
            }
            $allowedClasses = $validated;
        }
        $this->allowedClasses = $allowedClasses;
    }

    public function serialize(#[\SensitiveParameter] array $data): string
    {
        try {
            $this->validateGraph($data);
            return $this->checked(static fn (): string => serialize($data));
        } catch (\Throwable $failure) {
            throw SerializationException::encodeFailed('Invalid or unsupported PHP session data.', $failure);
        }
    }

    public function unserialize(#[\SensitiveParameter] string $data): array
    {
        if ($data === '') {
            return [];
        }

        try {
            $result = $this->checked(fn (): mixed => unserialize($data, [
                'allowed_classes' => $this->allowedClasses,
                'max_depth' => $this->maxDepth,
            ]));
            if (!is_array($result)) {
                throw new \UnexpectedValueException('Expected a session array.');
            }
            $this->validateGraph($result);
            return $result;
        } catch (\Throwable $failure) {
            throw SerializationException::decodeFailed('Invalid or unsupported PHP session data.', $failure);
        }
    }

    /**
     * Inspect values without invoking their getters. Track reference cells and
     * object identity so recursive arrays and allowed object cycles terminate.
     * @param array<array-key, mixed> $data
     */
    private function validateGraph(#[\SensitiveParameter] array $data): void
    {
        $pending = [[$data, 1]];
        $references = [];
        $objects = new \SplObjectStorage();
        while ($pending !== []) {
            [$branch, $depth] = array_pop($pending);
            if ($depth > $this->maxDepth) {
                throw new \UnexpectedValueException('Session data exceeds the supported nesting depth.');
            }
            foreach ($branch as $key => $value) {
                if (is_resource($value) || gettype($value) === 'resource (closed)') {
                    throw new \UnexpectedValueException('Resources are not serializable session values.');
                }
                if (is_array($value)) {
                    $reference = \ReflectionReference::fromArrayElement($branch, $key);
                    if ($reference !== null) {
                        $id = $reference->getId();
                        if (isset($references[$id])) {
                            continue;
                        }
                        $references[$id] = true;
                    }
                    $pending[] = [$value, $depth + 1];
                    continue;
                }
                if (!is_object($value) || $objects->offsetExists($value)) {
                    continue;
                }
                if ($value instanceof \__PHP_Incomplete_Class || !$this->allows($value::class)) {
                    throw new \UnexpectedValueException('Objects of this class are not allowed in session data.');
                }
                $objects->offsetSet($value, null);
                $pending[] = [(array) $value, $depth + 1];
            }
        }
    }

    private function allows(string $class): bool
    {
        if (is_bool($this->allowedClasses)) {
            return $this->allowedClasses;
        }
        foreach ($this->allowedClasses as $allowed) {
            if (strcasecmp($class, $allowed) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Convert native diagnostics rather than accepting partial/trailing data.
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function checked(\Closure $operation): mixed
    {
        set_error_handler(
            static function (int $severity, string $message, string $file, int $line): never {
                throw new \ErrorException('PHP session serialization failed.', 0, $severity, $file, $line);
            },
            E_WARNING | E_NOTICE,
        );
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
