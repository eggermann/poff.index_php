<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../Core/Host.php';

function cmsHandleHostAction(string $root, ?string $raw = null): void
{
    header('Cache-Control: no-store');
    cmsEditRequirePost('Host');
    if (!cmsRequestOriginIsAllowed()) {
        cmsJsonResponse(['error' => 'Cross-origin request denied.'], 403);
    }
    $limit = 8192;
    $raw ??= (string) file_get_contents('php://input', false, null, 0, $limit + 1);
    $input = cmsDecodeEditJsonBody($raw, $limit);
    if (!empty($input['__poffRequestTooLarge']) || !empty($input['__poffRequestTooComplex'])) {
        cmsJsonResponse(['error' => 'Host request too large.'], 413);
    }
    try {
        $result = PoffHost::execute(
            $root, $input, static fn(): bool => cmsIsEditorAuthenticated($root),
            (string) ($_SERVER['HTTP_X_POFF_CURATOR'] ?? ''),
            (string) ($_SERVER['HTTP_X_POFF_RECEIPT'] ?? '')
        );
        cmsJsonResponse(['ok' => true] + $result);
    } catch (DomainException $error) {
        cmsJsonResponse(['error' => $error->getMessage()], $error->getCode());
    } catch (LengthException) {
        cmsJsonResponse(['error' => 'Host limit reached.'], 413);
    } catch (Throwable) {
        cmsJsonResponse(['error' => 'Host unavailable.'], 503);
    }
}
