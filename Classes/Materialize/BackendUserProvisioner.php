<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Creates (or updates) the backend user the docshot runner logs in with.
 * The password is hashed by the DataHandler.
 */
final class BackendUserProvisioner
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly DataHandlerRunner $dataHandler,
    ) {}

    /**
     * True if the user exists and was not created by docshots (its password must not be reset).
     */
    public function isForeignUser(string $username): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $realName = $queryBuilder->select('realName')
            ->from('be_users')
            ->where($queryBuilder->expr()->eq('username', $queryBuilder->createNamedParameter($username)))
            ->executeQuery()
            ->fetchOne();
        return $realName !== false && $realName !== 'Docshots';
    }

    /**
     * @return 'created'|'updated'|'unchanged'
     */
    public function ensure(string $username, string $password, bool $admin, string $language, bool $resetPassword): string
    {
        if ($username === '') {
            throw new \RuntimeException('No backend username configured (--be-user / DOCSHOTS_BE_USER).', 1760620601);
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $uid = $queryBuilder->select('uid')
            ->from('be_users')
            ->where($queryBuilder->expr()->eq('username', $queryBuilder->createNamedParameter($username)))
            ->executeQuery()
            ->fetchOne();

        $fields = [
            'admin' => $admin ? 1 : 0,
            'disable' => 0,
            'lang' => $language === '' ? 'default' : $language,
            'realName' => 'Docshots',
        ];

        if ($uid === false) {
            if ($password === '') {
                throw new \RuntimeException('A password is required to create the backend user (--be-password / DOCSHOTS_BE_PASSWORD).', 1760620602);
            }
            $this->dataHandler->process(['be_users' => ['NEW_user' => ['pid' => 0, 'username' => $username, 'password' => $password] + $fields]]);
            return 'created';
        }

        if ($resetPassword && $password !== '') {
            $fields['password'] = $password;
            $this->dataHandler->process(['be_users' => [(int)$uid => $fields]]);
            return 'updated';
        }
        $this->dataHandler->process(['be_users' => [(int)$uid => $fields]]);
        return 'unchanged';
    }
}
