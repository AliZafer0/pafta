<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Docs\ApiBelgesi;

/** GET /belgeler: openapi.json'dan üretilen API belgesi sayfası. */
final class DocsController
{
    public function page(): void
    {
        try {
            $belge = ApiBelgesi::dosyadan(dirname(__DIR__, 2) . '/public/openapi.json');
        } catch (\RuntimeException $e) {
            error_log('pafta belgeler: ' . $e->getMessage());
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Belge şu an gösterilemiyor.';
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        require dirname(__DIR__, 2) . '/views/belgeler.php';
    }
}
