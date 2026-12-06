<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoFactory;

if (!function_exists('arazzo')) {
    /**
     * Return the active {@see ArazzoFactory} facade root, or swap/return a custom factory.
     */
    function arazzo(?ArazzoFactory $factory = null): ArazzoFactory
    {
        if ($factory !== null) {
            Arazzo::swap($factory);

            return $factory;
        }

        return Arazzo::getFacadeRoot();
    }
}
