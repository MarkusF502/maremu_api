<?php

namespace App\Services;

use App\Services\Concerns\ComparacaoPecaPrompt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Comparação por peça pela API da Anthropic. Mesma chamada de
 * AnthropicService (precificação): mesmo modelo (services.anthropic.model),
 * mesma versão da API, temperature 0.0, max_tokens 1024, timeout e retry,
 * e saída forçada a JSON pelo output_config.format.
 */
class ComparacaoPecaAnthropicService implements ComparacaoPecaIaInterface
{
    use ComparacaoPecaPrompt;

    private string $apiKey;
    private string $model;
    private string $baseUrl = 'https://api.anthropic.com/v1/messages';

    /** @var array{entrada: int, saida: int}|null */
    private ?array $uso = null;

    public function __construct()
    {
        $this->apiKey = (string) config('services.anthropic.key');
        $this->model  = config('services.anthropic.model', 'claude-haiku-4-5');

        if (empty($this->apiKey)) {
            throw new RuntimeException('ANTHROPIC_API_KEY não configurada no .env');
        }
    }

    public function selecionarComparaveis(array $payload): array
    {
        $response = Http::withHeaders([
            'x-api-key'         => $this->apiKey,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ])
            ->timeout(30)
            ->retry(2, 500)
            ->post($this->baseUrl, [
                'model'       => $this->model,
                'max_tokens'  => 1024,
                'temperature' => 0.0,
                'system'      => $this->systemPrompt(),
                'messages'    => [
                    ['role' => 'user', 'content' => json_encode($payload, JSON_UNESCAPED_UNICODE)],
                ],
                'output_config' => [
                    'format' => [
                        'type'   => 'json_schema',
                        'schema' => $this->responseSchemaEstrito(),
                    ],
                ],
            ]);

        if ($response->failed()) {
            // Sem o corpo no log: ele pode repetir as descrições enviadas.
            Log::error('Erro na API da Anthropic (comparação por peça).', ['status' => $response->status()]);

            throw new RuntimeException("Erro na API da Anthropic: {$response->status()}");
        }

        $this->uso = [
            'entrada' => (int) data_get($response->json(), 'usage.input_tokens', 0),
            'saida'   => (int) data_get($response->json(), 'usage.output_tokens', 0),
        ];

        if (data_get($response->json(), 'stop_reason') === 'max_tokens') {
            throw new RuntimeException('Resposta da Anthropic cortada por max_tokens.');
        }

        $texto = data_get($response->json(), 'content.0.text');

        if (! is_string($texto) || $texto === '') {
            throw new RuntimeException('Resposta da Anthropic veio vazia ou em formato inesperado.');
        }

        return $this->decodificar($texto, 'da Anthropic');
    }

    public function identificador(): string
    {
        return 'anthropic';
    }

    /**
     * Tokens da última chamada (usage da resposta), para custo e logs.
     *
     * @return array{entrada: int, saida: int}|null
     */
    public function usoDeTokens(): ?array
    {
        return $this->uso;
    }
}
