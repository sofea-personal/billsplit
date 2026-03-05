<?php

declare(strict_types=1);

namespace App\Models;

enum SplitStrategy: string
{
    case Equal = 'equal';
    case ByItem = 'by_item';
    case CustomPercent = 'custom_percent';
    case CustomAmount = 'custom_amount';
}
