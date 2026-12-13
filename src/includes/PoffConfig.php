<?php
/**
 * PoffConfig
 * Model/utility for reading or creating a poff.config.json file
 * with lightweight folder metadata and a first-level tree listing.
 */

require_once __DIR__ . '/PoffConfig/bootstrap.php';

class PoffConfig
{
    public const MAX_FOLDER_TREE_ITEMS = 5000;
    public const MAX_FOLDER_DIRECTORY_ENTRIES = 5000;
    public const MAX_FOLDER_CONFIG_BYTES = 8388608;
    public const MAX_FOLDER_TOTAL_CONFIG_BYTES = 33554432;
    public const MAX_FOLDER_TREE_DEPTH = 24;
    public const MAX_LAYOUT_TEXT_FILE_BYTES = 2097152;
    public const MAX_LAYOUT_ASSET_BYTES = 536870912;

    private const DEFAULT_LAYOUT_FOLDER = '.layout';
    private const EDIT_ONLY_TREE_ENTRIES = ['.layout'];
    private const LAYOUT_TEMPLATE_FILE = 'template.hbs';
    private const LAYOUT_STYLE_FILE = 'style.css';
    private const LAYOUT_SCRIPT_FILE = 'script.js';
    private const WORK_SECTION_TEMPLATE_FILE = 'work.hbs';
    private const WORKS_SECTION_TEMPLATE_FILE = 'works.hbs';

    use PoffConfigLayoutHelpers;
    use PoffConfigCoreHelpers;
    use PoffConfigLayoutFileHelpers;
    use PoffConfigLayoutViewHelpers;
    use PoffConfigLayoutCollectionHelpers;
    use PoffConfigPromptHelpers;
}

require_once __DIR__ . '/NodeMutationRecovery.php';
require_once __DIR__ . '/RemoteReferenceMoveRecovery.php';
require_once __DIR__ . '/GeneratedWorkRecovery.php';
require_once __DIR__ . '/LayoutMutationRecovery.php';
require_once __DIR__ . '/ParentTreeSyncRecovery.php';
