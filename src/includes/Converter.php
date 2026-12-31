<?php
declare(strict_types=1);

require_once __DIR__ . '/MediaType.php';
require_once __DIR__ . '/PoffConfig.php';
require_once __DIR__ . '/NodeIdentity.php';
require_once __DIR__ . '/worktypes/templates/converter/image-policy.php';
require_once __DIR__ . '/worktypes/templates/converter/peer-auth.php';
require_once __DIR__ . '/worktypes/templates/converter/text-operation.php';
require_once __DIR__ . '/worktypes/templates/converter/image-operation.php';

require_once __DIR__ . '/Converter/StarterAssets.php';
require_once __DIR__ . '/Converter/Discovery.php';
require_once __DIR__ . '/Converter/Installation.php';
require_once __DIR__ . '/Converter/Identity.php';
require_once __DIR__ . '/Converter/Execution.php';
require_once __DIR__ . '/Converter/Trust.php';
require_once __DIR__ . '/Converter/Persistence.php';
require_once __DIR__ . '/Converter/Remote.php';
require_once __DIR__ . '/Converter/Engines/Image.php';
require_once __DIR__ . '/Converter/Engines/Text.php';
require_once __DIR__ . '/Converter/Definition.php';

class Converter
{
    private const SOURCE_DIRECTORY = __DIR__;
    private const INSTALL_STAGE_PREFIX = '.poff-converter-';
    private const MAX_DEFINITION_JSON_BYTES = 1048576;
    private const MAX_TEMPLATE_PACKAGE_FILE_BYTES = ConverterStarterAssets::MAX_BYTES;
    private const MAX_TRUSTED_PHP_IMPLEMENTATION_BYTES = 2097152;
    public const MAX_SOURCE_BYTES = 104857600;
    public const MAX_REMOTE_REQUEST_BYTES = 150000000;
    private const MAX_TRUSTED_PHP_SECONDS = 30;
    private const MAX_REMOTE_OUTPUT_BYTES = self::MAX_SOURCE_BYTES;
    private const MAX_REMOTE_JSON_BYTES = 150000000;

    use ConverterDiscovery;
    use ConverterInstallation;
    use ConverterIdentity;
    use ConverterExecution;
    use ConverterTrust;
    use ConverterPersistence;
    use ConverterRemote;
    use ConverterEnginesImage;
    use ConverterEnginesText;
    use ConverterDefinition;
}
