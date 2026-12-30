<?php

declare(strict_types=1);

namespace Kiltau\History\Projection;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Kiltau\History\Domain\Change;
use Kiltau\History\Domain\ChangedDocument;
use Kiltau\History\Domain\Changeset;
use Kiltau\History\Domain\Entry;
use Kiltau\History\Domain\EntryKind;
use Kiltau\History\Domain\HistoryFilter;
use Neos\ContentRepository\Core\Projection\ProjectionStateInterface;
use Neos\Flow\Annotations as Flow;

/**
 * Reads the recorded history. It does not check permissions, that is up to the caller.
 */
#[Flow\Proxy(false)]
final readonly class HistoryFinder implements ProjectionStateInterface
{
    public function __construct(
        private Connection $dbal,
        private HistoryTables $tables,
    ) {
    }

    public function countChangesets(HistoryFilter $filter): int
    {
        return (int)$this->entryQuery($filter)
            ->select('COUNT(DISTINCT c.id)')
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @return list<Changeset> newest first
     */
    public function findChangesets(HistoryFilter $filter, int $limit, int $offset): array
    {
        $rows = $this->entryQuery($filter)
            ->select('DISTINCT c.id, c.sequence_number, c.recorded_at, c.user_id, c.source_workspace')
            ->orderBy('c.sequence_number', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->executeQuery()
            ->fetchAllAssociative();
        return array_map(static fn (array $row) => new Changeset(
            $row['id'],
            self::parseDate($row['recorded_at']),
            $row['user_id'],
            $row['source_workspace'],
        ), $rows);
    }

    /**
     * @param list<string> $changesetIds
     * @return array<string,list<ChangedDocument>> indexed by changeset id, in the order the documents were changed
     */
    public function findDocuments(array $changesetIds, HistoryFilter $filter): array
    {
        if ($changesetIds === []) {
            return [];
        }
        $rows = $this->entryQuery($filter)
            ->select('e.changeset_id, e.document_id, e.document_label')
            ->andWhere('e.changeset_id IN (:changesetIds)')
            ->setParameter('changesetIds', $changesetIds, ArrayParameterType::STRING)
            ->orderBy('e.sequence_number')
            ->executeQuery();
        $documents = [];
        foreach ($rows->iterateAssociative() as $row) {
            $key = $row['document_id'] ?? '';
            $label = $row['document_label'] ?? ($documents[$row['changeset_id']][$key]->label ?? null);
            // a later row replaces the earlier one in place, so the last title wins
            $documents[$row['changeset_id']][$key] = new ChangedDocument($row['changeset_id'], $row['document_id'], $label);
        }
        return array_map(array_values(...), $documents);
    }

    /**
     * @return list<Entry> oldest first
     */
    public function findEntries(string $changesetId, HistoryFilter $filter): array
    {
        $rows = $this->entryQuery($filter)
            ->select('e.*')
            ->andWhere('e.changeset_id = :changesetId')
            ->setParameter('changesetId', $changesetId)
            ->orderBy('e.sequence_number')
            ->executeQuery()
            ->fetchAllAssociative();
        return array_map(static fn (array $row) => new Entry(
            sequenceNumber: (int)$row['sequence_number'],
            changesetId: $row['changeset_id'],
            kind: EntryKind::from($row['kind']),
            nodeAggregateId: $row['node_aggregate_id'],
            nodeTypeName: $row['node_type'],
            isTethered: (bool)$row['is_tethered'],
            label: $row['label'],
            documentId: $row['document_id'],
            documentLabel: $row['document_label'],
            dimensions: json_decode($row['dimensions'], true, 512, JSON_THROW_ON_ERROR),
            authorId: $row['author_id'],
            editedAt: $row['edited_at'] === null ? null : self::parseDate($row['edited_at']),
            changes: array_map(Change::fromArray(...), json_decode($row['changes'], true, 512, JSON_THROW_ON_ERROR)),
        ), $rows);
    }

    /**
     * Everyone who edited or published something
     *
     * @return list<string>
     */
    public function findPersonIds(): array
    {
        return $this->dbal->fetchFirstColumn(
            'SELECT author_id FROM ' . $this->tables->entry . ' WHERE author_id IS NOT NULL'
            . ' UNION SELECT user_id FROM ' . $this->tables->changeset . ' WHERE user_id IS NOT NULL'
        );
    }

    public function findLatestDocumentLabel(string $documentId): ?string
    {
        $label = $this->dbal->fetchOne(
            'SELECT document_label FROM ' . $this->tables->entry
            . ' WHERE document_id = :id AND document_label IS NOT NULL ORDER BY sequence_number DESC LIMIT 1',
            ['id' => $documentId]
        );
        return $label === false ? null : $label;
    }

    private function entryQuery(HistoryFilter $filter): QueryBuilder
    {
        $query = $this->dbal->createQueryBuilder()
            ->from($this->tables->entry, 'e')
            ->innerJoin('e', $this->tables->changeset, 'c', 'c.id = e.changeset_id');
        if (!$filter->includeTechnical) {
            $query->andWhere('e.is_technical = 0');
        }
        if ($filter->personId !== null) {
            $query->andWhere('(e.author_id = :personId OR c.user_id = :personId)')->setParameter('personId', $filter->personId);
        }
        if ($filter->dimension !== null) {
            $query->andWhere('e.dimensions LIKE :dimension')->setParameter('dimension', '%"' . $filter->dimension . '"%');
        }
        if ($filter->documentId !== null) {
            $query->andWhere('e.document_id = :documentId')->setParameter('documentId', $filter->documentId);
        }
        if ($filter->fromDate() !== null) {
            $query->andWhere('c.recorded_at >= :from')->setParameter('from', self::formatDate($filter->fromDate()));
        }
        if ($filter->untilDate() !== null) {
            $query->andWhere('c.recorded_at < :until')->setParameter('until', self::formatDate($filter->untilDate()));
        }
        return $query;
    }

    private static function formatDate(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Stored in UTC, returned in the time zone of the server
     */
    private static function parseDate(string $date): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
