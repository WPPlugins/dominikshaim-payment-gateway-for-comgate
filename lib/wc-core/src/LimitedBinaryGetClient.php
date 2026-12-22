<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/** Optional HTTP capability for bounded binary downloads. */
interface LimitedBinaryGetClient
{
    /**
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,error:string,headers:array<string,string>}
     */
    public function getLimited(
        string $url,
        int $maxBytes,
        array $headers = [],
        int $timeout = 30
    ): array;
}
