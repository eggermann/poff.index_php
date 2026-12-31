<?php
declare(strict_types=1);

// Copied outside the disposable consumer's web root and loaded by FastCGI only.
// Only the runner can arm a checkpoint, never an HTTP parameter.
if (is_file(__DIR__ . '/interrupt-file')) {
    $GLOBALS['__poff_move_after_rename'] = static function (int $count): void {
        if ($count === 1) {
            http_response_code(503);
            exit('interrupted-file');
        }
    };
}
if (is_file(__DIR__ . '/interrupt-mount')) {
    $GLOBALS['__poff_reference_move_after_destination_commit'] = static function (): void {
        http_response_code(503);
        exit('interrupted-mount');
    };
}
