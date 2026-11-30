<?php

namespace Database\Seeders;

use App\Jobs\AgregarMetricasCategoria;
use App\Models\Categoria;
use App\Models\Loja;
use App\Models\SubCategoria;
use App\Models\User;
use App\Services\Camada3MercadoService;
use App\Services\OnboardingService;
use App\Services\PricingEngine;
use App\Services\TaxonomiaService;
use App\Support\CatalogoMapeado\LojasDoCatalogo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * CatalogoMapeadoSeeder
 *
 * Cadastra as lojas fictícias montadas a partir de catálogos públicos de lojas
 * pequenas reais (database/data/catalogos_mapeados/loja-NN.json). Cada loja
 * fictícia tem o catálogo de uma loja real: descrição limpa, sub-categoria e
 * preço praticado. O preço é o único dado real; o resto é estimado ou sintético:
 *
 *   - faturamento, custo fixo, volume e margem desejada: OnboardingService, a
 *     partir do posicionamento e da faixa de faturamento do JSON. A faixa vem
 *     em `faixa_faturamento`, com `faixa_faturamento_origem: "premissa"`: não
 *     foi coletada nem derivada do preço médio (as tabelas do onboarding
 *     aplicadas ao preço médio punham lojas pequenas acima de R$ 80 mil por
 *     mês). Hoje é `de_10k_a_30k` em todas. Sem o campo, ou com faixa fora das
 *     do onboarding, o seeder para antes de apagar qualquer coisa;
 *   - posicionamento: o do JSON. Loja que a regra deixou indeterminada vem
 *     como "medio" com `posicionamento_estimado: false`, porque a loja exige um;
 *   - regime `simples_nacional` e canal `loja_fisica`: o catálogo não diz o
 *     regime, e a loja virtual própria não é um canal do onboarding;
 *   - custo de cada peça: preço × (1 − margem bruta do DemoSeeder para o mesmo
 *     posicionamento) — premissa sem fonte, a mesma de premissas.php;
 *   - estoque de 1 a 10 unidades por peça e vendas de 90 dias: sorteados com
 *     semente fixa, nas faixas de premissas.php, como no DemoSeeder.
 *
 * Rodar:  php artisan db:seed --class=CatalogoMapeadoSeeder
 *
 * ─── SEGURANÇA ────────────────────────────────────────────────────────────
 * As lojas ficam com `origem_dados = catalogo_mapeado` (e `is_demo = true`) e
 * usuário no domínio DOMINIO. O seeder só apaga e recria lojas demo desse
 * domínio: loja real e loja de outro seeder nunca são tocadas. Em `production` ele se recusa a rodar sem
 * `DEMO_SEED_ALLOW=true`, e a senha tem de vir de `DEMO_PASSWORD`.
 *
 * Como o DemoSeeder, a única coisa que faz fora das próprias lojas é rodar o job
 * AgregarMetricasCategoria, que só grava métricas derivadas.
 *
 * ─── LOJA DEMO CATÁLOGO ───────────────────────────────────────────────────
 * Além das lojas dos JSON, o seeder cria a consulente da apresentação, "Loja
 * Demo Catálogo" (EMAIL_CONSULENTE): `catalogo_mapeado`, premium, faixa
 * de_10k_a_30k, com canais ativos e alguns produtos com estoque nas cinco
 * sub-categorias em que o patamar premium do catálogo tem de 7 a 9 lojas
 * (PRODUTOS_CONSULENTE). Ela vê a camada 3 das lojas do catálogo, mas tem
 * `entra_na_amostra = false`: os dados dela são de demonstração e não entram
 * na faixa de ninguém. Os produtos têm preço piso, para passar pela sugestão
 * de preço, e não têm venda. É criada depois das lojas dos JSON, sem usar o
 * sorteio: o estoque e as vendas delas não mudam por causa dela.
 *
 * O DemoSeeder também só apaga as lojas do próprio domínio (`@maremu.demo`):
 * os dois podem rodar em qualquer ordem sem desfazer o cadastro um do outro
 * (DemoSeederTest cobre os dois sentidos). Na camada 3 eles também não se
 * misturam: ela compara cada loja só com lojas da mesma `origem_dados`, e as
 * do DemoSeeder são `demo_sintetico`.
 */
class CatalogoMapeadoSeeder extends Seeder
{
    /** Domínio reservado às lojas do catálogo mapeado. É o que as identifica. */
    public const DOMINIO = 'catalogo.maremu.demo';

    /** Pasta dos JSON, relativa a database/. */
    public const PASTA = 'data/catalogos_mapeados';

    /** Semente própria: rodar duas vezes dá o mesmo estoque e as mesmas vendas. */
    private const SEMENTE = 20261113;

    /** Só fora de produção: lá a senha tem de vir de DEMO_PASSWORD. */
    private const SENHA_DESENVOLVIMENTO = 'demo12345';

    /** Padrões do onboarding para o que o catálogo não informa. */
    private const REGIME = 'simples_nacional';

    private const CANAIS = ['loja_fisica'];

    /**
     * Origens aceitas para `faixa_faturamento` no JSON. Só "premissa": nenhuma
     * faixa foi coletada das lojas reais (ver o cabeçalho).
     */
    public const ORIGENS_DA_FAIXA = ['premissa'];

    /** Consulente da apresentação: vê a camada 3 do catálogo e não entra em amostra nenhuma. */
    public const EMAIL_CONSULENTE = 'apresentacao@'.self::DOMINIO;

    public const NOME_CONSULENTE = 'Loja Demo Catálogo';

    private const POSICIONAMENTO_CONSULENTE = 'premium';

    private const FAIXA_CONSULENTE = 'de_10k_a_30k';

    private const CANAIS_CONSULENTE = ['loja_fisica', 'instagram_whatsapp'];

    /** Estoque fixo por tamanho de cada produto da consulente (P, M, G). */
    private const ESTOQUE_CONSULENTE = ['P' => 3, 'M' => 5, 'G' => 2];

    /**
     * Produtos da consulente, por sub-categoria ("Pai|Sub"): [nome, preço de
     * venda atual]. O custo segue a regra das lojas do catálogo: preço × (1 −
     * margem bruta premium). Preços de demonstração, não coletados. Em cada
     * sub-categoria há um abaixo do p25, um entre o p25 e o p75 e um acima do
     * p75 da faixa que ela vê, para a apresentação mostrar as três situações
     * (CatalogoMapeadoSeederTest confere).
     *
     * @var array<string, array<int, array{0: string, 1: float}>>
     */
    public const PRODUTOS_CONSULENTE = [
        'Camisetas e tops|Geral' => [
            ['Camiseta de algodão pima', 139.90],
            ['Blusa de viscose com botões', 259.90],
            ['Regata de linho', 419.90],
        ],
        'Calças|Geral' => [
            ['Calça jeans reta', 289.90],
            ['Calça de alfaiataria', 459.90],
            ['Calça pantalona de linho', 629.90],
        ],
        'Vestidos|Geral' => [
            ['Vestido curto de malha', 259.90],
            ['Vestido midi de viscose', 449.90],
            ['Vestido chemise de linho', 759.90],
        ],
        'Shorts|Geral' => [
            ['Short jeans de cintura alta', 149.90],
            ['Short de linho com cordão', 259.90],
            ['Short de alfaiataria com pregas', 459.90],
        ],
        'Casacos|Casacos e jaquetas' => [
            ['Casaco de tricô', 389.90],
            ['Jaqueta de sarja', 489.90],
            ['Blazer de alfaiataria', 699.90],
        ],
    ];

    /** Estoque por peça: uma variante de tamanho único. */
    private const ESTOQUE_POR_PECA = [1, 10];

    private const TAMANHO_UNICO = 'U';

    /** @var array<string, mixed> */
    private array $premissas;

    private Randomizer $sorteio;

    /** @var array<string, SubCategoria> indexado por "pai|sub" */
    private array $subCategorias = [];

    private array $filaProdutos = [];

    private array $filaVariantes = [];

    private array $filaPedidos = [];

    private array $filaItens = [];

    private int $itensVendidos = 0;

    /** @var array<int, array<string, mixed>> estimativas por loja, para o resumo */
    private array $estimativas = [];

    /** Pasta dos JSON; null = database/PASTA. */
    private ?string $pasta = null;

    public function run(): void
    {
        $senha = $this->ambienteSeguro();

        $this->premissas = require database_path('data/demo/premissas.php');
        $this->sorteio = new Randomizer(new Mt19937(self::SEMENTE));
        $this->itensVendidos = 0;
        $this->estimativas = [];

        $catalogos = self::lerCatalogos($this->pasta);

        $this->limpar();

        app(TaxonomiaService::class)->sincronizar(app(TaxonomiaService::class)->lerArquivo());
        $this->subCategorias = SubCategoria::with('categoriaPai')->get()
            ->keyBy(fn (SubCategoria $sub) => $sub->categoriaPai->nome.'|'.$sub->nome)
            ->all();

        foreach ($catalogos as $catalogo) {
            $this->criarLoja($catalogo, $senha);
        }
        $this->criarConsulente($senha);
        $this->descarregarFilas();

        AgregarMetricasCategoria::dispatchSync();

        $this->resumir($catalogos);
    }

    /** Lê os JSON de outra pasta (testes). Sem isso, database/PASTA. */
    public function usandoPasta(string $pasta): static
    {
        $this->pasta = $pasta;

        return $this;
    }

    /**
     * Os JSON do catálogo mapeado, em ordem de arquivo. Valida os campos de que
     * o seeder precisa; um JSON inválido para tudo antes de qualquer gravação.
     *
     * @param  string|null  $pasta  pasta absoluta; sem ela, database/PASTA
     * @return array<int, array<string, mixed>>
     */
    public static function lerCatalogos(?string $pasta = null): array
    {
        $pasta ??= database_path(self::PASTA);
        $arquivos = glob($pasta.'/loja-*.json') ?: [];
        sort($arquivos);

        if ($arquivos === []) {
            throw new RuntimeException('Nenhum catálogo em '.$pasta.'.');
        }

        $faixas = app(OnboardingService::class)->faixasDeFaturamento();

        return array_map(function (string $arquivo) use ($faixas): array {
            $dados = json_decode((string) file_get_contents($arquivo), true, flags: JSON_THROW_ON_ERROR);
            $nome = basename($arquivo);

            foreach (['loja', 'nome_ficticio', 'posicionamento', 'faixa_faturamento', 'faixa_faturamento_origem', 'pecas'] as $campo) {
                if (! isset($dados[$campo])) {
                    throw new RuntimeException($nome." sem o campo \"{$campo}\".");
                }
            }

            // Sem padrão silencioso: a faixa é premissa declarada loja a loja.
            if (! in_array($dados['faixa_faturamento'], $faixas, true)) {
                throw new RuntimeException(sprintf(
                    '%s: faixa_faturamento "%s" não é uma faixa do onboarding (%s).',
                    $nome, (string) $dados['faixa_faturamento'], implode(', ', $faixas)
                ));
            }

            if (! in_array($dados['faixa_faturamento_origem'], self::ORIGENS_DA_FAIXA, true)) {
                throw new RuntimeException(sprintf(
                    '%s: faixa_faturamento_origem "%s" não é aceita (%s).',
                    $nome, (string) $dados['faixa_faturamento_origem'], implode(', ', self::ORIGENS_DA_FAIXA)
                ));
            }

            return $dados;
        }, $arquivos);
    }

    /** E-mail do usuário dono da loja fictícia. */
    public static function emailDaLoja(string $codigo): string
    {
        return $codigo.'@'.self::DOMINIO;
    }

    // ─────────────────────────────────────────────────────────────────────
    // SEGURANÇA
    // ─────────────────────────────────────────────────────────────────────

    private function ambienteSeguro(): string
    {
        $producao = app()->environment('production');
        $autorizado = filter_var(env('DEMO_SEED_ALLOW'), FILTER_VALIDATE_BOOLEAN);

        if ($producao && ! $autorizado) {
            throw new RuntimeException(
                'CatalogoMapeadoSeeder recusou rodar: o ambiente é "production". Este seeder apaga e '
                .'recria as lojas do catálogo mapeado (origem_dados = catalogo_mapeado, domínio '.self::DOMINIO.'). Se é '
                .'mesmo isso que você quer, defina DEMO_SEED_ALLOW=true no ambiente antes de rodar.'
            );
        }

        $senha = env('DEMO_PASSWORD') ?: ($producao ? null : self::SENHA_DESENVOLVIMENTO);

        if ($senha === null) {
            throw new RuntimeException(
                'CatalogoMapeadoSeeder recusou rodar: em "production" a senha das lojas fictícias '
                .'tem de vir de DEMO_PASSWORD. Não existe senha padrão fora de desenvolvimento.'
            );
        }

        return (string) $senha;
    }

    /**
     * Apaga só as lojas do catálogo mapeado e o que pende delas. É a mesma
     * remoção do comando `catalogo:remover-lojas` (LojasDoCatalogo).
     */
    private function limpar(): void
    {
        LojasDoCatalogo::remover();
    }

    // ─────────────────────────────────────────────────────────────────────
    // LOJAS
    // ─────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $catalogo */
    private function criarLoja(array $catalogo, string $senha): void
    {
        $posicionamento = $catalogo['posicionamento'];
        $precos = array_map(fn (array $peca) => (float) $peca['preco'], $catalogo['pecas']);
        $precoMedio = array_sum($precos) / count($precos);
        $faixa = $catalogo['faixa_faturamento'];

        $user = User::create([
            'name' => 'Lojista '.$catalogo['nome_ficticio'],
            'email' => self::emailDaLoja($catalogo['loja']),
            'email_verified_at' => now(),
            'password' => Hash::make($senha),
        ]);

        $inferido = app(OnboardingService::class)
            ->inferirDadosDaLoja($faixa, $posicionamento, self::REGIME, self::CANAIS);

        $loja = new Loja(array_merge($inferido['loja'], [
            'user_id' => $user->id,
            'nome' => $catalogo['nome_ficticio'],
        ]));
        // Fora de $fillable: nenhuma rota marca uma loja como demonstração.
        $loja->definirOrigem(Loja::ORIGEM_CATALOGO_MAPEADO);
        $loja->save();

        foreach ($inferido['canais'] as $canal) {
            $loja->canais()->create(array_merge($canal, ['ativo' => true]));
        }

        $this->estimativas[] = [
            $catalogo['loja'], $catalogo['nome_ficticio'],
            $posicionamento.(($catalogo['posicionamento_estimado'] ?? true) ? '' : ' (indeterminado)'),
            number_format($precoMedio, 2, ',', '.'), $faixa,
            number_format((float) $loja->faturamento_medio_mensal, 0, ',', '.'),
            number_format((float) $loja->custo_fixo_mensal, 0, ',', '.'),
            $loja->volume_vendas_esperado,
            number_format((float) $loja->margem_lucro_desejada * 100, 0).'%',
        ];

        $margemBruta = (float) $this->premissas['margem_bruta'][$posicionamento];
        $categorias = [];

        foreach ($catalogo['pecas'] as $peca) {
            $chave = $peca['categoria_pai'].'|'.$peca['sub_categoria'];

            if (! isset($this->subCategorias[$chave])) {
                throw new RuntimeException(
                    "{$catalogo['loja']}: a sub-categoria \"{$chave}\" não existe na taxonomia."
                );
            }

            $categorias[$chave] ??= Categoria::create([
                'loja_id' => $loja->id,
                'nome' => $this->rotulo($chave),
                'sub_categoria_id' => $this->subCategorias[$chave]->id,
            ]);

            $preco = round((float) $peca['preco'], 2);
            $custo = round($preco * (1 - $margemBruta), 2);

            $produtoId = $this->registrarProduto($loja, $categorias[$chave], $peca, $preco, $custo);

            $vendas = $this->premissas['vendas_90_dias'][$chave] ?? $this->premissas['vendas_90_dias_padrao'];
            $this->registrarVendas($loja, $produtoId, $preco, $custo, $this->entre(...$vendas));
        }
    }

    /**
     * Loja Demo Catálogo: consulente da apresentação, fora da amostra de todas
     * as outras lojas. Não usa o sorteio (ver o cabeçalho).
     */
    private function criarConsulente(string $senha): void
    {
        $user = User::create([
            'name' => 'Lojista '.self::NOME_CONSULENTE,
            'email' => self::EMAIL_CONSULENTE,
            'email_verified_at' => now(),
            'password' => Hash::make($senha),
        ]);

        $inferido = app(OnboardingService::class)->inferirDadosDaLoja(
            self::FAIXA_CONSULENTE, self::POSICIONAMENTO_CONSULENTE, self::REGIME, self::CANAIS_CONSULENTE
        );

        $loja = new Loja(array_merge($inferido['loja'], [
            'user_id' => $user->id,
            'nome' => self::NOME_CONSULENTE,
        ]));
        // Fora de $fillable: nenhuma rota marca origem nem tira loja da amostra.
        $loja->definirOrigem(Loja::ORIGEM_CATALOGO_MAPEADO);
        $loja->entra_na_amostra = false;
        $loja->save();

        foreach ($inferido['canais'] as $canal) {
            $loja->canais()->create(array_merge($canal, ['ativo' => true]));
        }

        // Mesma conta de PrecificacaoController: a maior taxa entre os canais ativos.
        $taxaCanal = (float) $loja->canaisAtivos()->max('taxa_percentual');
        $margemBruta = (float) $this->premissas['margem_bruta'][self::POSICIONAMENTO_CONSULENTE];
        $cadastro = now()->subDays(30)->startOfDay();
        $sequencia = 0;

        foreach (self::PRODUTOS_CONSULENTE as $chave => $produtos) {
            if (! isset($this->subCategorias[$chave])) {
                throw new RuntimeException("Loja Demo Catálogo: a sub-categoria \"{$chave}\" não existe na taxonomia.");
            }

            $categoria = Categoria::create([
                'loja_id' => $loja->id,
                'nome' => $this->rotulo($chave),
                'sub_categoria_id' => $this->subCategorias[$chave]->id,
            ]);

            foreach ($produtos as [$nome, $preco]) {
                $custo = round($preco * (1 - $margemBruta), 2);
                $id = (string) Str::uuid();

                $this->filaProdutos[] = [
                    'id' => $id,
                    'loja_id' => $loja->id,
                    'categoria_id' => $categoria->id,
                    'nome' => $nome,
                    'genero' => 'feminino',
                    'sku' => sprintf('CM-DC-%03d', ++$sequencia),
                    'custo_aquisicao' => $custo,
                    'frete_entrada_unitario' => 0,
                    'preco_piso' => app(PricingEngine::class)->composicao(
                        custoAquisicao: $custo,
                        freteEntradaUnitario: 0.0,
                        aliquotaEfetiva: (float) $loja->aliquota_efetiva,
                        taxaCanal: $taxaCanal,
                        custoFixoMensal: (float) $loja->custo_fixo_mensal,
                        volumeVendasEsperado: (int) $loja->volume_vendas_esperado,
                    )['preco_piso'],
                    'preco_venda_atual' => $preco,
                    'preco_origem' => 'manual',
                    'status' => 'ativo',
                    'data_cadastro' => $cadastro,
                    'created_at' => $cadastro,
                    'updated_at' => $cadastro,
                ];

                foreach (self::ESTOQUE_CONSULENTE as $tamanho => $quantidade) {
                    $this->filaVariantes[] = [
                        'id' => (string) Str::uuid(),
                        'produto_id' => $id,
                        'tamanho' => $tamanho,
                        'quantidade_estoque' => $quantidade,
                        'estoque_minimo_alerta' => 1,
                        'created_at' => $cadastro,
                        'updated_at' => $cadastro,
                    ];
                }
            }
        }
    }

    /** A Loja Demo Catálogo, se já foi criada. */
    public static function lojaConsulente(): ?Loja
    {
        return Loja::where('origem_dados', Loja::ORIGEM_CATALOGO_MAPEADO)
            ->whereRelation('user', 'email', self::EMAIL_CONSULENTE)
            ->first();
    }

    // ─────────────────────────────────────────────────────────────────────
    // PRODUTOS E VENDAS (mesma mecânica do DemoSeeder)
    // ─────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $peca */
    private function registrarProduto(Loja $loja, Categoria $categoria, array $peca, float $preco, float $custo): string
    {
        $id = (string) Str::uuid();
        $cadastro = now()->subDays($this->entre(...$this->premissas['idade_cadastro_dias']));
        $sequencia = count($this->filaProdutos) + 1;

        $this->filaProdutos[] = [
            'id' => $id,
            'loja_id' => $loja->id,
            'categoria_id' => $categoria->id,
            'nome' => $peca['descricao'],
            'genero' => $peca['genero'] ?? null,
            'sku' => sprintf('CM-%s-%03d', substr($loja->nome, -2), $sequencia),
            'custo_aquisicao' => $custo,
            'frete_entrada_unitario' => 0,
            'preco_piso' => null,
            'preco_venda_atual' => $preco,
            'preco_origem' => 'manual',
            'status' => 'ativo',
            'data_cadastro' => $cadastro,
            'created_at' => $cadastro,
            'updated_at' => $cadastro,
        ];

        $this->filaVariantes[] = [
            'id' => (string) Str::uuid(),
            'produto_id' => $id,
            'tamanho' => self::TAMANHO_UNICO,
            'quantidade_estoque' => $this->entre(...self::ESTOQUE_POR_PECA),
            'estoque_minimo_alerta' => 3,
            'created_at' => $cadastro,
            'updated_at' => $cadastro,
        ];

        return $id;
    }

    private function registrarVendas(Loja $loja, string $produtoId, float $preco, float $custo, int $unidades): void
    {
        $horizonte = (int) $this->premissas['horizonte_vendas_dias'];
        $restante = $unidades;

        while ($restante > 0) {
            $quantidade = min($restante, $this->entre(...$this->premissas['unidades_por_pedido']));
            $restante -= $quantidade;

            $this->registrarPedido($loja, $produtoId, $preco, $custo, $quantidade, $this->entre(0, $horizonte - 1));
        }
    }

    private function registrarPedido(Loja $loja, string $produtoId, float $preco, float $custo, int $quantidade, int $diasAtras): void
    {
        $this->itensVendidos++;
        $quando = now()->subDays($diasAtras);

        $desconto = $this->itensVendidos % (int) $this->premissas['desconto_a_cada'] === 0
            ? round($preco * $quantidade * $this->premissas['desconto_percentual'], 2)
            : 0.0;

        $pedidoId = (string) Str::uuid();

        $this->filaPedidos[] = [
            'id' => $pedidoId,
            'loja_id' => $loja->id,
            // O único canal da loja: a venda sintética não inventa outro.
            'canal_venda' => self::CANAIS[0],
            'valor_total' => round($preco * $quantidade - $desconto, 2),
            'forma_pagamento' => null,
            'data_venda' => $quando,
            'created_at' => $quando,
            'updated_at' => $quando,
        ];

        $this->filaItens[] = [
            'id' => (string) Str::uuid(),
            'pedido_id' => $pedidoId,
            'produto_id' => $produtoId,
            'variante_id' => null,
            'quantidade' => $quantidade,
            'preco_unitario_vendido' => $preco,
            'custo_unitario_no_momento' => $custo,
            'desconto_aplicado' => $desconto,
            'created_at' => $quando,
            'updated_at' => $quando,
        ];
    }

    private function descarregarFilas(): void
    {
        foreach ([
            'produtos' => $this->filaProdutos,
            'variantes_produto' => $this->filaVariantes,
            'pedidos' => $this->filaPedidos,
            'itens_pedido' => $this->filaItens,
        ] as $tabela => $linhas) {
            // Lotes pequenos: o SQLite dos testes limita os parâmetros por consulta.
            foreach (array_chunk($linhas, 50) as $lote) {
                DB::table($tabela)->insert($lote);
            }
        }

        $this->filaProdutos = $this->filaVariantes = $this->filaPedidos = $this->filaItens = [];
    }

    private function entre(int $min, int $max): int
    {
        return $this->sorteio->getInt($min, $max);
    }

    /** Nome da categoria da loja: a sub-categoria, ou o pai quando a sub é "Geral". */
    private function rotulo(string $chave): string
    {
        $sub = $this->subCategorias[$chave];

        return $sub->nome === 'Geral' ? $sub->categoriaPai->nome : $sub->nome;
    }

    // ─────────────────────────────────────────────────────────────────────
    // RESUMO
    // ─────────────────────────────────────────────────────────────────────

    /** @param  array<int, array<string, mixed>>  $catalogos */
    private function resumir(array $catalogos): void
    {
        if ($this->command === null) {
            return;
        }

        $this->command->info('Catálogo mapeado: '.count($catalogos).' lojas fictícias (origem_dados = catalogo_mapeado, domínio '.self::DOMINIO.')');
        $this->command->line('Estimativas pelo OnboardingService (preço é o único dado real; estoque e vendas são sintéticos):');
        $this->command->table(
            ['loja', 'nome fictício', 'posicionamento', 'preço médio', 'faixa', 'faturamento', 'custo fixo', 'volume', 'margem desejada'],
            $this->estimativas,
        );

        // Loja de outra origem com usuário neste domínio entraria na amostra errada.
        $foraDaOrigem = Loja::where('origem_dados', '!=', Loja::ORIGEM_CATALOGO_MAPEADO)
            ->whereIn('user_id', User::where('email', 'like', '%@'.self::DOMINIO)->select('id'))
            ->count();
        if ($foraDaOrigem > 0) {
            $this->command->warn("Há {$foraDaOrigem} loja(s) com usuário @".self::DOMINIO.' e origem diferente de catalogo_mapeado.');
        }

        $chaves = [];
        foreach ($catalogos as $catalogo) {
            foreach ($catalogo['pecas'] as $peca) {
                $chaves[$peca['categoria_pai'].'|'.$peca['sub_categoria']] = true;
            }
        }
        ksort($chaves);

        // A vista de uma loja "medio" do catálogo; a premium é a da Loja Demo
        // Catálogo, logo abaixo.
        foreach (['medio'] as $posicionamento) {
            $consulente = $this->consulente($catalogos, $posicionamento);

            if ($consulente === null) {
                $this->command->warn("Nenhuma loja do catálogo mapeado é \"{$posicionamento}\".");

                continue;
            }

            $this->command->info("Camada 3 vista da {$consulente->nome} ({$posicionamento}; a própria loja não entra na amostra):");
            $this->tabelaDaCamada3($consulente, array_keys($chaves));
        }

        $consulente = self::lojaConsulente();
        if ($consulente !== null) {
            $this->command->info('Camada 3 vista da '.self::NOME_CONSULENTE.' (premium, fora da amostra das outras lojas). '
                .'Acesso: '.self::EMAIL_CONSULENTE.', senha de DEMO_PASSWORD.');
            $this->tabelaDaCamada3($consulente, array_keys(self::PRODUTOS_CONSULENTE));
        }
    }

    /**
     * Primeira loja do posicionamento, em ordem de arquivo, preferindo uma cujo
     * posicionamento a regra estimou (e não uma indeterminada gravada como medio).
     *
     * @param  array<int, array<string, mixed>>  $catalogos
     */
    private function consulente(array $catalogos, string $posicionamento): ?Loja
    {
        $candidatos = array_filter($catalogos, fn (array $c) => $c['posicionamento'] === $posicionamento);
        usort($candidatos, fn (array $a, array $b) => [! ($a['posicionamento_estimado'] ?? true), $a['loja']]
            <=> [! ($b['posicionamento_estimado'] ?? true), $b['loja']]);

        foreach ($candidatos as $catalogo) {
            $loja = Loja::where('is_demo', true)
                ->whereRelation('user', 'email', self::emailDaLoja($catalogo['loja']))
                ->first();

            if ($loja !== null) {
                return $loja;
            }
        }

        return null;
    }

    /** @param  string[]  $chaves */
    private function tabelaDaCamada3(Loja $consulente, array $chaves): void
    {
        $mercado = app(Camada3MercadoService::class);
        $linhas = [];
        foreach ($chaves as $chave) {
            $sub = $this->subCategorias[$chave];
            $categoria = $consulente->categorias()->where('sub_categoria_id', $sub->id)->first()
                // A consulente não vende a sub-categoria: consulta com uma categoria
                // não gravada, só para ler a faixa que ela veria se vendesse.
                ?? new Categoria(['loja_id' => $consulente->id, 'nome' => $this->rotulo($chave), 'sub_categoria_id' => $sub->id]);

            $faixa = $mercado->faixaDeMercado($consulente, $categoria);

            $linhas[] = [
                str_replace('|', ' › ', $chave),
                $faixa['disponivel'] ? $faixa['n_lojas'].' lojas' : 'indisponível',
                $faixa['disponivel']
                    ? 'R$ '.implode(' / ', array_map(fn ($v) => number_format($v, 2, ',', '.'), $faixa['preco']))
                    : $faixa['motivo'],
            ];
        }

        $this->command->table(['sub-categoria', 'amostra', 'preço p25 / mediana / p75'], $linhas);
    }
}
