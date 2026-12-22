<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * HTTP contract that API clients depend on, so they can be unit-tested with a
 * fake transport instead of hitting the network.
 */
interface HttpClient
{
    /**
     * @param array<string,mixed>  $body
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     *         headers: lowercase-key mapa odpovednich hlavicek (napr. 'location' u 201 Created)
     */
    public function postJson(string $url, array $body, array $headers = [], int $timeout = 15): array;

    /**
     * @param array<string,scalar> $fields
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function postForm(string $url, array $fields, array $headers = [], int $timeout = 20): array;

    /**
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function postRaw(string $url, string $body, string $contentType = 'text/xml; charset=utf-8', array $headers = [], int $timeout = 20): array;

    /**
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function get(string $url, array $headers = [], int $timeout = 15): array;
}
