<?php

// Lines for the panel's own activity log.
return [
    'user' => [
        'zrzur' => [
            'link' => 'Connected the Zrzur account :name',
            'unlink' => 'Disconnected the Zrzur account :name',
        ],
    ],
    'server' => [
        'zrzurbot' => [
            'rule-create' => 'Message about this server set up: :name',
            'rule-update' => 'Message about this server changed: :name',
            'rule-delete' => 'Message about this server deleted: :name',
            'bot' => 'Own bot connected: :name',
            'bot-removed' => 'Own bot removed: :name',
        ],
    ],
];
