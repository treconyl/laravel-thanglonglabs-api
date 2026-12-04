<?php

namespace App\Services\Order;

use App\Models\CustomerFrameCombo;

class FrameComboMatch
{
    public const TYPE_EXACT = 'exact';

    public const TYPE_SURPLUS = 'surplus';

    public const TYPE_SHORTAGE = 'shortage';

    /**
     * @param  string  $type  exact | surplus | shortage
     * @param  array<int, int>  $surplusByProduct  [product_id => surplus_qty]
     */
    public function __construct(
        public CustomerFrameCombo $combo,
        public string $type = self::TYPE_EXACT,
        public array $surplusByProduct = [],
    ) {}

    public function isSurplus(): bool
    {
        return $this->type === self::TYPE_SURPLUS;
    }
}
