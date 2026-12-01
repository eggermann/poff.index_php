<?php
return [
    'model' => [
        'type' => 'converter',
        'name' => 'Converter',
        'accepts' => ['image/tiff', 'image/*'],
        'outputs' => ['image/webp', 'image/jpeg', 'image/png'],
        'formats' => ['webp', 'jpeg', 'png'],
        'engine' => 'imagemagick',
        'description' => 'Converts incoming files into browser-readable PageOff Works.',
        'defaults' => [
            'quality' => 'default',
            'format' => 'webp',
            'saveMode' => 'new-hidden-work',
            'hiddenByDefault' => true,
        ],
        'ui' => [
            'quality' => [
                'type' => 'select',
                'label' => 'Quality',
                'options' => ['preview', 'default', 'archival', 'small-web'],
            ],
            'format' => [
                'type' => 'select',
                'label' => 'Output format',
                'options' => ['webp', 'jpeg', 'png'],
            ],
            'saveMode' => [
                'type' => 'select',
                'label' => 'Save mode',
                'options' => ['new-hidden-work', 'temporary-preview-only'],
            ],
        ],
    ],
    'mimes' => [],
    'template' => (string) file_get_contents(__DIR__ . '/templates/converter/default/template.hbs'),
];
