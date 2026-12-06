<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoFactory;

if (!function_exists('arazzo')) {
    /**
     * Return the active {@see ArazzoFactory} facade root.
     */
    function arazzo(): ArazzoFactory
    {
        return Arazzo::getFacadeRoot();
    }
}
