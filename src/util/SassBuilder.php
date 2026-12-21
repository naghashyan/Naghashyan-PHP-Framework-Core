<?php
/**
 * Compiles Sass bundles from the selected module's builder.json.
 * Production builds publish compressed CSS in a content-versioned directory.
 * Development requests compile and stream expanded CSS.
 *
 * @author Levon Naghashyan <levon@naghashyan.com>
 * @site http://naghashyan.com
 * @year 2017-2020
 * @package ngs.framework.util
 * @version 4.0.0
 *
 * This file is part of the NGS package.
 *
 * @copyright Naghashyan Solutions LLC
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 */

namespace ngs\util;

use ngs\exceptions\DebugException;
use ScssPhp\ScssPhp\Compiler;
use ScssPhp\ScssPhp\OutputStyle;
use ScssPhp\ScssPhp\Value\SassString;

class SassBuilder extends AbstractBuilder
{
    // The release pointer lives in the original Sass output directory.
    private const RELEASE_FILE = '.ngs-sass-release';
    private const BUNDLE_NAME = '/\A[a-z0-9_-][a-z0-9_.-]*\.css\z/i';

    public function streamFile(string $module, string $file): void
    {
        $name = basename($file);
        $legacySuffix = self::getLegacyOutputSuffix();
        $legacyPath = NGS()->get('PUBLIC_OUTPUT_DIR') . $legacySuffix . '/' . $name;
        $file = ltrim($file, '/');

        if ($this->getEnvironment() !== 'production') {
            if (preg_match(self::BUNDLE_NAME, $name) !== 1) {
                http_response_code(404);
                return;
            }
            $this->build($name);
            return;
        }

        $publicDir = NGS()->getPublicDir($module);
        $filePath = realpath($publicDir . '/' . $file);
        if ($filePath !== false && is_file($filePath) && str_starts_with($filePath, $publicDir . '/')) {
            NGS()->getFileUtils()->sendFile($filePath, ['mimeType' => $this->getContentType(), 'cache' => true]);
            return;
        }

        // Build missing CSS on demand only for the legacy URL.
        if ($file !== $legacyPath
            || ($module !== '' && $module !== NGS()->getModulesRoutesEngine()->getModuleNS())) {
            http_response_code(404);
            return;
        }
        $bundle = $this->findBundle($this->getBuilderJsonArr() ?? [], $name);
        if ($bundle === null) {
            http_response_code(404);
            return;
        }
        $filePath = $publicDir . '/' . $legacyPath;
        $this->writeFile(dirname($filePath), $name, $this->compileBundle($bundle, true));
        NGS()->getFileUtils()->sendFile($filePath, ['mimeType' => $this->getContentType(), 'cache' => true]);
    }

    public function build($file, $mode = false)
    {
        $name = basename($file);
        $bundle = $this->findBundle($this->getBuilderJsonArr() ?? [], $name);
        if ($bundle === null) {
            throw new DebugException('Unknown Sass bundle: ' . $name);
        }

        if ($mode) {
            $directory = NGS()->getPublicOutputDir() . self::getLegacyOutputSuffix();
            $this->writeFile($directory, $this->getOutputFileName() ?? $name, $this->compileBundle($bundle, true));
            return true;
        }

        $this->doDevOutput($this->getBuilderArr([$bundle], $name));
        exit;
    }

    /** Publish a release with one rebuilt bundle and reuse the other published bundles. */
    public function regenerate(string $name): void
    {
        $this->publishRelease($name);
    }

    /** Compile and publish every configured bundle, including changes to shared imports. */
    public function regenerateAll(): void
    {
        $this->publishRelease(null);
    }

    private function publishRelease(?string $selected): void
    {
        $bundles = [];
        $selectedOutput = null;
        foreach ($this->getBuilderJsonArr() ?? [] as $bundle) {
            $name = $this->getOutputFileName() ?? ($bundle->output_file ?? '');
            if (!is_string($name) || preg_match(self::BUNDLE_NAME, $name) !== 1 || isset($bundles[$name])) {
                throw new DebugException('Invalid or duplicate Sass output file');
            }
            $bundles[$name] = $bundle;
            if ($selected !== null && ($bundle->output_file ?? null) === $selected) {
                $selectedOutput = $name;
            }
        }
        if ($bundles === [] || ($selected !== null && $selectedOutput === null)) {
            throw new DebugException($selected === null ? 'No Sass bundles configured' : 'Unknown Sass bundle: ' . $selected);
        }

        $output = NGS()->getPublicDir() . '/' . NGS()->get('PUBLIC_OUTPUT_DIR');
        $legacySuffix = self::getLegacyOutputSuffix();
        $legacyDirectory = $output . $legacySuffix;
        $this->createDirectory($legacyDirectory);
        // Serialize publishers so a partial rebuild can reuse the latest published CSS.
        $lock = fopen($legacyDirectory . '/.ngs-sass-lock', 'c');
        if ($lock === false) {
            throw new DebugException('Could not open Sass publication lock');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new DebugException('Could not lock Sass publication');
            }

            $currentDirectory = $output . self::getPublishedSuffix($legacySuffix, $legacyDirectory);
            ksort($bundles);
            $stylesheets = [];
            foreach ($bundles as $name => $bundle) {
                $currentFile = $currentDirectory . '/' . $name;
                if ($selectedOutput !== null && $name !== $selectedOutput
                    && $currentDirectory !== $legacyDirectory && is_file($currentFile)) {
                    $cachedCss = file_get_contents($currentFile);
                    if ($cachedCss !== false) {
                        $stylesheets[$name] = $cachedCss;
                        continue;
                    }
                }
                $stylesheets[$name] = $this->compileBundle($bundle, true);
            }

            $hashes = array_map(static fn (string $css): string => hash('sha256', $css), $stylesheets);
            $release = hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR));
            // Keep the release directory at the original depth for relative CSS URLs.
            $directory = $output . $legacySuffix . '-' . $release;
            foreach ($stylesheets as $name => $css) {
                if (!is_file($directory . '/' . $name) || hash_file('sha256', $directory . '/' . $name) !== $hashes[$name]) {
                    $this->writeFile($directory, $name, $css);
                }
            }

            // Publish the pointer only when every stylesheet is available.
            $this->writeFile($legacyDirectory, self::RELEASE_FILE, $release . PHP_EOL);
        } finally {
            fclose($lock);
        }
    }

    private function findBundle(array $bundles, string $name): ?object
    {
        if (preg_match(self::BUNDLE_NAME, $name) !== 1) {
            return null;
        }
        foreach ($bundles as $bundle) {
            if (($bundle->output_file ?? null) === $name) {
                return $bundle;
            }
            $child = $this->findBundle((array)($bundle->builders ?? []), $name);
            if ($child !== null) {
                return $child;
            }
        }
        return null;
    }

    private function compileBundle(object $bundle, bool $compressed): string
    {
        return $this->compileCss($this->getBuilderArr([$bundle], $bundle->output_file), $compressed);
    }

    private function compileCss(array $bundle, bool $compressed): string
    {
        if (empty($bundle['files'])) {
            throw new DebugException('Please add Sass files to bundle ' . $bundle['output_file']);
        }

        $compiler = new Compiler();
        $compiler->setOutputStyle($compressed ? OutputStyle::COMPRESSED : OutputStyle::EXPANDED);
        $compiler->addImportPath(NGS()->getSassDir());
        $compiler->addImportPath(static function (string $path): ?string {
            $cms = NGS()->get('NGS_CMS_NS');
            foreach (['@ngs-cms/' => 'ngs-cms', '@' . $cms . '/' => $cms] as $prefix => $module) {
                if (str_starts_with($path, $prefix)) {
                    return NGS()->getSassDir($module) . '/' . substr($path, strlen($prefix));
                }
            }
            return null;
        });
        $compiler->replaceVariables([
            'NGS_PATH' => new SassString((string)NGS()->getHttpUtils()->getHttpHost(true), false),
            'NGS_MODULE_PATH' => new SassString((string)NGS()->getPublicHostByNS(), false),
        ]);

        $sources = [];
        foreach ($bundle['files'] as $entry) {
            $file = NGS()->getSassDir($entry['module'] ?? 'ngs') . '/' . $entry['file'];
            $source = is_file($file) ? file_get_contents($file) : false;
            if ($source === false) {
                throw new DebugException('Could not read Sass source: ' . $entry['file']);
            }
            $sources[] = $source;
        }
        return $compiler->compileString(implode("\n", $sources))->getCss();
    }

    private function writeFile(string $directory, string $name, string $content): void
    {
        $this->createDirectory($directory);
        $temporaryFile = tempnam($directory, '.sass-');
        if ($temporaryFile === false) {
            throw new DebugException('Could not create temporary Sass output');
        }
        try {
            if (file_put_contents($temporaryFile, $content) !== strlen($content)
                || !chmod($temporaryFile, 0644)
                || !rename($temporaryFile, $directory . '/' . $name)) {
                throw new DebugException('Could not publish Sass output: ' . $name);
            }
        } finally {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }

    private function createDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new DebugException('Could not create Sass output directory: ' . $directory);
        }
    }

    /** Resolve the directory suffix used by both the output path and Smarty URLs. */
    public static function getOutputSuffix(string $module = ''): string
    {
        $suffix = self::getLegacyOutputSuffix();
        if (NGS()->get('SASS_BUILD_MODE') !== 'production') {
            return $suffix;
        }
        $directory = NGS()->getPublicDir($module) . '/' . NGS()->get('PUBLIC_OUTPUT_DIR') . $suffix;
        return self::getPublishedSuffix($suffix, $directory);
    }

    private static function getPublishedSuffix(string $legacySuffix, string $legacyDirectory): string
    {
        $releaseFile = $legacyDirectory . '/' . self::RELEASE_FILE;
        clearstatcache(true, $releaseFile);
        if (!is_file($releaseFile)) {
            return $legacySuffix;
        }

        $release = trim((string)file_get_contents($releaseFile));
        if (preg_match('/\A[a-f0-9]{64}\z/', $release) !== 1 || !is_dir($legacyDirectory . '-' . $release)) {
            return $legacySuffix;
        }
        return $legacySuffix . '-' . $release;
    }

    private static function getLegacyOutputSuffix(): string
    {
        $version = NGS()->get('SASS_BUILD_VERSION');
        $directory = '/' . NGS()->get('SASS_DIR');
        if ($version === null || $version === '') {
            return $directory;
        }
        if (!is_string($version) || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) !== 1) {
            throw new DebugException('SASS_BUILD_VERSION must use the format X.Y.Z');
        }
        return $directory . '/' . $version;
    }

    public function getOutputDir(): string
    {
        $directory = NGS()->getPublicOutputDir() . self::getOutputSuffix();
        $this->createDirectory($directory);
        return $directory;
    }

    protected function getOutputFileName()
    {
        return null;
    }

    public function doDevOutput(array $files)
    {
        $css = $this->compileCss($files, false);
        header('Content-Type: ' . $this->getContentType());
        header('Cache-Control: no-store');
        echo $css;
    }

    protected function getItemDir($module)
    {
        return NGS()->getSassDir($module);
    }

    protected function getBuilderFile()
    {
        return realpath(NGS()->getSassDir() . '/builder.json');
    }

    protected function getEnvironment(): string
    {
        return NGS()->get('SASS_BUILD_MODE');
    }

    protected function getContentType()
    {
        return 'text/css';
    }
}
