<?php

namespace WapplerSystems\WsScss;

use League\Uri\Uri;
use Psr\EventDispatcher\EventDispatcherInterface;
use ScssPhp\ScssPhp\Exception\SassException;
use ScssPhp\ScssPhp\Importer\CanonicalizeContext;
use ScssPhp\ScssPhp\Importer\ImportContext;
use ScssPhp\ScssPhp\OutputStyle;
use ScssPhp\ScssPhp\Util\Path;
use ScssPhp\ScssPhp\Value\SassColor;
use ScssPhp\ScssPhp\Value\SassNumber;
use ScssPhp\ScssPhp\Value\SassString;
use ScssPhp\ScssPhp\Value\Value;
use ScssPhp\ScssPhp\ValueConverter;
use TYPO3\CMS\Core\Cache\Backend\FileBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Log\Logger;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;
use WapplerSystems\WsScss\Event\AfterScssCompilationEvent;
use WapplerSystems\WsScss\Importer\ExtensionFilesystemImporter;
use WapplerSystems\WsScss\Importer\FilesystemImporter;
use WapplerSystems\WsScss\Importer\VariableFilesystemImporter;

class Compiler
{

    /**
     * @param $scssContent
     * @param $variables
     * @param null $cssFilename
     * @param bool $useSourceMap
     * @param string $outputStyle
     * @return string
     * @throws FileDoesNotExistException
     * @throws NoSuchCacheException
     * @throws SassException
     */
    public static function compileSassString($scssContent, $variables, $cssFilename = null, bool $useSourceMap = false, ?OutputStyle $outputStyle = null): string
    {
        if ($outputStyle === null) {
            $outputStyle = OutputStyle::COMPRESSED;
        }

        $hash = sha1($scssContent);
        $tempScssFilePath = 'typo3temp/assets/scss/' . $hash . '.scss';
        $absoluteTempScssFilePath = GeneralUtility::getFileAbsFileName($tempScssFilePath);

        if (!file_exists($absoluteTempScssFilePath)) {
            GeneralUtility::mkdir_deep(dirname($absoluteTempScssFilePath));
            GeneralUtility::writeFile($absoluteTempScssFilePath, $scssContent);
        }

        return self::compileFile($tempScssFilePath, $variables, $cssFilename, $useSourceMap, $outputStyle);
    }


    /**
     * @param string $scssFilePath
     * @param array $variables
     * @param string|null $cssFilePath
     * @param bool $useSourceMap
     * @param OutputStyle|null $outputStyle
     * @return string the compiled css file as path
     * @throws FileDoesNotExistException
     * @throws NoSuchCacheException
     * @throws SassException
     */
    public static function compileFile(string $scssFilePath, array $variables, ?string $cssFilePath = null, bool $useSourceMap = false, ?OutputStyle $outputStyle = null): string
    {
        if ($outputStyle === null) {
            $outputStyle = OutputStyle::COMPRESSED;
        }
        $scssFilePath = GeneralUtility::getFileAbsFileName($scssFilePath);
        $variablesHash = hash('md5', implode(',', $variables) . $scssFilePath);
        $sitePath = Environment::getPublicPath() . '/';

        if (!file_exists($scssFilePath)) {
            throw new FileDoesNotExistException($scssFilePath);
        }

        if ($cssFilePath === null) {
            // no target filename -> auto

            $pathInfo = pathinfo($scssFilePath);
            $filename = $pathInfo['filename'];
            $outputDir = 'typo3temp/assets/css/';


            $outputDir = str_ends_with($outputDir, '/') ? $outputDir : $outputDir . '/';
            if (!strcmp(substr($outputDir, 0, 4), 'EXT:')) {
                [$extKey, $script] = explode('/', substr($outputDir, 4), 2);
                if ($extKey && ExtensionManagementUtility::isLoaded($extKey)) {
                    $extPath = ExtensionManagementUtility::extPath($extKey);
                    $outputDir = substr($extPath, \strlen($sitePath)) . $script;
                }
            }

            $cssFilePath = $outputDir . $filename . ($variablesHash ? '_' . $variablesHash : '') . '.css';
        }

        /** @var FileBackend $cache */
        $cache = GeneralUtility::makeInstance(CacheManager::class)->getCache('ws_scss');

        // The cache key must fold in every parameter that can make two calls
        // for the SAME $scssFilePath produce different output (cssFilePath,
        // sourceMap, outputStyle, variables) -- previously only $scssFilePath
        // was part of the key while these were only mixed into the compared
        // VALUE below, so two callers compiling the same file with e.g.
        // different sourceMap settings (a `[{$liveMode}]`-style TypoScript
        // condition) shared one cache slot and thrashed each other.
        $cacheKey = hash('sha1', $scssFilePath . '|' . $cssFilePath . '|' . ($useSourceMap ? '1' : '0') . '|' . $outputStyle->value . '|' . implode(',', $variables));

        // See trustCacheWithoutRevalidation() docblock: when true (the
        // default), a cache hit is trusted unconditionally -- no scssphp
        // Compiler/importers get built, no file is read, no hash gets
        // recomputed. This removes the per-request cost of
        // calculateContentHash() (a full @import-tree walk: file_get_contents
        // + sha1 per file, plus filesystem stat probing per @import via the
        // importer chain) that previously ran on EVERY call, hit or miss.
        $trust = self::trustCacheWithoutRevalidation();

        // A cache entry only says "this output is up to date", not that it is
        // still on disk. typo3temp/ gets wiped by deployments, core updates and
        // the Install Tool's "Remove Temporary Assets", while this cache
        // survives a cache:flush (NonFlushableFileBackend) -- without this
        // check the stale entry kept returning a path to a missing file, and
        // TYPO3 v14 answered every page with CanNotResolveSystemResourceException.
        $absoluteCssFilePath = GeneralUtility::getFileAbsFileName($cssFilePath);
        $outputExists = $absoluteCssFilePath !== '' && is_file($absoluteCssFilePath);

        if ($trust && $outputExists && $cache->has($cacheKey)) {
            return $cssFilePath;
        }

        $absoluteFilePath = dirname($scssFilePath);
        $relativeFilePath = PathUtility::getAbsoluteWebPath($absoluteFilePath);
        $visualImportPath = dirname($scssFilePath);

        // Only the importer chain is needed for calculateContentHash() below
        // (in non-trust mode) -- the full scssphp Compiler object is built
        // further down, only once we know a real (re)compile is happening.
        $importers = [
            new ExtensionFilesystemImporter($visualImportPath),
            //new VariableFilesystemImporter($absoluteFilePath, $scssCompiler),
            new FilesystemImporter($absoluteFilePath)
        ];
        $importResolver = new ImportResolver($importers);

        $calculatedContentHash = null;
        if (!$trust) {
            // Path::toUri() creates a file: URI; Uri::new() would take the drive letter of a Windows path as scheme
            $calculatedContentHash = self::calculateContentHash($importResolver, Path::toUri($scssFilePath), $variables);
            if ($outputExists && $cache->has($cacheKey) && $cache->get($cacheKey) === $calculatedContentHash) {
                return $cssFilePath;
            }
        }

        $convertedVariables = [];
        foreach ($variables as $varName => $varValue) {

            if ($varValue instanceof Value) {
                $convertedVariables[$varName] = $varValue;
                continue;
            }

            // Skip empty values — would otherwise be injected as empty SCSS
            // strings and break functions like shade-color() when a site
            // setting / TypoScript constant is unset. Let the SCSS-level
            // !default fall back instead.
            if ($varValue === null || $varValue === '') {
                continue;
            }

            if (str_ends_with($varValue, 'rem')) {
                $convertedVariables[$varName] = SassNumber::create((float)$varValue, 'rem');
            } elseif (str_ends_with($varValue, 'px')) {
                $convertedVariables[$varName] = SassNumber::create((int)$varValue, 'px');
            } elseif (str_starts_with($varValue, '#')) {
                $rgb = self::hex2rgb($varValue);
                $convertedVariables[$varName] = SassColor::rgb($rgb[0], $rgb[1], $rgb[2]);
            } elseif (str_contains($varName,'font-family')) {
                $convertedVariables[$varName] = new SassString($varValue, false);
            } else {
                $convertedVariables[$varName] = ValueConverter::fromPhp($varValue);
            }
        }

        $scssCompiler = new \ScssPhp\ScssPhp\Compiler();
        $scssCompiler->addVariables($convertedVariables);
        $scssCompiler->setOutputStyle($outputStyle);

        if ($useSourceMap) {
            $scssCompiler->setSourceMap(\ScssPhp\ScssPhp\Compiler::SOURCE_MAP_INLINE);

            $scssCompiler->setSourceMapOptions([
                'sourceMapBasepath' => $sitePath,
                'sourceMapRootpath' => '/',
            ]);
        }

        foreach ($importers as $importer) {
            $scssCompiler->addImporter($importer);
        }

        $scssCompiler->registerFunction(
            'url',
            function ($args) use (
                $scssCompiler,
                $absoluteFilePath,
                $relativeFilePath
            ): SassString {
                $marker = $args[0][1];
                $args[0][1] = '';
                $result = $scssCompiler->compileValue($args[0]);
                if (str_starts_with($result,'data:')) {
                    return new SassString('url(' . $marker . $result . $marker . ')', false);
                }
                if (is_file(PathUtility::getCanonicalPath($absoluteFilePath . '/' . $result))) {
                    $result = PathUtility::getAbsoluteWebPath(PathUtility::getCanonicalPath($relativeFilePath . '/' . $result));
                } elseif (str_starts_with($result, 'EXT:')) {
                    // Split off a query string (e.g. ?v=1 for cache busting) -- strstr() returns false
                    // without one, which made every EXT: path without "?" end up unresolved in the CSS
                    $query = strstr($result, '?') ?: '';
                    $file = GeneralUtility::getFileAbsFileName(substr($result, 0, \strlen($result) - \strlen($query)));
                    if ($file !== '' && is_file($file)) {
                        $result = PathUtility::getAbsoluteWebPath($file) . $query;
                    }
                }
                //$result = str_starts_with($result, '/') ? substr($result, 1) : $result;

                return new SassString( 'url(' . $marker . $result . $marker . ')', false);
            },
            [0 => 'string']
        );

        try {

            $scssSource = GeneralUtility::getUrl($scssFilePath);
            if ($scssSource === false) {
                throw new FileDoesNotExistException('SCSS file not found: ' . $scssFilePath, 1633031234);
            }
            // The URL lets scssphp resolve relative imports against the entry file
            $result = $scssCompiler->compileString($scssSource, Path::toUri($scssFilePath));
            $cssCode = $result->getCss();

            // scssphp marks non-ASCII output in COMPRESSED style with a
            // leading byte order mark instead of @charset. That is fine for a
            // standalone file, but TYPO3 inlines CSS files (`inline = 1`,
            // liveMode) behind a `/*name*/` comment -- there the BOM is no
            // longer at the start of the stylesheet, becomes part of the first
            // selector (`\u{FEFF}:root`) and silently drops that whole rule
            // (e.g. every --bs-* variable, so the body font fell back to the
            // browser default). @charset carries the same information and is
            // simply ignored when it does not come first.
            if (str_starts_with($cssCode, "\u{FEFF}")) {
                $cssCode = '@charset "UTF-8";' . substr($cssCode, 3);
            }

            $eventDispatcher = GeneralUtility::makeInstance(EventDispatcherInterface::class);
            $event = $eventDispatcher->dispatch(
                new AfterScssCompilationEvent($cssCode)
            );
            $cssCode = $event->getCssCode();

            GeneralUtility::mkdir_deep(dirname($absoluteCssFilePath));
            // writeFile() returns false instead of warning since TYPO3 14.3.8,
            // so a failed write has to be checked here -- and the cache entry
            // is only written afterwards, otherwise it would mark a file as
            // compiled that never reached the disk.
            if (!GeneralUtility::writeFile($absoluteCssFilePath, $cssCode)) {
                throw new \RuntimeException('Could not write compiled CSS to ' . $absoluteCssFilePath, 1791679076);
            }

            // In trust mode the value is never read back for comparison (see
            // the early-return above) -- a short, human-readable marker is
            // enough, and lets anyone inspecting the cache on disk tell a
            // trust-mode entry apart from a real content hash.
            $cache->set($cacheKey, $trust ? ('trusted:' . date('c')) : $calculatedContentHash, ['scss'], 0);

        } catch (\Exception $ex) {
            debug($ex->getMessage());

            /** @var $logger Logger */
            $logger = GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__);
            $logger->error($ex->getMessage());
        }

        return $cssFilePath;
    }

    /**
     * Whether an existing 'ws_scss' cache entry is trusted without
     * re-validating the .scss source (skips calculateContentHash() and the
     * whole scssphp Compiler/importer setup on a cache hit).
     *
     * Defaults to true: NonFlushableFileBackend (see ext_localconf.php)
     * already keeps this cache out of reach of a generic cache:flush, and
     * the wsscss:flush CLI command / Backend "Flush SCSS cache" clear-cache
     * action provide the deliberate invalidation path -- once that pipeline
     * exists, re-hashing the whole @import tree on every single request just
     * to confirm "yes, still unchanged" is redundant work.
     *
     * Trade-off: with this enabled, editing a .scss source (including a
     * transitively @import-ed partial, or -- for ws-components -- a
     * component .scss file that isn't the top-level synthesized bundle
     * string) no longer self-heals on the next request. An explicit
     * `wsscss:flush` (CLI, a composer post-autoload-dump/post-update-cmd
     * hook, or the Backend button) is required after every real .scss
     * change, in every environment (this is NOT gated by Production vs.
     * Development context) -- otherwise the previously compiled CSS keeps
     * being served indefinitely, without error or warning.
     *
     * Toggle in the Backend under Admin Tools > Settings > Extension
     * Configuration > ws_scss (see ext_conf_template.txt), or per-project via
     * config/system/settings.php:
     *   $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_scss']['trustCacheWithoutRevalidation'] = '0';
     * to restore the always-revalidate-by-content-hash behaviour (safe, but
     * pays the full @import-tree walk cost on every call, hit or miss).
     */
    private static function trustCacheWithoutRevalidation(): bool
    {
        return (bool)GeneralUtility::makeInstance(ExtensionConfiguration::class)
            ->get('ws_scss', 'trustCacheWithoutRevalidation');
    }


    /**
     * Calculating content hash to detect changes
     *
     * @param string $scssFileName Existing scss file absolute path
     * @param array $vars
     * @param array $visitedFiles
     * @return string
     */
    public static function calculateContentHash(ImportResolver $importerResolver, Uri $scssFileName, array $vars = [], array $visitedFiles = []): string
    {
        if (\in_array($scssFileName->toString(), $visitedFiles, true)) {
            return '';
        }
        $visitedFiles[] = $scssFileName->toString();

        $path = Path::fromUri($scssFileName);
        $content = file_get_contents($path);
        $pathInfo = pathinfo($scssFileName);

        $hash = hash('sha1', $content);
        $hash = hash('sha1', $hash . implode(',', $vars));

        $imports = self::collectImports($content);
        foreach ($imports as $importPath) {

            $canonicalizeContext = new CanonicalizeContext($scssFileName, true);
            $absoluteImportPath = ImportContext::withCanonicalizeContext($canonicalizeContext, fn () => $importerResolver->resolveImportPath($importPath, $pathInfo['dirname']));
            if ($absoluteImportPath !== null) {
                $hashImport = self::calculateContentHash($importerResolver, $absoluteImportPath, $vars, $visitedFiles);
                if ($hashImport !== '') {
                    $hash = hash('sha1', $hash . $hashImport);
                }
            }
        }

        return $hash;
    }


    /**
     * Collect all @import files in the given content.
     *
     * @param string $content
     * @return array
     */
    private static function collectImports(string $content): array
    {
        $matches = [];
        $imports = [];

        // Skip comments, an "@import" mentioned in a comment is no import (and its text no valid URI); "//" after
        // ":", quotes or "(" is part of a URL like "http://" or "url(//...)", not a comment
        $content = preg_replace(['#/\*.*?\*/#s', '#(?<![:\'"(\w])//[^\n]*#'], '', $content) ?? $content;

        preg_match_all('/@import([^;]*);/', $content, $matches);

        foreach ($matches[1] as $importString) {
            $files = explode(',', $importString);

            array_walk($files, function (string &$file) {
                $file = trim($file, " \t\n\r\0\x0B'\"");
            });

            $imports = array_merge($imports, $files);
        }

        return $imports;
    }

    private static function hex2rgb($hex)
    {
        $hex = str_replace("#", "", $hex);
        if (strlen($hex) === 3) {
            $r = hexdec($hex[0] . $hex[0]);
            $g = hexdec($hex[1] . $hex[1]);
            $b = hexdec($hex[2] . $hex[2]);
        } else {
            $r = hexdec(substr($hex, 0, 2));
            $g = hexdec(substr($hex, 2, 2));
            $b = hexdec(substr($hex, 4, 2));
        }
        return [$r, $g, $b];
    }

}
