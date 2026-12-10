<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Docshots for content elements',
    'description' => 'Generates all variants of content elements and renders RST/Gherkin docshot instructions for frontend and backend screenshots.',
    'category' => 'be',
    'author' => '4Viewture GmbH',
    'state' => 'beta',
    'version' => '13.5.0',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-14.99.99',
        ],
        'conflicts' => [],
        'suggests' => [
            'fluid_styled_content' => '',
        ],
    ],
];
