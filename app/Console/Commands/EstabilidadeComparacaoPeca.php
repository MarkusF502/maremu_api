<?php

namespace App\Console\Commands;

use App\Models\Loja;
use App\Models\Produto;
use App\Services\CatalogoPecasRepository;
use App\Services\ComparacaoPecaIaInterface;
use App\Services\ComparacaoPecaService;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\Event;
use RuntimeException;

/**
 * Mede a estabilidade da seleção da comparação por peça: roda as mesmas
 * peças várias vezes com o cache desligado e compara as escolhas.
 *
 *   php artisan comparacao-peca:estabilidade --saida=relatorio.md
 *
 * Usa o provedor ativo (IA_PROVIDER). Com provedor real, cada rodada é uma
 * chamada paga: o comando recusa passar de --maximo-chamadas (padrão 30) e
 * pede confirmação antes de começar. As peças vêm da Loja Demo Apresentação,
 * uma por sub-categoria, até --pecas.
 *
 * O relatório tem preço individual de peças de catálogos reais: grave-o fora
 * do repositório.
 */
class EstabilidadeComparacaoPeca extends Command
{
    protected $signature = 'comparacao-peca:estabilidade
        {--email= : e-mail da loja consulente (padrão: Loja Demo Apresentação)}
        {--pecas=10 : quantas peças}
        {--produtos= : nomes dos produtos, separados por ";" (padrão: alterna as categorias)}
        {--rodadas=3 : rodadas por peça}
        {--maximo-chamadas=30 : teto de chamadas à IA}
        {--saida= : arquivo .md do relatório (fora do repositório)}
        {--confirmar : não pergunta antes das chamadas reais (execução sem terminal)}';

    protected $description = 'Roda a comparação por peça várias vezes, sem cache, e relata a estabilidade da seleção';

    public function handle(ComparacaoPecaService $servico, CatalogoPecasRepository $catalogo): int
    {
        $pecas = max(1, (int) $this->option('pecas'));
        $rodadas = max(1, (int) $this->option('rodadas'));
        $teto = (int) $this->option('maximo-chamadas');

        if ($pecas * $rodadas > $teto) {
            $this->error("{$pecas} peças × {$rodadas} rodadas passam do teto de {$teto} chamadas.");

            return self::FAILURE;
        }

        $email = $this->option('email') ?: DemoSeeder::EMAIL_CONSULENTE;
        $loja = Loja::whereHas('user', fn ($q) => $q->where('email', $email))->first();

        if ($loja === null) {
            $this->error("Loja de {$email} não encontrada. Rode o DemoSeeder antes.");

            return self::FAILURE;
        }

        $produtos = $this->escolherProdutos($loja, $pecas, $servico);

        if ($produtos === []) {
            $this->error('Nenhum produto da loja tem candidatas suficientes no catálogo.');

            return self::FAILURE;
        }

        config(['comparacao_peca.enabled' => true]);
        $provedor = app(ComparacaoPecaIaInterface::class)->identificador();
        $chamadas = count($produtos) * $rodadas;

        $this->info(sprintf('%d peças × %d rodadas = %d chamadas ao provedor "%s" (modelo %s).',
            count($produtos), $rodadas, $chamadas, $provedor, (string) config('services.'.config('services.ia_provider').'.model')));

        if ($provedor !== 'simulado' && ! $this->option('confirmar') && ! $this->confirm('Fazer as chamadas reais?', false)) {
            return self::FAILURE;
        }

        // Teto rígido de requisições HTTP enviadas ao provedor, contando as
        // novas tentativas do retry: a de número teto + 1 nem sai.
        $enviadas = 0;
        Event::listen(RequestSending::class, function () use (&$enviadas, $teto) {
            if ($enviadas >= $teto) {
                throw new RuntimeException("Teto de {$teto} requisições à IA atingido.");
            }
            $enviadas++;
        });
        $tokens = ['entrada' => 0, 'saida' => 0];
        $interrompido = false;

        $todas = $catalogo->pecas();
        $linhas = [
            '# Estabilidade da comparação por peça',
            '',
            sprintf('Provedor `%s`, modelo `%s`, prompt `%s`, catálogos `%s`, %d rodadas por peça, cache desligado. %s.',
                $provedor, (string) config('services.'.config('services.ia_provider').'.model'),
                (string) config('comparacao_peca.versao_prompt'), $catalogo->versao(), $rodadas, now()->toDateTimeString()),
            '',
            '> Tem preço individual de peças de catálogos reais: não versionar.',
            '',
            '| peça do lojista | rodada | escolhidas | descartadas | lojas | faixa (p25 / mediana / p75) | tokens entrada / saída |',
            '|---|---|---|---|---|---|---|',
        ];
        $detalhes = [];
        $jaccards = [];
        $resumo = [];

        foreach ($produtos as $produto) {
            $porRodada = [];

            for ($r = 1; $r <= $rodadas; $r++) {
                if ($enviadas >= $teto) {
                    $interrompido = true;
                    $this->warn("Teto de {$teto} requisições atingido: parando.");
                    break 2;
                }

                $resultado = $servico->comparar($produto, usarCache: false);
                $uso = $resultado['interno']['tokens'] ?? null;
                $tokens['entrada'] += $uso['entrada'] ?? 0;
                $tokens['saida'] += $uso['saida'] ?? 0;
                $resposta = $resultado['resposta'];
                $porRodada[$r] = $resultado['interno']['escolhidas'];
                $faixa = $resposta['disponivel']
                    ? sprintf('%.2f / %.2f / %.2f', $resposta['preco']['p25'], $resposta['preco']['mediana'], $resposta['preco']['p75'])
                    : $resposta['motivo'];

                $linhas[] = sprintf('| %s | %d | %d | %d | %s | %s | %s |',
                    $produto->nome, $r, count($porRodada[$r]), $resultado['interno']['descartadas'],
                    $resposta['n_lojas'] ?? '-', $faixa,
                    $uso ? $uso['entrada'].' / '.$uso['saida'] : '-');

                $justificativas = $resultado['interno']['justificativas'] ?? [];
                $detalhes[$produto->id][$r] = [$porRodada[$r], $justificativas, $resposta];
                $this->line(sprintf('  %s, rodada %d: %d escolhidas, %s', $produto->nome, $r, count($porRodada[$r]), $faixa));
            }

            $comuns = array_values(array_intersect(...array_values($porRodada)));
            $uniao = array_values(array_unique(array_merge(...array_values($porRodada))));
            // Recusada: amostra_insuficiente em todas as rodadas. Fica fora
            // da média e do piso do critério de aprovação.
            $recusada = collect($detalhes[$produto->id])->every(fn ($d) => ($d[2]['motivo'] ?? null) === 'amostra_insuficiente');
            $jaccard = $uniao === [] ? null : count($comuns) / count($uniao);

            if (! $recusada && $jaccard !== null) {
                $jaccards[$produto->nome] = $jaccard;
            }

            $resumo[] = sprintf('| %s | %s | %d | %d | %s |',
                $produto->nome,
                $produto->categoria?->subCategoria?->categoriaPai?->nome.' › '.$produto->categoria?->subCategoria?->nome,
                count($comuns), count($uniao),
                ($jaccard === null ? '-' : number_format($jaccard, 2, ',', '')).($recusada ? ' (recusada)' : ''));
        }

        $linhas[] = '';
        $linhas[] = '## Repetição nas rodadas';
        $linhas[] = '';
        $linhas[] = '| peça do lojista | categoria | nas todas as rodadas | escolhidas em alguma | Jaccard |';
        $linhas[] = '|---|---|---|---|---|';
        array_push($linhas, ...$resumo);

        // Critério decidido antes do resultado: média ≥ 0,6 e nenhuma peça
        // (fora as recusadas) abaixo de 0,4.
        $media = $jaccards === [] ? null : array_sum($jaccards) / count($jaccards);
        $abaixo = array_keys(array_filter($jaccards, fn ($j) => $j < 0.4));
        $aprovado = $media !== null && $media >= 0.6 && $abaixo === [] && ! $interrompido;
        $linhas[] = '';
        $linhas[] = sprintf('Média do Jaccard (%d peças, sem as recusadas): **%s**. Abaixo de 0,40: %s. Critério (média ≥ 0,60 e nenhuma abaixo de 0,40): **%s**.',
            count($jaccards), $media === null ? '-' : number_format($media, 2, ',', ''),
            $abaixo === [] ? 'nenhuma' : implode(', ', $abaixo), $aprovado ? 'APROVADO' : 'REPROVADO');
        $this->info(sprintf('Média do Jaccard: %s. Veredito: %s.', $media === null ? '-' : number_format($media, 2, ',', ''), $aprovado ? 'APROVADO' : 'REPROVADO'));

        $linhas[] = '';
        $linhas[] = '## Peças escolhidas';

        foreach ($produtos as $produto) {
            if (! isset($detalhes[$produto->id])) {
                continue;
            }

            $linhas[] = '';
            $linhas[] = '### '.$produto->nome;
            $linhas[] = '';
            $linhas[] = '| peça do catálogo | preço | '.implode(' | ', array_map(fn ($r) => "rodada {$r}", range(1, $rodadas))).' |';
            $linhas[] = '|---|---|'.str_repeat('---|', $rodadas);

            $posicoes = array_values(array_unique(array_merge(...array_map(fn ($d) => $d[0], $detalhes[$produto->id]))));

            foreach ($posicoes as $posicao) {
                $celulas = [];
                for ($r = 1; $r <= $rodadas; $r++) {
                    [$escolhidas, $justificativas] = $detalhes[$produto->id][$r] ?? [[], []];
                    $indice = array_search($posicao, $escolhidas, true);
                    $celulas[] = $indice === false ? '' : ('#'.($indice + 1).' '.str_replace('|', '/', (string) ($justificativas[$indice] ?? '')));
                }

                $linhas[] = sprintf('| %s | %.2f | %s |', $todas[$posicao]['descricao'], $todas[$posicao]['preco'], implode(' | ', $celulas));
            }
        }

        $linhas[] = '';
        $linhas[] = '## Custo';
        $linhas[] = '';
        $linhas[] = sprintf('%d requisições HTTP enviadas ao provedor (teto %d)%s. Tokens: %d de entrada, %d de saída.',
            $enviadas, $teto, $interrompido ? ', execução interrompida no teto' : '', $tokens['entrada'], $tokens['saida']);

        $texto = implode("\n", $linhas)."\n";
        $this->info(sprintf('Requisições: %d. Tokens: %d entrada, %d saída.', $enviadas, $tokens['entrada'], $tokens['saida']));

        if ($saida = $this->option('saida')) {
            file_put_contents($saida, $texto);
            $this->info("Relatório em {$saida}.");
        } else {
            $this->line($texto);
        }

        return self::SUCCESS;
    }

    /**
     * Uma peça por sub-categoria (as que têm candidatas suficientes no
     * catálogo), na ordem do nome, até $quantas; se faltar, completa com
     * outras peças das mesmas sub-categorias.
     *
     * @return Produto[]
     */
    private function escolherProdutos(Loja $loja, int $quantas, ComparacaoPecaService $servico): array
    {
        $produtos = Produto::with('categoria.subCategoria.categoriaPai')
            ->where('loja_id', $loja->id)
            ->orderBy('nome')
            ->get()
            ->filter(function (Produto $produto) use ($servico) {
                $sub = $produto->categoria?->subCategoria;
                $pai = $sub?->categoriaPai;

                if ($pai === null) {
                    return false;
                }

                $candidatas = $servico->candidatas($pai->nome, $sub->nome, $produto->genero);

                return count($candidatas) >= (int) config('comparacao_peca.minimo_pecas')
                    && count(array_unique(array_column($candidatas, 'loja'))) >= (int) config('comparacao_peca.minimo_lojas');
            })
            ->unique(fn (Produto $p) => mb_strtolower($p->nome))
            ->values();

        if ($nomes = $this->option('produtos')) {
            $pedidos = array_map(fn ($n) => mb_strtolower(trim($n)), explode(';', $nomes));
            $achados = $produtos->filter(fn (Produto $p) => in_array(mb_strtolower($p->nome), $pedidos, true));
            $faltam = array_diff($pedidos, $achados->map(fn (Produto $p) => mb_strtolower($p->nome))->all());

            if ($faltam !== []) {
                $this->warn('Sem candidatas suficientes ou não encontrados: '.implode('; ', $faltam));
            }

            return $achados->take($quantas)->values()->all();
        }

        // Alterna as categorias-pai (e, dentro delas, as sub-categorias).
        $grupos = $produtos
            ->sortBy(fn (Produto $p) => $p->categoria->sub_categoria_id.'|'.mb_strtolower($p->nome))
            ->groupBy(fn (Produto $p) => $p->categoria->subCategoria->categoria_pai_id)
            ->map(fn ($grupo) => $grupo->values()->all())
            ->all();
        $escolhidos = [];

        while ($grupos !== [] && count($escolhidos) < $quantas) {
            foreach (array_keys($grupos) as $pai) {
                $escolhidos[] = array_shift($grupos[$pai]);

                if ($grupos[$pai] === []) {
                    unset($grupos[$pai]);
                }

                if (count($escolhidos) >= $quantas) {
                    break;
                }
            }
        }

        return $escolhidos;
    }
}
