<?php

declare(strict_types=1);

namespace FourViewture\Docshots\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Configuration\Event\AfterTcaCompilationEvent;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Event\AlterTableDefinitionStatementsEvent;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Marks sample records of other tables (defaults.records, e.g. a news) like EXT:styleguide does:
 * every table of the extension configuration "recordTables" gets the column tx_docshots_key
 * (database + passthrough TCA), so docshots finds and cleans up its own records by key.
 */
final class RecordTables
{
    public const COLUMN = 'tx_docshots_key';

    public function __construct(private readonly ExtensionConfiguration $extensionConfiguration) {}

    #[AsEventListener('docshots/record-tables-schema')]
    public function addColumns(AlterTableDefinitionStatementsEvent $event): void
    {
        foreach ($this->tables() as $table) {
            $event->addSqlData(sprintf(
                "CREATE TABLE %s (\n\t%s varchar(255) DEFAULT '' NOT NULL,\n\tKEY docshots_key (%s)\n);",
                $table,
                self::COLUMN,
                self::COLUMN
            ));
        }
    }

    #[AsEventListener('docshots/record-tables-tca')]
    public function addTca(AfterTcaCompilationEvent $event): void
    {
        $tca = $event->getTca();
        foreach ($this->tables() as $table) {
            if (isset($tca[$table]['columns']) && !isset($tca[$table]['columns'][self::COLUMN])) {
                // passthrough: invisible in the backend, writable by the DataHandler
                $tca[$table]['columns'][self::COLUMN] = ['config' => ['type' => 'passthrough']];
            }
        }
        $event->setTca($tca);
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        try {
            $list = (string)($this->extensionConfiguration->get('docshots', 'recordTables') ?? '');
        } catch (\Throwable) {
            $list = 'tx_news_domain_model_news';
        }
        $tables = GeneralUtility::trimExplode(',', $list, true);
        return array_values(array_filter($tables, static fn (string $table): bool => (bool)preg_match('/^[a-z0-9_]+$/', $table)));
    }
}
