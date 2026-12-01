<?php

namespace App\Support\CatalogoMapeado;

use App\Models\Categoria;
use App\Models\CategoriaPai;
use App\Models\Loja;
use App\Models\SubCategoria;
use App\Services\Camada3MercadoService;
use App\Services\OnboardingService;
use App\Services\TaxonomiaService;
use Database\Seeders\CatalogoMapeadoSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Retrato do mundo demo, tirado só com SELECT.
 *
 * O mesmo retrato é tirado na produção (catalogo:verificar-producao) e no
 * banco descartável da simulação (catalogo:simular-camada3). Por isso ele não
 * traz nada que dependa da data em que o seeder rodou nem de id gerado: só
 * contagens, somas e a camada 3 vista da Loja Demo Apresentação (DemoSeeder) e
 * da Loja Demo Catálogo (CatalogoMapeadoSeeder). Nunca traz
 * nome, e-mail ou valor de uma loja real: delas só sai a contagem.
 */
final class RetratoDoMundoDemo
{
    /** Domínio do DemoSeeder. O "@" antes deixa de fora catalogo.maremu.demo. */
    public const DOMINIO_DEMO = 'maremu.demo';

    /** Mesma janela do Camada3MercadoService. */
    public const JANELA_CAMADA3_DIAS = 90;

    /**
     * Tabelas e colunas que o CatalogoMapeadoSeeder lê ou grava, incluindo o
     * job AgregarMetricasCategoria, a sincronização da taxonomia e a remoção
     * (LojasDoCatalogo). CatalogoMapeadoVerificacaoTest confere que toda
     * coluna gravada pelo seeder está aqui.
     *
     * @var array<string, string[]>
     */
    public const COLUNAS_USADAS = [
        'users' => ['id', 'name', 'email', 'email_verified_at', 'password', 'created_at', 'updated_at'],
        'lojas' => [
            'id', 'user_id', 'nome', 'is_demo', 'origem_dados', 'entra_na_amostra', 'posicionamento', 'regime_tributario', 'aliquota_efetiva',
            'aliquota_origem', 'faturamento_medio_mensal', 'custo_fixo_mensal', 'custo_fixo_origem',
            'volume_vendas_esperado', 'margem_lucro_desejada', 'created_at', 'updated_at',
        ],
        'canais_venda_loja' => [
            'id', 'loja_id', 'canal', 'taxa_percentual', 'taxa_origem', 'ativo', 'created_at', 'updated_at',
        ],
        'categorias_pai' => ['id', 'nome', 'slug', 'google_taxonomy_id', 'ordem', 'created_at', 'updated_at'],
        'sub_categorias' => [
            'id', 'categoria_pai_id', 'nome', 'slug', 'google_taxonomy_id', 'comparavel', 'complementar',
            'ordem', 'created_at', 'updated_at',
        ],
        'categorias' => ['id', 'loja_id', 'nome', 'sub_categoria_id', 'created_at', 'updated_at'],
        'produtos' => [
            'id', 'loja_id', 'categoria_id', 'nome', 'genero', 'sku', 'custo_aquisicao', 'frete_entrada_unitario',
            'preco_piso', 'preco_venda_atual', 'preco_origem', 'status', 'data_cadastro', 'created_at', 'updated_at',
        ],
        'variantes_produto' => [
            'id', 'produto_id', 'tamanho', 'quantidade_estoque', 'estoque_minimo_alerta', 'created_at', 'updated_at',
        ],
        'pedidos' => [
            'id', 'loja_id', 'canal_venda', 'valor_total', 'forma_pagamento', 'data_venda', 'created_at', 'updated_at',
        ],
        'itens_pedido' => [
            'id', 'pedido_id', 'produto_id', 'variante_id', 'quantidade', 'preco_unitario_vendido',
            'custo_unitario_no_momento', 'desconto_aplicado', 'created_at', 'updated_at',
        ],
        'metricas_categoria_loja' => [
            'id', 'loja_id', 'categoria_id', 'periodo_referencia', 'periodo_inicio', 'janela_dias', 'fechada',
            'giro_medio_dias', 'margem_realizada_media', 'margem_planejada_media', 'qtd_vendas_periodo',
            'volume_minimo_atingido', 'preco_mediano', 'margem_mediana', 'n_produtos', 'estoque_total',
            'unidades_vendidas_janela', 'vendas_por_dia', 'desatualizada', 'data_calculo', 'created_at', 'updated_at',
        ],
        // Só lidas ou apagadas, pela remoção das lojas do catálogo mapeado.
        'entradas' => ['loja_id', 'produto_id'],
        'logs_sugestao_ia' => ['produto_id'],
        'logs_onboarding_ia' => ['loja_id', 'user_id'],
        'personal_access_tokens' => ['tokenable_type', 'tokenable_id'],
    ];

    public function __construct(
        private readonly Camada3MercadoService $mercado,
        private readonly OnboardingService $onboarding,
        private readonly TaxonomiaService $taxonomia,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function tirar(): array
    {
        return [
            'lojas' => $this->lojasPorDominio(),
            'origens' => $this->lojasPorOrigem(),
            'mundo_demo' => $this->impressaoDigital(self::DOMINIO_DEMO),
            'catalogo' => $this->impressaoDigital(CatalogoMapeadoSeeder::DOMINIO),
            'reais' => $this->impressaoDigital(null),
            'consulente' => $this->consulente(),
            'camada3' => $this->camada3(),
            'consulente_catalogo' => $this->resumoDaConsulente(CatalogoMapeadoSeeder::lojaConsulente()),
            'camada3_catalogo' => $this->camada3(CatalogoMapeadoSeeder::lojaConsulente()),
            'metricas' => $this->metricas(),
            'taxonomia' => $this->taxonomiaPendente(),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // CONTAGENS
    // ─────────────────────────────────────────────────────────────────────

    /** @return array<string, int> */
    public function lojasPorDominio(): array
    {
        $demo = fn () => DB::table('lojas')->join('users', 'users.id', '=', 'lojas.user_id')->where('lojas.is_demo', true);

        $maremu = $demo()->where('users.email', 'like', '%@'.self::DOMINIO_DEMO)->count();
        $catalogo = $demo()->where('users.email', 'like', '%@'.CatalogoMapeadoSeeder::DOMINIO)->count();

        return [
            'demo_maremu_demo' => $maremu,
            'demo_catalogo_maremu_demo' => $catalogo,
            'demo_outros_dominios' => DB::table('lojas')->where('is_demo', true)->count() - $maremu - $catalogo,
            'reais' => DB::table('lojas')->where('is_demo', false)->count(),
            'usuarios_catalogo_maremu_demo' => DB::table('users')
                ->where('email', 'like', '%@'.CatalogoMapeadoSeeder::DOMINIO)->count(),
            // Usuário do domínio reservado dono de loja real: não deveria existir,
            // e a remoção não o apaga (apagaria a loja real em cascata).
            'lojas_reais_com_usuario_do_catalogo' => DB::table('lojas')
                ->join('users', 'users.id', '=', 'lojas.user_id')
                ->where('lojas.is_demo', false)
                ->where('users.email', 'like', '%@'.CatalogoMapeadoSeeder::DOMINIO)
                ->count(),
        ];
    }

    /**
     * Lojas por `origem_dados` e as incoerências que a camada 3 não pode ter:
     * origem que não bate com `is_demo` ou com o domínio do seeder. Num banco
     * ainda sem a coluna (migração pendente) devolve null.
     *
     * @return array<string, mixed>|null
     */
    public function lojasPorOrigem(): ?array
    {
        if (! Schema::hasColumn('lojas', 'origem_dados') || ! Schema::hasColumn('lojas', 'entra_na_amostra')) {
            return null;
        }

        $porOrigem = array_fill_keys(Loja::ORIGENS, 0);
        foreach (DB::table('lojas')->groupBy('origem_dados')->selectRaw('origem_dados, COUNT(*) as n')->get() as $linha) {
            $porOrigem[$linha->origem_dados] = (int) $linha->n;
        }

        $doDominio = fn (string $dominio) => DB::table('lojas')
            ->join('users', 'users.id', '=', 'lojas.user_id')
            ->where('users.email', 'like', '%@'.$dominio);

        return [
            'por_origem' => $porOrigem,
            'fora_da_amostra' => DB::table('lojas')->where('entra_na_amostra', false)->count(),
            'incoerencias' => [
                // is_demo tem de ser verdadeiro nas duas origens demo e falso na real.
                'is_demo_diferente_da_origem' => DB::table('lojas')
                    ->where(fn ($q) => $q
                        ->where(fn ($q) => $q->where('origem_dados', Loja::ORIGEM_REAL)->where('is_demo', true))
                        ->orWhere(fn ($q) => $q->where('origem_dados', '!=', Loja::ORIGEM_REAL)->where('is_demo', false)))
                    ->count(),
                'dominio_demo_com_outra_origem' => $doDominio(self::DOMINIO_DEMO)
                    ->where('lojas.origem_dados', '!=', Loja::ORIGEM_DEMO_SINTETICO)->count(),
                'dominio_catalogo_com_outra_origem' => $doDominio(CatalogoMapeadoSeeder::DOMINIO)
                    ->where('lojas.origem_dados', '!=', Loja::ORIGEM_CATALOGO_MAPEADO)->count(),
                'catalogo_mapeado_fora_do_dominio' => DB::table('lojas')
                    ->join('users', 'users.id', '=', 'lojas.user_id')
                    ->where('lojas.origem_dados', Loja::ORIGEM_CATALOGO_MAPEADO)
                    ->where('users.email', 'not like', '%@'.CatalogoMapeadoSeeder::DOMINIO)
                    ->count(),
                // Loja real fora da amostra: só por engano (a coluna é para demonstração).
                'real_fora_da_amostra' => DB::table('lojas')
                    ->where('origem_dados', Loja::ORIGEM_REAL)->where('entra_na_amostra', false)->count(),
            ],
        ];
    }

    /**
     * Contagens e somas das lojas demo de um domínio. Tudo o que o seeder
     * gera com semente fixa e não depende da data: serve para reconhecer, na
     * produção, o mesmo mundo demo que a simulação local montou.
     *
     * @return array<string, mixed>
     */
    public function impressaoDigital(?string $dominio): array
    {
        // Sem domínio: as lojas reais, só em agregado (nenhum dado de uma loja só).
        $lojas = fn () => $dominio === null
            ? DB::table('lojas')->where('is_demo', false)->select('id')
            : DB::table('lojas')
                ->join('users', 'users.id', '=', 'lojas.user_id')
                ->where('lojas.is_demo', true)
                ->where('users.email', 'like', '%@'.$dominio)
                ->select('lojas.id');
        $produtos = fn () => DB::table('produtos')->whereIn('loja_id', $lojas());
        $pedidos = fn () => DB::table('pedidos')->whereIn('loja_id', $lojas());

        $porPerfil = [];
        foreach (DB::table('lojas')->whereIn('id', $lojas())->get(['posicionamento', 'faturamento_medio_mensal']) as $loja) {
            $chave = $loja->posicionamento.'|'.$this->onboarding->faixaDoFaturamento((float) $loja->faturamento_medio_mensal);
            $porPerfil[$chave] = ($porPerfil[$chave] ?? 0) + 1;
        }
        ksort($porPerfil);

        return [
            'lojas' => DB::table('lojas')->whereIn('id', $lojas())->count(),
            'lojas_por_posicionamento_e_faixa' => $porPerfil,
            'categorias' => DB::table('categorias')->whereIn('loja_id', $lojas())->count(),
            'produtos' => $produtos()->count(),
            'soma_precos' => round((float) $produtos()->sum('preco_venda_atual'), 2),
            'soma_custos' => round((float) $produtos()->sum('custo_aquisicao'), 2),
            'estoque_total' => (int) DB::table('variantes_produto')
                ->whereIn('produto_id', $produtos()->select('id'))->sum('quantidade_estoque'),
            'pedidos' => $pedidos()->count(),
            'unidades_vendidas' => (int) DB::table('itens_pedido')
                ->whereIn('pedido_id', $pedidos()->select('id'))->sum('quantidade'),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // CAMADA 3 DA LOJA DEMO APRESENTAÇÃO
    // ─────────────────────────────────────────────────────────────────────

    public function lojaConsulente(): ?Loja
    {
        return Loja::where('is_demo', true)
            ->whereRelation('user', 'email', DemoSeeder::EMAIL_CONSULENTE)
            ->first();
    }

    /** @return array<string, mixed>|null */
    private function consulente(): ?array
    {
        return $this->resumoDaConsulente($this->lojaConsulente());
    }

    /** @return array<string, mixed>|null */
    private function resumoDaConsulente(?Loja $loja): ?array
    {
        if ($loja === null) {
            return null;
        }

        return [
            'posicionamento' => $loja->posicionamento,
            'origem_dados' => $loja->origem_dados,
            'entra_na_amostra' => (bool) $loja->entra_na_amostra,
            'faixa_faturamento' => $this->onboarding->faixaDoFaturamento((float) $loja->faturamento_medio_mensal),
            'categorias' => $loja->categorias()->count(),
            'produtos' => $loja->produtos()->count(),
        ];
    }

    /**
     * Sub-categorias que interessam: as que a Loja Demo Apresentação vende e
     * as que o catálogo mapeado vende. Chave "Pai|Sub", em ordem alfabética.
     *
     * @return array<string, true>
     */
    public function subCategoriasDeInteresse(?Loja $consulente): array
    {
        $chaves = [];

        if ($consulente !== null) {
            foreach ($consulente->categorias()->with('subCategoria.categoriaPai')->get() as $categoria) {
                if ($categoria->subCategoria !== null) {
                    $chaves[$categoria->subCategoria->categoriaPai->nome.'|'.$categoria->subCategoria->nome] = true;
                }
            }
        }

        foreach (CatalogoMapeadoSeeder::lerCatalogos() as $catalogo) {
            foreach ($catalogo['pecas'] as $peca) {
                $chaves[$peca['categoria_pai'].'|'.$peca['sub_categoria']] = true;
            }
        }

        ksort($chaves);

        return $chaves;
    }

    /**
     * Faixa de mercado que uma consulente vê hoje, por sub-categoria; sem
     * argumento, a Loja Demo Apresentação. Para a sub-categoria que ela não
     * vende, a consulta usa uma categoria não gravada (como o resumo do
     * CatalogoMapeadoSeeder): é a faixa que ela veria.
     *
     * @return array<string, array<string, mixed>>
     */
    public function camada3(?Loja $consulente = null): array
    {
        $consulente = func_num_args() === 0 ? $this->lojaConsulente() : $consulente;

        if ($consulente === null) {
            return [];
        }

        $subs = SubCategoria::with('categoriaPai')->get()
            ->keyBy(fn (SubCategoria $sub) => $sub->categoriaPai->nome.'|'.$sub->nome);
        $categorias = $consulente->categorias()->whereNotNull('sub_categoria_id')->get()->groupBy('sub_categoria_id');

        $linhas = [];
        foreach (array_keys($this->subCategoriasDeInteresse($consulente)) as $chave) {
            $sub = $subs->get($chave);

            if ($sub === null) {
                $linhas[$chave] = ['vende' => false, 'disponivel' => false, 'motivo' => 'sub_categoria_ausente_no_banco'];

                continue;
            }

            $categoria = $categorias->get($sub->id)?->first()
                ?? new Categoria(['loja_id' => $consulente->id, 'nome' => $sub->nome, 'sub_categoria_id' => $sub->id]);

            $faixa = $this->mercado->faixaDeMercado($consulente, $categoria);

            $linhas[$chave] = $faixa['disponivel']
                ? [
                    'vende' => $categoria->exists,
                    'disponivel' => true,
                    'n_lojas' => $faixa['n_lojas'],
                    'origem_amostra' => $faixa['origem_amostra'],
                    'filtros' => $faixa['filtros_aplicados'],
                    'preco' => $faixa['preco'],
                    'margem' => $faixa['margem'],
                ]
                : ['vende' => $categoria->exists, 'disponivel' => false, 'motivo' => $faixa['motivo']];
        }

        return $linhas;
    }

    // ─────────────────────────────────────────────────────────────────────
    // MÉTRICAS E TAXONOMIA
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Frescor de metricas_categoria_loja: a camada 3 só usa registro dos
     * últimos 90 dias. Datas, não valores: nada de loja real sai daqui.
     *
     * @return array<string, mixed>
     */
    public function metricas(): array
    {
        $limite = now()->subDays(self::JANELA_CAMADA3_DIAS)->toDateString();

        $porDominio = function (string $dominio) use ($limite): array {
            // Último registro de cada loja + categoria do domínio.
            $ultimos = DB::table('metricas_categoria_loja as m')
                ->join('lojas as l', 'l.id', '=', 'm.loja_id')
                ->join('users as u', 'u.id', '=', 'l.user_id')
                ->where('l.is_demo', true)
                ->where('u.email', 'like', '%@'.$dominio)
                ->groupBy('m.loja_id', 'm.categoria_id')
                ->selectRaw('MAX(m.periodo_referencia) as ultimo')
                ->pluck('ultimo')
                ->map(fn ($data) => substr((string) $data, 0, 10));

            return [
                'categorias_com_metrica' => $ultimos->count(),
                'mais_antiga' => $ultimos->min(),
                'mais_recente' => $ultimos->max(),
                'fora_da_janela_da_camada3' => $ultimos->filter(fn ($data) => $data < $limite)->count(),
            ];
        };

        $ultima = DB::table('metricas_categoria_loja')->max('periodo_referencia');

        return [
            'ultima_agregacao_qualquer_loja' => $ultima === null ? null : substr((string) $ultima, 0, 10),
            'janela_camada3_desde' => $limite,
            'demo_maremu_demo' => $porDominio(self::DOMINIO_DEMO),
            'demo_catalogo_maremu_demo' => $porDominio(CatalogoMapeadoSeeder::DOMINIO),
        ];
    }

    /**
     * O que a sincronização da taxonomia (que o seeder roda antes de cadastrar)
     * criaria ou alteraria neste banco. Ela nunca apaga.
     *
     * @return array{criar: string[], alterar: string[]}
     */
    public function taxonomiaPendente(): array
    {
        $criar = [];
        $alterar = [];

        foreach (array_values($this->taxonomia->lerArquivo()) as $ordemPai => $pai) {
            $registroPai = CategoriaPai::where('slug', Str::slug($pai['nome']))->first();

            if ($registroPai === null) {
                $criar[] = $pai['nome'];
            } elseif ($registroPai->nome !== $pai['nome']
                || (int) $registroPai->ordem !== $ordemPai
                || $this->inteiroOuNulo($registroPai->google_taxonomy_id) !== $this->inteiroOuNulo($pai['google_taxonomy_id'] ?? null)) {
                $alterar[] = $pai['nome'];
            }

            foreach (array_values($pai['sub_categorias']) as $ordemSub => $sub) {
                $registro = $registroPai === null ? null : SubCategoria::where('categoria_pai_id', $registroPai->id)
                    ->where('slug', Str::slug($sub['nome']))->first();
                $rotulo = $pai['nome'].' › '.$sub['nome'];

                if ($registro === null) {
                    $criar[] = $rotulo;
                } elseif ($registro->nome !== $sub['nome']
                    || (int) $registro->ordem !== $ordemSub
                    || (bool) $registro->comparavel !== (bool) ($sub['comparavel'] ?? true)
                    || (bool) $registro->complementar !== (bool) ($sub['complementar'] ?? false)
                    || $this->inteiroOuNulo($registro->google_taxonomy_id) !== $this->inteiroOuNulo($sub['google_taxonomy_id'] ?? null)) {
                    $alterar[] = $rotulo;
                }
            }
        }

        return ['criar' => $criar, 'alterar' => $alterar];
    }

    private function inteiroOuNulo(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }

    // ─────────────────────────────────────────────────────────────────────
    // ESQUEMA
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Migrações do código que o banco ainda não rodou.
     *
     * @return string[]
     */
    public function migracoesPendentes(): array
    {
        $arquivos = array_map(fn (string $f) => basename($f, '.php'), glob(database_path('migrations/*.php')) ?: []);
        sort($arquivos);

        if (! Schema::hasTable('migrations')) {
            return $arquivos;
        }

        $rodadas = DB::table('migrations')->pluck('migration')->all();

        return array_values(array_diff($arquivos, $rodadas));
    }

    /**
     * Tabelas e colunas que o seeder usa e o banco não tem.
     *
     * @return array<string, string[]> tabela => colunas faltando (['*'] = tabela inteira)
     */
    public function colunasFaltando(): array
    {
        $faltando = [];

        foreach (self::COLUNAS_USADAS as $tabela => $colunas) {
            if (! Schema::hasTable($tabela)) {
                $faltando[$tabela] = ['*'];

                continue;
            }

            $existentes = array_map('strtolower', Schema::getColumnListing($tabela));
            $ausentes = array_values(array_diff($colunas, $existentes));

            if ($ausentes !== []) {
                $faltando[$tabela] = $ausentes;
            }
        }

        return $faltando;
    }

    /**
     * Linhas de cada tabela do banco. Serve para conferir um backup restaurado
     * contra o banco de onde ele saiu.
     *
     * @return array<string, int>
     */
    public function linhasPorTabela(): array
    {
        $tabelas = array_map(
            fn (array $t) => $t['name'],
            array_filter(Schema::getTables(), fn (array $t) => in_array($t['schema'] ?? null, [null, 'main', 'public', DB::connection()->getDatabaseName()], true))
        );
        sort($tabelas);

        $linhas = [];
        foreach ($tabelas as $tabela) {
            $linhas[$tabela] = DB::table($tabela)->count();
        }

        return $linhas;
    }
}
