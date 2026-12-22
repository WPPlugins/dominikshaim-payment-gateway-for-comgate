<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * Base class for a suite feature module (payment gateway, shipping method,
 * accounting connector, feed, compliance helper...).
 *
 * Analogous to a PrestaShop module class, but here a module is just a small
 * unit that the Suite can enable/disable and boot. All shared infrastructure
 * (config, logging, telemetry, updates) lives in the core, not copy-pasted
 * into every module the way the PrestaShop skeleton does it.
 */
abstract class Module
{
    /**
     * 2026-10-28 - User-Agent vsech odchozich HTTP volani pluginu: UA prohlizece jako PS moduly (vlastnik 27. 10. 2026:
     * jeden User-Agent vsude; WordPress jinak posila WordPress/<verze>; <web>). Jiny jen tam, kde ho predepisuje API
     * dodavatele: GO balik (e-mail uctu) a Fakturoid (nazev aplikace s e-mailem). Hlida to tests/OutgoingUserAgentTest.php.
     */
    public const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/147.0.0.0 Safari/537.36';

    /** Stable machine id, e.g. "bankwire_qr". Used as the enable/disable key. */
    abstract public function id(): string;

    /** Human label shown in the suite dashboard. */
    abstract public function name(): string;

    /** Called once, only when the module is enabled and WooCommerce is ready. */
    abstract public function boot(): void;

    /** Short one-line description for the dashboard tile. */
    public function description(): string
    {
        return '';
    }

    /** Grouping for the dashboard: payment|shipping|accounting|feed|compliance|tools. */
    public function group(): string
    {
        return 'tools';
    }

    /** Native WooCommerce gateway id used for a direct settings link. */
    public function paymentGatewayId(): ?string
    {
        return null;
    }

    /** Whether the module is on by default before the merchant touches anything. */
    public function defaultEnabled(): bool
    {
        return false;
    }

    /**
     * Optional declarative settings page (shown as a submenu under "Shaim
     * Suite"). Payment gateways return null - they use the native WooCommerce
     * gateway settings screen instead.
     */
    public function settingsPage(): ?\Shaim\Comgate\WcCore\Admin\SettingsPage
    {
        return null;
    }

    /**
     * Register notices rendered on this module's settings page.
     *
     * The hub and solo runtimes call this only while the module is active.
     */
    public function registerSettingsNotices(): void
    {
    }

    /**
     * Export a vymaz osobnich udaju v nastrojich WordPressu a odkazy na odhlaseni z uz odeslanych e-mailu. Data modulu
     * zustavaji v databazi i po jeho vypnuti, proto tuhle cast v sade vola Plugin::boot() i u vypnuteho modulu (Woo#694).
     * Zapnuty modul ji vola sam z boot(), jinde se neregistruje, at neni dvakrat. Bezi uz na plugins_loaded, tedy bez __().
     */
    public function registerPrivacy(): void
    {
    }

    /** Called once when the module is switched on in the dashboard. */
    public function onEnable(): void
    {
    }

    /** Called once when the module is switched off (e.g. cancel schedules). */
    public function onDisable(): void
    {
    }

    /** Create/upgrade DB tables. Run on plugin activation and on enable. */
    public function install(): void
    {
    }

    /**
     * Register rewrite rules needed by the module during activation/upgrade.
     * Return true when WordPress should flush its persisted rewrite rules.
     */
    public function registerRewriteRules(): bool
    {
        return false;
    }

    /**
     * Smaze data modulu (tabulky, soubory, ulozene klice). Vola ho jen Uninstall::run() z uninstall.php pluginu,
     * tedy pri smazani pluginu na strance Pluginy, a jen kdyz obchodnik v nastaveni modulu zapnul "Pri smazani
     * pluginu smazat i data modulu" (pole Uninstall::field()) a tentyz modul nenese jiny aktivni plugin.
     * Deaktivace vola jen onDisable(), aktualizace pluginu nic. Modul, ktery metodu prepise, tu volbu musi
     * nabidnout v nastaveni (Woo#284).
     */
    public function uninstall(): void
    {
    }

    /**
     * Extra admin screens (beyond the settings page) registered as submenus when
     * the module is enabled. The optional parent_slug overrides the runtime's
     * default menu parent.
     *
     * @return array<int,array{slug:string,title:string,callback:callable,parent_slug?:string}>
     */
    public function adminPages(): array
    {
        return [];
    }

    /**
     * Navod k pouziti modulu, vykresleny nahore na jeho strance nastaveni.
     *
     * 2026-09-06 - obchodnik se zapnutym modulem nemel odkud zjistit, ze se
     * formular vklada zkratkou: byla zminena jen na vedlejsi strance se seznamem
     * zadosti. Navod proto patri tam, kde se modul nastavuje, ne do souboru v ZIPu.
     *
     * Prvni radek je shrnuti "k cemu to je", dalsi nesou to, co obchodnik
     * potrebuje k rozjeti: kam se to na webu vlozi, co uz je zapnute a na cem to
     * zavisi. Presny tvar zkratky sem patri VZDY - je to jedina vec, kterou
     * uzivatel nikde jinde neuhodne.
     *
     * Prazdne pole = blok se nevykresli.
     *
     * @return string[]
     */
    public function usage(): array
    {
        return [];
    }
}
