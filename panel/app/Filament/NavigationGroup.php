<?php

namespace App\Filament;

use Filament\Support\Contracts\HasLabel;

/** The sidebar's groups, in their order; Dashboard and Monitoring stand above them. */
enum NavigationGroup implements HasLabel
{
    case Sites;
    case Server;
    case Security;
    case Panel;

    public function getLabel(): string
    {
        return __('zimam.navigation.'.strtolower($this->name));
    }
}
