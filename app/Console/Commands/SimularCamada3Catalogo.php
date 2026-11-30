<?php

namespace App\Console\Commands;

use App\Support\CatalogoMapeado\ReferenciaDaSimulacao;
use App\Support\CatalogoMapeado\RetratoDoMundoDemo;
use Database\Seeders\CatalogoMapeadoSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Simula, num banco SQLite descartável, o efeito do CatalogoMapeadoSeeder na
 * camada 3 da Loja Demo Apresentação (com as origens separadas, nenhum) e a
 * camada 3 que a Loja Demo Catálogo passa a ver.
 *
 * Reproduz o mundo demo da produção com o DemoSeeder (determinístico: semente
 * fixa), tira o retrato, roda o CatalogoMapeadoSeeder e tira o retrato de
 * novo. Grava os dois lados em JSON: é a referência que
 * `catalogo:verificar-producao` compara com a produção.
 *
 * Nunca usa a conexão configurada no .env: cria um arquivo temporário próprio
 * e o apaga no fim.
 */
class SimularCamada3Catalogo extends Command
{
    protected $signature = 'catalogo:simular-camada3
        {--saida= : Onde gravar a referência (padrão: database/data/catalogos_mapeados/simulacao-camada3.json)}';

    protected $description = 'Simula num banco descartável a camada 3 da Loja Demo Apresentação antes e depois do catálogo mapeado';

    private const CONEXAO = 'simulacao_catalogo';

    public function handle(): int
    {
        if ($this->laravel->environment('production')) {
            $this->error('A simulação não roda com APP_ENV=production. Rode sem --env=production: ela não usa o banco do .env.');

            return self::FAILURE;
        }

        $resultado = self::simular();

        $saida = $this->option('saida') ?: database_path(ReferenciaDaSimulacao::ARQUIVO);
        file_put_contents($saida, json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)."\n");

        $this->info('Camada 3 da Loja Demo Apresentação, simulada (DemoSeeder + CatalogoMapeadoSeeder):');
        $this->table(
            ['sub-categoria', 'ela vende', 'lojas antes', 'p25 / mediana / p75 antes', 'lojas depois', 'p25 / mediana / p75 depois', 'muda'],
            self::tabelaAntesDepois($resultado['antes']['camada3'], $resultado['depois']['camada3']),
        );
        $this->info('Camada 3 da Loja Demo Catálogo, depois do CatalogoMapeadoSeeder (só as sub-categorias que ela vende):');
        $this->table(
            ['sub-categoria', 'ela vende', 'amostra', 'preço p25 / mediana / p75', 'filtros'],
            VerificarProducaoCatalogo::linhasDaCamada3(array_filter($resultado['depois']['camada3_catalogo'], fn (array $l) => $l['vende'])),
        );
        $this->line("Referência gravada em {$saida}");

        return self::SUCCESS;
    }

    /**
     * Roda a simulação e devolve a referência. Restaura a conexão padrão e
     * apaga o banco temporário mesmo se algo falhar.
     *
     * @return array<string, mixed>
     */
    public static function simular(): array
    {
        $arquivo = tempnam(sys_get_temp_dir(), 'simulacao-catalogo-');
        $padrao = DB::getDefaultConnection();

        config(['database.connections.'.self::CONEXAO => [
            'driver' => 'sqlite',
            'database' => $arquivo,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        try {
            DB::setDefaultConnection(self::CONEXAO);

            Artisan::call('migrate', ['--database' => self::CONEXAO, '--force' => true]);

            app(DemoSeeder::class)->__invoke();
            $antes = app(RetratoDoMundoDemo::class)->tirar();

            app(CatalogoMapeadoSeeder::class)->__invoke();
            $depois = app(RetratoDoMundoDemo::class)->tirar();
        } finally {
            DB::setDefaultConnection($padrao);
            DB::purge(self::CONEXAO);
            @unlink($arquivo);
        }

        // Datas de métrica dependem do dia da simulação: ficam fora da referência.
        unset($antes['metricas'], $depois['metricas']);

        return [
            'gerada_em' => now()->toDateString(),
            'codigo' => ReferenciaDaSimulacao::hashDoCodigo(),
            'arquivos_de_origem' => ReferenciaDaSimulacao::arquivosDeOrigem(),
            'antes' => $antes,
            'depois' => $depois,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $antes
     * @param  array<string, array<string, mixed>>  $depois
     * @return array<int, array<int, string>>
     */
    public static function tabelaAntesDepois(array $antes, array $depois): array
    {
        $chaves = array_unique(array_merge(array_keys($antes), array_keys($depois)));
        sort($chaves);

        $amostra = fn (?array $l) => $l === null ? '-' : ($l['disponivel'] ? (string) $l['n_lojas'] : 'indisp.');
        $faixa = fn (?array $l) => $l === null ? '-' : ($l['disponivel']
            ? VerificarProducaoCatalogo::faixa($l['preco']).(in_array('faixa_faturamento', $l['filtros'], true) ? ' (estreitada pela faixa)' : '')
            : $l['motivo']);

        $linhas = [];
        foreach ($chaves as $chave) {
            $a = $antes[$chave] ?? null;
            $d = $depois[$chave] ?? null;
            $linhas[] = [
                str_replace('|', ' › ', $chave),
                ($a['vende'] ?? $d['vende'] ?? false) ? 'sim' : 'não',
                $amostra($a), $faixa($a),
                $amostra($d), $faixa($d),
                [$amostra($a), $faixa($a)] === [$amostra($d), $faixa($d)] ? '' : 'MUDA',
            ];
        }

        return $linhas;
    }
}
