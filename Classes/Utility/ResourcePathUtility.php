<?php

declare(strict_types=1);

namespace WapplerSystems\WsScss\Utility;

use TYPO3\CMS\Core\Package\Exception\UnknownPackageException;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Resolves a resource identifier to an absolute file system path.
 *
 * The SCSS compiler needs a real file on disk (scssphp resolves @import and
 * url() relative to it), so the System Resource API of TYPO3 v14 -- which only
 * offers the contents and a public URI of a resource -- is not enough here.
 *
 * Since v14 the PageRenderer stores every page.includeCSS entry under its
 * normalised identifier, i.e. "EXT:ext_key/Resources/Public/x.scss" arrives in
 * the render-preProcess hook as "PKG:vendor/package:Resources/Public/x.scss".
 * Handing such a PKG: identifier to GeneralUtility::getFileAbsFileName() works,
 * but triggers "Resolving absolute file system path from a package resource is
 * deprecated" on every frontend request. PKG: identifiers are therefore
 * resolved here via the package manager -- with the same result as the core
 * (package path + relative path) and the same validation of the relative path.
 * Everything else (EXT:, relative and absolute paths) still goes through
 * getFileAbsFileName(), which does not raise a deprecation for those.
 */
final class ResourcePathUtility
{
    private const PACKAGE_RESOURCE_PREFIX = 'PKG:';

    /**
     * @return string Absolute path, or an empty string if the identifier can not be resolved
     *                (same contract as GeneralUtility::getFileAbsFileName())
     */
    public static function getAbsolutePath(string $identifier): string
    {
        if (!str_starts_with($identifier, self::PACKAGE_RESOURCE_PREFIX)) {
            return GeneralUtility::getFileAbsFileName($identifier);
        }

        $parts = explode(':', $identifier);
        if (count($parts) !== 3) {
            return '';
        }
        [, $packageKey, $relativePath] = $parts;
        if ($relativePath === ''
            || str_starts_with($relativePath, '/')
            || !GeneralUtility::validPathStr($relativePath)
        ) {
            return '';
        }

        try {
            $package = GeneralUtility::makeInstance(PackageManager::class)->getPackage($packageKey);
        } catch (UnknownPackageException) {
            return '';
        }

        return $package->getPackagePath() . $relativePath;
    }
}
