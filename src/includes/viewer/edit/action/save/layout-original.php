<?php

function cmsEditSaveOriginalLayoutFiles(array $layout): array
{
    $files = [];
    foreach (['originalTemplate' => 'template', 'originalCss' => 'css', 'originalJs' => 'js'] as $field => $file) {
        if (array_key_exists($field, $layout)) {
            $files[$file] = (string) $layout[$field];
        }
    }
    return $files;
}
