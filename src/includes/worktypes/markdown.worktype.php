<?php
return [
    'model' => ['type' => 'text', 'syntax' => 'text/markdown'],
    'label' => 'Markdown',
    'extensions' => ['md', 'markdown'],
    'mimes' => ['text/markdown'],
    'template' => (string) file_get_contents(__DIR__ . '/templates/markdown.hbs'),
];
