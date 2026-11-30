<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Config;

final class HomeController
{
    public function index(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        $googleEnabled = Config::get('GOOGLE_MAPS_API_KEY') !== null;
        $demoNotice = Config::get('DEMO_NOTICE');
        require dirname(__DIR__, 2) . '/views/home.php';
    }
}
