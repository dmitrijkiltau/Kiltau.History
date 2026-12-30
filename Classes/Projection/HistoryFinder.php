<?php

declare(strict_types=1);

namespace Kiltau\History\Projection;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Kiltau\History\Domain\Change;
use Kiltau\History\Domain\ChangedDocument;
use Kiltau\History\Domain\Changeset;
use Kiltau\History\Domain\Cursor;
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
    /** How far back the recently changed documents are looked for */
    private const int RECENT_ENTRIES = 200;

    public function __construct(
        private Connection $dbal,
        private HistoryTables $tables,
    ) {
    }

    /**
     * @param Cursor|null $before only those listed after this position
     * @return list<Changeset> newest first
     */
    public function findChangesets(HistoryFilter $filter, int $limit, ?Cursor $before = null): array
    {
        $columns = 'c.id, c.sequence_number, c.recorded_at, c.user_id, c.source_workspace';
        // The history of one document is found fastest by the index on document_id. Everything else is read in the
        // order of publication until the limit is reached, which is slow only if the filter matches very little.
        $query = $filter->documentId === null
            ? $this->changesetQuery($filter)->select($columns)
            : $this->entryQuery($filter)->select('DISTINCT ' . $columns);
        if ($before !== null) {
            // the first condition alone lets the database use the index on the time
            $query->andWhere('c.recorded_at <= :before')
                ->andWhere('(c.recorded_at < :before OR c.sequence_number < :beforeSequenceNumber)')
                ->setParameter('before', self::formatDate($before->recordedAt))
                ->setParameter('beforeSequenceNumber', $before->sequenceNumber);
        }
        $rows = $query
            ->orderBy('c.recorded_at', 'DESC')
            ->addOrderBy('c.sequence_number', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
        return array_map(static fn (array $row) => new Changeset(
            $row['id'],
            self::parseDate($row['recorded_at']),
            $row['user_id'],
            $row['source_workspace'],
            (int)$row['sequence_number'],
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
            ->select('e.changeset_id, e.site_id, e.document_id, e.document_label')
            ->andWhere('e.changeset_id IN (:changesetIds)')
            ->setParameter('changesetIds', $changesetIds, ArrayParameterType::STRING)
            ->orderBy('e.sequence_number')
            ->executeQuery();
        $documents = [];
        foreach ($rows->iterateAssociative() as $row) {
            $key = $row['document_id'] ?? '';
            $label = $row['document_label'] ?? ($documents[$row['changeset_id']][$key]->label ?? null);
            // a later row replaces the earlier one in place, so the last title wins
            $documents[$row['changeset_id']][$key] = new ChangedDocument($row['changeset_id'], $row['document_id'], $label, $row['site_id']);
        }
        return array_map(array_values(...), $documents);
    }

    /**
     * @return list<Entry> oldest first
     */
    public function findEntries(string $changesetId, HistoryFilter $filter): array
    {
        return $this->fetchEntries($this->entryQuery($filter)
            ->andWhere('e.changeset_id = :changesetId')
            ->setParameter('changesetId', $changesetId));
    }

    /**
     * The entries of some documents within several changesets
     *
     * @param list<string> $changesetIds
     * @param list<string|null> $documentIds NULL stands for the changes that do not belong to a document
     * @return list<Entry> oldest first
     */
    public function findEntriesOfDocuments(array $changesetIds, array $documentIds, HistoryFilter $filter): array
    {
        if ($changesetIds === [] || $documentIds === []) {
            return [];
        }
        $query = $this->entryQuery($filter)
            ->andWhere('e.changeset_id IN (:changesetIds)')
            ->setParameter('changesetIds', $changesetIds, ArrayParameterType::STRING);
        $ids = array_values(array_unique(array_filter($documentIds, static fn (?string $id) => $id !== null)));
        $conditions = [];
        if ($ids !== []) {
            $conditions[] = 'e.document_id IN (:documentIds)';
            $query->setParameter('documentIds', $ids, ArrayParameterType::STRING);
        }
        if (in_array(null, $documentIds, true)) {
            $conditions[] = 'e.document_id IS NULL';
        }
        return $this->fetchEntries($query->andWhere('(' . implode(' OR ', $conditions) . ')'));
    }

    /**
     * The documents of the latest changes. Only those are read, grouping the whole history would be slow.
     *
     * @param list<string> $hiddenSiteIds
     * @return list<ChangedDocument> the last changed one first
     */
    public function findRecentDocuments(array $hiddenSiteIds, int $limit): array
    {
        $query = $this->dbal->createQueryBuilder()->from($this->tables->entry, 'e');
        $this->restrictEntries($query, HistoryFilter::create()->withHiddenSites($hiddenSiteIds));
        $rows = $query
            ->select('e.changeset_id, e.site_id, e.document_id, e.document_label')
            ->andWhere('e.document_id IS NOT NULL')
            ->orderBy('e.sequence_number', 'DESC')
            ->setMaxResults(self::RECENT_ENTRIES)
            ->executeQuery();
        $documents = [];
        foreach ($rows->iterateAssociative() as $row) {
            $known = $documents[$row['document_id']] ?? null;
            // the latest entry wins, but a title may only be known from an earlier one
            if ($known === null || ($known->label === null && $row['document_label'] !== null)) {
                $documents[$row['document_id']] = new ChangedDocument($row['changeset_id'], $row['document_id'], $row['document_label'], $row['site_id']);
            }
        }
        return array_slice(array_values($documents), 0, $limit);
    }

    /**
     * @return list<string> node aggregate ids of all sites that have a history
     */
    public function findSiteIds(): array
    {
        return $this->dbal->fetchFirstColumn(
            'SELECT DISTINCT site_id FROM ' . $this->tables->entry . ' WHERE site_id IS NOT NULL'
        );
    }

    /**
     * Everyone who edited or published something
     *
     * @param list<string> $hiddenSiteIds
     * @return list<string>
     */
    public function findPersonIds(array $hiddenSiteIds = []): array
    {
        // two queries, because joining entries and changesets reads the whole history
        $filter = HistoryFilter::create(includeTechnical: true)->withHiddenSites($hiddenSiteIds);
        $authors = $this->dbal->createQueryBuilder()->from($this->tables->entry, 'e');
        $this->restrictEntries($authors, $filter);
        // every changeset has entries, so they only need to be joined to leave sites out
        $publishers = $hiddenSiteIds === []
            ? $this->dbal->createQueryBuilder()->from($this->tables->changeset, 'c')
            : $this->entryQuery($filter);
        $personIds = array_merge(
            $authors->select('DISTINCT e.author_id')->executeQuery()->fetchFirstColumn(),
            $publishers->select('DISTINCT c.user_id')->executeQuery()->fetchFirstColumn(),
        );
        return array_values(array_unique(array_filter($personIds, static fn (?string $personId) => $personId !== null)));
    }

    /**
     * @param list<string> $hiddenSiteIds
     */
    public function findLatestDocumentLabel(string $documentId, array $hiddenSiteIds = []): ?string
    {
        $label = $this->entryQuery(HistoryFilter::create(documentId: $documentId, includeTechnical: true)->withHiddenSites($hiddenSiteIds))
            ->select('e.document_label')
            ->andWhere('e.document_label IS NOT NULL')
            ->orderBy('e.sequence_number', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        return $label === false ? null : $label;
    }

    /**
     * The matching entries, joined with their changesets
     */
    private function entryQuery(HistoryFilter $filter): QueryBuilder
    {
        $query = $this->dbal->createQueryBuilder()
            ->from($this->tables->entry, 'e')
            ->innerJoin('e', $this->tables->changeset, 'c', 'c.id = e.changeset_id');
        $this->restrictEntries($query, $filter);
        $this->restrictDates($query, $filter);
        return $query;
    }

    /**
     * The changesets with at least one matching entry. The subquery is compared with a value on purpose: MariaDB turns
     * EXISTS and IN into a join, and then reads the whole history before it can sort it.
     */
    private function changesetQuery(HistoryFilter $filter): QueryBuilder
    {
        $entries = $this->dbal->createQueryBuilder()
            ->select('1')
            ->from($this->tables->entry, 'e')
            ->where('e.changeset_id = c.id')
            ->setMaxResults(1);
        $this->restrictEntries($entries, $filter);
        $query = $this->dbal->createQueryBuilder()
            ->from($this->tables->changeset, 'c')
            ->where('(' . $entries->getSQL() . ') = 1')
            ->setParameters($entries->getParameters(), $entries->getParameterTypes());
        $this->restrictDates($query, $filter);
        return $query;
    }

    /**
     * Expects the entries as "e", and the changesets as "c" if a person is filtered for
     */
    private function restrictEntries(QueryBuilder $query, HistoryFilter $filter): void
    {
        if (!$filter->includeTechnical) {
            $query->andWhere('e.is_technical = 0');
        }
        if ($filter->personId !== null) {
            $query->andWhere('(e.author_id = :personId OR c.user_id = :personId)')->setParameter('personId', $filter->personId);
        }
        if ($filter->dimension !== null) {
            $query->andWhere('e.dimensions LIKE :dimension')->setParameter('dimension', '%"' . $filter->dimension . '"%');
        }
        if ($filter->siteId !== null) {
            $query->andWhere('e.site_id = :siteId')->setParameter('siteId', $filter->siteId);
        }
        if ($filter->hiddenSiteIds !== []) {
            $query->andWhere('(e.site_id IS NULL OR e.site_id NOT IN (:hiddenSiteIds))')
                ->setParameter('hiddenSiteIds', $filter->hiddenSiteIds, ArrayParameterType::STRING);
        }
        if ($filter->documentId !== null) {
            $query->andWhere('e.document_id = :documentId')->setParameter('documentId', $filter->documentId);
        }
    }

    private function restrictDates(QueryBuilder $query, HistoryFilter $filter): void
    {
        if ($filter->fromDate() !== null) {
            $query->andWhere('c.recorded_at >= :from')->setParameter('from', self::formatDate($filter->fromDate()));
        }
        if ($filter->untilDate() !== null) {
            $query->andWhere('c.recorded_at < :until')->setParameter('until', self::formatDate($filter->untilDate()));
        }
    }

    /**
     * @return list<Entry> oldest first
     */
    private function fetchEntries(QueryBuilder $query): array
    {
        $rows = $query
            ->select('e.*')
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
            siteId: $row['site_id'],
        ), $rows);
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
