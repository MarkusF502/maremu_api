<?php

namespace Tests\Feature;

use App\Console\Commands\SimularCamada3Catalogo;
use App\Console\Commands\VerificarProducaoCatalogo;
use App\Models\Categoria;
use App\Models\Loja;
use App\Models\Produto;
use App\Models\SubCategoria;
use App\Models\User;
use App\Support\CatalogoMapeado\LojasDoCatalogo;
use App\Support\CatalogoMapeado\ReferenciaDaSimulacao;
use App\Support\CatalogoMapeado\RetratoDoMundoDemo;
use App\Support\CatalogoMapeado\SessaoSomenteLeitura;
use Database\Seeders\CatalogoMapeadoSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\TaxonomiaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Preparação do cadastro do catálogo mapeado em produção: verificação só de
 * leitura, simulação da camada 3 e reversão.
 */
class CatalogoMapeadoProducaoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-28 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ─── verificação: só leitura ─────────────────────────────────────────

    public function test_verificacao_nao_escreve_nada_e_so_faz_select(): void
    {
        $this->seed(DemoSeeder::class);
        $this->lojaReal('dona@loja-real.test');
        $antes = $this->conteudoDoBanco();

        $comandos = [];
        DB::listen(function ($query) use (&$comandos) {
            $comandos[] = $query->sql;
        });

        $this->artisan('catalogo:verificar-producao', ['--linhas' => true])->assertSuccessful();

        $this->assertSame($antes, $this->conteudoDoBanco());

        $this->assertNotEmpty($comandos);
        foreach ($comandos as $sql) {
            $this->assertMatchesRegularExpression('/^\s*(select|pragma|set session|show)\b/i', $sql, "Comando que não é leitura: {$sql}");
        }
        // A sessão entra em somente leitura antes de qualquer consulta.
        $this->assertSame('PRAGMA query_only = ON', $comandos[0]);
    }

    public function test_sessao_somente_leitura_faz_o_banco_recusar_escrita(): void
    {
        $sessao = new SessaoSomenteLeitura(DB::connection());
        $sessao->entrar();

        try {
            $this->assertTrue($sessao->ativa());
            DB::table('users')->insert(['id' => (string) Str::uuid(), 'name' => 'x', 'email' => 'x@x.test', 'password' => 'x']);
            $this->fail('A escrita deveria ter sido recusada.');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('readonly', $e->getMessage());
        } finally {
            $sessao->sair();
        }

        $this->assertFalse($sessao->ativa());
        $this->assertSame(0, DB::table('users')->where('email', 'x@x.test')->count());
    }

    public function test_verificacao_mostra_contagens_por_dominio_e_a_camada_3(): void
    {
        $this->seed(DemoSeeder::class);
        $this->lojaReal('dona@loja-real.test');
        $this->lojaReal('outra@loja-real.test');

        $this->artisan('catalogo:verificar-producao')
            ->expectsOutputToContain('Migrações pendentes em relação ao código: nenhuma')
            ->expectsOutputToContain('Colunas que o seeder usa e faltam no banco: nenhuma')
            ->expectsTable(['grupo', 'quantidade'], [
                ['lojas demo @maremu.demo (DemoSeeder)', 28],
                ['lojas demo @catalogo.maremu.demo (catálogo mapeado)', 0],
                ['lojas demo de outros domínios', 0],
                ['lojas reais (is_demo = false)', 2],
            ])
            ->expectsOutputToContain('Usuários no domínio: 0')
            ->expectsTable(['origem', 'lojas'], [
                ['real', 2],
                ['demo_sintetico', 28],
                ['catalogo_mapeado', 0],
            ])
            ->expectsOutputToContain('Casacos › Casacos e jaquetas')
            ->expectsOutputToContain('Este banco foi comparado com o lado "antes"')
            ->expectsOutputToContain('BATE')
            ->assertSuccessful();
    }

    public function test_depois_do_catalogo_a_verificacao_compara_com_o_lado_depois(): void
    {
        $this->seed(DemoSeeder::class);
        $this->seed(CatalogoMapeadoSeeder::class);

        $this->artisan('catalogo:verificar-producao')
            ->expectsOutputToContain('Usuários no domínio: 15')
            ->expectsOutputToContain('Origem catalogo_mapeado, fora da amostra das outras lojas, posicionamento premium')
            ->expectsOutputToContain('Este banco foi comparado com o lado "depois"')
            ->expectsOutputToContain('BATE')
            ->assertSuccessful();
    }

    public function test_loja_demo_catalogo_dentro_da_amostra_bloqueia(): void
    {
        $this->seed(DemoSeeder::class);
        $this->seed(CatalogoMapeadoSeeder::class);
        DB::table('lojas')->where('id', CatalogoMapeadoSeeder::lojaConsulente()->id)->update(['entra_na_amostra' => true]);

        $this->artisan('catalogo:verificar-producao')
            ->expectsOutputToContain('a Loja Demo Catálogo está com entra_na_amostra = true')
            ->assertFailed();
    }

    public function test_mundo_demo_diferente_da_simulacao_aparece_como_diferenca(): void
    {
        $this->seed(DemoSeeder::class);
        // Alguém mudou um preço da Loja Demo Apresentação pela interface.
        $consulente = app(RetratoDoMundoDemo::class)->lojaConsulente();
        Produto::where('loja_id', $consulente->id)->limit(1)->update(['preco_venda_atual' => 1]);

        $this->artisan('catalogo:verificar-producao')
            ->expectsOutputToContain('diferença(s) em relação à simulação')
            ->expectsOutputToContain('mundo_demo.soma_precos')
            ->assertSuccessful();
    }

    public function test_sem_a_loja_demo_apresentacao_a_verificacao_bloqueia(): void
    {
        $this->seed(TaxonomiaSeeder::class);

        $this->artisan('catalogo:verificar-producao')
            ->expectsOutputToContain('a Loja Demo Apresentação não existe neste banco')
            ->expectsOutputToContain('NÃO siga para a gravação.')
            ->assertFailed();
    }

    public function test_loja_real_com_usuario_do_dominio_do_catalogo_bloqueia(): void
    {
        $this->seed(DemoSeeder::class);
        $this->lojaReal('intrusa@'.CatalogoMapeadoSeeder::DOMINIO);

        $this->artisan('catalogo:verificar-producao')
            ->expectsOutputToContain('têm usuário @catalogo.maremu.demo')
            ->assertFailed();
    }

    /** @return array<string, array{0: callable(): void, 1: string}> */
    public static function incoerenciasDeOrigem(): array
    {
        return [
            'loja do catálogo gravada como real' => [
                fn () => DB::table('lojas')->whereIn('user_id', User::where('email', 'like', '%@catalogo.maremu.demo')->select('id'))
                    ->limit(1)->update(['origem_dados' => 'real', 'is_demo' => false]),
                'dominio_catalogo_com_outra_origem',
            ],
            'loja do DemoSeeder gravada como catálogo' => [
                fn () => DB::table('lojas')->whereIn('user_id', User::where('email', 'like', '%@maremu.demo')->select('id'))
                    ->limit(1)->update(['origem_dados' => 'catalogo_mapeado']),
                'catalogo_mapeado_fora_do_dominio',
            ],
            'is_demo falso numa origem demo' => [
                fn () => DB::table('lojas')->whereIn('user_id', User::where('email', 'like', '%@maremu.demo')->select('id'))
                    ->limit(1)->update(['is_demo' => false]),
                'is_demo_diferente_da_origem',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('incoerenciasDeOrigem')]
    public function test_incoerencia_de_origem_bloqueia(callable $estragar, string $caso): void
    {
        $this->seed(DemoSeeder::class);
        $this->seed(CatalogoMapeadoSeeder::class);
        $estragar();

        $this->artisan('catalogo:verificar-producao')
            ->expectsOutputToContain("incoerência de origem: {$caso}")
            ->assertFailed();
    }

    public function test_banco_remoto_fora_de_production_ou_sem_ssl_bloqueia(): void
    {
        $azure = ['driver' => 'pgsql', 'host' => 'exemplo.postgres.database.azure.com', 'cache' => 'array', 'sessao_somente_leitura' => true];

        $errado = VerificarProducaoCatalogo::regrasDeConexao($azure + ['ambiente' => 'local', 'sslmode' => 'prefer']);
        $this->assertCount(2, $errado['bloqueios']);
        $this->assertStringContainsString('APP_ENV é "local"', $errado['bloqueios'][0]);
        $this->assertStringContainsString('DB_SSLMODE=require', $errado['bloqueios'][1]);

        $certo = VerificarProducaoCatalogo::regrasDeConexao($azure + ['ambiente' => 'production', 'sslmode' => 'require']);
        $this->assertSame(['bloqueios' => [], 'avisos' => []], $certo);

        $comCache = VerificarProducaoCatalogo::regrasDeConexao(['cache' => 'database'] + $azure + ['ambiente' => 'production', 'sslmode' => 'require']);
        $this->assertStringContainsString('CACHE_STORE=array', $comCache['avisos'][0]);
    }

    public function test_salvar_dentro_de_repositorio_e_recusado(): void
    {
        $this->artisan('catalogo:verificar-producao', ['--salvar' => base_path('retrato.json')])
            ->expectsOutputToContain('aponta para dentro de um repositório git')
            ->assertFailed();

        $this->assertFileDoesNotExist(base_path('retrato.json'));
    }

    public function test_linhas_de_confere_um_retrato_salvo(): void
    {
        $this->seed(DemoSeeder::class);
        $linhas = app(RetratoDoMundoDemo::class)->linhasPorTabela();
        $arquivo = tempnam(sys_get_temp_dir(), 'retrato-');
        file_put_contents($arquivo, json_encode(['linhas_por_tabela' => $linhas]));

        try {
            $this->artisan('catalogo:verificar-producao', ['--linhas-de' => $arquivo])
                ->expectsOutputToContain('Todas as tabelas têm o mesmo número de linhas do retrato salvo.')
                ->assertSuccessful();

            $linhas['produtos']++;
            file_put_contents($arquivo, json_encode(['linhas_por_tabela' => $linhas]));

            $this->artisan('catalogo:verificar-producao', ['--linhas-de' => $arquivo])
                ->expectsOutputToContain('1 tabela(s) com número de linhas diferente do retrato salvo')
                ->assertFailed();
        } finally {
            @unlink($arquivo);
        }
    }

    public function test_desde_confere_lojas_reais_e_mostra_o_que_a_gravacao_acrescentou(): void
    {
        $this->seed(DemoSeeder::class);
        $real = $this->lojaReal('dona@loja-real.test');
        $arquivo = tempnam(sys_get_temp_dir(), 'retrato-');

        try {
            $this->artisan('catalogo:verificar-producao', ['--linhas' => true, '--salvar' => $arquivo])->assertSuccessful();
            $this->seed(CatalogoMapeadoSeeder::class);

            $this->artisan('catalogo:verificar-producao', ['--desde' => $arquivo])
                ->expectsOutputToContain('Lojas reais: IGUAIS ao retrato salvo')
                ->expectsTable(['tabela', 'no retrato salvo', 'agora', 'diferença'], [
                    // 14 lojas dos JSON + a Loja Demo Catálogo (2 canais, 5 categorias,
                    // 15 produtos em P/M/G, sem venda).
                    ['canais_venda_loja', 47, 63, '+16'],
                    ['categorias', 128, 229, '+101'],
                    ['itens_pedido', 2273, 5218, '+2945'],
                    ['lojas', 29, 44, '+15'],
                    // A loja real não tinha métrica: o job do seeder criou uma.
                    ['metricas_categoria_loja', 127, 229, '+102'],
                    ['pedidos', 2273, 5218, '+2945'],
                    ['produtos', 517, 1310, '+793'],
                    ['users', 29, 44, '+15'],
                    ['variantes_produto', 1549, 2372, '+823'],
                ])
                ->expectsOutputToContain('conferência pós-gravação')
                ->assertSuccessful();

            Produto::where('loja_id', $real->id)->update(['preco_venda_atual' => 1]);

            $this->artisan('catalogo:verificar-producao', ['--desde' => $arquivo])
                ->expectsOutputToContain('as lojas reais mudaram desde o retrato salvo')
                ->assertFailed();
        } finally {
            @unlink($arquivo);
        }
    }

    public function test_coluna_faltando_aparece_e_bloqueia(): void
    {
        $this->seed(DemoSeeder::class);
        Schema::table('produtos', fn ($t) => $t->dropColumn('genero'));

        $this->assertSame(['produtos' => ['genero']], app(RetratoDoMundoDemo::class)->colunasFaltando());
        $this->artisan('catalogo:verificar-producao')
            ->expectsOutputToContain('produtos: genero')
            ->assertFailed();
    }

    /** Toda coluna que o seeder (com o job e a taxonomia) grava está no mapa que a verificação confere. */
    public function test_mapa_de_colunas_cobre_tudo_o_que_o_seeder_grava(): void
    {
        $gravadas = [];
        DB::listen(function ($query) use (&$gravadas) {
            if (preg_match('/^insert into "(\w+)" \((.+?)\) values/i', $query->sql, $m)
                || preg_match('/^update "(\w+)" set (.+?) where/i', $query->sql, $m)) {
                preg_match_all('/"(\w+)"/', $m[2], $colunas);
                foreach ($colunas[1] as $coluna) {
                    $gravadas[$m[1]][$coluna] = true;
                }
            }
        });

        $this->seed(CatalogoMapeadoSeeder::class);

        $this->assertNotEmpty($gravadas);
        foreach ($gravadas as $tabela => $colunas) {
            $this->assertArrayHasKey($tabela, RetratoDoMundoDemo::COLUNAS_USADAS, "Tabela {$tabela} fora do mapa.");
            $this->assertSame([], array_values(array_diff(array_keys($colunas), RetratoDoMundoDemo::COLUNAS_USADAS[$tabela])), "Colunas de {$tabela} fora do mapa.");
        }
    }

    // ─── simulação ───────────────────────────────────────────────────────

    /** A referência versionada é a que o código atual gera: se o seeder mudar, ela tem de ser refeita. */
    public function test_referencia_versionada_e_a_que_a_simulacao_gera_hoje(): void
    {
        $versionada = ReferenciaDaSimulacao::ler();

        $this->assertSame(ReferenciaDaSimulacao::hashDoCodigo(), $versionada['codigo'],
            'O código mudou: rode php artisan catalogo:simular-camada3 e versione o JSON.');

        $nova = SimularCamada3Catalogo::simular();
        unset($nova['gerada_em'], $versionada['gerada_em']);

        $this->assertSame(
            json_decode(json_encode($versionada, JSON_PRESERVE_ZERO_FRACTION), true),
            json_decode(json_encode($nova, JSON_PRESERVE_ZERO_FRACTION), true),
        );
    }

    public function test_simulacao_nao_toca_o_banco_configurado(): void
    {
        $this->lojaReal('dona@loja-real.test');
        $antes = $this->conteudoDoBanco();

        SimularCamada3Catalogo::simular();

        $this->assertSame($antes, $this->conteudoDoBanco());
        $this->assertSame('sqlite', DB::getDefaultConnection());
    }

    public function test_simulacao_recusa_rodar_em_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('catalogo:simular-camada3')->assertFailed();
    }

    // ─── reversão ────────────────────────────────────────────────────────

    public function test_remover_apaga_so_o_catalogo_e_tudo_o_que_pende_dele(): void
    {
        $this->seed(DemoSeeder::class);
        $real = $this->lojaReal('dona@loja-real.test');
        $semCatalogo = $this->conteudoDoBanco(excluir: ['metricas_categoria_loja', 'sub_categorias', 'categorias_pai']);
        $metricasDeOutras = DB::table('metricas_categoria_loja')->pluck('id')->sort()->values()->all();
        $this->assertSame(0, DB::table('metricas_categoria_loja')->where('loja_id', $real->id)->count());

        $this->seed(CatalogoMapeadoSeeder::class);
        $this->assertSame(15, DB::table('lojas')->where('is_demo', true)
            ->whereIn('user_id', User::where('email', 'like', '%@'.CatalogoMapeadoSeeder::DOMINIO)->select('id'))->count());

        $this->artisan('catalogo:remover-lojas', ['--force' => true])->assertSuccessful();

        // Tudo o que pertencia às outras lojas segue igual, linha por linha.
        $this->assertSame($semCatalogo, $this->conteudoDoBanco(excluir: ['metricas_categoria_loja', 'sub_categorias', 'categorias_pai']));
        // Métricas das outras lojas: nenhuma sumiu. O job que o seeder dispara
        // agrega TODAS as lojas: a loja real, que não tinha métrica, ganhou uma
        // (derivada) e a remoção não a apaga.
        $depois = DB::table('metricas_categoria_loja')->pluck('id')->all();
        $this->assertSame([], array_values(array_diff($metricasDeOutras, $depois)));
        $this->assertSame(1, DB::table('metricas_categoria_loja')->where('loja_id', $real->id)->count());
        $this->assertSame(0, User::where('email', 'like', '%@'.CatalogoMapeadoSeeder::DOMINIO)->count());
        $this->assertSame(array_fill_keys(array_keys(LojasDoCatalogo::plano()), 0), LojasDoCatalogo::contar());
        $this->assertTrue(Loja::whereKey($real->id)->exists());

        // De novo: nada a fazer.
        $this->artisan('catalogo:remover-lojas', ['--force' => true])
            ->expectsOutputToContain('Nada a fazer')
            ->assertSuccessful();
    }

    public function test_remover_com_dry_run_nao_apaga_nada(): void
    {
        $this->seed(CatalogoMapeadoSeeder::class);
        $antes = $this->conteudoDoBanco();

        $this->artisan('catalogo:remover-lojas', ['--dry-run' => true])
            ->expectsOutputToContain('--dry-run: nada foi apagado.')
            ->assertSuccessful();

        $this->assertSame($antes, $this->conteudoDoBanco());
    }

    public function test_remover_sem_confirmacao_nao_apaga(): void
    {
        $this->seed(CatalogoMapeadoSeeder::class);
        $antes = $this->conteudoDoBanco();

        $this->artisan('catalogo:remover-lojas')
            ->expectsConfirmation('Apagar 15 lojas do catálogo mapeado e o que pende delas?', 'no')
            ->assertFailed();

        $this->assertSame($antes, $this->conteudoDoBanco());
    }

    public function test_remover_nao_apaga_usuario_do_dominio_dono_de_loja_real(): void
    {
        $this->seed(CatalogoMapeadoSeeder::class);
        $real = $this->lojaReal('intrusa@'.CatalogoMapeadoSeeder::DOMINIO);

        $this->artisan('catalogo:remover-lojas', ['--force' => true])->assertSuccessful();

        $this->assertTrue(Loja::whereKey($real->id)->exists());
        $this->assertTrue(User::where('email', 'intrusa@'.CatalogoMapeadoSeeder::DOMINIO)->exists());
    }

    /** Usuário do domínio sem loja (sobra de uma remoção parcial) não impede o seeder de recriar. */
    public function test_seeder_recria_mesmo_com_usuario_do_dominio_sem_loja(): void
    {
        $this->seed(CatalogoMapeadoSeeder::class);
        DB::table('lojas')->whereIn('user_id', User::where('email', CatalogoMapeadoSeeder::emailDaLoja('loja-01'))->select('id'))->delete();

        $this->seed(CatalogoMapeadoSeeder::class);

        $this->assertSame(15, User::where('email', 'like', '%@'.CatalogoMapeadoSeeder::DOMINIO)->count());
    }

    // ─── apoio ───────────────────────────────────────────────────────────

    /** Loja real com categoria, produto, variante, pedido e item. */
    private function lojaReal(string $email): Loja
    {
        if (SubCategoria::count() === 0) {
            $this->seed(TaxonomiaSeeder::class);
        }

        $user = User::factory()->create(['email' => $email]);
        $loja = Loja::factory()->create(['user_id' => $user->id, 'posicionamento' => 'medio', 'faturamento_medio_mensal' => 20_000]);
        $sub = SubCategoria::whereRelation('categoriaPai', 'nome', 'Camisetas e tops')->sole();
        $categoria = Categoria::factory()->create(['loja_id' => $loja->id, 'nome' => 'Camisetas', 'sub_categoria_id' => $sub->id]);
        $produto = Produto::factory()->create([
            'loja_id' => $loja->id, 'categoria_id' => $categoria->id,
            'preco_venda_atual' => 90, 'custo_aquisicao' => 40, 'frete_entrada_unitario' => 0,
        ]);
        DB::table('variantes_produto')->insert([
            'id' => (string) Str::uuid(), 'produto_id' => $produto->id, 'tamanho' => 'M',
            'quantidade_estoque' => 4, 'estoque_minimo_alerta' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $pedido = (string) Str::uuid();
        DB::table('pedidos')->insert([
            'id' => $pedido, 'loja_id' => $loja->id, 'canal_venda' => 'loja_fisica', 'valor_total' => 90,
            'data_venda' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('itens_pedido')->insert([
            'id' => (string) Str::uuid(), 'pedido_id' => $pedido, 'produto_id' => $produto->id, 'quantidade' => 1,
            'preco_unitario_vendido' => 90, 'custo_unitario_no_momento' => 40, 'desconto_aplicado' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $loja;
    }

    /**
     * Conteúdo de todas as tabelas, linha por linha, em ordem estável.
     *
     * @param  string[]  $excluir
     * @return array<string, string>
     */
    private function conteudoDoBanco(array $excluir = []): array
    {
        $conteudo = [];
        foreach (Schema::getTables() as $tabela) {
            $nome = $tabela['name'];
            if (in_array($nome, $excluir, true)) {
                continue;
            }
            $linhas = DB::table($nome)->get()->map(fn ($l) => json_encode($l))->sort()->values()->all();
            $conteudo[$nome] = hash('sha256', implode("\n", $linhas)).':'.count($linhas);
        }
        ksort($conteudo);

        return $conteudo;
    }
}
