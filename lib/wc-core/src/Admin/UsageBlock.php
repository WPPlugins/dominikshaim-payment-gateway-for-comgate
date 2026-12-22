<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore\Admin;

use Shaim\Comgate\WcCore\Module;

/**
 * Vykresleni bloku "Jak modul pouzit" (Module::usage()).
 *
 * Zije zvlast, protoze modul se nastavuje na CTYRECH ruznych obrazovkach a
 * navod musi byt na vsech - jinak zustane bez navodu prave ta skupina, ktera
 * ma nastaveni "hezci" nez ostatni:
 *  - vlastni SettingsPage (86 modulu),
 *  - nativni obrazovka platebni brany ve WooCommerce (11 modulu),
 *  - WooCommerce - Nastaveni - Doprava (dopravci a vydejni mista bez vlastni stranky),
 *  - vlastni admin stranka modulu z adminPages().
 *
 * Zaroven to plati pro vsechny tri runtimy (solo, hub dashboard, verejny
 * wp.org build), takze registrace hooku patri na jedno misto - pri prvnim
 * pokusu byla jen v SoloRuntime a v hubu i ve verejnem buildu by navod
 * u platebnich bran nikdo neuvidel.
 */
final class UsageBlock
{
    /** Odkaz na hodnoceni pluginu; nastavuje ho jen PublicRuntime oficialniho buildu z WordPress.org. */
    private static string $reviewUrl = '';

    /**
     * @param string $url Prazdne = bez odkazu (solo, hub a kompatibilni build na nasich webech).
     *
     * @return void
     */
    public static function setReviewUrl(string $url): void
    {
        self::$reviewUrl = $url;
    }

    /**
     * Blok nad formularem nastaveni. Zamerne neni notice - notice WordPress
     * vytahuje hned pod nadpis a nechceme, aby trvaly navod odsouval nahoru
     * varovani, ktera opravdu neco resi.
     *
     * @param string[] $usage
     * @param string   $moduleName Nazev modulu do nadpisu. Vyplnuje ho jen
     *                             obrazovka, kde muze vedle sebe skoncit vic
     *                             bloku (koren zalozky Doprava); jinde je nazev
     *                             modulu uz v nadpisu stranky a byl by zdvojeny.
     *
     * @return void
     */
    public static function render(array $usage, string $moduleName = ''): void
    {
        $usage = array_values(array_filter(array_map('trim', $usage), static function (string $line): bool {
            return $line !== '';
        }));

        if ($usage === []) {
            return;
        }

        $summary = array_shift($usage);
        $moduleName = trim($moduleName);

        // Nadpis je anglicky zamerne: tenhle soubor se zabaluje i do public buildu
        // pro wordpress.org, kde je anglictina vychozi jazyk. Stejnou konvenci drzi
        // sousedni Admin/SettingsPage.php ("Settings saved."). Cestinu dodava cs_CZ.
        $heading = $moduleName === ''
            ? __('How to use this module', 'dominikshaim-payment-gateway-for-comgate')
            /* translators: %s: nazev modulu, napr. "DPD - vydejni mista (Pickup)" */
            : sprintf(__('How to use this module: %s', 'dominikshaim-payment-gateway-for-comgate'), $moduleName);

        echo '<div class="card" style="max-width:46em;margin:1em 0 1.5em">';
        echo '<h2 style="margin-top:0">' . esc_html($heading) . '</h2>';
        echo '<p style="margin-top:0">' . esc_html($summary) . '</p>';

        if ($usage !== []) {
            echo '<ul style="list-style:disc;margin:0 0 0 1.4em">';
            foreach ($usage as $line) {
                echo '<li>' . esc_html($line) . '</li>';
            }
            echo '</ul>';
        }

        if (self::$reviewUrl !== '') {
            echo '<p style="margin:1em 0 0">' . esc_html__('Does this plugin help you?', 'dominikshaim-payment-gateway-for-comgate')
                . ' <a href="' . esc_url(self::$reviewUrl) . '" target="_blank" rel="noopener noreferrer">'
                . esc_html__('Rate it on WordPress.org', 'dominikshaim-payment-gateway-for-comgate') . '</a></p>';
        }

        echo '</div>';
    }

    /**
     * Navesi navod na vsechny obrazovky, kde se dany modul nastavuje.
     *
     * Vlastni SettingsPage se resi mimo (stranka si navod nese v sobe), protoze
     * tam ho vykresluje primo SettingsPage::render().
     *
     * @param Module $module
     *
     * @return void
     */
    public static function hook(Module $module): void
    {
        $usage = $module->usage();
        if ($usage === []) {
            return;
        }

        // Priorita 5, ne vychozich 10: obsah zalozky si WooCommerce registruje na
        // tentyz hook s prioritou 10 a driv nez my, takze na 10 by navod vysel AZ
        // POD formularem, tesne nad tlacitkem Ulozit zmeny (zmereno na demu).
        $gatewayId = $module->paymentGatewayId();
        if ($gatewayId !== null) {
            add_action('woocommerce_settings_checkout', static function () use ($usage, $gatewayId) {
                if (self::currentSection() === $gatewayId) {
                    self::render($usage);
                }
            }, 5);

            return;
        }

        if ($module->settingsPage() === null && $module->group() === 'shipping') {
            // Tuhle podminku splnuji ctyri moduly (Balik na postu, DPD, DPD SK,
            // zmena vydejniho mista v adminu), takze e-shop, ktery jich ma vic,
            // vidi jejich bloky pod sebou. Nadpis proto nese nazev modulu -
            // bez nej jsou k nerozeznani a rozlisit je jde az z prvni vety.
            // name() se vola az pri vykresleni, stejne jako u ostatnich nazvu
            // modulu v runtimu - registrace hooku muze probehnout driv, nez je
            // nacteny jazykovy katalog.
            add_action('woocommerce_settings_shipping', static function () use ($usage, $module) {
                // Jen na korenu zalozky Doprava; v editaci konkretni zony by to
                // jen prekazelo.
                if (self::currentSection() === '') {
                    self::render($usage, $module->name());
                }
            }, 5);
        }
    }

    /**
     * Obali callback vlastni admin stranky modulu tak, aby se navod vykreslil
     * nad ni. Pouziva se u modulu, ktere vlastni SettingsPage nemaji a jedina
     * jejich obrazovka je stranka z adminPages().
     *
     * @param callable $callback
     * @param string[] $usage
     *
     * @return callable
     */
    public static function wrap(callable $callback, array $usage): callable
    {
        if ($usage === []) {
            return $callback;
        }

        return static function () use ($callback, $usage) {
            self::render($usage);

            return $callback();
        };
    }

    /**
     * Ktera sekce nastaveni WooCommerce se prave vykresluje.
     *
     * @return string
     */
    private static function currentSection(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- jen cteni, ktera sekce nastaveni se prave vykresluje
        return isset($_GET['section']) ? sanitize_title(wp_unslash((string) $_GET['section'])) : '';
    }
}
