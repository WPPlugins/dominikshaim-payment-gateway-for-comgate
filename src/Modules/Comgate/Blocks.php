<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcSuite\Modules\Comgate;

use Shaim\Comgate\WcCore\Payment\BlocksSupport;

final class Blocks extends BlocksSupport
{
    protected $name = 'shaim_comgate';

    public function get_payment_method_script_handles(): array
    {
        return [$this->parityBlocksScript('shaim-comgate-blocks', 'assets/js/comgate-blocks.js', 'assets/js/payment-parity-blocks.js', SHAIM_COMGATE_VERSION)];
    }

    /** @return array<string, mixed> */
    public function get_payment_method_data(): array
    {
        $data = $this->parityMethodData(__('Online card payment', 'dominikshaim-payment-gateway-for-comgate'));
        // Castku kosiku zna blokova pokladna az v prohlizeci, vyber metod podle pasem proto
        // zuzuje payment-parity-blocks.js; server ho pri odeslani objednavky overi znovu.
        $data['providerMethodBands'] = FinancingAmountBand::forCodes(array_keys($data['providerMethods']));

        return $data;
    }
}
