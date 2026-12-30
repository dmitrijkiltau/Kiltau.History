<?php

declare(strict_types=1);

namespace Kiltau\History\Projection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\Flow\Annotations as Flow;

/**
 * @internal
 */
#[Flow\Proxy(false)]
final readonly class NodeStateStore
{
    public function __construct(
        private Connection $dbal,
        private string $tableName,
    ) {
    }

    public function find(string $nodeAggregateId, string $originHash): ?NodeState
    {
        return $this->findAll($nodeAggregateId)[$originHash] ?? null;
    }

    /**
     * The state in one of the given dimension space points, or in any other if the node does not originate in them.
     *
     * @param list<string> $preferredHashes
     */
    public function findAny(string $nodeAggregateId, array $preferredHashes): ?NodeState
    {
        $states = $this->findAll($nodeAggregateId);
        foreach ($preferredHashes as $hash) {
            if (isset($states[$hash])) {
                return $states[$hash];
            }
        }
        return array_values($states)[0] ?? null;
    }

    /**
     * @return array<string,NodeState> indexed by origin hash
     */
    public function findAll(string $nodeAggregateId): array
    {
        $rows = $this->dbal->fetchAllAssociative(
            'SELECT * FROM ' . $this->tableName . ' WHERE node_aggregate_id = :id ORDER BY origin_hash',
            ['id' => $nodeAggregateId]
        );
        $states = [];
        foreach ($rows as $row) {
            $states[$row['origin_hash']] = new NodeState(
                $row['node_aggregate_id'],
                $row['origin_hash'],
                json_decode($row['origin'], true, 512, JSON_THROW_ON_ERROR),
                $row['parent_id'],
                $row['node_type'],
                $row['name'],
                (bool)$row['is_tethered'],
                (bool)$row['is_removed'],
                json_decode($row['properties'], true, 512, JSON_THROW_ON_ERROR),
                json_decode($row['node_references'], true, 512, JSON_THROW_ON_ERROR),
            );
        }
        return $states;
    }

    public function save(NodeState $state): void
    {
        $key = ['node_aggregate_id' => $state->nodeAggregateId, 'origin_hash' => $state->originHash];
        $this->dbal->delete($this->tableName, $key);
        $this->dbal->insert($this->tableName, [
            ...$key,
            'origin' => json_encode($state->origin, JSON_THROW_ON_ERROR),
            'parent_id' => $state->parentId,
            'node_type' => $state->nodeTypeName,
            'name' => $state->name,
            'is_tethered' => $state->isTethered,
            'is_removed' => $state->isRemoved,
            'properties' => json_encode($state->properties, JSON_THROW_ON_ERROR),
            'node_references' => json_encode($state->references, JSON_THROW_ON_ERROR),
        ], [
            'is_tethered' => ParameterType::BOOLEAN,
            'is_removed' => ParameterType::BOOLEAN,
        ]);
    }

    /**
     * Removes the node and its descendants
     *
     * @param list<string> $originHashes
     */
    public function remove(string $nodeAggregateId, array $originHashes): void
    {
        $queue = [$nodeAggregateId];
        while ($queue !== []) {
            $id = array_shift($queue);
            $removedRows = 0;
            foreach ($originHashes as $hash) {
                $removedRows += $this->dbal->delete($this->tableName, ['node_aggregate_id' => $id, 'origin_hash' => $hash]);
            }
            if ($removedRows === 0) {
                continue;
            }
            foreach ($originHashes as $hash) {
                array_push($queue, ...$this->dbal->fetchFirstColumn(
                    'SELECT node_aggregate_id FROM ' . $this->tableName . ' WHERE parent_id = :id AND origin_hash = :hash',
                    ['id' => $id, 'hash' => $hash]
                ));
            }
        }
    }

    public function changeOrigin(DimensionSpacePoint $from, DimensionSpacePoint $to): void
    {
        $this->dbal->update(
            $this->tableName,
            ['origin_hash' => $to->hash, 'origin' => $to->toJson()],
            ['origin_hash' => $from->hash]
        );
    }
}
