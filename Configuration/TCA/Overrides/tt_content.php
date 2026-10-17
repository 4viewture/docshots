<?php

defined('TYPO3') or die();

// Passthrough columns: invisible in the backend, but writable by the DataHandler.
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTCAcolumns('tt_content', [
    'tx_docshots_key' => [
        'config' => ['type' => 'passthrough'],
    ],
    'tx_docshots_hash' => [
        'config' => ['type' => 'passthrough'],
    ],
]);
