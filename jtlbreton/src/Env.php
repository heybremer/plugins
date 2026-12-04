<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Shop environment facts, read once. In the shop built via fromShop(); in tests set directly.
 */
final class Env
{
    /**
     * @param string[]             $loggerModes   values of CONF_GLOBAL admin_login_logger_mode ('db', 'file')
     * @param array<string, mixed> $constants     debug-relevant constants
     * @param array<string, string> $globalConf   global_cookie_* settings
     */
    public function __construct(
        public string $root,
        public string $shopVersion,
        public string $phpVersion,
        public array $loggerModes,
        public string $authLogFile,
        public string $shopUrl,
        public array $constants = [],
        public array $globalConf = [],
        public int $adminGroup = 1,
        public string $pluginDir = 'plugins/',
        public string $templateDir = 'templates/'
    ) {
    }

    public static function fromShop(): self
    {
        $modes = [];
        $conf  = [];
        try {
            $raw   = \JTL\Shop::getSettingValue(\CONF_GLOBAL, 'admin_login_logger_mode');
            $modes = is_array($raw) ? array_map('strval', $raw) : ($raw === null || $raw === '' ? [] : [(string)$raw]);
            foreach (['global_cookie_secure', 'global_cookie_httponly', 'global_cookie_samesite'] as $k) {
                $v        = \JTL\Shop::getSettingValue(\CONF_GLOBAL, $k);
                $conf[$k] = is_scalar($v) ? (string)$v : '';
            }
        } catch (\Throwable) {
        }
        $consts = [];
        foreach ([
            'DEBUG_LEVEL', 'SMARTY_DEBUG_CONSOLE', 'NICEDB_EXCEPTION_ECHO', 'NICEDB_EXCEPTION_BACKTRACE',
            'PROFILE_SHOP', 'PROFILE_QUERIES', 'PROFILE_QUERIES_ECHO', 'PROFILE_PLUGINS', 'PLUGIN_DEV_MODE',
            'SHOW_DEBUG_BAR', 'TEMPLATE_DEV_MODE', 'SAFE_MODE', 'ADMIN_MIGRATION', 'SHOP_LOG_LEVEL',
        ] as $c) {
            if (defined($c)) {
                $consts[$c] = constant($c);
            }
        }
        $consts['ini.display_errors'] = (string)ini_get('display_errors');

        return new self(
            \PFAD_ROOT,
            \APPLICATION_VERSION,
            PHP_VERSION,
            $modes,
            \PFAD_LOGFILES . 'auth.log',
            rtrim(\JTL\Shop::getURL(), '/') . '/',
            $consts,
            $conf,
            \defined('ADMINGROUP') ? (int)\ADMINGROUP : 1,
            \defined('PFAD_PLUGIN') ? \PFAD_PLUGIN : 'plugins/',
            \defined('PFAD_TEMPLATES') ? \PFAD_TEMPLATES : 'templates/'
        );
    }
}
