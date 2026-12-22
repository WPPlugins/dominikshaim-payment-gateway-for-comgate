<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/** Optional HTTP capability for API clients that need JSON PUT requests. */
interface JsonPutClient
{
    /**
     * @param array<string,mixed>  $body
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function putJson(string $url, array $body, array $headers = [], int $timeout = 15): array;
}
