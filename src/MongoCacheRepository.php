<?php

namespace Engine\Cache\MongoDB;

use Engine\Cache\Contract\CacheableInterface;
use Engine\Cache\Contract\CacheableTypeRegistryInterface;
use Engine\Cache\Contract\CacheRepositoryInterface;
use Engine\Database\Exception\CoreDatabaseException;
use Engine\Database\MongoDB\MongoDBClient;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\Exception;

readonly class MongoCacheRepository implements CacheRepositoryInterface
{

    public function __construct(
        private string $storageCollectionName,
        private MongoDBClient $storage,
        private CacheableTypeRegistryInterface $cacheableTypeRegistry,
        private int $maxDocumentSizeBytes = 15 * 1024 * 1024,
    )
    {
    }

    /**
     * @throws CoreDatabaseException|Exception
     */
    public function getByKey(string $cacheKey): ?CacheableInterface
    {
        $cacheRecord = current(
            $this
                ->storage
                ->select(
                    $this->storageCollectionName,
                    [
                        'key' => $cacheKey,
                        'expiresAt' => [
                            '$gt' => new UTCDateTime(),
                        ],
                    ],
                ),
        );

        if (!is_array($cacheRecord)) {
            return null;
        }

        $cacheableType = $this->cacheableTypeRegistry->getByName((string) $cacheRecord['type']);

        if ($cacheableType === null) {
            return null;
        }

        $blueprintClass = $cacheableType->getBlueprintClass();

        if (!is_a($blueprintClass, CacheableInterface::class, true)) {
            return null;
        }

        return $blueprintClass::fromArray((array) $cacheRecord['value']);
    }

    /**
     * @throws CoreDatabaseException
     */
    public function set(
        string $cacheKey,
        CacheableInterface $cacheValue,
        int $ttl = 3600,
    ): void
    {
        $data = [
            'key' => $cacheKey,
            'type' => $cacheValue->getCachedItemType()->getName(),
            'expiresAt' => new UTCDateTime(
                (time() + $ttl) * 1000,
            ),
            'value' => $cacheValue->toArray(),
        ];

        if ($this->isDocumentTooLarge($data)) {
            return;
        }

        $this
            ->storage
            ->upsert(
                $this->storageCollectionName,
                $data,
                [
                    'key' => $cacheKey,
                ],
            );
    }

    /**
     * @throws CoreDatabaseException
     */
    public function delete(string $cacheKey): void
    {
        $this
            ->storage
            ->delete(
                $this->storageCollectionName,
                [
                    'key' => $cacheKey,
                ],
            );
    }

    /**
     * @throws CoreDatabaseException
     */
    public function clear(): void
    {
        $this
            ->storage
            ->delete(
                $this->storageCollectionName,
                [],
            );
    }

    /**
     * @throws CoreDatabaseException
     */
    public function clearExpired(): int
    {
        $this
            ->storage
            ->delete(
                $this->storageCollectionName,
                [
                    'expiresAt' => [
                        '$lte' => new UTCDateTime(),
                    ],
                ],
            );

        return 0;
    }

    private function isDocumentTooLarge(array $data): bool
    {
        $json = json_encode($data);

        if ($json === false) {
            return true;
        }

        return strlen($json) > $this->maxDocumentSizeBytes;
    }
}
