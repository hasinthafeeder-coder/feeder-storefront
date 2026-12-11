<?php

namespace App\Services\FileServer;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FileProxyService
{
    public function view(string $uuid): Response
    {
        $baseUrl = trim((string) config('feeder.file_server.url'));
        $apiKey = trim((string) config('feeder.file_server.api_key'));

        if ($baseUrl === '' || $apiKey === '') {
            abort(404);
        }

        try {
            $response = $this->client($baseUrl, $apiKey)->get('/api/files/'.$uuid.'/view');
        } catch (ConnectionException $exception) {
            Log::warning('Storefront file proxy connection failed.', [
                'file_uuid' => $uuid,
                'message' => $exception->getMessage(),
            ]);

            abort(404);
        }

        return $this->toResponse($response);
    }

    private function client(string $baseUrl, string $apiKey): PendingRequest
    {
        return Http::baseUrl($baseUrl)
            ->accept('*/*')
            ->timeout(10)
            ->withToken($apiKey);
    }

    private function toResponse(ClientResponse $response): Response
    {
        if (! $response->successful()) {
            abort($response->status() >= 400 ? $response->status() : 404);
        }

        return response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/octet-stream')
            ->header('Cache-Control', $response->header('Cache-Control') ?: 'private, max-age=3600');
    }
}
