<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * Jednotny vystupni kontrakt financniho variabilniho symbolu.
 *
 * Hodnota se prijima jen jako cele cislo o 1-10 cislicich. Znaky se
 * neodstranuji a hodnota se nezkracuje, aby ruzni konzumenti nemohli ze
 * stejne reference odvodit ruzne symboly.
 */
final class VariableSymbol
{
    public static function exact(string $candidate): string
    {
        return preg_match('/^[0-9]{1,10}$/D', $candidate) === 1 ? $candidate : '';
    }

    public static function resolve(int $orderId, string ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            $exact = self::exact($candidate);
            if ($exact !== '') {
                return $exact;
            }
        }

        return self::exact((string) $orderId);
    }
}
