<?php

defined('TYPO3') or die();

\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTCAcolumns('pages', [
    'tx_docshots_key' => [
        'config' => ['type' => 'passthrough'],
    ],
]);
