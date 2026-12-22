<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/JsonPutClient.php';
require_once __DIR__ . '/JsonRequestClient.php';
require_once __DIR__ . '/LimitedBinaryGetClient.php';

/**
 * Minimal HTTP helper over the WP HTTP API (never raw cURL).
 *
 * @phpstan-type Response array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
 */
final class Http implements HttpClient, JsonPutClient, JsonRequestClient, LimitedBinaryGetClient
{
    /**
     * Pravidla duvery k hlavickam proxy pro clientIp() (2026-11-30 - #353, drive 5 pravidel ve 12 kopiich modulu).
     * Jen REMOTE_ADDR: hlavicce se neveri nikdy. Pro rozhodnuti a limity bez znamych adres proxy (whitelist bez proxy,
     * omezeni poctu pokusu, vyjimka z mereni) a zaznamy, ktere maji byt bez proxy duvery.
     */
    public const CLIENT_IP_REMOTE_ADDR = 'remote_addr';

    /**
     * X-Forwarded-For jen od proxy v privatni nebo rezervovane siti (REMOTE_ADDR, napr. nginx pred Apache) a jen adresa,
     * kterou retez takovych proxy pripojil (prvni verejna zprava); adresy vlevo od ni poslal klient a podvrhnout je muze.
     */
    public const CLIENT_IP_PRIVATE_PROXY = 'private_proxy';

    /**
     * Jako CLIENT_IP_PRIVATE_PROXY, duveryhodnou proxy ale urci predany test (adresy proxy z nastaveni modulu). Chybejici
     * REMOTE_ADDR tu proxy neni: hlavicce se pak neveri a adresa je prazdna.
     */
    public const CLIENT_IP_TRUSTED_PROXY = 'trusted_proxy';

    /**
     * CF-Connecting-IP, prvni adresa X-Forwarded-For, nakonec REMOTE_ADDR: adresa navstevnika pro parovani konverzi
     * u reklamnich systemu za CDN. Podvrhnout ji muze kdokoli, na rozhodnuti se nehodi.
     */
    public const CLIENT_IP_FORWARDED = 'forwarded';

    /**
     * Adresa, kterou WooCommerce uklada k objednavce (WC_Geolocation::get_ip_address(): X-Real-IP, X-Forwarded-For,
     * REMOTE_ADDR od kohokoli), bez platne adresy REMOTE_ADDR. Pro zaznamy vedle objednavky a udaje pro platebni branu.
     */
    public const CLIENT_IP_WOOCOMMERCE = 'woocommerce';

    // CA bundle sluzby s vlastni certifikacni autoritou (nAPI Ceske posty, PostSignum); prazdny = CA bundle WordPressu
    private string $caBundle;

    // 2026-10-28 - false = user-agent nenastavovat, WordPress posle svuj vychozi (withWordPressUserAgent())
    private bool $browserUserAgent;

    /**
     * @param string $caBundle
     * @param bool   $browserUserAgent
     *
     * @return void
     */
    public function __construct(string $caBundle = '', bool $browserUserAgent = true)
    {
        $this->caBundle = $caBundle;
        $this->browserUserAgent = $browserUserAgent;
    }

    /**
     * 2026-10-28 - vyjimka z jednoho UA prohlizece, musi zustat: licence a aktualizace (nas server woomoduly.cz) a ucetni
     * sluzby VyFakturuj a ABRA Flexi posilaji vychozi UA WordPressu jako pred 15134772 (vlastnik 28. 10., parita s PS
     * shaim_updater a dobropisy, ktere si vlastni UA nechavaji). Od 2026-12-07 (#554) nesou volani API Vyfakturuj.cz vlastni
     * User-Agent v hlavickach, vychozi UA WordPressu zustava jen u stazeni PDF.
     */
    public static function withWordPressUserAgent(): self
    {
        return new self('', false);
    }

    /**
     * IP adresa navstevnika aktualniho requestu podle pravidla duvery CLIENT_IP_*. Vraci jen platnou IPv4 nebo IPv6,
     * jinak ''. Nezname pravidlo i CLIENT_IP_TRUSTED_PROXY bez testu duvery se berou jako CLIENT_IP_REMOTE_ADDR.
     *
     * 2026-12-01 - #362 (parita s PS#602, IpKlientaOS::Ip()): vsechno je vycet, co v nem neni, se odmita.
     * - Tvary: kazda adresa (REMOTE_ADDR, polozka hlavicky, hodnota od WooCommerce) se cte pres address(): IPv4, IPv4:port,
     *   IPv6, [IPv6] a [IPv6]:port (port pripojuji napr. Azure Application Gateway a IIS ARR). Vraci se bez portu a zavorek,
     *   jinak v zapisu, v jakem prisla (seznamy obchodnika s ::ffff: plati dal). Drive adresa s portem dala '' vsem.
     * - Za proxy (CLIENT_IP_PRIVATE_PROXY a CLIENT_IP_TRUSTED_PROXY) cte X-Forwarded-For behindProxy(), popis je u ni.
     * - Proxy v privatni siti urcuje vlastni vycet siti (isPrivateOrReservedIp()), stejny na kazdem PHP.
     * - Hodnota ze $_SERVER se cte bez uprav (serverValue()), polozka se znakem mimo vycet tvaru je necitelna.
     *
     * @param string                     $rule           CLIENT_IP_*
     * @param (callable(string): bool)|null $isTrustedProxy pro CLIENT_IP_TRUSTED_PROXY: je adresa duveryhodna proxy?
     *                                                   Dostava adresu bez portu a zavorek v zapisu, v jakem prisla; IPv4
     *                                                   zapsanou jako IPv6 (::ffff:a.b.c.d), kterou nezna, i jako IPv4.
     *
     * @return string
     */
    public static function clientIp(string $rule = self::CLIENT_IP_REMOTE_ADDR, ?callable $isTrustedProxy = null): string
    {
        $remote = self::address(self::serverValue('REMOTE_ADDR'));
        if ($rule === self::CLIENT_IP_FORWARDED) {
            foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR'] as $key) {
                $hops = explode(',', self::serverValue($key));
                $ip = self::address($hops[0]);
                if ($ip !== '') {
                    return $ip;
                }
            }

            return $remote;
        }
        if ($rule === self::CLIENT_IP_WOOCOMMERCE) {
            $ip = class_exists('WC_Geolocation') ? self::address((string) \WC_Geolocation::get_ip_address()) : '';

            return $ip !== '' ? $ip : $remote;
        }
        if ($rule === self::CLIENT_IP_PRIVATE_PROXY) {
            // REMOTE_ADDR nastavuje server, ne klient: kdyz chybi (i prazdna), je to proxy na tomto stroji jako v jadru PrestaShopu;
            // stejne tak unix: a link-local adresa se zonou (localPeer(), vyjmenovana odchylka od PS).
            return self::behindProxy([self::class, 'isPrivateOrReservedIp'], true);
        }
        if ($rule === self::CLIENT_IP_TRUSTED_PROXY && $isTrustedProxy !== null) {
            // Proxy z nastaveni modulu: chybejici ani necitelna REMOTE_ADDR v seznamu neni, hlavicce se pak neveri (zamerne jinak
            // nez u privatni site).
            return self::behindProxy(static function (string $ip) use ($isTrustedProxy): bool {
                if ($isTrustedProxy($ip)) {
                    return true;
                }
                $ipv4 = self::mappedIpv4($ip);

                return $ipv4 !== '' && $isTrustedProxy($ipv4);
            }, false);
        }

        return $remote;
    }

    /**
     * Platna adresa v privatni nebo rezervovane siti, tedy proxy na tomto stroji nebo v siti hostingu: 10.0.0.0/8,
     * 172.16.0.0/12, 192.168.0.0/16, 0.0.0.0/8, 127.0.0.0/8, 169.254.0.0/16, 240.0.0.0/4, ::, ::1, fc00::/7 a fe80::/10.
     * IPv4 zapsana jako IPv6 (::ffff:a.b.c.d, i hexadecimalne ::ffff:a00:2) se posuzuje jako IPv4.
     *
     * 2026-12-01 - #362: vlastni vycet stejny jako PS IpKlientaOS (PS#602), filter_var() uz jen overuje zapis. Jeho priznaky
     * FILTER_FLAG_NO_PRIV_RANGE a FILTER_FLAG_NO_RES_RANGE posuzuji IPv6 po verzich PHP ruzne (::ffff:0:0/96 je od 8.3.16
     * a 8.4.3 rezervovany a 2001:db8::/32 uz ne), takze tataz adresa byla na jednom PHP proxy a na druhem navstevnik.
     */
    public static function isPrivateOrReservedIp(string $ip): bool
    {
        $bytes = self::addressBytes($ip);
        if (strlen($bytes) === 16) {
            $first = ord($bytes[0]);

            // ::, ::1, fc00::/7 a fe80::/10
            return $bytes === str_repeat("\0", 16) || $bytes === str_repeat("\0", 15) . "\1" || ($first & 0xfe) === 0xfc || ($first === 0xfe && (ord($bytes[1]) & 0xc0) === 0x80);
        }
        if (strlen($bytes) !== 4) {
            return false;
        }
        $first = ord($bytes[0]);
        $second = ord($bytes[1]);

        // 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 0.0.0.0/8, 127.0.0.0/8, 169.254.0.0/16 a 240.0.0.0/4
        return $first === 10 || ($first === 172 && $second >= 16 && $second <= 31) || ($first === 192 && $second === 168) || $first === 0 || $first === 127 || ($first === 169 && $second === 254) || $first >= 240;
    }

    /**
     * Adresa navstevnika za proxy podle REMOTE_ADDR a X-Forwarded-For, stejne jako PS IpKlientaOS::Ip() (#362, PS#602).
     * - REMOTE_ADDR, ktera neni proxy, je prime spojeni: hlavicce se neveri a plati ona (bez portu a zavorek).
     * - Necitelna REMOTE_ADDR (text, port nad 65535, zona u jine nez link-local adresy) da '': neni to proxy a adresu urcit
     *   nelze. S $localPeer (jen CLIENT_IP_PRIVATE_PROXY) se za proxy bere i REMOTE_ADDR z vyctu localPeer(): chybejici
     *   (i prazdna) jako v PS, a navic unix: a link-local IPv6 se zonou - tim se Woo od PS zamerne lisi (PS da '').
     * - Hlavicka se cte zprava: plati prvni adresa, ktera neni proxy, tedy ta, kterou pripojila posledni proxy obchodu.
     *   Adresy vlevo od ni poslal klient a podvrhnout je muze.
     * - Necitelna polozka (unknown, zona %eth0, text, i prazdna) cteni ukonci: adresu navstevnika z ni urcit nelze a polozky
     *   vlevo od ni uz nepripojila proxy obchodu. Plati adresa posledni proxy, ktera se predtim precetla, jinak REMOTE_ADDR:
     *   navstevnici ji sdili jako za CDN bez obnovy IP, ale nemaji vsichni prazdnou adresu. Drive se prazdna polozka
     *   preskocila a platila adresa vlevo od ni, jina necitelna dala ''.
     * - Cely retez z adres proxy (navstevnik v siti obchodu): adresa, kterou videla posledni proxy (prvni zprava), jako
     *   opravene jadro PrestaShopu. Drive prvni zleva, tu ale posila klient.
     *
     * @param callable(string): bool $isProxy   je adresa (vystup address()) proxy, ktere se veri?
     * @param bool                   $localPeer REMOTE_ADDR z vyctu localPeer() je proxy
     */
    private static function behindProxy(callable $isProxy, bool $localPeer): string
    {
        $remote = trim(self::serverValue('REMOTE_ADDR'));
        $last = self::address($remote);
        if ($last === '') {
            $peer = $localPeer ? self::localPeer($remote) : null;
            if ($peer === null) {
                return '';
            }
            $last = $peer;
        } elseif (!$isProxy($last)) {
            return $last;
        }
        $read = false;
        foreach (array_reverse(explode(',', self::serverValue('HTTP_X_FORWARDED_FOR'))) as $hop) {
            $ip = self::address($hop);
            if ($ip === '') {
                break;
            }
            if (!$isProxy($ip)) {
                return $ip;
            }
            if (!$read) {
                $last = $ip;
                $read = true;
            }
        }

        return $last;
    }

    /**
     * REMOTE_ADDR, ktera neni adresa z vyctu tvaru, a presto ji nastavil server pro spojeni od proxy na tomto stroji nebo
     * na stejne lince. Jen pro CLIENT_IP_PRIVATE_PROXY, vycet:
     * - chybejici nebo prazdna (jako PS IpKlientaOS a jadro PrestaShopu),
     * - presne unix: (spojeni pres unixovy socket, napr. nginx za jinou proxy na temze stroji),
     * - link-local IPv6 (fe80::/10) se zonou, napr. fe80::1%eth0 nebo fe80::1%12.
     * 2026-12-01 - #362 (kontrola RWIK, rozhodl koordinator): druhe dva tvary jsou vyjmenovana odchylka od PS, ktera pro ne
     * vraci ''. Vydani 1.0.164 v takovem obchode adresu navstevnika z hlavicky melo; s '' by blokace a limity podle IP
     * prestaly platit pro vsechny. CLIENT_IP_TRUSTED_PROXY se netyka, proxy tam urcuje seznam z nastaveni modulu.
     *
     * @return string|null adresa proxy bez zony ('' = proxy bez adresy), null = neni to proxy
     */
    private static function localPeer(string $remote): ?string
    {
        if ($remote === '' || $remote === 'unix:') {
            return '';
        }
        if (preg_match('/^([0-9a-f:]+)%[0-9a-z._-]{1,32}$/iD', $remote, $parts) !== 1) {
            return null;
        }
        $ip = self::address($parts[1]);
        $bytes = self::addressBytes($ip);

        return strlen($bytes) === 16 && ord($bytes[0]) === 0xfe && (ord($bytes[1]) & 0xc0) === 0x80 ? $ip : null;
    }

    /**
     * Hodnota ze $_SERVER presne tak, jak prisla, bez sanitize_text_field() i wp_unslash().
     *
     * 2026-12-01 - #362 (kontrola RWIK): sanitize_text_field() nad celou hlavickou ji pri jedinem neplatnem bajtu UTF-8
     * smazal celou, takze cteni za proxy skoncilo u adresy proxy misto u navstevnika, a z polozky odstranoval znacky
     * a %xx, takze z necitelne polozky vznikla platna adresa. Vstup overuje address(): polozka se znakem mimo vycet tvaru
     * je necitelna a nic se z ni neodstranuje.
     * wp_unslash() chybi zamerne. WordPress do $_SERVER pridava zpetne lomitko jen pred ', ", zpetne lomitko a NUL
     * (wp_magic_quotes(), az po plugins_loaded) a polozka s kterymkoli z nich je necitelna s lomitkem i bez nej; vysledek je
     * tedy stejny jako nad puvodni hodnotou (krome NUL na kraji polozky, ktery by trim() orizl a ktery HTTP server
     * v hlavicce nepusti). Pred wp_magic_quotes() by naopak stripslashes() odstranil skutecne lomitko z hlavicky.
     */
    private static function serverValue(string $key): string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- adresu cte address() prisnym vyctem tvaru, uprava hodnoty by vysledek zmenila (#362).
        return isset($_SERVER[$key]) && is_string($_SERVER[$key]) ? $_SERVER[$key] : '';
    }

    /**
     * Adresa z REMOTE_ADDR, z polozky hlavicky nebo od WooCommerce: IPv4, IPv4:port, IPv6, [IPv6] nebo [IPv6]:port, nic
     * jineho (#362, stejny vycet jako PS IpKlientaOS::Adresa()). Vraci adresu bez portu a zavorek, jinak v zapisu, v jakem
     * prisla; '' kdyz text neni v povolenem tvaru.
     */
    private static function address(string $text): string
    {
        $text = trim($text);
        if (preg_match('/^\[([0-9a-f:.]+)\](?::([0-9]{1,5}))?$/iD', $text, $parts) === 1) {
            $ip = filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        } elseif (preg_match('/^([0-9]{1,3}(?:\.[0-9]{1,3}){3})(?::([0-9]{1,5}))?$/D', $text, $parts) === 1) {
            $ip = filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        } else {
            $parts = [];
            $ip = filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        }
        if (!is_string($ip) || (isset($parts[2]) && (int) $parts[2] > 65535)) {
            return '';
        }

        return self::addressBytes($ip) !== '' ? $ip : '';
    }

    /** IPv4 adresa zapsana jako IPv6 (::ffff:a.b.c.d, i hexadecimalne) v zapisu IPv4, jinak ''. */
    private static function mappedIpv4(string $ip): string
    {
        $bytes = strpos($ip, ':') !== false ? self::addressBytes($ip) : '';
        $ipv4 = strlen($bytes) === 4 ? inet_ntop($bytes) : false;

        return is_string($ipv4) ? $ipv4 : '';
    }

    /** 4 bajty IPv4 (i pro IPv4 zapsanou jako IPv6, ::ffff:a.b.c.d), 16 bajtu IPv6, '' kdyz to adresa neni. */
    private static function addressBytes(string $ip): string
    {
        // filter_var() drzi vstup u platne adresy, bez nej by inet_pton() u nesmyslu jeste vypsal warning
        $bytes = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if (!is_string($bytes) || (strlen($bytes) !== 4 && strlen($bytes) !== 16)) {
            return '';
        }

        return strlen($bytes) === 16 && strncmp($bytes, str_repeat("\0", 10) . "\xff\xff", 12) === 0 ? substr($bytes, 12) : $bytes;
    }

    /**
     * @param array<string,mixed>  $body
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function postJson(string $url, array $body, array $headers = [], int $timeout = 15): array
    {
        $requestHeaders = array_merge(['Content-Type' => 'application/json; charset=utf-8'], $headers);
        $response = wp_remote_post($url, $this->requestArgs([
            'timeout'   => $timeout,
            'sslverify' => true,
            'headers'   => $requestHeaders,
            'body'      => wp_json_encode($body),
        ], $requestHeaders));

        return $this->normalize($response);
    }

    /**
     * @param array<string,mixed>  $body
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function putJson(string $url, array $body, array $headers = [], int $timeout = 15): array
    {
        $requestHeaders = array_merge(['Content-Type' => 'application/json; charset=utf-8'], $headers);

        return $this->normalize(wp_remote_request($url, $this->requestArgs([
            'method'    => 'PUT',
            'timeout'   => $timeout,
            'sslverify' => true,
            'headers'   => $requestHeaders,
            'body'      => $body === [] ? '' : wp_json_encode($body),
        ], $requestHeaders)));
    }

    /**
     * 2026-12-08 - Woo#601: JSON PATCH nebo DELETE (uprava a smazani faktury v ucetni sluzbe), bez tela bez Content-Type.
     *
     * @param array<string,mixed>  $body
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function requestJson(string $method, string $url, array $body = [], array $headers = [], int $timeout = 15): array
    {
        $requestHeaders = $body === [] ? $headers : array_merge(['Content-Type' => 'application/json; charset=utf-8'], $headers);

        return $this->normalize(wp_remote_request($url, $this->requestArgs([
            'method'    => strtoupper($method),
            'timeout'   => $timeout,
            'sslverify' => true,
            'headers'   => $requestHeaders,
            'body'      => $body === [] ? '' : wp_json_encode($body),
        ], $requestHeaders)));
    }

    /**
     * Form-encoded POST (application/x-www-form-urlencoded), e.g. for the
     * Comgate v1.0 protocol.
     *
     * @param array<string,scalar> $fields
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function postForm(string $url, array $fields, array $headers = [], int $timeout = 20): array
    {
        $requestHeaders = array_merge(['Content-Type' => 'application/x-www-form-urlencoded'], $headers);

        return $this->normalize(wp_remote_post($url, $this->requestArgs([
            'timeout'   => $timeout,
            'sslverify' => true,
            'headers'   => $requestHeaders,
            'body'      => $fields,
        ], $requestHeaders)));
    }

    /**
     * Raw-body POST - the request body is sent verbatim with the given content
     * type (e.g. an XML document for carrier submission APIs that expect the
     * document directly in the body, not form-encoded).
     *
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function postRaw(string $url, string $body, string $contentType = 'text/xml; charset=utf-8', array $headers = [], int $timeout = 20): array
    {
        $requestHeaders = array_merge(['Content-Type' => $contentType], $headers);

        return $this->normalize(wp_remote_post($url, $this->requestArgs([
            'timeout'   => $timeout,
            'sslverify' => true,
            'headers'   => $requestHeaders,
            'body'      => $body,
        ], $requestHeaders)));
    }

    /**
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function get(string $url, array $headers = [], int $timeout = 15): array
    {
        return $this->normalize(wp_remote_get($url, $this->requestArgs([
            'timeout'   => $timeout,
            'sslverify' => true,
            'headers'   => $headers,
        ], $headers)));
    }

    /**
     * Stream response bytes to a caller-owned file without retaining the body.
     *
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function downloadToFile(string $url, string $filename, array $headers = [], int $timeout = 30): array
    {
        return $this->normalize(wp_remote_get($url, $this->requestArgs([
            'timeout'   => $timeout,
            'sslverify' => true,
            'headers'   => $headers,
            'stream'    => true,
            'filename'  => $filename,
        ], $headers)));
    }

    /**
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function getLimited(
        string $url,
        int $maxBytes,
        array $headers = [],
        int $timeout = 30
    ): array {
        if ($maxBytes < 1) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'invalid_size_limit', 'headers' => []];
        }

        return $this->normalize(wp_remote_get($url, $this->requestArgs([
            'timeout'             => $timeout,
            'sslverify'           => true,
            'headers'             => $headers,
            'limit_response_size' => $maxBytes + 1,
        ], $headers)));
    }

    /**
     * Prevent WordPress from forwarding credentials to a redirect target.
     *
     * @param array<string,mixed>  $args
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    private function requestArgs(array $args, array $headers): array
    {
        // 2026-10-28 - jeden User-Agent u vsech volani pluginu (Module::USER_AGENT); hlavicka User-Agent od klienta
        // (predpis API dodavatele, GO balik) ma prednost, WP HTTP API ji posle misto teto hodnoty
        if ($this->browserUserAgent) {
            $args['user-agent'] = Module::USER_AGENT;
        }

        // 2026-10-24 - vlastni CA predava WP HTTP API v sslcertificates; CA bundle WordPressu napr. PostSignum nema
        // a TLS by skoncilo cURL error 60
        if ($this->caBundle !== '') {
            $args['sslcertificates'] = $this->caBundle;
        }

        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $args['redirection'] = 0;
                break;
            }
        }

        return $args;
    }

    /**
     * @param mixed $response
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    private function normalize($response): array
    {
        if (is_wp_error($response)) {
            $reason = (string) $response->get_error_message();

            return ['ok' => false, 'status' => 0, 'body' => $reason, 'error' => $reason, 'headers' => []];
        }

        $status = (int) wp_remote_retrieve_response_code($response);

        // Lowercase-key headers: minimalne Location (PPL myAPI2 vraci batch URL v Location u 201 Created;
        // od 2026-04-17 PPL pouziva lowercase 'location', viz PS API_PPL.php koment. k emailu ppl#12605847)
        // Hlavicka muze byt pole (vic stejnojmennych vyskytu) - Location bereme jen jako skalar.
        $locationHeader = wp_remote_retrieve_header($response, 'location');
        $location = is_array($locationHeader) ? '' : (string) $locationHeader;

        return [
            'ok'      => $status >= 200 && $status < 300,
            'status'  => $status,
            'body'    => (string) wp_remote_retrieve_body($response),
            'error'   => '',
            'headers' => $location !== '' ? ['location' => $location] : [],
        ];
    }
}
