<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/worktypes/templates/converter/convert-pageoff-remote-text/converter.php';
require_once __DIR__ . '/../src/includes/worktypes/templates/converter/convert-text-editor/converter.php';
require_once __DIR__ . '/../src/includes/worktypes/templates/converter/convert-pageoff-remote-image/converter.php';

function imageParity(string $root): array
{
    $input = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    file_put_contents($root . '/source.png', $input);
    $folder = $root . '/tools/image';
    mkdir($folder, 0700, true);
    file_put_contents($folder . '/poff.config.json', json_encode([
        'id' => 'image-work', 'work' => ['type' => 'converter', 'capabilities' => ['converter' => [
            'name' => 'image', 'engine' => 'imagemagick', 'imageProfile' => 'legacy-remote',
            'accepts' => ['image/png'], 'outputs' => ['image/png', 'image/jpeg', 'image/webp'],
            'formats' => ['png', 'jpeg', 'webp'], 'network' => ['publish' => true],
        ]]],
    ]));
    $results = [];
    foreach (['png', 'jpeg', 'webp'] as $format) foreach (['preview', 'default', 'archival', 'small-web'] as $quality) {
        $payload = [
            'source' => ['path' => 'source.png', 'name' => 'source.png', 'mimeType' => 'image/png', 'bodyBase64' => base64_encode($input)],
            'converter' => ['id' => 'converter/convert-pageoff-remote-image', 'format' => $format, 'quality' => $quality],
            'target' => ['saveAs' => 'result.' . $format],
        ];
        $legacy = pageoffRemoteImageConverterHandle($payload);
        $payload['converter']['id'] = 'converter/image';
        $local = Converter::convert($payload, $root);
        $offered = Converter::convertOffered($payload, $root);
        $results[] = ['legacy' => $legacy['output'] ?? $legacy, 'local' => $local['output'] ?? $local, 'offered' => $offered['output'] ?? $offered];
    }
    return $results;
}

$root = sys_get_temp_dir() . '/poff-legacy-parity-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$results = [];
try {
    foreach (['txt', 'json', 'html', 'md'] as $extension) file_put_contents($root . '/draft.' . $extension, 'original');
    if (($argv[1] ?? '') === 'image') {
        $results = imageParity($root);
    } else foreach ([
        ['remote-text', 'html', '22px'], ['remote-text', 'txt', '14px'],
        ['remote-text', 'html', '16px;background:url(https://bad.example/)'],
        ['editor', 'html', '16px'], ['editor', 'txt', '16px'], ['editor', 'json', '16px'], ['editor', 'md', '16px'], ['editor', 'source', '16px'], ['editor', 'txt', 'empty'],
    ] as [$profile, $format, $font]) {
        $extension = $format === 'source' ? 'json' : $format;
        $payload = [
            'source' => ['path' => 'draft.' . $extension, 'name' => 'draft.' . $extension, 'mimeType' => $extension === 'json' ? 'application/json' : 'text/plain'],
            'converter' => ['id' => $profile === 'editor' ? 'converter/convert-text-editor' : 'converter/convert-pageoff-remote-text', 'format' => $format, 'fontSize' => $font, 'label' => 'Convert Text Editor'],
            'editor' => ['content' => $font === 'empty' ? '' : "<hello> & world\n{\"draft\":true}"],
            'target' => ['saveAs' => 'result.' . $extension],
        ];
        $legacy = $profile === 'editor' ? textEditorConverterHandle($payload) : pageoffRemoteTextConverterHandle($payload);
        $record = ['legacy' => $legacy['output'] ?? $legacy];
        if (($argv[1] ?? '') === 'canonical') {
            $folder = $root . '/tools/' . $profile;
            if (!is_dir($folder)) mkdir($folder, 0700, true);
            file_put_contents($folder . '/poff.config.json', json_encode([
                'id' => $profile . '-work',
                'work' => ['type' => 'converter', 'capabilities' => ['converter' => [
                    'name' => $profile, 'label' => 'Convert Text Editor', 'engine' => 'text-copy', 'textProfile' => $profile,
                    'accepts' => ['text/*', 'application/json'], 'outputs' => ['text/html', 'text/plain', 'application/json', 'text/markdown'],
                    'formats' => ['html', 'txt', 'json', 'md'], 'network' => ['publish' => true],
                ]]],
            ]));
            $payload['converter']['id'] = 'converter/' . $profile;
            $local = Converter::convert($payload, $root);
            $record['local'] = $local['output'] ?? $local;
            $payload['source']['bodyBase64'] = base64_encode('original');
            $offered = Converter::convertOffered($payload, $root);
            $record['offered'] = $offered['output'] ?? $offered;
        }
        $results[] = $record;
    }
    echo json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($root);
}
