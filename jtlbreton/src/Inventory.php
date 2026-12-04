<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Installed versions: JTL-Shop, PHP, plugins (tplugin + info.xml), templates, Composer packages.
 */
final class Inventory
{
    public function __construct(private Db $db, private Env $env)
    {
    }

    /**
     * @return array<int, array{id: string, name: string, version: string, dir: string, active: bool}>
     */
    public function plugins(): array
    {
        $out  = [];
        $seen = [];
        if ($this->db->tableExists('tplugin')) {
            foreach ($this->db->all('SELECT cPluginID, cName, nVersion, cVerzeichnis, nStatus FROM tplugin ORDER BY cName') as $r) {
                $dir    = (string)$r['cVerzeichnis'];
                $seen[] = $dir;
                $out[]  = [
                    'id'      => (string)$r['cPluginID'],
                    'name'    => (string)$r['cName'],
                    'version' => $this->xmlVersion($this->env->root . $this->env->pluginDir . $dir . '/info.xml')
                        ?? (string)$r['nVersion'],
                    'dir'     => $dir,
                    'active'  => (int)$r['nStatus'] === 2,
                ];
            }
        }

        return $out;
    }

    /**
     * @return array<int, array{name: string, version: string, dir: string}>
     */
    public function templates(): array
    {
        $out  = [];
        $base = $this->env->root . $this->env->templateDir;
        foreach (glob($base . '*', GLOB_ONLYDIR) ?: [] as $d) {
            $xml = $d . '/template.xml';
            if (!is_file($xml)) {
                continue;
            }
            $out[] = ['name' => basename($d), 'version' => $this->xmlVersion($xml) ?? 'Unbekannt', 'dir' => basename($d)];
        }

        return $out;
    }

    /**
     * Composer packages per location (installed.json preferred, composer.lock fallback).
     *
     * @return array<string, array<string, string>> location => [package => version]
     */
    public function composer(): array
    {
        $root = $this->env->root;
        $locs = ['includes' => $root . 'includes/'];
        foreach (glob($root . $this->env->pluginDir . '*', GLOB_ONLYDIR) ?: [] as $d) {
            $locs[$this->env->pluginDir . basename($d)] = $d . '/';
        }
        foreach (glob($root . $this->env->templateDir . '*', GLOB_ONLYDIR) ?: [] as $d) {
            $locs[$this->env->templateDir . basename($d)] = $d . '/';
        }
        $out = [];
        foreach ($locs as $label => $dir) {
            $pk = self::readInstalled($dir . 'vendor/composer/installed.json') ?? self::readLock($dir . 'composer.lock');
            if ($pk !== null && $pk !== []) {
                $out[$label] = $pk;
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>|null
     */
    public static function readLock(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $j = json_decode((string)file_get_contents($file), true);
        if (!is_array($j)) {
            return null;
        }
        $out = [];
        foreach (array_merge((array)($j['packages'] ?? []), (array)($j['packages-dev'] ?? [])) as $p) {
            if (isset($p['name'], $p['version'])) {
                $out[(string)$p['name']] = Advisories::normVersion((string)$p['version']);
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>|null
     */
    public static function readInstalled(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $j = json_decode((string)file_get_contents($file), true);
        if (!is_array($j)) {
            return null;
        }
        $list = isset($j['packages']) ? (array)$j['packages'] : $j;
        $out  = [];
        foreach ($list as $p) {
            if (is_array($p) && isset($p['name'], $p['version'])) {
                $out[(string)$p['name']] = Advisories::normVersion((string)$p['version']);
            }
        }

        return $out;
    }

    private function xmlVersion(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $head = (string)file_get_contents($file, false, null, 0, 200_000);
        if (preg_match_all('#<Version>\s*([^<\s]+)\s*</Version>#i', $head, $m) && $m[1] !== []) {
            return (string)end($m[1]);
        }

        return null;
    }
}
