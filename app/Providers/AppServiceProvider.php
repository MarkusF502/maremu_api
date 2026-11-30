<?php

namespace App\Providers;

use App\Services\AnthropicService;
use App\Services\CatalogoPecasRepository;
use App\Services\ComparacaoPecaAnthropicService;
use App\Services\ComparacaoPecaGeminiService;
use App\Services\ComparacaoPecaIaInterface;
use App\Services\ComparacaoPecaSimuladaService;
use App\Services\GeminiService;
use App\Services\OnboardingIaAnthropicService;
use App\Services\OnboardingIaGeminiService;
use App\Services\OnboardingIaInterface;
use App\Services\OpenAiService;
use App\Services\PrecificacaoIaInterface;
use App\Services\PrecificacaoIaSimuladaService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Provedor de IA para sugestão de margens de precificação, selecionável
        // via IA_PROVIDER (config('services.ia_provider')) sem que
        // PrecificacaoController ou TestarVarianciaPrecificacao precisem saber
        // qual implementação está ativa.
        $this->app->bind(PrecificacaoIaInterface::class, function () {
            return match (config('services.ia_provider')) {
                'anthropic' => $this->app->make(AnthropicService::class),
                'openai'    => $this->app->make(OpenAiService::class),
                // Sem IA: margens fixas para testes e verificação local.
                // Recusa rodar em production (ver o próprio serviço).
                'simulado'  => $this->app->make(PrecificacaoIaSimuladaService::class),
                default     => $this->app->make(GeminiService::class),
            };
        });

        // Mesmo switch de provedor (IA_PROVIDER) para a comparação por peça,
        // com o mesmo modelo e os mesmos parâmetros da precificação. Só é
        // resolvido quando COMPARACAO_PECA_ENABLED está ligada e há
        // candidatas suficientes (ver ComparacaoPecaService).
        $this->app->bind(ComparacaoPecaIaInterface::class, function () {
            return match (config('services.ia_provider')) {
                'anthropic' => $this->app->make(ComparacaoPecaAnthropicService::class),
                'simulado'  => $this->app->make(ComparacaoPecaSimuladaService::class),
                default     => $this->app->make(ComparacaoPecaGeminiService::class),
            };
        });

        // Catálogo de peças da comparação por peça: lê os JSON uma vez por
        // processo (as peças e o hash dos arquivos ficam em memória).
        $this->app->singleton(CatalogoPecasRepository::class, fn () => new CatalogoPecasRepository());

        // Mesmo switch de provedor (IA_PROVIDER) aplicado ao onboarding via IA
        // (Tela 2 do onboarding — ver OnboardingIaController). Sem implementação
        // própria de OpenAI aqui (o provedor 'openai' existe só para o
        // experimento de variância da precificação) — cai no Gemini por padrão
        // nesse caso.
        $this->app->bind(OnboardingIaInterface::class, function () {
            return match (config('services.ia_provider')) {
                'anthropic' => $this->app->make(OnboardingIaAnthropicService::class),
                default     => $this->app->make(OnboardingIaGeminiService::class),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
