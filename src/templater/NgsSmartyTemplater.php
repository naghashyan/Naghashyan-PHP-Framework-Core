<?php
/**
 * NGS predefined templater class
 * handle smarty and json responses
 *
 * @author Levon Naghashyan <levon@naghashyan.com>
 * @site http://naghashyan.com
 * @package ngs.framework.templater
 * @version 4.0.0
 * @year 2010-2020
 *
 * This file is part of the NGS package.
 *
 * @copyright Naghashyan Solutions LLC
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ngs\templater;

use InvalidArgumentException;
use LogicException;
use ngs\exceptions\DebugException;
use ngs\util\NgsArgs;
use ngs\util\StringUtil;
use Smarty\Smarty;
use Smarty\Template;

class NgsSmartyTemplater extends Smarty
{

    private bool $isHtml = true;
    private string $customJsHeader = '';
    private array $params = [];

    /**
     * NgsSmartyTemplater constructor.
     * @param bool $isHtml
     * @throws \Smarty\Exception
     * @throws \ngs\exceptions\DebugException
     */
    public function __construct(bool $isHtml = true)
    {
        parent::__construct();
        $this->assign('NGS_CMS_DIR', NGS()->getTemplateDir(NGS()->get('NGS_CMS_NS')));
        $this->assign('ADMIN_DIR', NGS()->getTemplateDir('admin'));
        $this->isHtml = $isHtml;
        // Load rendering and framework URLs depend on the current request.
        $this->registerPlugin('function', 'nest', [$this, 'nest'], false);
        $this->registerPlugin('function', 'nestLoad', [$this, 'nestLoad'], false);
        $this->registerPlugin('function', 'ngs', [$this, 'NGS'], false);
        $this->registerPlugin('modifier', 'json_encode', [$this, "jsonEncode"]);
        $this->registerPlugin('modifier', 'json_encode_html', [$this, "jsonEncodeHtml"]);
        $this->registerPlugin('modifier', 'generate_table_view', [$this, "generateTableView"]);
        $this->registerPlugin('modifier', 'print_r', [$this, "printR"]);
        $moduleList = NGS()->getModulesRoutesEngine()->getAllModules();
        $tmpTplArr = [];
        foreach ($moduleList as $value) {
            $tmpTplArr[$value] = NGS()->getTemplateDir($value);
        }
        $this->setTemplateDir($tmpTplArr);
        $this->configureCaching();
        $this->setConfigDir($this->getSmartyConfigDir());
        if ($isHtml) {
            $this->registerFilter('output', [$this, 'addScripts']);
        }
    }


    private function configureCaching(): void
    {
        $release = NGS()->get('SMARTY_CACHE_VERSION');
        if ($release !== null && !is_string($release)) {
            throw new DebugException('SMARTY_CACHE_VERSION must be a string');
        }

        $hasRelease = $release !== null && $release !== '';
        $compileDir = $this->getSmartyCompileDir();
        $cacheDir = $this->getSmartyCacheDir();
        if ($hasRelease) {
            $suffix = '/release-' . hash('sha256', $release);
            $compileDir = rtrim($compileDir, '/\\') . $suffix;
            $cacheDir = rtrim($cacheDir, '/\\') . $suffix;
        }

        $this->setCompileDir($compileDir);
        $this->setCacheDir($cacheDir);
        $this->setCompileCheck($hasRelease && NGS()->getEnvironment() === 'production'
            ? Smarty::COMPILECHECK_OFF
            : Smarty::COMPILECHECK_ON);
    }

    /**
     * Cache a public fragment for a specific variant without changing the engine's cache mode.
     *
     * @param array<string, mixed> $variables Values to assign for this render.
     */
    public function fetchCachedFragment(string $templatePath, string $key, int $ttl, array $variables = []): string
    {
        if ($this->isHtml) {
            throw new LogicException('Use NgsSmartyTemplater(false) to cache a public fragment');
        }
        if ($ttl < 1) {
            throw new InvalidArgumentException('Fragment cache lifetime must be positive');
        }

        $cacheId = $this->getFragmentCacheId($key);
        $caching = $this->caching;
        // Smarty chooses the compiled file when the template object is created.
        $this->setCaching(Smarty::CACHING_LIFETIME_CURRENT);
        try {
            $template = $this->createTemplate($templatePath, $cacheId);
        } finally {
            $this->setCaching($caching);
        }

        $template->setCacheLifetime($ttl);
        $template->assign($variables);
        return $template->fetch();
    }

    /** Remove one rendered fragment from the current release. */
    public function clearCachedFragment(string $templatePath, string $key): int
    {
        return $this->clearCache($templatePath, $this->getFragmentCacheId($key));
    }

    private function getFragmentCacheId(string $key): string
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Fragment cache key must not be empty');
        }

        return 'ngs_fragment_' . hash('sha256', serialize([$this->compile_id, $key]));
    }

    /**
     * json_encode modifier added to smarty
     *
     * @param mixed $value
     * @return string
     */
    public function jsonEncode(mixed $value) :string
    {
        if(!$value) {
            return "";
        }

        $formattedValue = json_encode($value);
        return $formattedValue ? $formattedValue : "";
    }

    /**
     * html_entity_decode modifier added to smarty
     *
     * @param array $value
     * @return string
     */
    public function generateTableView(array $value) :string
    {
        if(!$value) {
            return "";
        }
        
        $htmlTableAsString = StringUtil::generateHtmlTableStringFromArray($value);

        return html_entity_decode($htmlTableAsString);
    }


    /**
     * json_encode_html modifier added to smatry, so encoded by this function array can be used in attribute of html tag
     *
     * @param mixed $value
     *
     * @return string
     */
    public function jsonEncodeHtml(mixed $value) :string
    {
        if(!$value) {
            return "";
        }

        $formattedValue = htmlspecialchars(json_encode($value), ENT_QUOTES, 'UTF-8');
        return $formattedValue ? $formattedValue : "";
    }


    /**
     * json_encode modifier added to smarty
     *
     * @param mixed $value
     * @return string
     */
    public function printR(mixed $value) :string
    {
        if(!$value) {
            return "";
        }

        $formattedValue = print_r($value);
        return $formattedValue ? (string) $formattedValue : "";
    }

    /**
     * Runs an NGS load and renders it inside the current template.
     *
     * @param array $params Plugin arguments, including the load action.
     * @param Template $template Parent template.
     * @return string|null Rendered HTML, or null when the action is missing.
     */
    public function nestLoad(array $params, Template $template)
    {
        if (!isset($params['action'])) {
            trigger_error('nest: missing action parameter');
            return;
        }
        $parent = NGS()->getLoadMapper()->getGlobalParentLoad();
        if (isset($params['parent'])) {
            $parent = $params['parent'];
        }
        $actionArr = NGS()->getRoutesEngine()->getLoadORActionByAction($params['action']);
        $action = $actionArr['action'];
        if ($actionArr['type'] !== 'load') {
            throw new DebugException($action . ' Load Not found');
        }
        if (class_exists($action) == false) {
            throw new DebugException($action . ' Load Not found');
        }
        if (isset($params['args']) && is_array($params['args'])) {
            NgsArgs::getInstance()->setArgs($params['args']);
        }
        $loadObj = new $action;
        $loadObj->setIsNestedLoad(true);
        $loadObj->setLoadName($action);
        $loadObj->initialize();
        if (NGS()->getSessionManager()->validateRequest($loadObj) === false) {
            $loadObj->onNoAccess();
        }
        $loadObj->service();
        NGS()->getLoadMapper()->setNestedLoads($parent, $params['action'], $loadObj->getJsonParams());
        $namespace = $template->getTemplateVars('ns') ?? [];
        $namespace['inc'][$action] = [
            'filename' => $loadObj->getTemplate(),
            'params' => $loadObj->getParams(),
            'namespace' => $params['action'],
            'action' => $params['action'],
            'parent' => $parent,
            'jsonParam' => $loadObj->getJsonParams(),
            'permalink' => $loadObj->getPermalink(),
        ];
        $template->assign('ns', $namespace);
        return $this->nest(['ns' => $action], $template);
    }

    /**
     * Renders a registered nested load with the parent template's variables.
     *
     * @param array $params Plugin arguments, including the nested load namespace.
     * @param Template $template Parent template.
     * @return string Rendered HTML.
     * @throws DebugException
     */
    public function nest($params, $template)
    {
        if (!isset($params['ns'])) {
            throw new DebugException('missing tpl nest parameter');
        }

        $nsValue = $template->getTemplateVars('ns');
        if ($nsValue === null) {
            throw new DebugException('missing "' . $params['ns'] . '" nest load');
        }
        if (!isset($nsValue['inc'][$params['ns']])) {
            return '';
        }
        $namespace = $nsValue['inc'][$params['ns']]['namespace'];

        $include_file = $nsValue['inc'][$params['ns']]['filename'];
        if (!file_exists($include_file)) {
            throw new DebugException('nest: missing file' . $include_file);
        }
        $_tpl = $this->createTemplate($include_file, null, null, $template);
        $_tpl->assign('ns', $nsValue['inc'][$params['ns']]['params']);
        $_output = $_tpl->fetch();
        if (NGS()->isJsFrameworkEnable() && !NGS()->getHttpUtils()->isAjaxRequest()) {
            $jsonParams = $nsValue['inc'][$params['ns']]['jsonParam'];
            $parentLoad = $nsValue['inc'][$params['ns']]['parent'];
            $ngsHost = NGS()->getHttpUtils()->getHttpHostByNs('', true, false, true);
            $jsString = '<script type="text/javascript">';
            $jsString .= '(async ()=>{';
            if ($parentLoad) {
                $jsString .= 'window.ngsloader.setNestedLoad("' . $parentLoad . '","' . $namespace . '", ' . json_encode(
                        $jsonParams,
                        JSON_THROW_ON_ERROR,
                        512
                    ) . ')';
            } elseif (isset($nsValue["inc"][$params["ns"]]["action"])) {
                $jsString .= 'NGS.nestLoad("' . $nsValue["inc"][$params["ns"]]["action"] . '", ' . json_encode(
                        $jsonParams,
                        JSON_THROW_ON_ERROR,
                        512
                    ) . ', "")';
            }
            $jsString .= '})();';
            $jsString .= '</script>';
            $_output = $jsString . $_output;
        }
        return $_output;
    }


    /**
     * Resolves framework paths and URLs for the Smarty {ngs} plugin.
     *
     * @param array $params Plugin arguments, including the command.
     * @param Template $template Current template.
     * @return string|null The requested path or URL, when available.
     */
    public function NGS($params, $template)
    {
        if (!isset($params['cmd'])) {
            trigger_error("NGS: missing 'cmd' parameter");
            return;
        }
        $ns = '';
        if (isset($params['ns'])) {
            $ns = $params['ns'];
        }
        switch ($params['cmd']) {
            case 'get_js_out_path' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                return NGS()->getPublicJsOutputHost($ns, $protocol);
                break;
            case 'get_js_out_dir' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                return NGS()->getPublicOutputHost($ns, $protocol) . '/js';
                break;
            case 'get_libs_out_dir' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                return NGS()->getPublicHost($ns, $protocol) . '/libs';
                break;
            case 'get_css_out_dir' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                return NGS()->getPublicOutputHost($ns, $protocol) . '/css';
                break;
            case 'get_less_out_dir' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                return NGS()->getPublicOutputHost($ns, $protocol) . '/less';
                break;
            case 'get_sass_out_dir' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                $moduleRoutes = NGS()->getModulesRoutesEngine();
                if ($ns === '' && $moduleRoutes->getModuleType() === 'path') {
                    $ns = $moduleRoutes->getModuleNS();
                }
                return NGS()->getPublicOutputHost($ns, $protocol) . \ngs\util\SassBuilder::getOutputSuffix($ns);
                break;
            case 'get_template_dir' :
                return NGS()->getTemplateDir($ns);
                break;
            case 'get_http_host' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                return NGS()->getHttpUtils()->getHttpHostByNs($ns, $protocol);
                break;
            case 'get_host' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                return NGS()->getHttpUtils()->getHost();
                break;
            case 'get_environment' :
                return NGS()->getEnvironment();
                break;
            case 'get_static_path' :
                $protocol = false;
                if (isset($params['protocol']) && $params['protocol'] == true) {
                    $protocol = true;
                }
                return NGS()->getHttpUtils()->getNgsStaticPath($ns, $protocol);
                break;
            case 'get_version' :
                return NGS()->getVersion();
                break;
            case 'get_media_url' :
                if (isset(NGS()->getConfig()->API->params->media_url)) {
                    return '' . NGS()->getConfig()->API->params->media_url;
                }
                break;
            default :
                break;
        }
    }

    /**
     * set custom smarty headers
     *
     */
    public function addScripts($tpl_output, $template)
    {
        $jsString = '<meta name="generator" content="Naghashyan Framework ' . NGS()->getNGSVersion() . '" />';
        if (NGS()->isJsFrameworkEnable() == false) {
            $jsString .= '</head>';
            $tpl_output = str_replace('</head>', $jsString, $tpl_output) . "\n";
            return $tpl_output;
        }
        $namespace = NGS()->getModulesRoutesEngine()->getModuleNS();
        $ngsHost = NGS()->getHttpUtils()->getHttpHostByNs('', true, false, true);
        $importFile = $ngsHost . '/' . NGS()->getPublicJsOutputDir() . '/index.js?' . NGS()->getVersion();
        $jsString .= '<script type="text/javascript">';
        $ngsModuleHost = NGS()->getHttpUtils()->getHttpHostByNs('', true, false, true);
        $jsString .= '
            window.ngsloader = {
               nestedLoads:{},
               setNestedLoad: function (parent, loadName, params) {
                if (typeof (this.nestedLoads[parent]) === "undefined") {
                  this.nestedLoads[parent] = [];
                }
                this.nestedLoads[parent].push({
                  "parent": parent,
                  "load": loadName,
                  "params": params
                });
              }
            };              
            (async ()=>{
            let ngsItemPath = "' . $importFile . '";
            const initialloadModule = await import(ngsItemPath);
            const initialload = new initialloadModule.default();
            NGS.setInitialLoad("' . NGS()->getRoutesEngine()->getContentLoad() . '", ' . json_encode(
                $this->params
            ) . ');';
        if (NGS()->get('IS_NGS_COMPONENT_MOD')) {
            $jsString .= 'NGS.setComponentTampltePath("' . $ngsModuleHost . '/")
                NGS.setEnvironment("' . NGS()->getEnvironment() . '");';
        }
        $jsString .= '
            NGS.setJsPublicDir("' . NGS()->getPublicJsOutputDir() . '");
            NGS.setModule("' . NGS()->getModulesRoutesEngine()->getModuleNS() . '");
            NGS.setTmst("' . time() . '");
            NGS.setModuleHttpHost("' . $ngsModuleHost . '");';

        if (!NGS()->getModulesRoutesEngine()->isDefaultModule()) {
            $jsString .= 'NGS.setModuleHttpHost("' . $ngsModuleHost . '");';
        }
        $staticPath = NGS()->getHttpUtils()->getHttpHost(true);
        if (isset(NGS()->getConfig()->static_path)) {
            $staticPath = NGS()->getHttpUtils()->getHttpHostByNs('', true, false, true);
        }
        $jsString .= 'NGS.setStaticPath("' . $ngsHost . '");';
        foreach ($this->getCustomJsParams() as $key => $value) {
            $jsString .= $key . " = '" . $value . "';";
        }
        $jsString .= $this->getCustomHeader();
        $jsString .= 'const ngsInit = ()=>{
                initialload.initialize();
            };
            document.onreadystatechange = () => {
              if (document.readyState === "complete") {
                ngsInit();
              }
            };
            if (document.readyState === "complete") {
              ngsInit();
            }
             ';
        $jsString .= '
        })();</script></head>';
        $tpl_output = str_replace('</head>', $jsString, $tpl_output);
        if (NGS()->getEnvironment() == "production") {
            $tpl_output = preg_replace('![\t ]*[\r]+[\t ]*!', '', $tpl_output);
        }
        return $tpl_output;
    }

    /**
     * add multiple json parameters
     *
     * @access public
     * @param array $paramsArr
     *
     * @return void
     */
    public function assignJsonParams($paramsArr)
    {
        if (!is_array($paramsArr)) {
            $paramsArr = [$paramsArr];
        }
        $this->params = array_merge($this->params, $paramsArr);
    }


    public function fetchTemplate($templatePath)
    {
        return $this->fetch($templatePath);
    }

    protected function getCustomJsParams()
    {
        return array();
    }


    public function setCustomHeader($customJsHeader)
    {
        $this->customJsHeader = $customJsHeader;
    }

    protected function getCustomHeader()
    {
        return $this->customJsHeader;
    }

    public function getSmartyCompileDir()
    {
        return NGS()->getTemplateDir() . "/" . NGS()->getDefinedValue("SMARTY_COMPILE_DIR");
    }

    public function getSmartyCacheDir()
    {
        return NGS()->getTemplateDir() . "/" . NGS()->getDefinedValue("SMARTY_CACHE_DIR");
    }

    public function getSmartyConfigDir()
    {
        return NGS()->getTemplateDir() . "/" . NGS()->getDefinedValue("SMARTY_CONFIG_DIR");
    }


}
