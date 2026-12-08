<?php

namespace App\Http\Controllers\Api\V1;

use Symfony\Component\HttpFoundation\Response;

/**
 * Documentation de l'API publique v1 : pages statiques servies depuis
 * public/docs (hors throttling, cache navigateur 1 h) — comme sur
 * l'Observatoire des ABC.
 */
class DocController extends Controller
{
    public function show(): Response
    {
        return $this->file('index.html', 'text/html; charset=utf-8');
    }

    public function spec(): Response
    {
        return $this->file('openapi.yaml', 'application/yaml; charset=utf-8');
    }

    private function file(string $name, string $contentType): Response
    {
        $path = public_path('docs/'.$name);

        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
