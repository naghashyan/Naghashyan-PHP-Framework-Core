<?php
/**
 * Helper class for getting SASS files
 * have 3 general options connected with site mode (production/development)
 * 1. compress css files
 * 2. merge in one
 * 3. stream seperatly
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
use ScssPhp\ScssPhp\Formatter\Crunched;

class SassBuilder extends AbstractBuilder
{

    private $sassParser;

    public function streamFile(string $module, string $file): void
    {
        if ($this->getEnvironment() === 'production') {
            $filePath = realpath(NGS()->getPublicDir() . '/' . $file);
            if (!$filePath) {
                $outputPath = $this->getOutputDir() . '/' . basename($file);
                $publicPath = NGS()->getPublicDir() . '/' . ltrim($file, '/');
                if (NGS()->get('SASS_BUILD_VERSION') && $publicPath !== $outputPath) {
                    http_response_code(404);
                    return;
                }
                $this->build($file, true);
                $filePath = $outputPath;
            }
            NGS()->getFileUtils()->sendFile($filePath, ['mimeType' => $this->getContentType(), 'cache' => true]);
            return;
        }
        $this->build($file, false);
    }

    public function build($file, $mode = false)
    {
        return $this->buildBundle($this->getBuilderArr($this->getBuilderJsonArr(), $file), $mode);
    }

    private function buildBundle(array $files, bool $mode)
    {
        if (count($files) == 0) {
            throw new DebugException('Please add sass files in builder');
        }
        $this->sassParser = new Compiler();
        $this->sassParser->addImportPath(function ($path) {
            if (strpos($path, '@ngs-cms') !== false) {
                return NGS()->getSassDir('ngs-cms') . '/' . str_replace('@ngs-cms/', '', $path) . '.scss';
            }

            if (strpos($path, '@' . NGS()->get('NGS_CMS_NS')) !== false) {
                return NGS()->getSassDir(NGS()->get('NGS_CMS_NS')) . '/' . str_replace('@' . NGS()->get('NGS_CMS_NS') . '/', '', $path) . '.scss';
            }
            return NGS()->getSassDir() . '/' . $path . '.scss';
        });

        if ($mode) {
            $this->sassParser->setFormatter(Crunched::class);
        }
        $this->sassParser->setVariables([
          'NGS_PATH' => NGS()->getHttpUtils()->getHttpHost(true),
          'NGS_MODULE_PATH' => NGS()->getPublicHostByNS()
        ]);
        if ($mode) {
            $outFileName = $this->getOutputFileName() ?? $files['output_file'];
            $this->writeCss($outFileName, $this->getCss($files));
            return true;
        }
        header('Content-type: ' . $this->getContentType());
        echo $this->getCss($files);
        exit;

    }

    /**
     * Regenerate one explicitly configured top-level Sass bundle.
     */
    public function regenerate(string $name): void
    {
        foreach ($this->getBuilderJsonArr() ?? [] as $bundle) {
            if (($bundle->output_file ?? null) === $name) {
                $this->buildBundle($this->getBuilderArr([$bundle], $name), true);
                return;
            }
        }
        throw new DebugException('Unknown Sass bundle: ' . $name);
    }

    private function getCss($files)
    {
        $importDirs = [];
        $sassFiles = [];
        $sassStream = '';
        foreach ($files['files'] as $value) {
            $modulePath = '';
            $module = 'ngs';
            if ($value['module'] != null) {
                $modulePath = $value['module'];
                $module = $value['module'];
            }
            $sassHost = NGS()->getHttpUtils()->getHttpHostByNs($modulePath) . '/sass/';
            $sassFilePath = realpath(NGS()->getSassDir($module) . '/' . $value['file']);
            if ($sassFilePath == false) {
                throw new DebugException('Please add or check if correct sass file in builder under section ' . $value['file']);
            }
            $sassStream .= file_get_contents($sassFilePath);

        }
        return $this->sassParser->compile($sassStream);
    }

    /**
     * Write a compiled bundle without exposing partial output to requests.
     */
    private function writeCss(string $name, string $css): void
    {
        $directory = $this->getOutputDir();
        $temporaryFile = tempnam($directory, '.sass-');
        if ($temporaryFile === false) {
            throw new DebugException('Could not create temporary Sass output');
        }
        try {
            if (file_put_contents($temporaryFile, $css) !== strlen($css)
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

    /**
     * Return the output suffix used by both the filesystem and stylesheet URLs.
     */
    public static function getOutputSuffix(): string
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

    /**
     * Return the CSS output directory for the selected module and version.
     */
    public function getOutputDir(): string
    {
        $directory = NGS()->getPublicOutputDir() . self::getOutputSuffix();
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new DebugException('Could not create Sass output directory: ' . $directory);
        }
        return $directory;
    }

    protected function getOutputFileName()
    {
        return null;
    }

    public function doDevOutput(array $files)
    {
    }

    protected function getItemDir($module)
    {
        return NGS()->getCssDir($module);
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
