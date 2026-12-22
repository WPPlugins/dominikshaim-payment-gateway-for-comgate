<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * Suite runtime: a tiny registry + bootstrapper shared by all modules.
 *
 * The hub plugin registers Module instances; the Suite decides which are
 * enabled and boots them once WooCommerce is initialised. This is the single
 * shared bootstrap the PrestaShop side never had (every PS module re-implements
 * the same ~150 lines).
 */
final class Suite
{
    private static ?Suite $instance = null;

    /** @var array<string,Module> */
    private array $modules = [];

    private Config $config;

    private string $version = '0.0.0';

    private string $pluginFile = '';

    private bool $initialized = false;

    /** @var array<string,string> namespace prefix => asset base URL */
    private array $assetBases = [];

    private function __construct()
    {
        $this->config = new Config('shaim');
    }

    public static function instance(): Suite
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function init(string $pluginFile, string $version): void
    {
        if ($this->pluginFile === '') {
            $this->pluginFile = $pluginFile;
            $this->version = $version;
        }

        // A-la-carte: kazdy samostatny plugin vola init(), ale hooky navesime jen
        // jednou (jinak by bootModules/registerAdmin bezely vickrat).
        if ($this->initialized) {
            return;
        }
        $this->initialized = true;

        Mail::registerSenderFilters();
        // Platebni brany musi stihnout filtr 'woocommerce_payment_gateways' driv,
        // nez WC postavi seznam bran - na woocommerce_init je pozde (load-order
        // race, posledni brana vypadne). Bootujeme je uz na plugins_loaded
        // (stejne jako SoloRuntime); ostatni moduly az na woocommerce_init.
        add_action('plugins_loaded', [$this, 'bootPaymentModules'], 20);
        add_action('woocommerce_init', [$this, 'bootModules']);
        add_action('admin_menu', [$this, 'registerAdmin']);
    }

    public function registerAdmin(): void
    {
        (new \Shaim\Comgate\WcCore\Admin\Dashboard($this))->register();
    }

    public function register(Module $module): void
    {
        $this->modules[$module->id()] = $module;
    }

    /** @return array<string,Module> */
    public function modules(): array
    {
        return $this->modules;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function version(): string
    {
        return $this->version;
    }

    /**
     * Registruje zakladni URL pro assety daneho namespace (klic = prefix tridy).
     * V monolitu se registruje siroky `Shaim\Comgate\WcSuite` -> URL pluginu; v a-la-carte
     * kazdy samostatny plugin registruje svuj modul-namespace -> URL sveho pluginu.
     */
    public function registerAssetBase(string $namespacePrefix, string $url): void
    {
        $this->assetBases[trim($namespacePrefix, '\\') . '\\'] = rtrim($url, '/') . '/';
    }

    /**
     * Sestavi URL assetu pro volajici tridu (resi monolit i samostatny plugin).
     *
     * Navratovy typ je zuzeny zamerne: `wp_register_script()` a `wp_enqueue_script()` prijimaji
     * podle stubu WordPressu 7.1 jen `non-empty-string|false`. Prazdny retezec by neskoncil chybou,
     * ale registraci handle bez zdroje - skript by se tise nikdy nenacetl.
     *
     * @param non-empty-string $relative
     *
     * @return non-empty-string
     */
    public function assetUrl(string $forClass, string $relative): string
    {
        $forClass = ltrim($forClass, '\\');
        $best = '';
        $bestLen = -1;
        foreach ($this->assetBases as $prefix => $url) {
            if (strpos($forClass, $prefix) === 0 && strlen($prefix) > $bestLen) {
                $best = $url;
                $bestLen = strlen($prefix);
            }
        }
        if ($best === '') {
            $best = defined('SHAIM_WC_SUITE_URL') ? SHAIM_WC_SUITE_URL : '';
        }

        $path = ltrim($relative, '/');

        // Cesta ze samych lomitek je nesmyslny vstup, ktery zadny dnesni volajici neposila
        // (vsech 64 mist predava literal typu 'assets/js/x.js'). Vetev tu je proto, aby byl
        // navratovy typ dokazatelny bez castu a bez potlaceni.
        return $path === '' ? $relative : $best . $path;
    }

    public function pluginFile(): string
    {
        return $this->pluginFile;
    }

    public function isEnabled(Module $module): bool
    {
        $enabled = (array) $this->config->get('enabled_modules', []);

        if (!array_key_exists($module->id(), $enabled)) {
            return $module->defaultEnabled();
        }

        return !empty($enabled[$module->id()]);
    }

    public function setEnabled(string $moduleId, bool $on): void
    {
        $module = $this->modules[$moduleId] ?? null;
        $was = $module !== null && $this->isEnabled($module);

        $enabled = (array) $this->config->get('enabled_modules', []);
        $enabled[$moduleId] = $on;
        $this->config->set('enabled_modules', $enabled);

        if ($module !== null && $on !== $was) {
            $on ? $module->onEnable() : $module->onDisable();
        }
    }

    /**
     * Platebni moduly bootujeme drive (plugins_loaded), aby stihly registrovat
     * branu do 'woocommerce_payment_gateways'. Gateway boot je cista registrace
     * hooku, takze ho lze bezpecne spustit uz tady.
     */
    public function bootPaymentModules(): void
    {
        if (!class_exists('WooCommerce')) {
            return;
        }
        foreach ($this->modules as $module) {
            if ($module->group() === 'payment' && $this->isEnabled($module)) {
                $module->boot();
            }
        }
    }

    public function bootModules(): void
    {
        foreach ($this->modules as $module) {
            // Platby uz bootnute na plugins_loaded (bootPaymentModules).
            if ($module->group() === 'payment') {
                continue;
            }
            if ($this->isEnabled($module)) {
                $module->boot();
            }
        }
    }
}
