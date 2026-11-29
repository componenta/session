<?php

declare(strict_types=1);

namespace Componenta\Session\Serializer;

use Componenta\Session\Exception\SerializationException;

interface SessionSerializerInterface
{
    /**
     * @param array<array-key, mixed> $data
     *
     * @throws SerializationException
     */
    public function serialize(array $data): string;

    /**
     * @return array<array-key, mixed>
     *
     * @throws SerializationException
     */
    public function unserialize(string $data): array;
}
