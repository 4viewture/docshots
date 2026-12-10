<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Thin wrapper around DataHandler and docshot record lookups.
 */
final class DataHandlerRunner
{
    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @return array<string, int> NEW id => uid
     */
    public function process(array $data, array $cmd = []): array
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, $cmd);
        $dataHandler->process_datamap();
        $dataHandler->process_cmdmap();
        if ($dataHandler->errorLog !== []) {
            throw new \RuntimeException("DataHandler errors:\n" . implode("\n", $dataHandler->errorLog), 1760620401);
        }
        return array_map('intval', $dataHandler->substNEWwithIDs);
    }

    /**
     * @return array{uid: int, pid: int, hidden: int, hash: string}|null
     */
    public function findByKey(string $table, string $key): ?array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $fields = ['uid', 'pid', 'hidden'];
        if ($table === 'tt_content') {
            $fields[] = 'tx_docshots_hash';
        }
        $row = $queryBuilder->select(...$fields)
            ->from($table)
            ->where($queryBuilder->expr()->eq('tx_docshots_key', $queryBuilder->createNamedParameter($key)))
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        if ($row === false) {
            return null;
        }
        return [
            'uid' => (int)$row['uid'],
            'pid' => (int)$row['pid'],
            'hidden' => (int)$row['hidden'],
            'hash' => (string)($row['tx_docshots_hash'] ?? ''),
        ];
    }

    /**
     * @return array<string, array{uid: int, hidden: int}> key => record
     */
    public function findElementsWithPrefix(string $prefix): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $rows = $queryBuilder->select('uid', 'hidden', 'tx_docshots_key')
            ->from('tt_content')
            ->where($queryBuilder->expr()->like(
                'tx_docshots_key',
                $queryBuilder->createNamedParameter($queryBuilder->escapeLikeWildcards($prefix) . '%')
            ))
            ->executeQuery()
            ->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(string)$row['tx_docshots_key']] = ['uid' => (int)$row['uid'], 'hidden' => (int)$row['hidden']];
        }
        return $result;
    }

    /**
     * @return list<int> uids of the file references of a record
     */
    public function findFileReferences(string $table, int $uid): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        return array_map('intval', $queryBuilder->select('uid')
            ->from('sys_file_reference')
            ->where(
                $queryBuilder->expr()->eq('tablenames', $queryBuilder->createNamedParameter($table)),
                $queryBuilder->expr()->eq('uid_foreign', $queryBuilder->createNamedParameter($uid, \TYPO3\CMS\Core\Database\Connection::PARAM_INT))
            )
            ->executeQuery()
            ->fetchFirstColumn());
    }

    /**
     * @return list<int> uids of the inline children of a record (foreign_field relation)
     */
    public function findInlineChildren(string $table, string $foreignField, int $parentUid): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        return array_map('intval', $queryBuilder->select('uid')
            ->from($table)
            ->where($queryBuilder->expr()->eq($foreignField, $queryBuilder->createNamedParameter($parentUid, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchFirstColumn());
    }

    /**
     * Sample records of a table that docshots created (tx_docshots_key starts with $prefix).
     *
     * @return array<string, int> key => uid
     */
    public function findKeyedRecords(string $table, string $prefix): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $rows = $queryBuilder->select('uid', 'tx_docshots_key')
            ->from($table)
            ->where($queryBuilder->expr()->like(
                'tx_docshots_key',
                $queryBuilder->createNamedParameter($queryBuilder->escapeLikeWildcards($prefix) . '%')
            ))
            ->executeQuery()
            ->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(string)$row['tx_docshots_key']] = (int)$row['uid'];
        }
        return $result;
    }

    public function pageExists(int $uid): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        return (bool)$queryBuilder->count('uid')
            ->from('pages')
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();
    }
}
