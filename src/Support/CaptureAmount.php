<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Support;

/**
 * 2026-12-16 - Woo#780 (parita PS#1478, VzorCastky() a CastkaZPole()): castka ke strzeni predautorizovane platby, kterou
 * obchodnik prepise v detailu objednavky (Comgate, GoPay). Z ciselneho pole odeslal Firefox v cestine misto "1,200" rovnou
 * 1.2 a brana strhla 1,20 Kc misto 1 200 Kc, strzene penize zpatky vzit nejde. Pole je proto textove a stejny vycet zapisu
 * drzi prohlizec (atribut pattern) i server (cents()). Co v nem neni, se nestrhne. Amount z jadra tu nestaci: prohlizec
 * potrebuje pravidlo jako vzor.
 */
final class CaptureAmount
{
    /**
     * Povolene zapisy, srozumitelne pro PHP i pro prohlizec: "1200", "1 200" (i s pevnou mezerou) a nejvys dve desetinna
     * mista za teckou nebo carkou, dal uz jen nuly ("1200,50", "0,5"). Prave tri cislice za jedinym oddelovacem ("1.200",
     * "1,200") muze byt tisic dve ste i jedna cela dva, proto neprojdou. Vedle castky smi stat mena platby ("1 200,00 Kc"
     * zkopirovane z objednavky), jina ne.
     *
     * @param string $currency ISO kod meny platby
     *
     * @return string regularni vyraz bez oddelovacu, prvni skupina je cislo
     */
    public static function pattern(string $currency): string
    {
        $symbol = function_exists('get_woocommerce_currency_symbol') ? html_entity_decode((string) get_woocommerce_currency_symbol($currency), ENT_QUOTES, 'UTF-8') : '';
        // Znak meny si obchod muze zmenit filtrem (",-"). preg_quote() by pred pomlcku dal lomitko, kvuli kteremu prohlizec cely vzor zahodi.
        $mark = '\s*(?:' . addcslashes($currency, '\\^$.*+?()[]{}|/') . '|' . addcslashes($symbol, '\\^$.*+?()[]{}|/') . ')?\s*';

        return $mark . '(?![1-9][0-9]{0,2}[.,][0-9]{3}(?![0-9]))((?:[0-9]+|[0-9]{1,3}(?:\s[0-9]{3})+)(?:[.,][0-9]{0,2}0*)?|[.,][0-9]{1,2})' . $mark;
    }

    /**
     * @param string $raw      zapis z pole
     * @param string $currency ISO kod meny platby
     *
     * @return int|null castka v setinach meny, null = zapis nejde precist jednoznacne a nic se nesmi strhnout
     */
    public static function cents(string $raw, string $currency): ?int
    {
        if (preg_match('/\A(?:' . self::pattern($currency) . ')\z/u', $raw, $match) !== 1) {
            return null;
        }

        return (int) round((float) str_replace(',', '.', (string) preg_replace('/\s/u', '', $match[1])) * 100);
    }

    /** Jak castku napsat: vysvetleni u pole i v poznamce objednavky. */
    public static function hint(): string
    {
        return __('Enter a number only: thousands without a separator (1200, not 1.200), at most two decimals after a dot or a comma.', 'dominikshaim-payment-gateway-for-comgate');
    }

    /**
     * Poznamka u objednavky, kdyz se zapis nepodarilo precist.
     *
     * @param string $provider nazev brany (Comgate, GoPay)
     *
     * @return string
     */
    public static function unreadableNote(string $provider): string
    {
        /* translators: %s: payment gateway name */
        return sprintf(__('%s: the amount to capture could not be read unambiguously, so nothing was captured.', 'dominikshaim-payment-gateway-for-comgate'), $provider) . ' ' . self::hint();
    }
}
