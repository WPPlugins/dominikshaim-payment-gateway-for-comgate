<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * Kanonicka normalizace telefonnich cisel pro cely suite.
 *
 * Do jednoho mista slucuje logiku, ktera byla drive zkopirovana v exportni
 * vrstve podani i ve vsech marketingovych modulech (kazdy s vlastni mapou
 * predvoleb). Rozhodovaci jadro je prevzate z PS shaim_payu
 * (TelCisloPlusPrevolba / EditPhone):
 *
 *   - mezinarodni zapis pozname podle '+' pred prvni cislici (i "(+420...")
 *     nebo podle '00' na zacatku cislic - takovemu cislu se predvolba nikdy
 *     nevnucuje,
 *   - vodici trunk prefix (u CZ/SK/DE '0', u HU '06', u LT '8') je narodni
 *     tvar, ne mezinarodni zapis; trunk se ridi predvolbou zeme, ne cislem -
 *     IT si naopak vodici nulu v narodnim cisle ponechava,
 *   - kdyz cislo trunk nema, rozhodne delka: narodni cislo v obsluhovanych
 *     zemich ma nejvyse MAX_NATIONAL_DIGITS cislic, delsi uz predvolbu nese;
 *     v CZ, SK a PL nese predvolbu jen cislo delsi nez 9 cislic (NATIONAL_DIGITS).
 *
 * Tri tvary, protoze kazdy konzument chce jiny:
 *
 *   - e164()     '+420777111222' - Google Enhanced Conversions, Sklik tid,
 *                                  Seznam SEM ph, dopravci s predvolbou v cisle
 *   - digits()   '420777111222'  - Meta / Facebook CAPI (spec chce bez '+')
 *   - national() '777111222'     - dopravci a stitky s predvolbou ve vlastnim poli
 *
 * Kdyz predvolbu zeme nezname (prazdna nebo neznama ISO2) a cislo neni zapsane
 * mezinarodne, vraci se jen ocistene cislice bez '+' - vnutit cizimu cislu
 * nahodnou predvolbu je horsi nez ji nedoplnit.
 *
 * WC-core je bundlovan v kazdem solo pluginu, takze trida nesmi zaviset na
 * zadne tride modulu - je proto ciste staticka a bez vazby na WP i WC.
 */
final class Phone
{
    /**
     * Nejdelsi narodni cislo v obsluhovanych zemich (DE ma 11 cislic). Rozhoduje
     * o tom, jestli cislo bez '+' a bez trunk prefixu uz nese predvolbu.
     */
    private const MAX_NATIONAL_DIGITS = 11;

    /**
     * 2026-12-05 - Woo#488: narodni cislo ma v CZ, SK a PL vzdy 9 cislic. Cislo bez '+', bez '00' a bez trunk
     * prefixu, ktere ma nejvys 9 cislic, je proto narodni, i kdyz cislicemi predvolby jen zacina (PL Radom
     * 481 234 567, SK 421 234 567); predvolbu nese az delsi cislo (48 481 234 567). Jako PS shaim_pdf EditPhone()
     * (PS#881). Ostatni zeme maji narodni cisla promenne delky a zustavaji beze zmeny.
     *
     * @var array<int,int>
     */
    private const NATIONAL_DIGITS = ['420' => 9, '421' => 9, '48' => 9];

    /**
     * ISO2 zeme -> mezinarodni predvolba bez '+'. Nahrazuje osmizemnou mapu,
     * kterou drive nesl kazdy modul zvlast - e-shop muze dorucovat kamkoli.
     *
     * @var array<string,string>
     */
    private const CALLING_CODES = [
        // Zona 1 - Severni Amerika a Karibik (NANP)
        'AG' => '1', 'AI' => '1', 'AS' => '1', 'BB' => '1', 'BM' => '1', 'BS' => '1',
        'CA' => '1', 'DM' => '1', 'DO' => '1', 'GD' => '1', 'GU' => '1', 'JM' => '1',
        'KN' => '1', 'KY' => '1', 'LC' => '1', 'MP' => '1', 'MS' => '1', 'PR' => '1',
        'SX' => '1', 'TC' => '1', 'TT' => '1', 'US' => '1', 'VC' => '1', 'VG' => '1',
        'VI' => '1',
        // Zona 2 - Afrika a okoli
        'EG' => '20', 'SS' => '211', 'MA' => '212', 'EH' => '212', 'DZ' => '213',
        'TN' => '216', 'LY' => '218', 'GM' => '220', 'SN' => '221', 'MR' => '222',
        'ML' => '223', 'GN' => '224', 'CI' => '225', 'BF' => '226', 'NE' => '227',
        'TG' => '228', 'BJ' => '229', 'MU' => '230', 'LR' => '231', 'SL' => '232',
        'GH' => '233', 'NG' => '234', 'TD' => '235', 'CF' => '236', 'CM' => '237',
        'CV' => '238', 'ST' => '239', 'GQ' => '240', 'GA' => '241', 'CG' => '242',
        'CD' => '243', 'AO' => '244', 'GW' => '245', 'IO' => '246', 'SC' => '248',
        'SD' => '249', 'RW' => '250', 'ET' => '251', 'SO' => '252', 'DJ' => '253',
        'KE' => '254', 'TZ' => '255', 'UG' => '256', 'BI' => '257', 'MZ' => '258',
        'ZM' => '260', 'MG' => '261', 'RE' => '262', 'YT' => '262', 'ZW' => '263',
        'NA' => '264', 'MW' => '265', 'LS' => '266', 'BW' => '267', 'SZ' => '268',
        'KM' => '269', 'ZA' => '27', 'SH' => '290', 'ER' => '291', 'AW' => '297',
        'FO' => '298', 'GL' => '299',
        // Zona 3 a 4 - Evropa
        'GR' => '30', 'NL' => '31', 'BE' => '32', 'FR' => '33', 'ES' => '34',
        'GI' => '350', 'PT' => '351', 'LU' => '352', 'IE' => '353', 'IS' => '354',
        'AL' => '355', 'MT' => '356', 'CY' => '357', 'FI' => '358', 'AX' => '358',
        'BG' => '359', 'HU' => '36', 'LT' => '370', 'LV' => '371', 'EE' => '372',
        'MD' => '373', 'AM' => '374', 'BY' => '375', 'AD' => '376', 'MC' => '377',
        'SM' => '378', 'UA' => '380', 'RS' => '381', 'ME' => '382', 'XK' => '383',
        'HR' => '385', 'SI' => '386', 'BA' => '387', 'MK' => '389', 'IT' => '39',
        'VA' => '39', 'RO' => '40', 'CH' => '41', 'CZ' => '420', 'SK' => '421',
        'LI' => '423', 'AT' => '43', 'GB' => '44', 'GG' => '44', 'IM' => '44',
        'JE' => '44', 'DK' => '45', 'SE' => '46', 'NO' => '47', 'SJ' => '47',
        'PL' => '48', 'DE' => '49',
        // Zona 5 - Latinska Amerika
        'FK' => '500', 'GS' => '500', 'BZ' => '501', 'GT' => '502', 'SV' => '503',
        'HN' => '504', 'NI' => '505', 'CR' => '506', 'PA' => '507', 'PM' => '508',
        'HT' => '509', 'PE' => '51', 'MX' => '52', 'CU' => '53', 'AR' => '54',
        'BR' => '55', 'CL' => '56', 'CO' => '57', 'VE' => '58', 'GP' => '590',
        'BL' => '590', 'MF' => '590', 'BO' => '591', 'GY' => '592', 'EC' => '593',
        'GF' => '594', 'PY' => '595', 'MQ' => '596', 'SR' => '597', 'UY' => '598',
        'CW' => '599', 'BQ' => '599',
        // Zona 6 - jihovychodni Asie a Oceanie
        'MY' => '60', 'AU' => '61', 'CX' => '61', 'CC' => '61', 'ID' => '62',
        'PH' => '63', 'NZ' => '64', 'PN' => '64', 'SG' => '65', 'TH' => '66',
        'TL' => '670', 'NF' => '672', 'AQ' => '672', 'BN' => '673', 'NR' => '674',
        'PG' => '675', 'TO' => '676', 'SB' => '677', 'VU' => '678', 'FJ' => '679',
        'PW' => '680', 'WF' => '681', 'CK' => '682', 'NU' => '683', 'WS' => '685',
        'KI' => '686', 'NC' => '687', 'TV' => '688', 'PF' => '689', 'TK' => '690',
        'FM' => '691', 'MH' => '692',
        // Zona 7 - Rusko a Kazachstan
        'RU' => '7', 'KZ' => '7',
        // Zona 8 - vychodni Asie
        'JP' => '81', 'KR' => '82', 'VN' => '84', 'KP' => '850', 'HK' => '852',
        'MO' => '853', 'KH' => '855', 'LA' => '856', 'CN' => '86', 'BD' => '880',
        'TW' => '886',
        // Zona 9 - zapadni a jizni Asie
        'TR' => '90', 'IN' => '91', 'PK' => '92', 'AF' => '93', 'LK' => '94',
        'MM' => '95', 'MV' => '960', 'LB' => '961', 'JO' => '962', 'SY' => '963',
        'IQ' => '964', 'KW' => '965', 'SA' => '966', 'YE' => '967', 'OM' => '968',
        'PS' => '970', 'AE' => '971', 'IL' => '972', 'BH' => '973', 'QA' => '974',
        'BT' => '975', 'MN' => '976', 'NP' => '977', 'IR' => '98', 'TJ' => '992',
        'TM' => '993', 'AZ' => '994', 'GE' => '995', 'KG' => '996', 'UZ' => '998',
    ];

    /**
     * Predvolby zemi, ktere v narodnim tvaru pouzivaji trunk prefix '0'. Zeme
     * mimo tenhle seznam (IT, ES, DK, NO, PT, CY, LV, EE, ...) vodici nulu
     * v narodnim cisle bud nemaji, nebo je jeji vyznamnou soucasti - viz
     * italske "06" pro Rim.
     *
     * @var array<int,true>
     */
    private const ZERO_TRUNK_CODES = [
        '20' => true, '27' => true, '31' => true, '32' => true, '33' => true, '40' => true,
        '41' => true, '43' => true, '44' => true, '46' => true, '48' => true, '49' => true,
        '51' => true, '53' => true, '54' => true, '55' => true, '57' => true, '58' => true,
        '60' => true, '61' => true, '62' => true, '63' => true, '64' => true, '66' => true,
        '81' => true, '82' => true, '84' => true, '86' => true, '90' => true, '91' => true,
        '92' => true, '93' => true, '94' => true, '95' => true, '98' => true, '211' => true,
        '212' => true, '213' => true, '218' => true, '231' => true, '232' => true, '233' => true,
        '234' => true, '243' => true, '249' => true, '250' => true, '251' => true, '252' => true,
        '254' => true, '255' => true, '256' => true, '260' => true, '261' => true, '262' => true,
        '263' => true, '264' => true, '265' => true, '291' => true, '353' => true, '355' => true,
        '358' => true, '359' => true, '370' => true, '373' => true, '374' => true, '377' => true,
        '380' => true, '381' => true, '382' => true, '383' => true, '385' => true, '386' => true,
        '387' => true, '389' => true, '420' => true, '421' => true, '423' => true, '508' => true,
        '590' => true, '591' => true, '593' => true, '594' => true, '595' => true, '596' => true,
        '598' => true, '686' => true, '850' => true, '855' => true, '856' => true, '880' => true,
        '886' => true, '961' => true, '962' => true, '963' => true, '964' => true, '966' => true,
        '967' => true, '970' => true, '971' => true, '972' => true, '976' => true, '977' => true,
        '994' => true, '995' => true, '996' => true,
    ];

    /**
     * Predvolby s jinym trunk prefixem nez '0' - kvuli nim nestaci utrhnout
     * jednu vodici nulu. Madarske "0612345678" je Budapest 1/2345678, ne
     * predcisli 61.
     *
     * @var array<int,array<int,string>>
     */
    private const TRUNK_PREFIXES = [
        '1'   => ['1'],
        '7'   => ['8'],
        '36'  => ['06'],
        '370' => ['8', '0'],
        '375' => ['80', '8', '0'],
        '692' => ['1'],
        '992' => ['8'],
        '993' => ['8'],
    ];

    /** Mezinarodni telefonni predvolba dle ISO2 zeme (bez '+'); '' kdyz nezname. */
    public static function callingCode(string $countryIso2): string
    {
        return self::CALLING_CODES[strtoupper(trim($countryIso2))] ?? '';
    }

    /**
     * Telefon v E.164 s '+' ("+420777111222"). Kdyz predvolbu zeme nezname
     * a cislo neni zapsane mezinarodne, vraci jen cislice bez '+'.
     */
    public static function e164(string $phone, string $countryIso2 = ''): string
    {
        $parsed = self::parse($phone, $countryIso2);
        $digits = $parsed['code'] . $parsed['national'];

        if ($digits === '') {
            return '';
        }

        return $parsed['prefixed'] ? '+' . $digits : $digits;
    }

    /**
     * Telefon jako cislice s mezinarodni predvolbou, bez '+' ("420777111222").
     * Tenhle tvar chce Meta / Facebook CAPI pro hash.
     */
    public static function digits(string $phone, string $countryIso2 = ''): string
    {
        $parsed = self::parse($phone, $countryIso2);

        return $parsed['code'] . $parsed['national'];
    }

    /**
     * Narodni cislo bez predvolby a bez trunk prefixu ("777111222"). Pouzivaji
     * ho dopravci a stitky, ktere maji predvolbu ve vlastnim poli.
     */
    public static function national(string $phone, string $countryIso2 = ''): string
    {
        return self::parse($phone, $countryIso2)['national'];
    }

    /**
     * Rozklad cisla na predvolbu a narodni cast.
     *
     * 'prefixed' rika, jestli vysledne cislice predvolbu skutecne nesou - jen
     * tehdy smi vystup dostat '+'. 'code' zustava prazdny, kdyz predvolbu
     * neumime pojmenovat (neznama zeme nebo neprirazena predvolba); narodni
     * cast pak nese cele cislo.
     *
     * @return array{code:string,national:string,prefixed:bool}
     */
    private static function parse(string $phone, string $countryIso2): array
    {
        $empty = ['code' => '', 'national' => '', 'prefixed' => false];

        $digits = (string) (preg_replace('/[^0-9]/', '', $phone) ?? '');
        // Prazdny retezec ani samy nuly nejsou telefon
        if ($digits === '' || ltrim($digits, '0') === '') {
            return $empty;
        }

        $countryCode = self::callingCode($countryIso2);

        // Mezinarodni zapis: '+' pred prvni cislici (i "(+420...") nebo vodici '00'
        if (preg_match('/^[^0-9]*\+/', $phone) === 1 || strpos($digits, '00') === 0) {
            $digits = ltrim($digits, '0');
            $code = self::detectCallingCode($digits);

            return self::split(self::withoutTrunkZero($digits, $code), $code);
        }

        // Narodni tvar: trunk prefix se ridi predvolbou zeme (CZ/SK/DE '0',
        // HU '06', LT '8'), IT a dalsi zeme trunk nemaji a nulu si nechavaji.
        $national = false;
        foreach (self::trunkPrefixes($countryCode) as $trunk) {
            if (strpos($digits, $trunk) === 0 && strlen($digits) > strlen($trunk)) {
                $digits = substr($digits, strlen($trunk));
                $national = true;
                break;
            }
        }

        if (ltrim($digits, '0') === '') {
            return $empty;
        }

        // Predvolbu zeme nezname - cizimu cislu ji nevnucujeme
        if ($countryCode === '') {
            return ['code' => '', 'national' => $digits, 'prefixed' => false];
        }

        // Trunk prefix dokazuje narodni tvar, takze shoda zacatku s predvolbou
        // ji neprebije (nemecke 04941... zacina po nule "49" a presto je
        // narodni), ledaze je zbytek delsi nez nejdelsi narodni cislo - to je
        // zazity zapis "0420 605...". V CZ, SK a PL musi byt cislo s predvolbou delsi nez narodni
        // cislo (NATIONAL_DIGITS, Woo#488).
        $hasCode = strpos($digits, $countryCode) === 0
            && strlen($digits) > strlen($countryCode)
            && (!$national || strlen($digits) > self::MAX_NATIONAL_DIGITS)
            && strlen($digits) > (self::NATIONAL_DIGITS[$countryCode] ?? 0);

        if ($hasCode) {
            return self::split($digits, $countryCode);
        }

        if ($national || strlen($digits) <= self::MAX_NATIONAL_DIGITS) {
            return ['code' => $countryCode, 'national' => $digits, 'prefixed' => true];
        }

        // Delsi nez narodni maximum a nezacina predvolbou zeme adresy - je to
        // cizi cislo, ktere uz svou predvolbu nese (SK cislo na CZ adrese).
        return self::split($digits, self::detectCallingCode($digits));
    }

    /**
     * Rozdeli cislice na znamou predvolbu a zbytek. Prazdna predvolba znamena,
     * ze ji neumime pojmenovat - cislo pak zustane vcelku v narodni casti.
     *
     * @return array{code:string,national:string,prefixed:bool}
     */
    private static function split(string $digits, string $code): array
    {
        if ($digits === '') {
            return ['code' => '', 'national' => '', 'prefixed' => false];
        }

        if ($code === '') {
            return ['code' => '', 'national' => $digits, 'prefixed' => true];
        }

        return [
            'code'     => $code,
            'national' => substr($digits, strlen($code)),
            'prefixed' => true,
        ];
    }

    /**
     * Narodni nula za predvolbou v mezinarodnim zapisu ("+421 (0) 905 111 222",
     * "00421 0905 111 222", "+49 (0)30 1234567", HU "+36 06 1 234 5678") do cisla
     * nepatri a libphonenumber ji odebira taky (#123). Jen u predvolby, jejiz
     * trunk prefix zacina nulou (ZERO_TRUNK_CODES a nulove trunky z TRUNK_PREFIXES):
     * nenulovy trunk (RU "8", NANP "1") je za predvolbou cast cisla (Petrohrad
     * +7 812), IT a dalsi zeme bez trunku si nulu nechavaji (Rim +39 06).
     */
    private static function withoutTrunkZero(string $digits, string $code): string
    {
        $national = substr($digits, strlen($code));
        foreach (self::trunkPrefixes($code) as $trunk) {
            if (strpos($trunk, '0') === 0 && strpos($national, $trunk) === 0) {
                return $code . substr($national, strlen($trunk));
            }
        }

        return $digits;
    }

    /**
     * Predvolba na zacatku cislic. Predvolby jsou v E.164 prefixove
     * jednoznacne, takze se zkousi od nejdelsi; '' kdyz zadna nesedi.
     */
    private static function detectCallingCode(string $digits): string
    {
        /** @var array<string,int>|null $codes */
        static $codes = null;
        if ($codes === null) {
            $codes = array_flip(array_values(self::CALLING_CODES));
        }

        foreach ([3, 2, 1] as $length) {
            if (strlen($digits) <= $length) {
                continue;
            }
            $candidate = substr($digits, 0, $length);
            if (isset($codes[$candidate])) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Trunk prefixy narodniho tvaru pro danou predvolbu, od nejdelsiho.
     *
     * @return array<int,string>
     */
    private static function trunkPrefixes(string $callingCode): array
    {
        if ($callingCode === '') {
            return [];
        }

        if (isset(self::TRUNK_PREFIXES[$callingCode])) {
            return self::TRUNK_PREFIXES[$callingCode];
        }

        return isset(self::ZERO_TRUNK_CODES[$callingCode]) ? ['0'] : [];
    }
}
