<?php

namespace App\Services;

use App\Models\Produto;
use App\Support\Estatistica;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ComparacaoPecaService
 *
 * Comparação por peça: dada uma peça do lojista, a IA escolhe, numa lista
 * anônima de peças reais de catálogo, as realmente comparáveis; o SISTEMA
 * calcula a faixa. A IA nunca devolve preço.
 *
 *   1. candidatas: peças do catálogo da mesma categoria-pai, no máximo 60,
 *      as de sub-categoria igual primeiro (depois as de gênero compatível),
 *      alternando as lojas para a lista não ficar concentrada numa só;
 *   2. lista anônima, sem preço (AnonimizadorPecas), e prompt pelo provedor
 *      de IA ativo (mesmo provedor, modelo e parâmetros da precificação); os
 *      preços ficam no mapa do servidor;
 *   3. validação da resposta: descarta identificadores inexistentes e
 *      repetidos;
 *   4. faixa: p25, mediana e p75 dos preços escolhidos (PERCENTILE.INC, a
 *      mesma conta da camada 3), só com ao menos 5 peças de 3 lojas;
 *   5. cache por produto, descrição e versão dos catálogos;
 *   6. COMPARACAO_PECA_ENABLED desligada: nada é chamado.
 *
 * Respostas (nunca com loja nem identificador):
 *   { disponivel: true, n_pecas, n_lojas, preco: {p25, mediana, p75},
 *     pecas: [{descricao, preco, justificativa}] }
 *   { disponivel: false, motivo: desativado | amostra_insuficiente | erro_ia }
 */
class ComparacaoPecaService
{
    public function __construct(
        private readonly CatalogoPecasRepository $catalogo,
        private readonly AnonimizadorPecas $anonimizador,
    ) {}

    /** Resposta pública do endpoint. */
    public function compararProduto(Produto $produto): array
    {
        return $this->comparar($produto)['resposta'];
    }

    /**
     * Resposta pública e, só para uso interno (teste de estabilidade), as
     * posições no catálogo das peças escolhidas e de onde veio a resposta.
     *
     * @return array{resposta: array, interno: array{escolhidas: int[], descartadas: int, origem: string}}
     */
    public function comparar(Produto $produto, ?bool $usarCache = null): array
    {
        if (! config('comparacao_peca.enabled')) {
            return $this->sem('desativado', 'desligada');
        }

        $produto->loadMissing('categoria.subCategoria.categoriaPai');
        $subCategoria = $produto->categoria?->subCategoria;
        $pai = $subCategoria?->categoriaPai;

        if ($pai === null) {
            return $this->sem('amostra_insuficiente', 'sem_categoria');
        }

        $candidatas = $this->candidatas($pai->nome, $subCategoria->nome, $produto->genero);

        if (! $this->atingeMinimos($candidatas)) {
            return $this->sem('amostra_insuficiente', 'poucas_candidatas');
        }

        $usarCache ??= (bool) config('comparacao_peca.cache', true);
        $chave = $this->chaveDoCache($produto);

        if ($usarCache && ($guardado = Cache::get($chave)) !== null) {
            return $guardado + ['interno' => ['escolhidas' => [], 'descartadas' => 0, 'origem' => 'cache']];
        }

        $anonima = $this->anonimizador->anonimizar($this->ordemFixa($candidatas));
        $payload = [
            'categoria'       => $pai->nome,
            'peca_da_loja'    => [
                'descricao'     => $this->anonimizador->limpar((string) $produto->nome),
                'sub_categoria' => $subCategoria->nome,
            ],
            'maximo_escolhas' => (int) config('comparacao_peca.maximo_escolhas', 20),
            'candidatas'      => $anonima['candidatas'],
        ];

        $inicio = microtime(true);
        $ia = null;

        try {
            $ia = app(ComparacaoPecaIaInterface::class);
            $resposta = $ia->selecionarComparaveis($payload);
            [$escolhidas, $descartadas] = $this->validar($resposta, $anonima['mapa'], $payload['maximo_escolhas']);
        } catch (Throwable $e) {
            // Só a classe do erro: a mensagem pode repetir o corpo da resposta.
            Log::warning('Comparação por peça: erro da IA.', [
                'produto_id' => $produto->id,
                'erro'       => $e::class,
                'tokens'     => $this->tokens($ia ?? null),
            ]);

            $sem = $this->sem('erro_ia', 'ia');
            $sem['interno']['tokens'] = $this->tokens($ia ?? null);

            return $sem;
        }

        $resultado = $this->resultado($escolhidas);

        Log::info('Comparação por peça.', [
            'produto_id'  => $produto->id,
            'provedor'    => $ia->identificador(),
            'candidatas'  => count($anonima['candidatas']),
            'escolhidas'  => count($escolhidas),
            'descartadas' => $descartadas,
            'disponivel'  => $resultado['disponivel'],
            'tokens'      => $this->tokens($ia),
            'latencia_ms' => (int) round((microtime(true) - $inicio) * 1000),
        ]);

        if ($usarCache) {
            Cache::put($chave, ['resposta' => $resultado], now()->addDays((int) config('comparacao_peca.cache_ttl_dias', 30)));
        }

        return [
            'resposta' => $resultado,
            'interno'  => [
                'escolhidas'  => array_column($escolhidas, 'posicao'),
                'justificativas' => array_column($escolhidas, 'justificativa'),
                'descartadas' => $descartadas,
                'origem'      => 'ia',
                'tokens'      => $this->tokens($ia),
            ],
        ];
    }

    /** Tokens da última chamada, quando o provedor informa (Anthropic). */
    private function tokens(?ComparacaoPecaIaInterface $ia): ?array
    {
        return $ia !== null && method_exists($ia, 'usoDeTokens') ? $ia->usoDeTokens() : null;
    }

    // ─────────────────────────────────────────────────────────────────────
    // CANDIDATAS
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Peças da mesma categoria-pai, no máximo comparacao_peca.maximo_candidatas.
     * Ordem: sub-categoria igual primeiro; dentro dela, gênero compatível
     * primeiro; dentro de cada grupo, uma peça de cada loja por vez (na ordem
     * do catálogo), para a amostra cobrir o máximo de lojas.
     *
     * @return array<int, array{loja: string, descricao: string, categoria_pai: string, sub_categoria: string, genero: string, preco: float, posicao: int}>
     */
    public function candidatas(string $categoriaPai, string $subCategoria, ?string $genero): array
    {
        $grupos = [];

        foreach ($this->catalogo->pecas() as $posicao => $peca) {
            if (! $this->mesmoNome($peca['categoria_pai'], $categoriaPai)) {
                continue;
            }

            $peca['posicao'] = $posicao;
            $grupo = ($this->mesmoNome($peca['sub_categoria'], $subCategoria) ? 0 : 2)
                + ($this->generoCompativel($genero, $peca['genero']) ? 0 : 1);
            $grupos[$grupo][$peca['loja']][] = $peca;
        }

        ksort($grupos);
        $maximo = (int) config('comparacao_peca.maximo_candidatas', 60);
        $candidatas = [];

        foreach ($grupos as $porLoja) {
            ksort($porLoja);

            while ($porLoja !== [] && count($candidatas) < $maximo) {
                foreach ($porLoja as $loja => $pecas) {
                    $candidatas[] = array_shift($porLoja[$loja]);

                    if ($porLoja[$loja] === []) {
                        unset($porLoja[$loja]);
                    }

                    if (count($candidatas) >= $maximo) {
                        break;
                    }
                }
            }
        }

        return $candidatas;
    }

    /**
     * Ordem em que as candidatas vão para a IA: fixa, por sub-categoria e
     * descrição (empate: posição no catálogo). A mesma peça recebe a mesma
     * lista na mesma ordem a cada requisição; só os identificadores mudam.
     * A seleção das 60 (candidatas()) não muda.
     *
     * @param  array<int, array{sub_categoria: string, descricao: string, posicao: int}>  $candidatas
     */
    public function ordemFixa(array $candidatas): array
    {
        usort($candidatas, fn (array $a, array $b) => [mb_strtolower($a['sub_categoria']), mb_strtolower($a['descricao']), $a['posicao']]
            <=> [mb_strtolower($b['sub_categoria']), mb_strtolower($b['descricao']), $b['posicao']]);

        return $candidatas;
    }

    private function generoCompativel(?string $daLoja, string $daPeca): bool
    {
        $daLoja = mb_strtolower(trim((string) $daLoja));
        $daPeca = mb_strtolower(trim($daPeca));

        if ($daLoja === '' || $daPeca === '' || $daLoja === $daPeca) {
            return true;
        }

        // Unissex combina com feminino e masculino; infantil só com infantil.
        $adultos = ['feminino', 'masculino', 'unissex'];

        return in_array($daLoja, $adultos, true) && in_array($daPeca, $adultos, true)
            && ($daLoja === 'unissex' || $daPeca === 'unissex');
    }

    private function mesmoNome(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    // ─────────────────────────────────────────────────────────────────────
    // VALIDAÇÃO E FAIXA
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Mantém só identificadores que existem na lista enviada, cada um uma vez,
     * até o máximo pedido. Resposta fora do formato lança exceção (erro_ia).
     *
     * @param  array<string, array>  $mapa  identificador → peça (só no servidor)
     * @return array{0: array<int, array>, 1: int} peças escolhidas (com a justificativa) e quantos itens foram descartados
     */
    public function validar(mixed $resposta, array $mapa, int $maximo): array
    {
        $itens = is_array($resposta) ? ($resposta['comparaveis'] ?? null) : null;

        if (! is_array($itens) || ! array_is_list($itens)) {
            throw new \UnexpectedValueException('Resposta da IA sem a lista "comparaveis".');
        }

        $escolhidas = [];
        $descartadas = 0;

        foreach ($itens as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;

            if (! is_string($id) || ! isset($mapa[$id]) || isset($escolhidas[$id]) || count($escolhidas) >= $maximo) {
                $descartadas++;

                continue;
            }

            $justificativa = trim(preg_replace('/\s+/u', ' ', (string) ($item['justificativa'] ?? '')) ?? '');
            $escolhidas[$id] = $mapa[$id] + ['justificativa' => mb_substr($justificativa, 0, 160)];
        }

        return [array_values($escolhidas), $descartadas];
    }

    /** @param  array<int, array{loja: string, descricao: string, preco: float, justificativa: string}>  $escolhidas */
    private function resultado(array $escolhidas): array
    {
        if (! $this->atingeMinimos($escolhidas)) {
            return ['disponivel' => false, 'motivo' => 'amostra_insuficiente'];
        }

        $precos = array_map(fn (array $peca) => (float) $peca['preco'], $escolhidas);
        sort($precos);

        return [
            'disponivel' => true,
            'n_pecas'    => count($escolhidas),
            'n_lojas'    => count(array_unique(array_column($escolhidas, 'loja'))),
            'preco'      => [
                'p25'     => round(Estatistica::percentil($precos, 0.25), 2),
                'mediana' => round(Estatistica::percentil($precos, 0.50), 2),
                'p75'     => round(Estatistica::percentil($precos, 0.75), 2),
            ],
            // Só descrição, preço e justificativa: nunca loja nem identificador.
            'pecas' => array_map(fn (array $peca) => [
                'descricao'     => $peca['descricao'],
                'preco'         => round((float) $peca['preco'], 2),
                'justificativa' => $peca['justificativa'],
            ], $escolhidas),
        ];
    }

    /** @param  array<int, array{loja: string}>  $pecas */
    private function atingeMinimos(array $pecas): bool
    {
        return count($pecas) >= (int) config('comparacao_peca.minimo_pecas', 5)
            && count(array_unique(array_column($pecas, 'loja'))) >= (int) config('comparacao_peca.minimo_lojas', 3);
    }

    // ─────────────────────────────────────────────────────────────────────

    /**
     * Produto, descrição (e o que define as candidatas: sub-categoria e
     * gênero), versão dos catálogos, versão do prompt e provedor/modelo.
     */
    public function chaveDoCache(Produto $produto): string
    {
        $provedor = (string) config('services.ia_provider');

        return 'comparacao_peca:'.hash('sha256', implode('|', [
            $produto->id,
            mb_strtolower(trim((string) $produto->nome)),
            (string) $produto->categoria?->sub_categoria_id,
            mb_strtolower(trim((string) $produto->genero)),
            $this->catalogo->versao(),
            (string) config('comparacao_peca.versao_prompt'),
            $provedor,
            (string) config("services.{$provedor}.model"),
        ]));
    }

    private function sem(string $motivo, string $origem): array
    {
        return [
            'resposta' => ['disponivel' => false, 'motivo' => $motivo],
            'interno'  => ['escolhidas' => [], 'descartadas' => 0, 'origem' => $origem],
        ];
    }
}
