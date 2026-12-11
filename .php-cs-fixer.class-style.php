<?php

declare(strict_types=1);

return [
    'class_attributes_separation' => ['elements' => ['method' => 'one']],
    'ordered_class_elements' => [
        'order' => [
            'use_trait',
            'case',
            'constant_public',
            'constant_protected',
            'constant_private',
            'property_public',
            'property_protected',
            'property_private',
            'construct',
            'destruct',
            'magic',
            'phpunit',
            'method_public_static',
            'method_public',
            'method_protected',
            'method_private',
        ],
    ],
];
