<?php

declare(strict_types=1);

namespace Kiltau\History\Projection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Dbal\DbalSchemaDiff;
use Neos\ContentRepository\Dbal\DbalSchemaFactory;
use Neos\Flow\Annotations as Flow;

/**
 * Names and schema of the tables this projection owns.
 *
 * @internal
 */
#[Flow\Proxy(false)]
final readonly class HistoryTables
{
    private function __construct(
        /** One row per publish, or per command that changed the live workspace directly */
        public string $changeset,
        /** One row per node event on the live workspace */
        public string $entry,
        /** Current state of the live nodes, needed to know the values before a change */
        public string $node,
    ) {
    }

    public static function forContentRepository(ContentRepositoryId $contentRepositoryId): self
    {
        $prefix = sprintf('cr_%s_p_kiltau_history', $contentRepositoryId->value);
        return new self($prefix . '_changeset', $prefix . '_entry', $prefix . '_node');
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return [$this->changeset, $this->entry, $this->node];
    }

    /**
     * @return array<string>
     */
    public function requiredSqlStatements(Connection $dbal): array
    {
        $platform = $dbal->getDatabasePlatform();
        return DbalSchemaDiff::determineRequiredSqlStatements($dbal, DbalSchemaFactory::createSchemaWithTables($dbal, [
            $this->changesetTable($platform),
            $this->entryTable($platform),
            $this->nodeTable($platform),
        ]));
    }

    private function changesetTable(AbstractPlatform $platform): Table
    {
        $table = new Table($this->changeset, [
            self::asciiColumn('id', 40, $platform),
            self::column('sequence_number', Types::BIGINT),
            self::column('recorded_at', Types::DATETIME_IMMUTABLE),
            self::asciiColumn('user_id', 64, $platform)->setNotnull(false),
            DbalSchemaFactory::columnForWorkspaceName('source_workspace', $platform)->setNotnull(false),
        ]);
        $table->setPrimaryKey(['id']);
        // the order of the list, also within a date range
        $table->addIndex(['recorded_at', 'sequence_number']);
        return $table;
    }

    private function entryTable(AbstractPlatform $platform): Table
    {
        $table = new Table($this->entry, [
            self::column('sequence_number', Types::BIGINT),
            self::asciiColumn('changeset_id', 40, $platform),
            self::asciiColumn('kind', 20, $platform),
            DbalSchemaFactory::columnForNodeAggregateId('node_aggregate_id', $platform)->setNotnull(false),
            DbalSchemaFactory::columnForNodeTypeName('node_type', $platform)->setNotnull(false),
            self::column('is_tethered', Types::BOOLEAN),
            self::column('is_technical', Types::BOOLEAN),
            DbalSchemaFactory::columnForGenericText('label', $platform)->setNotnull(false),
            DbalSchemaFactory::columnForNodeAggregateId('site_id', $platform)->setNotnull(false),
            DbalSchemaFactory::columnForNodeAggregateId('document_id', $platform)->setNotnull(false),
            DbalSchemaFactory::columnForGenericText('document_label', $platform)->setNotnull(false),
            DbalSchemaFactory::columnForGenericText('dimensions', $platform),
            self::asciiColumn('author_id', 64, $platform)->setNotnull(false),
            self::column('edited_at', Types::DATETIME_IMMUTABLE)->setNotnull(false),
            DbalSchemaFactory::columnForGenericText('changes', $platform),
        ]);
        $table->setPrimaryKey(['sequence_number']);
        $table->addIndex(['changeset_id', 'site_id']);
        $table->addIndex(['site_id', 'author_id']);
        $table->addIndex(['document_id']);
        $table->addIndex(['node_aggregate_id']);
        $table->addIndex(['author_id']);
        return $table;
    }

    private function nodeTable(AbstractPlatform $platform): Table
    {
        $table = new Table($this->node, [
            DbalSchemaFactory::columnForNodeAggregateId('node_aggregate_id', $platform),
            DbalSchemaFactory::columnForDimensionSpacePointHash('origin_hash', $platform),
            DbalSchemaFactory::columnForGenericText('origin', $platform),
            DbalSchemaFactory::columnForNodeAggregateId('parent_id', $platform)->setNotnull(false),
            DbalSchemaFactory::columnForNodeTypeName('node_type', $platform),
            DbalSchemaFactory::columnForGenericString('name', $platform)->setLength(255)->setNotnull(false),
            self::column('is_tethered', Types::BOOLEAN),
            self::column('is_removed', Types::BOOLEAN),
            DbalSchemaFactory::columnForGenericText('properties', $platform),
            DbalSchemaFactory::columnForGenericText('node_references', $platform),
        ]);
        $table->setPrimaryKey(['node_aggregate_id', 'origin_hash']);
        $table->addIndex(['parent_id']);
        return $table;
    }

    private static function column(string $name, string $type): Column
    {
        return (new Column($name, Type::getType($type)))->setNotnull(true);
    }

    private static function asciiColumn(string $name, int $length, AbstractPlatform $platform): Column
    {
        $column = self::column($name, Types::STRING)->setLength($length);
        if ($platform instanceof AbstractMySQLPlatform) {
            $column->setPlatformOption('charset', 'ascii')->setPlatformOption('collation', 'ascii_general_ci');
        }
        return $column;
    }
}
