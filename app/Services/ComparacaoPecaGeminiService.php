<?php

namespace App\Services;

use App\Services\Concerns\ComparacaoPecaPrompt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Comparação por peça pela API do Gemini. Mesma chamada de GeminiService
 * (precificação): mesmo modelo (services.gemini.model), temperature 0.0,
 * timeout e retry, e saída forçada a JSON pelo responseSchema.
 */
class ComparacaoPecaGeminiService implements ComparacaoPecaIaInterface
{
    use ComparacaoPecaPrompt;

    private string $apiKey;
    private string $model;
    private string $baseUrl = 'https://generativelanguage.googleapis.com/v1beta/models';

    public function __construct()
    {
        $this->apiKey = (string) config('services.gemini.api_key');
        $this->model  = config('services.gemini.model', 'gemini-1.5-flash-latest');

        if (empty($this->apiKey)) {
            throw new RuntimeException('GEMINI_API_KEY não configurada no .env');
        }
    }

    public function selecionarComparaveis(array $payload): array
    {
        $response = Http::timeout(30)
            ->retry(2, 500)
            ->post("{$this->baseUrl}/{$this->model}:generateContent?key={$this->apiKey}", [
                'systemInstruction' => [
                    'parts' => [['text' => $this->systemPrompt()]],
                ],
                'contents' => [
                    [
                        'role'  => 'user',
                        'parts' => [['text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                    ],
                ],
                'generationConfig' => [
                    'temperature'      => 0.0,
                    'responseMimeType' => 'application/json',
                    'responseSchema'   => $this->responseSchema(),
                ],
            ]);

        if ($response->failed()) {
            Log::error('Erro na API do Gemini (comparação por peça).', ['status' => $response->status()]);

            throw new RuntimeException("Erro na API do Gemini: {$response->status()}");
        }

        $texto = data_get($response->json(), 'candidates.0.content.parts.0.text');

        if (! is_string($texto) || $texto === '') {
            throw new RuntimeException('Resposta do Gemini veio vazia ou em formato inesperado.');
        }

        return $this->decodificar($texto, 'do Gemini');
    }

    public function identificador(): string
    {
        return 'gemini';
    }
}
