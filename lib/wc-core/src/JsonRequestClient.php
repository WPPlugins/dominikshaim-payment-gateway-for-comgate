<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * Optional HTTP capability for API clients that need JSON PATCH or DELETE requests.
 *
 * 2026-12-08 - Woo#601: uprava a smazani faktury v ucetnich sluzbach (Fakturoid PATCH, iDoklad PATCH, DELETE ve vsech
 * ctyrech); HttpClient ani JsonPutClient tyto metody nemaji.
 */
interface JsonRequestClient
{
    /**
     * @param string               $method  PATCH nebo DELETE
     * @param array<string,mixed>  $body    prazdne pole = pozadavek bez tela
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function requestJson(string $method, string $url, array $body = [], array $headers = [], int $timeout = 15): array;
}
