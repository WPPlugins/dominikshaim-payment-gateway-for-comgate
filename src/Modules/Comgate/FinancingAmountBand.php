<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Modules\Comgate;

/**
 * Castky, ve kterych Comgate bere splatky (LOAN_*), platbu na tretiny (PART_*) a odlozenou
 * platbu (LATER_*). Mimo ne zakaznik metodu v pokladne nevidi, misto aby mu ji zamitla brana.
 *
 * method.json zadny rozsah castky nevraci, plati apidoc Comgate, cteno 22. 10. 2026 (shodne
 * s tabulkou Forgy ComgateFinancingAmountBand, ctenou 13. 10. a 21. 10. 2026):
 * - LOAN_*  https://apidoc.comgate.cz/nakup-na-splatky/
 * - LATER_* https://apidoc.comgate.cz/odlozena-platba/
 * - PART_*  https://apidoc.comgate.cz/platba-na-tretiny/
 *
 * 2026-12-15 - Woo#762: Skip Pay na tretiny (PART_SKIPPAY, PART_SK_SKIPPAY) cteno znovu 15. 12. 2026,
 * 1 000 az 60 000 CZK a 30 az 3 000 EUR: apidoc CZ vyse, https://apidoc.comgate.cz/sk/platba-na-tretiny/
 * a https://help.comgate.eu/docs/platba-na-tri-splatky. Driv tu byla maxima 15 000 CZK a 1 000 EUR
 * a pokladna skryla metodu, kterou Comgate prijme.
 *
 * 2026-12-15 - Woo#763: polske Twisto na tretiny (PART_PL_TWISTO) od 150 PLN, cteno 15. 12. 2026 tamtez.
 * Maximum Comgate cislem neuvadi, "se ridi obchodnimi podminkami spolecnosti Twisto".
 *
 * Meze jsou vcetne a v hlavnich jednotkach meny, min null = apidoc uvadi jen maximum, max null = jen minimum.
 * Kod nebo mena, ktere tabulka nejmenuje, se nezuzuji (stejne jako u Forgy): novy kod,
 * metoda v jine mene i skupiny LOAN_ALL, LATER_ALL a PART_ALL, pro ktere apidoc pasmo
 * neuvadi a uvnitr kterych vybira metodu podle castky Comgate sam.
 */
final class FinancingAmountBand
{
    /** @var array<string,array{currency:string,min:?int,max:?int}> */
    private const PUBLISHED = [
        // Nakup na splatky
        'LOAN_COFIDIS'    => ['currency' => 'CZK', 'min' => 2000, 'max' => 50000],
        'LOAN_ESSOX'      => ['currency' => 'CZK', 'min' => 2000, 'max' => 500000],
        'LOAN_HOMECREDIT' => ['currency' => 'CZK', 'min' => 1000, 'max' => 100000],
        'LOAN_TB'         => ['currency' => 'EUR', 'min' => 100, 'max' => 30000],
        // Odlozena platba
        'LATER_TWISTO'    => ['currency' => 'CZK', 'min' => null, 'max' => 25000],
        'LATER_SKIPPAY'   => ['currency' => 'CZK', 'min' => null, 'max' => 50000],
        'LATER_PLATIMPAK' => ['currency' => 'CZK', 'min' => null, 'max' => 25000],
        // Platba na tretiny
        'PART_TWISTO'     => ['currency' => 'CZK', 'min' => 1000, 'max' => 25000],
        'PART_ESSOX'      => ['currency' => 'CZK', 'min' => 2000, 'max' => 30000],
        'PART_SKIPPAY'    => ['currency' => 'CZK', 'min' => 1000, 'max' => 60000],
        'PART_SK_SKIPPAY' => ['currency' => 'EUR', 'min' => 30, 'max' => 3000],
        'PART_PL_TWISTO'  => ['currency' => 'PLN', 'min' => 150, 'max' => null],
    ];

    /**
     * $priceCents je castka v setinach meny, tedy presne `price`, ktery dostane brana.
     *
     * @param string $code
     * @param int $priceCents
     * @param string $currency
     *
     * @return bool
     */
    public static function admits(string $code, int $priceCents, string $currency): bool
    {
        $band = self::PUBLISHED[$code] ?? null;
        if ($band === null || strtoupper($currency) !== $band['currency']) {
            return true;
        }

        return ($band['min'] === null || $priceCents >= $band['min'] * 100)
            && ($band['max'] === null || $priceCents <= $band['max'] * 100);
    }

    /**
     * Metody z nastaveni, ktere brana pro tuto castku vezme; poradi i nazvy zustanou.
     *
     * @param array<string,string> $methods kod => nazev
     * @param int $priceCents
     * @param string $currency
     *
     * @return array<string,string>
     */
    public static function admitted(array $methods, int $priceCents, string $currency): array
    {
        $admitted = [];
        foreach ($methods as $code => $label) {
            if (self::admits((string) $code, $priceCents, $currency)) {
                $admitted[$code] = $label;
            }
        }

        return $admitted;
    }

    /**
     * Pasma zadanych kodu pro blokovou pokladnu, ktera castku kosiku zna az v prohlizeci.
     * Meze jsou v setinach meny jako `price`.
     *
     * @param array<array-key,array-key> $codes
     *
     * @return array<string,array{currency:string,min:?int,max:?int}>
     */
    public static function forCodes(array $codes): array
    {
        $bands = [];
        foreach ($codes as $code) {
            $band = self::PUBLISHED[(string) $code] ?? null;
            if ($band === null) {
                continue;
            }
            $bands[(string) $code] = [
                'currency' => $band['currency'],
                'min'      => $band['min'] === null ? null : $band['min'] * 100,
                'max'      => $band['max'] === null ? null : $band['max'] * 100,
            ];
        }

        return $bands;
    }
}
