<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Modules\Comgate;

use Shaim\Comgate\WcCore\Http;
use Shaim\Comgate\WcCore\HttpClient;

/**
 * Comgate v1.0 protocol client (form-encoded). The IPN is verified by
 * re-querying the payment status server-to-server, so we never trust the
 * notification parameters alone.
 */
final class Client
{
    private const CREATE = 'https://payments.comgate.cz/v1.0/create';
    private const STATUS = 'https://payments.comgate.cz/v1.0/status';

    private const CAPTURE = 'https://payments.comgate.cz/v1.0/capturePreauth';

    private const CANCEL = 'https://payments.comgate.cz/v1.0/cancelPreauth';

    private const CANCEL_PAYMENT = 'https://payments.comgate.cz/v1.0/cancel';

    private string $merchant;

    private string $secret;

    private bool $test;

    private HttpClient $http;

    public function __construct(string $merchant, string $secret, bool $test = false, ?HttpClient $http = null)
    {
        $this->merchant = $merchant;
        $this->secret = $secret;
        $this->test = $test;
        $this->http = $http ?? new Http();
    }

    /**
     * @param array<string,scalar> $params order-specific fields (price, curr, label, refId, email, ...)
     * @return array{ok:bool,transId:string,redirect:string,raw:string}
     */
    public function createPayment(array $params): array
    {
        // 2026-11-27 - Woo#323 CG-03: pole platby ($params) prepisou jen vychozi hodnoty (metoda, jazyk). Ucet, rezim
        // a partnerske IC jdou az za nimi, zadne volani je tak nevynecha ani neprepise.
        $fields = array_merge(
            [
                'method'      => 'ALL',
                // 'country' neni tady natvrdo - Gateway predava region podle meny objednavky
                // (viz Gateway::process_payment a handleCountry()), platba v EUR dostane SK bankovni tlacitka.
                'lang'        => 'cs',
            ],
            $params,
            [
                'merchant'    => $this->merchant,
                'secret'      => $this->secret,
                'test'        => $this->test ? 'true' : 'false',
                'prepareOnly' => 'true',
                // Partnerske IC (provize od Comgate) - stejne jako v PS modulu
                // (vendor_comgate/AgmoPaymentsSimpleProtocolOS.php: 'integrator').
                'integrator'  => '74729381',
            ]
        );

        $response = $this->http->postForm(self::CREATE, $fields);
        $parsed = self::parseResponse($response['body']);
        $transId = (string) ($parsed['transId'] ?? '');
        $redirect = (string) ($parsed['redirect'] ?? '');

        return [
            'ok'       => self::isSuccessfulResponse($response)
                && ($parsed['code'] ?? null) === '0'
                && $transId !== ''
                && $redirect !== '',
            'transId'  => $transId,
            'redirect' => $redirect,
            'raw'      => $response['body'],
        ];
    }

    /** @return array<string,string> */
    public function getStatus(string $transId): array
    {
        $response = $this->http->postForm(self::STATUS, [
            'merchant' => $this->merchant,
            'secret'   => $this->secret,
            'transId'  => $transId,
        ]);

        if (!self::isSuccessfulResponse($response)) {
            return [];
        }

        return self::parseResponse($response['body']);
    }

    /** @return array{ok:bool,code:string,message:string,raw:string,uncertain:bool} */
    public function capturePreauthorization(string $transId, int $amountCents): array
    {
        return $this->preauthorizationRequest(self::CAPTURE, $transId, ['amount' => (string) $amountCents]);
    }

    /** @return array{ok:bool,code:string,message:string,raw:string,uncertain:bool} */
    public function cancelPreauthorization(string $transId): array
    {
        return $this->preauthorizationRequest(self::CANCEL, $transId);
    }

    /**
     * Storno cekajici (pending) platby, napr. platby nahrazene novou platbou (apidoc /v1.0/cancel: merchant, transId,
     * secret; code 0 OK, 1400 platba neni ve stavu pending, nenalezena nebo neopravneny pristup).
     *
     * @return array{ok:bool,code:string,message:string,raw:string,uncertain:bool}
     */
    public function cancelPayment(string $transId): array
    {
        return $this->preauthorizationRequest(self::CANCEL_PAYMENT, $transId);
    }

    /**
     * @param array<string,string> $extra
     * @return array{ok:bool,code:string,message:string,raw:string,uncertain:bool}
     */
    private function preauthorizationRequest(string $endpoint, string $transId, array $extra = []): array
    {
        $response = $this->http->postForm($endpoint, array_merge([
            'merchant' => $this->merchant,
            'secret'   => $this->secret,
            'transId'  => $transId,
        ], $extra));
        $parsed = self::parseResponse($response['body']);
        $httpOk = self::isSuccessfulResponse($response);

        return [
            'ok'      => $httpOk && ($parsed['code'] ?? '') === '0',
            'code'    => $parsed['code'] ?? '',
            'message' => $parsed['message'] ?? '',
            'raw'     => $response['body'],
            // Transportni chyba nebo odpoved bez Comgate kodu nemuze dokazat,
            // zda provider akci provedl. Volajici ji musi overit pres status.
            'uncertain' => !$httpOk || ($parsed['code'] ?? '') === '',
        ];
    }

    /** @param array{ok:bool,status:int,body:string,error:string} $response */
    private static function isSuccessfulResponse(array $response): bool
    {
        $status = (int) ($response['status'] ?? 0);

        return !empty($response['ok']) && $status >= 200 && $status < 300;
    }

    /**
     * Vrati platbu (plnou nebo castecnou).
     *
     * Endpoint: https://payments.comgate.cz/v1.0/refund
     * Parametry dle API dokumentace (viz PS vendor_comgate/AgmoPaymentsSimpleProtocolOS.php refundPayment()).
     *
     * @param string $refId Stable merchant-side refund reference.
     * @return array{ok:bool,code:string,message:string,raw:string,uncertain:bool}
     */
    public function refundPayment(string $transId, int $amountCents, string $curr, string $refId = ''): array
    {
        $fields = [
            'merchant' => $this->merchant,
            'secret'   => $this->secret,
            'transId'  => $transId,
            'amount'   => (string) $amountCents,
            'curr'     => $curr,
            'test'     => $this->test ? 'true' : 'false',
        ];
        if ($refId !== '') {
            $fields['refId'] = $refId;
        }

        $response = $this->http->postForm('https://payments.comgate.cz/v1.0/refund', $fields);

        $parsed = self::parseResponse($response['body']);

        return [
            'ok'        => $response['ok'] && ($parsed['code'] ?? null) === '0',
            'code'      => $parsed['code'] ?? '',
            'message'   => $parsed['message'] ?? '',
            'raw'       => $response['body'],
            'uncertain' => !$response['ok'] || ($parsed['code'] ?? '') === '',
        ];
    }

    /**
     * Comgate responds in application/x-www-form-urlencoded.
     *
     * @return array<string,string>
     */
    public static function parseResponse(string $body): array
    {
        $out = [];
        parse_str($body, $out);

        // parse_str muze do hodnoty dat i pole (klic[]=...); takove pole nese pro
        // Comgate odpoved nesmyslny tvar, mapujeme ho na prazdny retezec.
        $result = [];
        foreach ($out as $key => $value) {
            $result[(string) $key] = is_array($value) ? '' : $value;
        }

        return $result;
    }
}
