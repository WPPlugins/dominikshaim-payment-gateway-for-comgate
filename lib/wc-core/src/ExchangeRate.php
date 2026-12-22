<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * Kanonicky, solo-safe helper pro prepocty men.
 *
 * Ceny (perUnit) bere z marzovych kurzu modulu Cnb - pocet jednotek meny za
 * 1 jednotku zakladni meny e-shopu, stejne jako ceny na webu. Doklady
 * a ucetni exporty (perUnitOn) prevadeji cistym kurzem CNB/ECB bez marze
 * (ZDPH par. 4 odst. 8): k datu z historie modulu Cnb, jinak aktualnim
 * kurzem z raw mapy "CZK za jednotku meny" v option shaim_kurz_cnb_rates.
 * Ta je i fallbackem perUnit() pro starsi instalace bez marzovych kurzu.
 * Souborove ucetni exporty (perUnitOnDay) dokladu starsimu nez historie kurzu
 * aktualni kurz nedaji (Woo#164).
 *
 * WC-core je bundlovan v kazdem solo pluginu, takze tento helper je vzdy
 * dostupny bez zavislosti na treti class (Cnb::class atd.).
 */
final class ExchangeRate
{
    private const OPTION = 'shaim_kurz_cnb_rates';

    private const OPTION_ALL_FROM_BASE = 'shaim_kurz_cnb_all_from_base';

    private const OPTION_BASE = 'shaim_kurz_cnb_base';

    /**
     * Tabulka denni historie kurzu, kterou plni modul Cnb (History::record()).
     * Nazev je literal ze stejneho duvodu jako nazvy option vyse - solo build
     * prejmenovava jmenne prostory, ne retezce, takze na tabulku dosahne kazdy
     * plugin bez zavislosti na tride modulu Cnb.
     */
    private const HISTORY_TABLE = 'shaim_kurz_cnb_history';

    /** Den bez horni meze pro historicRates(): posledni zaznam kazde meny, kterou historie vede (Woo#164). */
    private const HISTORY_ANY_DAY = '9999-12-31';

    /** @var array<string,array<string,float>> kurzy k datu, memo v ramci requestu */
    private static array $historyCache = [];

    /** Tabulka historie neexistuje (instalace bez modulu Cnb) - dal se na ni neptame. */
    private static bool $historyUnavailable = false;

    /**
     * Vraci pocet jednotek cilove meny za 1 jednotku zdrojove meny.
     * Priklad: perUnit('EUR', 'CZK') => 25.40.
     *
     * Aktualni kurz pro ceny (feedy, poplatky, limity): marze je uz obsazena
     * v kurzech vuci zakladni mene a aplikuje se pred vypoctem krizoveho
     * kurzu. Doklad prevadi perUnitOn(). Neznamy kurz vraci 0.0.
     */
    public static function perUnit(string $from, string $to = 'CZK'): float
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));
        $rate = 0.0;

        if ($from !== '' && $to !== '') {
            if ($from === $to) {
                $rate = 1.0;
            } else {
                $rate = self::adjustedRate($from, $to);
                if ($rate <= 0.0) {
                    $rate = self::legacyRate($from, $to);
                }
            }
        }

        /**
         * Filtruje pocet jednotek cilove meny za 1 jednotku zdrojove meny.
         *
         * @param float  $rate Vypocteny kurz; 0.0 kdyz kurz neni znamy.
         * @param string $from ISO kod zdrojove meny.
         * @param string $to   ISO kod cilove meny.
         */
        if (function_exists('apply_filters')) {
            return (float) \apply_filters('shaim_wc_exchange_rate_per_unit', $rate, $from, $to);
        }

        return $rate;
    }

    /**
     * Prepocitava WOOCS i ceny v kosiku? V rezimu vice men ano a aktualni mena je skutecna mena kosiku.
     * Jinak WOOCS jen zobrazuje prepoctene ceny a kosik zustava v zakladni mene obchodu.
     */
    public static function woocsConvertsCart(): bool
    {
        global $WOOCS;

        return is_object($WOOCS) && !empty($WOOCS->is_multiple_allowed);
    }

    /**
     * Jednotek aktualni meny WOOCS za 1 jednotku zakladni meny obchodu, pro castky zadane v zakladni mene.
     * 1.0 bez WOOCS a kdyz kosik zustava v zakladni mene. Stejny vypocet jako WOOCS::woocs_exchange_value().
     */
    public static function woocsRate(): float
    {
        global $WOOCS;

        return self::woocsConvertsCart() ? (float) $WOOCS->get_currencies()[$WOOCS->current_currency]['rate'] : 1.0;
    }

    /**
     * Pocet jednotek meny feedu $to za 1 jednotku zakladni meny $from. Zakaznik z odkazu s menou vidi na strance cenu
     * pocitanou kurzem WOOCS, ne CNB, i bez rezimu vice men (tam v zakladni mene zustava jen pokladna), takze feed pocita
     * stejne. Bez WOOCS a kdyz WOOCS menu nema nebo ma bez kurzu, perUnit().
     */
    public static function feedRate(string $from, string $to): float
    {
        global $WOOCS;
        $rate = is_object($WOOCS) && method_exists($WOOCS, 'get_currencies') ? (float) ($WOOCS->get_currencies()[$to]['rate'] ?? 0.0) : 0.0;

        return $rate > 0.0 ? $rate : self::perUnit($from, $to);
    }

    /**
     * Prepne WOOCS jen pro tento beh na zakladni menu obchodu, do uloziste navstevnika se nezapisuje.
     *
     * @return string|null puvodni mena pro restoreWoocs(), null = nebylo co prepinat
     */
    public static function forceWoocsDefault(): ?string
    {
        global $WOOCS;
        if (!is_object($WOOCS) || !isset($WOOCS->current_currency, $WOOCS->default_currency)) {
            return null;
        }
        $previous = (string) $WOOCS->current_currency;
        $WOOCS->current_currency = $WOOCS->default_currency;

        return $previous;
    }

    /**
     * Prepne WOOCS jen pro tento beh na menu $currency, do uloziste navstevnika se nezapisuje. WooCommerce pak
     * zaokrouhluje na desetinna mista teto meny a wc_price() ji dava znak i pozici meny z nastaveni WOOCS. Bez WOOCS
     * a s menou, kterou WOOCS nema, se nic neprepina.
     * 2026-12-17 - Woo#813: platebni udaje a QR brany Prevod s QR v mene objednavky, ne v mene zvolene navstevnikem.
     *
     * @return string|null puvodni mena pro restoreWoocs(), null = nebylo co prepinat
     */
    public static function forceWoocsCurrency(string $currency): ?string
    {
        global $WOOCS;
        if (!is_object($WOOCS) || !isset($WOOCS->current_currency) || !method_exists($WOOCS, 'get_currencies')) {
            return null;
        }
        $currencies = $WOOCS->get_currencies();
        if (!is_array($currencies) || !isset($currencies[$currency])) {
            return null;
        }
        $previous = (string) $WOOCS->current_currency;
        $WOOCS->current_currency = $currency;

        return $previous;
    }

    public static function restoreWoocs(?string $currency): void
    {
        global $WOOCS;
        if ($currency !== null && is_object($WOOCS) && isset($WOOCS->current_currency)) {
            $WOOCS->current_currency = $currency;
        }
    }

    /**
     * Mena pro parametr currency v odkazu z feedu: WOOCS z nej nastavi aktualni menu navstevnika. Cena ve feedu je
     * v mene kanalu nebo trhu, novy navstevnik z holeho odkazu ale prijde v zakladni mene. Bez WOOCS nebo s menou,
     * kterou WOOCS nema zapnutou, '' (odkaz zustava holy).
     *
     * 2026-11-30 - #353: drive kopie woocsCurrency() ve feedech (Feeds, GLAMI, ChatGPT Ads; P3-02b, RC-10).
     */
    public static function woocsUrlCurrency(string $currency): string
    {
        global $WOOCS;
        if (!is_object($WOOCS) || !method_exists($WOOCS, 'set_currency') || !method_exists($WOOCS, 'get_currencies')) {
            return '';
        }

        return isset($WOOCS->get_currencies()[$currency]) ? $currency : '';
    }

    /**
     * Vraci kolik CZK odpovida 1 jednotce $currency.
     * Priklad: czkPerUnit('EUR') => 25.40
     *
     * @param string $currency ISO kod cizi meny (napr. 'EUR', 'USD').
     * @param string $base     ISO kod domaci meny (vychozi 'CZK').
     * @return float Kladna hodnota = kurz; 0.0 = kurz neznamy.
     */
    public static function czkPerUnit(string $currency, string $base = 'CZK'): float
    {
        return self::perUnit($currency, $base);
    }

    /**
     * Kurz pro doklady a ucetni exporty: cisty kurz CNB/ECB bez marze
     * z nastaveni modulu Cnb, platny K DANEMU DNI. Doklad k objednavce musi
     * pouzit kurz z okamziku objednavky, ne kurz ze dne, kdy se doklad
     * vystavuje - jinak se kazda faktura v cizi mene preceni. Marze patri jen
     * cenam (perUnit()); v dokladu by DPH v Kc prepocetla jinym kurzem, nez
     * pripousti ZDPH par. 4 odst. 8 (audit 2026-10-24, OTH-B-01).
     *
     * Zdrojem je denni historie modulu Cnb ("kolik jednotek meny za 1 jednotku
     * zakladni meny", bez marze). Kdyz pro dany den zaznam neni (starsi
     * objednavka nez historie, chybejici modul Cnb) nebo datum chybi, vraci se
     * aktualni cisty kurz z option shaim_kurz_cnb_rates.
     *
     * 2026-12-05 - Woo#498: danove doklady (faktura PDF, Fakturoid, iDoklad, ABRA Flexi, Vyfakturuj) a ucetni exporty
     * (Woo#164) berou perUnitOnDay(), doklad starsi nez historie kurzu aktualni kurz nedostane. perUnitOn() zustava
     * ostatnim modulum (vernostni program, obrat skupin, konverze, export objednavek).
     *
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     * @param string $date datum Y-m-d; prazdne = aktualni kurz
     *
     * @return float Kladna hodnota = kurz; 0.0 = kurz neznamy.
     */
    public static function perUnitOn(string $from, string $to, string $date): float
    {
        return self::dated($from, $to, $date, false);
    }

    /**
     * Vraci kolik CZK odpovidalo 1 jednotce $currency k danemu dni.
     *
     * @param string $currency ISO kod cizi meny (napr. 'EUR', 'USD')
     * @param string $date     datum Y-m-d; prazdne = aktualni kurz
     * @param string $base     ISO kod domaci meny (vychozi 'CZK')
     *
     * @return float Kladna hodnota = kurz; 0.0 = kurz neznamy.
     */
    public static function czkPerUnitOn(string $currency, string $date, string $base = 'CZK'): float
    {
        return self::perUnitOn($currency, $base, $date);
    }

    /**
     * 2026-11-14 - Woo#164: kurz souboroveho ucetniho exportu jen ke dni dokladu. Jako perUnitOn(), ale doklad starsi nez
     * historie kurzu sve meny (modul Kurzy CNB / ECB zapnuty az po nem, zpetne historii nedoplni) nedostane aktualni kurz:
     * vraci 0.0, export ho vynecha jako doklad bez kurzu (Woo#154) a ABRA Flexi XML kurz neposle a prepocte doklad svym
     * listkem. Drive se takovy doklad zauctoval dnesnim kurzem. PS bere kurz zmrazeny v objednavce (conversion_rate,
     * shaim_kurz_cnb_order), Forga kurz objednavky (exchange_rate), dnesni kurz doklad nedostane ani tam. Bez historie
     * (modul Kurzy nikdy nebezel) a u meny, kterou historie nevede, zustava aktualni kurz jako u perUnitOn().
     *
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     * @param string $date datum dokladu Y-m-d; prazdne = aktualni kurz
     *
     * @return float Kladna hodnota = kurz; 0.0 = kurz ke dni dokladu neznamy.
     */
    public static function perUnitOnDay(string $from, string $to, string $date): float
    {
        return self::dated($from, $to, $date, true);
    }

    /**
     * 2026-11-14 - Woo#164: kolik CZK odpovidalo 1 jednotce $currency ke dni dokladu, bez aktualniho kurzu pro doklad starsi
     * nez historie kurzu (perUnitOnDay()).
     *
     * @param string $currency ISO kod cizi meny
     * @param string $date     datum dokladu Y-m-d; prazdne = aktualni kurz
     * @param string $base     ISO kod domaci meny (vychozi 'CZK')
     *
     * @return float Kladna hodnota = kurz; 0.0 = kurz ke dni dokladu neznamy.
     */
    public static function czkPerUnitOnDay(string $currency, string $date, string $base = 'CZK'): float
    {
        return self::perUnitOnDay($currency, $base, $date);
    }

    /**
     * 2026-12-09 - Woo#640 (parita PS#1297 shaim_zalohova_faktura::KurzDokladu): kurz z kurzovniho listku k danemu dni, jen
     * z historie modulu Kurzy CNB / ECB a nejvys tyden stary. Danovy doklad k prijate platbe prevadi DPH do meny obchodu
     * kurzem ke dni prijeti platby: CZ par. 4 odst. 8 ZDPH kurz CNB platny v ten den, tedy posledni listek k tomu dni (doklad
     * vystaveny v pracovni den pred vyhlasenim listku kolem 14:30 nese listek predchoziho pracovniho dne), SK par. 26 ods. 1
     * zakona o DPH kurz ECB vyhlaseny den pred vznikom danovej povinnosti ($dayBefore: posledni listek pred tim dnem).
     * Listek starsi nez tyden (i o Vanocich je bez listku nejvys 5 dni) zustal po zastavenem cronu nebo vypnutem modulu
     * a nebere se. Na rozdil od perUnitOnDay() tu neni aktualni kurz jako nahrada, doklad pak vezme kurz objednavky.
     *
     * @param string $from      ISO kod zdrojove meny
     * @param string $to        ISO kod cilove meny
     * @param string $date      den Y-m-d
     * @param bool   $dayBefore jen listek vyhlaseny pred $date (obchod v eurech, kurz ECB)
     *
     * @return float Kladna hodnota = kurz; 0.0 = listek z tydne pred dnem neni.
     */
    public static function perUnitFromListing(string $from, string $to, string $date, bool $dayBefore): float
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($date), new \DateTimeZone('UTC'));
        $base = strtoupper(trim((string) get_option(self::OPTION_BASE, '')));
        $rate = 0.0;

        if ($from !== '' && $to !== '' && $base !== '' && $day !== false) {
            $rates = self::listingRates($day->sub(new \DateInterval('P7D'))->format('Y-m-d'), ($dayBefore ? $day->sub(new \DateInterval('P1D')) : $day)->format('Y-m-d'));
            $fromListing = $from === $base ? 1.0 : (float) ($rates[$from] ?? 0.0);
            $toListing = $to === $base ? 1.0 : (float) ($rates[$to] ?? 0.0);
            if ($fromListing > 0.0 && $toListing > 0.0) {
                $rate = $toListing / $fromListing;
            }
        }

        // Stejny filtr jako perUnit() a perUnitOn(): prepis kurzu na e-shopu plati i tady.
        if (function_exists('apply_filters')) {
            return (float) \apply_filters('shaim_wc_exchange_rate_per_unit', $rate, $from, $to);
        }

        return $rate;
    }

    /**
     * 2026-12-05 - Woo#498 (kontrola RV5W20 B2): je den dokladu starsi nez historie kurzu nektere z obou men? Takovy doklad
     * kurz z perUnitOnDay() nedostane nikdy, modul Kurzy CNB / ECB historii zpetne nedoplni. Fakturoid a iDoklad podle toho
     * obchodnikovi neradi doplnit kurz v modulu Kurzy, ale vystavit fakturu rucne, jako ucetni exporty po Woo#164.
     *
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     * @param string $date datum dokladu Y-m-d; prazdne = ne (perUnitOnDay() bez data vraci aktualni kurz)
     *
     * @return bool
     */
    public static function dayPredatesHistory(string $from, string $to, string $date): bool
    {
        $date = trim($date);

        return $date !== '' && self::predatesHistory(strtoupper(trim($from)), strtoupper(trim($to)), $date);
    }

    /**
     * Kurz k datu pro perUnitOn() a perUnitOnDay().
     *
     * @param string $from    ISO kod zdrojove meny
     * @param string $to      ISO kod cilove meny
     * @param string $date    datum Y-m-d; prazdne = aktualni kurz
     * @param bool   $dayOnly ucetni export: doklad starsi nez historie kurzu aktualni kurz nedostane (Woo#164)
     *
     * @return float Kladna hodnota = kurz; 0.0 = kurz neznamy.
     */
    private static function dated(string $from, string $to, string $date, bool $dayOnly): float
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));
        $date = trim($date);
        $rate = 0.0;

        if ($from !== '' && $to !== '') {
            if ($from === $to) {
                $rate = 1.0;
            } else {
                $rate = $date !== '' ? self::historicRate($from, $to, $date) : 0.0;
                // 2026-11-14 - Woo#164: doklad starsi nez historie kurzu dostal v ucetnim exportu dnesni kurz
                if ($rate <= 0.0 && !($dayOnly && $date !== '' && self::predatesHistory($from, $to, $date))) {
                    $rate = self::legacyRate($from, $to);
                }
            }
        }

        // Stejny dokumentovany filtr jako u perUnit() - prepis kurzu na e-shopu
        // musi platit i pro doklady.
        if (function_exists('apply_filters')) {
            return (float) \apply_filters('shaim_wc_exchange_rate_per_unit', $rate, $from, $to);
        }

        return $rate;
    }

    /**
     * 2026-11-14 - Woo#164: je den dokladu starsi nez historie kurzu nektere z obou men? Historie menu vede (ma k ni
     * nejaky zaznam), ale k danemu dni ani drive zadny: modul Kurzy zacal kurzy ukladat az po dokladu a zpetne je
     * nedoplni. Zakladni mena obchodu v historii neni (kurz 1), mena, kterou historie nevede, se nepocita.
     *
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     * @param string $date datum dokladu Y-m-d
     *
     * @return bool
     */
    private static function predatesHistory(string $from, string $to, string $date): bool
    {
        $tracked = self::historicRates(self::HISTORY_ANY_DAY);
        $onDay = self::historicRates($date);
        foreach ([$from, $to] as $code) {
            if (isset($tracked[$code]) && !isset($onDay[$code])) {
                return true;
            }
        }

        return false;
    }

    private static function adjustedRate(string $from, string $to): float
    {
        $base = strtoupper(trim((string) get_option(self::OPTION_BASE, '')));
        $rates = (array) get_option(self::OPTION_ALL_FROM_BASE, []);
        if ($base === '' || $rates === []) {
            return 0.0;
        }

        $fromBase = $from === $base ? 1.0 : (float) ($rates[$from] ?? 0.0);
        $toBase = $to === $base ? 1.0 : (float) ($rates[$to] ?? 0.0);
        if ($fromBase <= 0.0 || $toBase <= 0.0) {
            return 0.0;
        }

        return $toBase / $fromBase;
    }

    /**
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     * @param string $date datum Y-m-d
     *
     * @return float 0.0 = pro dany den kurz neznamy
     */
    private static function historicRate(string $from, string $to, string $date): float
    {
        $rates = self::historicRates($date);
        if ($rates === []) {
            return 0.0;
        }

        $base = strtoupper(trim((string) get_option(self::OPTION_BASE, '')));
        if ($base === '') {
            return 0.0;
        }

        $fromBase = $from === $base ? 1.0 : (float) ($rates[$from] ?? 0.0);
        $toBase = $to === $base ? 1.0 : (float) ($rates[$to] ?? 0.0);
        if ($fromBase <= 0.0 || $toBase <= 0.0) {
            return 0.0;
        }

        return $toBase / $fromBase;
    }

    /**
     * Kurzy vsech men k danemu dni - pro kazdou menu nejblizsi starsi nebo
     * rovny zaznam (kdyz se v dany den listek nezverejnil, plati posledni znamy).
     *
     * @param string $date datum Y-m-d
     *
     * @return array<string,float>
     */
    private static function historicRates(string $date): array
    {
        if (self::$historyUnavailable) {
            return [];
        }

        if (isset(self::$historyCache[$date])) {
            return self::$historyCache[$date];
        }

        global $wpdb;
        if (!$wpdb instanceof \wpdb) {
            return [];
        }

        $table = $wpdb->prefix . self::HISTORY_TABLE;

        // Tabulku zaklada az modul Cnb. Bez nej dotaz skonci chybou, kterou
        // potlacime a uz se neopakuje - jinak by kazdy doklad hlasil chybu SQL.
        $suppressed = $wpdb->suppress_errors(true);
        // Nazev tabulky jde do prepare() jako %i (identifier, WP 6.2+), takze cely dotaz
        // zustava literalni retezec - jinak ho staticka analyza pravem hlasi jako
        // slozeny z promennych a nelze u nej dokazat, ze v nem neni cizi vstup.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT h.currency AS currency, h.rate AS rate
                 FROM %i h
                 INNER JOIN (
                     SELECT currency, MAX(rate_date) AS max_date
                     FROM %i
                     WHERE rate_date <= %s
                     GROUP BY currency
                 ) latest
                 ON latest.currency = h.currency AND latest.max_date = h.rate_date',
                $table,
                $table,
                $date
            ),
            ARRAY_A
        );
        $failed = (string) $wpdb->last_error !== '';
        $wpdb->suppress_errors($suppressed);

        if ($failed) {
            self::$historyUnavailable = true;

            return [];
        }

        $result = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $code = strtoupper((string) ($row['currency'] ?? ''));
                $rate = (float) ($row['rate'] ?? 0.0);
                if ($code !== '' && $rate > 0.0) {
                    $result[$code] = $rate;
                }
            }
        }

        self::$historyCache[$date] = $result;

        return $result;
    }

    /**
     * 2026-12-09 - Woo#640: kurzy vsech men z posledniho listku v rozmezi dni (perUnitFromListing()). Jako historicRates(),
     * jen s dolni mezi dne; bez mezipameti, dotaz bezi jednou pri vystaveni dokladu.
     *
     * @param string $since prvni den rozmezi Y-m-d
     * @param string $upTo  posledni den rozmezi Y-m-d
     *
     * @return array<string,float>
     */
    private static function listingRates(string $since, string $upTo): array
    {
        if (self::$historyUnavailable) {
            return [];
        }

        global $wpdb;
        if (!$wpdb instanceof \wpdb) {
            return [];
        }

        $table = $wpdb->prefix . self::HISTORY_TABLE;
        // Bez modulu Cnb tabulka neni, chybu potlacime a dal se na ni neptame (jako historicRates()).
        $suppressed = $wpdb->suppress_errors(true);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT h.currency AS currency, h.rate AS rate
                 FROM %i h
                 INNER JOIN (
                     SELECT currency, MAX(rate_date) AS max_date
                     FROM %i
                     WHERE rate_date >= %s AND rate_date <= %s
                     GROUP BY currency
                 ) latest
                 ON latest.currency = h.currency AND latest.max_date = h.rate_date',
                $table,
                $table,
                $since,
                $upTo
            ),
            ARRAY_A
        );
        $failed = (string) $wpdb->last_error !== '';
        $wpdb->suppress_errors($suppressed);

        if ($failed) {
            self::$historyUnavailable = true;

            return [];
        }

        $result = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $code = strtoupper((string) ($row['currency'] ?? ''));
            $listed = (float) ($row['rate'] ?? 0.0);
            if ($code !== '' && $listed > 0.0) {
                $result[$code] = $listed;
            }
        }

        return $result;
    }

    /**
     * Aktualni cisty kurz zdroje bez marze z mapy "CZK za jednotku meny"
     * (option shaim_kurz_cnb_rates plni modul Cnb pri kazdem stazeni listku).
     *
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     *
     * @return float 0.0 = kurz neznamy
     */
    private static function legacyRate(string $from, string $to): float
    {
        $rates = (array) get_option(self::OPTION, []);
        $fromCzk = $from === 'CZK' ? 1.0 : (float) ($rates[$from] ?? 0.0);
        $toCzk = $to === 'CZK' ? 1.0 : (float) ($rates[$to] ?? 0.0);
        if ($fromCzk <= 0.0 || $toCzk <= 0.0) {
            return 0.0;
        }

        return $fromCzk / $toCzk;
    }
}
