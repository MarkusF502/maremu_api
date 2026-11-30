<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\CategoriaPai;
use App\Models\Loja;
use App\Models\Produto;
use App\Models\SubCategoria;
use App\Services\CatalogoPecasRepository;
use App\Services\ComparacaoPecaIaInterface;
use App\Services\ComparacaoPecaService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Comparação por peça de ponta a ponta, sem IA real: um provedor falso
 * registra o payload e devolve a escolha pedida pelo teste.
 *
 * Catálogo de teste (pasta temporária), categoria Vestidos:
 *   loja-91  Vestido linho 100, Vestido linho 110
 *   loja-92  Vestido linho 120, Vestido linho 130
 *   loja-93  Vestido linho 140, Vestido linho 150
 *   loja-94  Vestido linho 160
 *   loja-95  Vestido infantil 50 (infantil)
 * e Saias só em duas lojas (loja-91 e loja-92).
 */
class ComparacaoPecaTest extends TestCase
{
    use RefreshDatabase;

    private string $pasta;

    private Loja $loja;

    private Produto $produto;

    /** @var array<int, array> payloads recebidos pelo provedor falso */
    private array $chamadas = [];

    /** Descrições que o provedor falso escolhe; null = resposta de $this->resposta. */
    private ?Closure $escolha = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'comparacao-peca-'.Str::random(8);
        mkdir($this->pasta);
        $this->catalogo([
            'loja-91' => [['Vestido linho 100', 100], ['Vestido linho 110', 110], ['Saia plissada', 90, 'Saias']],
            'loja-92' => [['Vestido linho 120', 120], ['Vestido linho 130', 130], ['Saia midi', 95, 'Saias']],
            'loja-93' => [['Vestido linho 140', 140], ['Vestido linho 150', 150]],
            'loja-94' => [['Vestido linho 160', 160]],
            'loja-95' => [['Vestido infantil', 50, 'Vestidos', 'infantil']],
        ]);
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository($this->pasta));

        config([
            'comparacao_peca.enabled' => true,
            'comparacao_peca.cache' => true,
            'services.ia_provider' => 'simulado',
        ]);

        $this->escolherTodas();
        $this->app->instance(ComparacaoPecaIaInterface::class, $this->provedorFalso());

        $vestidos = CategoriaPai::create(['nome' => 'Vestidos', 'slug' => 'vestidos']);
        $geral = SubCategoria::create(['categoria_pai_id' => $vestidos->id, 'nome' => 'Geral', 'slug' => 'vestidos-geral']);

        $this->loja = Loja::factory()->create();
        $categoria = Categoria::factory()->create([
            'loja_id' => $this->loja->id,
            'nome' => 'Vestidos',
            'sub_categoria_id' => $geral->id,
        ]);
        $this->produto = Produto::factory()->create([
            'loja_id' => $this->loja->id,
            'categoria_id' => $categoria->id,
            'nome' => 'Vestido midi de linho',
            'genero' => 'feminino',
        ]);

        Sanctum::actingAs($this->loja->user);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->pasta.DIRECTORY_SEPARATOR.'*') ?: []);
        @rmdir($this->pasta);

        parent::tearDown();
    }

    // ─── chave desligada ─────────────────────────────────────────────────

    public function test_chave_desligada_responde_desativado_sem_chamar_a_ia(): void
    {
        config(['comparacao_peca.enabled' => false]);
        // Se a IA fosse resolvida, este binding falharia.
        $this->app->bind(ComparacaoPecaIaInterface::class, fn () => throw new RuntimeException('não deveria chamar a IA'));

        $this->consultar()
            ->assertOk()
            ->assertExactJson(['disponivel' => false, 'motivo' => 'desativado']);
    }

    public function test_chave_vem_desligada_por_padrao(): void
    {
        $this->assertFalse((require config_path('comparacao_peca.php'))['enabled']);
    }

    // ─── endpoint ────────────────────────────────────────────────────────

    public function test_sem_produto_ou_com_id_invalido_responde_422(): void
    {
        $this->getJson('/api/mercado/pecas-comparaveis')->assertStatus(422)->assertJsonValidationErrors('produto_id');
        $this->getJson('/api/mercado/pecas-comparaveis?produto_id=abc')->assertStatus(422)->assertJsonValidationErrors('produto_id');
        $this->assertSame([], $this->chamadas);
    }

    public function test_produto_de_outra_loja_ou_inexistente_responde_404(): void
    {
        $outro = Produto::factory()->create(['nome' => 'Vestido de outra loja']);

        $this->consultar($outro->id)->assertNotFound();
        $this->consultar((string) Str::uuid())->assertNotFound();
        $this->assertSame([], $this->chamadas);
    }

    public function test_sem_autenticacao_responde_401(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/mercado/pecas-comparaveis?produto_id='.$this->produto->id)->assertUnauthorized();
    }

    public function test_devolve_a_faixa_calculada_pelo_sistema_e_as_pecas_sem_loja_nem_id(): void
    {
        $resposta = $this->consultar()->assertOk();

        // 7 vestidos adultos de 4 lojas: 100..160. PERCENTILE.INC: p25 115, mediana 130, p75 145.
        $resposta->assertJsonPath('disponivel', true)
            ->assertJsonPath('n_pecas', 7)
            ->assertJsonPath('n_lojas', 4)
            ->assertJsonPath('preco.p25', 115)
            ->assertJsonPath('preco.mediana', 130)
            ->assertJsonPath('preco.p75', 145);

        $this->assertSame(['disponivel', 'n_pecas', 'n_lojas', 'preco', 'pecas'], array_keys($resposta->json()));

        foreach ($resposta->json('pecas') as $peca) {
            $this->assertSame(['descricao', 'preco', 'justificativa'], array_keys($peca));
        }

        $this->assertSame('Vestido linho 100', $resposta->json('pecas.0.descricao'));
        $this->assertEquals(100, $resposta->json('pecas.0.preco'));
        $this->assertSame('mesmo tecido', $resposta->json('pecas.0.justificativa'));

        $json = $resposta->getContent();
        $this->assertDoesNotMatchRegularExpression('/loja-\d+/', $json);
        foreach (array_column($this->chamadas[0]['candidatas'], 'id') as $id) {
            $this->assertStringNotContainsString('"'.$id.'"', $json, 'Identificador da lista anônima saiu na resposta.');
        }
    }

    public function test_payload_enviado_a_ia_so_tem_campos_anonimos_e_nao_tem_preco_do_lojista(): void
    {
        $this->consultar()->assertOk();

        $payload = $this->chamadas[0];
        $this->assertSame(['categoria', 'peca_da_loja', 'maximo_escolhas', 'candidatas'], array_keys($payload));
        $this->assertSame('Vestidos', $payload['categoria']);
        $this->assertSame(['descricao' => 'Vestido midi de linho', 'sub_categoria' => 'Geral'], $payload['peca_da_loja']);
        $this->assertSame(20, $payload['maximo_escolhas']);

        foreach ($payload['candidatas'] as $candidata) {
            $this->assertSame(['id', 'descricao', 'sub_categoria'], array_keys($candidata));
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->assertDoesNotMatchRegularExpression('/loja-\d+/', $json);
        $this->assertStringNotContainsString($this->produto->id, $json);
        $this->assertStringNotContainsString($this->loja->nome, $json);
    }

    /**
     * Com o catálogo real: nenhum preço (das candidatas nem do lojista) e
     * nenhum número com cara de preço vai para a IA; a faixa continua sendo
     * calculada com os preços do mapa do servidor.
     */
    public function test_payload_real_nao_leva_preco_nem_numero_com_cara_de_preco(): void
    {
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository());
        $this->produto->update(['preco_venda_atual' => 187.35, 'custo_aquisicao' => 93.41]);

        $this->consultar()->assertOk();

        $payload = $this->chamadas[0];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

        $this->assertGreaterThan(5, count($payload['candidatas']));
        $this->assertStringNotContainsString('preco', $json);
        $this->assertStringNotContainsString('R$', $json);
        $this->assertDoesNotMatchRegularExpression('/\d+[.,]\d{1,2}(?!\d)/', $json, 'Número decimal no payload.');
        // Preço e custo do lojista, fora os identificadores (aleatórios, podem ter dígitos).
        $semIds = json_encode(array_map(fn ($c) => array_diff_key($c, ['id' => 1]), $payload['candidatas'])
            + ['peca' => $payload['peca_da_loja']], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('187', $semIds);
        $this->assertStringNotContainsString('93', $semIds);

        foreach ($payload['candidatas'] as $candidata) {
            $this->assertSame(['id', 'descricao', 'sub_categoria'], array_keys($candidata));
            $this->assertContainsOnly('string', $candidata);
        }
    }

    public function test_faixa_e_lista_usam_o_preco_do_mapa_do_servidor(): void
    {
        $this->consultar()->assertOk();

        $this->assertArrayNotHasKey('preco', $this->chamadas[0]['candidatas'][0]);
        $resposta = $this->consultar()->assertOk();
        $resposta->assertJsonPath('preco.mediana', 130);
        $this->assertEquals([100, 110, 120, 130, 140, 150, 160], array_map(
            fn ($p) => $p['preco'],
            collect($resposta->json('pecas'))->sortBy('preco')->values()->all()
        ));
    }

    // ─── validação da resposta da IA ─────────────────────────────────────

    public function test_descarta_identificadores_inexistentes_e_repetidos(): void
    {
        $this->escolha = function (array $payload): array {
            $ids = $this->idsPorDescricao($payload);
            $comparaveis = [];
            foreach (['Vestido linho 100', 'Vestido linho 120', 'Vestido linho 140', 'Vestido linho 160', 'Vestido linho 110'] as $descricao) {
                $comparaveis[] = ['id' => $ids[$descricao], 'justificativa' => 'ok'];
            }
            $comparaveis[] = ['id' => $ids['Vestido linho 100'], 'justificativa' => 'repetida'];
            $comparaveis[] = ['id' => 'zzzzzz', 'justificativa' => 'inventada'];
            $comparaveis[] = ['id' => 123, 'justificativa' => 'não é texto'];
            $comparaveis[] = 'lixo';

            return ['comparaveis' => $comparaveis];
        };

        $resposta = $this->consultar()->assertOk();

        $resposta->assertJsonPath('disponivel', true)->assertJsonPath('n_pecas', 5)->assertJsonPath('n_lojas', 4);
        $this->assertSame(
            ['Vestido linho 100', 'Vestido linho 120', 'Vestido linho 140', 'Vestido linho 160', 'Vestido linho 110'],
            array_column($resposta->json('pecas'), 'descricao')
        );
    }

    public function test_justificativa_longa_e_cortada_e_o_maximo_de_escolhas_e_respeitado(): void
    {
        config(['comparacao_peca.maximo_escolhas' => 5]);
        $this->escolherTodas(str_repeat('a', 300));

        $resposta = $this->consultar()->assertOk();

        $resposta->assertJsonPath('n_pecas', 5);
        $this->assertSame(160, mb_strlen($resposta->json('pecas.0.justificativa')));
    }

    public function test_resposta_fora_do_formato_vira_erro_ia(): void
    {
        $this->escolha = fn () => ['outra_coisa' => []];

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'erro_ia']);
    }

    public function test_excecao_do_provedor_vira_erro_ia_e_nao_500(): void
    {
        $this->escolha = fn () => throw new RuntimeException('timeout');

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'erro_ia']);
    }

    public function test_erro_ia_nao_fica_no_cache(): void
    {
        $this->escolha = fn () => throw new RuntimeException('timeout');
        $this->consultar()->assertJsonPath('motivo', 'erro_ia');

        $this->escolherTodas();
        $this->consultar()->assertJsonPath('disponivel', true);

        $this->assertCount(2, $this->chamadas);
    }

    // ─── mínimos ─────────────────────────────────────────────────────────

    public function test_cinco_pecas_de_tres_lojas_formam_amostra(): void
    {
        $this->escolherDescricoes(['Vestido linho 100', 'Vestido linho 110', 'Vestido linho 120', 'Vestido linho 130', 'Vestido linho 140']);

        $this->consultar()->assertOk()
            ->assertJsonPath('disponivel', true)
            ->assertJsonPath('n_pecas', 5)
            ->assertJsonPath('n_lojas', 3)
            ->assertJsonPath('preco.p25', 110)
            ->assertJsonPath('preco.mediana', 120)
            ->assertJsonPath('preco.p75', 130);
    }

    public function test_quatro_pecas_nao_formam_amostra(): void
    {
        $this->escolherDescricoes(['Vestido linho 100', 'Vestido linho 120', 'Vestido linho 140', 'Vestido linho 160']);

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'amostra_insuficiente']);
    }

    public function test_cinco_pecas_de_duas_lojas_nao_formam_amostra(): void
    {
        $this->catalogo([
            'loja-96' => [['Vestido linho 170', 170], ['Vestido linho 180', 180]],
        ]);
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository($this->pasta));
        $this->escolherDescricoes(['Vestido linho 100', 'Vestido linho 110', 'Vestido linho 120', 'Vestido linho 130', 'Vestido linho 170']);
        // 100 e 110 da loja-91, 120 e 130 da loja-92: com 170 (loja-96) são 3 lojas.
        $this->consultar()->assertJsonPath('n_lojas', 3);

        $this->escolherDescricoes(['Vestido linho 100', 'Vestido linho 110', 'Vestido linho 120', 'Vestido linho 130']);
        $this->produto->update(['nome' => 'Vestido midi de linho cru']);

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'amostra_insuficiente']);
    }

    public function test_nenhuma_peca_escolhida_e_amostra_insuficiente(): void
    {
        $this->escolherDescricoes([]);

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'amostra_insuficiente']);
    }

    public function test_categoria_com_candidatas_de_menos_de_tres_lojas_nao_chama_a_ia(): void
    {
        $saias = CategoriaPai::create(['nome' => 'Saias', 'slug' => 'saias']);
        $sub = SubCategoria::create(['categoria_pai_id' => $saias->id, 'nome' => 'Geral', 'slug' => 'saias-geral']);
        $this->produto->categoria->update(['sub_categoria_id' => $sub->id]);

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'amostra_insuficiente']);
        $this->assertSame([], $this->chamadas);
    }

    public function test_categoria_sem_classificacao_nao_chama_a_ia(): void
    {
        $this->produto->categoria->update(['sub_categoria_id' => null]);

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'amostra_insuficiente']);
        $this->assertSame([], $this->chamadas);
    }

    // ─── cache ───────────────────────────────────────────────────────────

    public function test_mesma_peca_usa_o_cache_e_nao_chama_a_ia_de_novo(): void
    {
        $primeira = $this->consultar()->assertOk()->json();
        $segunda = $this->consultar()->assertOk()->json();

        $this->assertSame($primeira, $segunda);
        $this->assertCount(1, $this->chamadas);
    }

    public function test_cache_muda_com_a_descricao(): void
    {
        $this->consultar();
        $this->produto->update(['nome' => 'Vestido longo de linho']);
        $this->consultar();
        $this->consultar();

        $this->assertCount(2, $this->chamadas, 'Descrição nova deveria chamar a IA (uma vez).');
    }

    public function test_cache_muda_com_a_versao_dos_catalogos(): void
    {
        // O catálogo é lido uma vez por processo (muda com o deploy): aqui,
        // um serviço novo por versão, chamado direto.
        $comparar = fn () => app(ComparacaoPecaService::class)->compararProduto($this->produto->fresh());

        $comparar();
        $comparar();
        $this->assertCount(1, $this->chamadas);

        $this->catalogo(['loja-96' => [['Vestido linho 170', 170]]]);
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository($this->pasta));
        $comparar();
        $comparar();

        $this->assertCount(2, $this->chamadas, 'Catálogo novo deveria chamar a IA (uma vez).');
    }

    public function test_cache_desligado_chama_a_ia_toda_vez(): void
    {
        config(['comparacao_peca.cache' => false]);

        $this->consultar();
        $this->consultar();

        $this->assertCount(2, $this->chamadas);
    }

    public function test_amostra_insuficiente_vinda_da_ia_fica_no_cache(): void
    {
        $this->escolherDescricoes([]);

        $this->consultar()->assertJsonPath('motivo', 'amostra_insuficiente');
        $this->consultar()->assertJsonPath('motivo', 'amostra_insuficiente');

        $this->assertCount(1, $this->chamadas);
    }

    // ─── candidatas ──────────────────────────────────────────────────────

    public function test_selecao_das_candidatas_e_da_categoria_pai_com_genero_compativel_primeiro(): void
    {
        $descricoes = array_column(app(ComparacaoPecaService::class)->candidatas('Vestidos', 'Geral', 'feminino'), 'descricao');

        $this->assertNotContains('Saia plissada', $descricoes);
        $this->assertSame('Vestido infantil', end($descricoes), 'Gênero incompatível deveria vir por último.');
        // Uma peça de cada loja por vez.
        $this->assertSame(['Vestido linho 100', 'Vestido linho 120', 'Vestido linho 140', 'Vestido linho 160', 'Vestido linho 110'], array_slice($descricoes, 0, 5));
    }

    public function test_candidatas_vao_para_a_ia_em_ordem_fixa_por_sub_categoria_e_descricao(): void
    {
        config(['comparacao_peca.cache' => false]);

        $this->consultar();
        $this->consultar();

        [$primeira, $segunda] = $this->chamadas;
        $this->assertSame(
            ['Vestido infantil', 'Vestido linho 100', 'Vestido linho 110', 'Vestido linho 120', 'Vestido linho 130', 'Vestido linho 140', 'Vestido linho 150', 'Vestido linho 160'],
            array_column($primeira['candidatas'], 'descricao')
        );
        $this->assertSame(array_column($primeira['candidatas'], 'descricao'), array_column($segunda['candidatas'], 'descricao'));
        $this->assertNotSame(array_column($primeira['candidatas'], 'id'), array_column($segunda['candidatas'], 'id'), 'Os identificadores deveriam mudar.');
    }

    public function test_no_catalogo_real_a_ordem_enviada_e_por_sub_categoria_e_descricao(): void
    {
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository());
        $servico = app(ComparacaoPecaService::class);

        $ordenadas = $servico->ordemFixa($servico->candidatas('Casacos', 'Coletes', null));
        $chaves = array_map(fn ($p) => [mb_strtolower($p['sub_categoria']), mb_strtolower($p['descricao'])], $ordenadas);
        $esperadas = $chaves;
        sort($esperadas);

        $this->assertCount(60, $ordenadas);
        $this->assertSame($esperadas, $chaves);
        $this->assertSame('Casacos e jaquetas', $ordenadas[0]['sub_categoria']);
        $this->assertSame('Coletes', end($ordenadas)['sub_categoria']);
    }

    public function test_no_catalogo_real_no_maximo_60_candidatas_com_a_sub_categoria_igual_primeiro(): void
    {
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository());
        $servico = app(ComparacaoPecaService::class);

        $camisetas = $servico->candidatas('Camisetas e tops', 'Geral', 'feminino');
        $this->assertCount(60, $camisetas);
        $this->assertGreaterThanOrEqual(10, count(array_unique(array_column($camisetas, 'loja'))));

        $coletes = $servico->candidatas('Casacos', 'Coletes', null);
        $subs = array_column($coletes, 'sub_categoria');
        $this->assertSame(array_fill(0, 9, 'Coletes'), array_slice($subs, 0, 9));
        $this->assertNotContains('Coletes', array_slice($subs, 9));
    }

    // ─── provedores reais, com HTTP falso ────────────────────────────────

    public function test_anthropic_usa_o_mesmo_modelo_e_parametros_da_precificacao(): void
    {
        config(['services.ia_provider' => 'anthropic', 'services.anthropic.key' => 'chave-ficticia']);
        $this->app->forgetInstance(ComparacaoPecaIaInterface::class);
        $this->app->offsetUnset(ComparacaoPecaIaInterface::class);
        (new \App\Providers\AppServiceProvider($this->app))->register();
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository($this->pasta));

        Http::fake(['api.anthropic.com/*' => function (HttpRequest $request) {
            $payload = json_decode($request['messages'][0]['content'], true);
            $comparaveis = array_map(
                fn ($c) => ['id' => $c['id'], 'justificativa' => 'mesmo tecido'],
                array_slice($payload['candidatas'], 0, 7)
            );

            return Http::response([
                'content' => [['type' => 'text', 'text' => json_encode(['comparaveis' => $comparaveis])]],
                'stop_reason' => 'end_turn',
            ]);
        }]);

        $this->consultar()->assertOk()->assertJsonPath('disponivel', true)->assertJsonPath('n_pecas', 7);

        Http::assertSent(function (HttpRequest $request) {
            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->hasHeader('anthropic-version', '2023-06-01')
                && $request['model'] === 'claude-haiku-4-5'
                && $request['temperature'] === 0.0
                && $request['max_tokens'] === 1024
                && $request['output_config']['format']['type'] === 'json_schema'
                && $request['output_config']['format']['schema']['additionalProperties'] === false;
        });
    }

    public function test_anthropic_fora_do_ar_vira_erro_ia(): void
    {
        Sleep::fake();
        config(['services.ia_provider' => 'anthropic', 'services.anthropic.key' => 'chave-ficticia']);
        $this->app->offsetUnset(ComparacaoPecaIaInterface::class);
        (new \App\Providers\AppServiceProvider($this->app))->register();
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository($this->pasta));

        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'overloaded'], 529)]);

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'erro_ia']);
    }

    public function test_sem_chave_da_anthropic_vira_erro_ia(): void
    {
        config(['services.ia_provider' => 'anthropic', 'services.anthropic.key' => null]);
        $this->app->offsetUnset(ComparacaoPecaIaInterface::class);
        (new \App\Providers\AppServiceProvider($this->app))->register();
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository($this->pasta));

        $this->consultar()->assertOk()->assertExactJson(['disponivel' => false, 'motivo' => 'erro_ia']);
        Http::assertNothingSent();
    }

    public function test_gemini_usa_o_mesmo_modelo_e_temperatura_da_precificacao(): void
    {
        config(['services.ia_provider' => 'gemini', 'services.gemini.api_key' => 'chave-ficticia', 'services.gemini.model' => 'gemini-flash-latest']);
        $this->app->offsetUnset(ComparacaoPecaIaInterface::class);
        (new \App\Providers\AppServiceProvider($this->app))->register();
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository($this->pasta));

        Http::fake(['generativelanguage.googleapis.com/*' => function (HttpRequest $request) {
            $payload = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $comparaveis = array_map(fn ($c) => ['id' => $c['id'], 'justificativa' => 'ok'], array_slice($payload['candidatas'], 0, 7));

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['comparaveis' => $comparaveis])]]]]]]);
        }]);

        $this->consultar()->assertOk()->assertJsonPath('n_pecas', 7);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'gemini-flash-latest:generateContent')
            && $request['generationConfig']['temperature'] === 0.0
            && $request['generationConfig']['responseMimeType'] === 'application/json');
    }

    // ─── comando de estabilidade ─────────────────────────────────────────

    public function test_comando_de_estabilidade_recusa_passar_do_teto_de_chamadas(): void
    {
        $this->artisan('comparacao-peca:estabilidade', ['--pecas' => 11, '--rodadas' => 3])
            ->assertFailed();

        $this->assertSame([], $this->chamadas);
    }

    public function test_comando_de_estabilidade_roda_sem_cache_e_grava_o_relatorio(): void
    {
        config(['comparacao_peca.enabled' => false]);
        $saida = $this->pasta.DIRECTORY_SEPARATOR.'relatorio.md';

        $this->artisan('comparacao-peca:estabilidade', [
            '--email' => $this->loja->user->email,
            '--rodadas' => 3,
            '--saida' => $saida,
        ])->expectsConfirmation('Fazer as chamadas reais?', 'yes')->assertSuccessful();

        $this->assertCount(3, $this->chamadas, 'Sem cache: uma chamada por rodada.');
        $relatorio = (string) file_get_contents($saida);
        $this->assertStringContainsString('| Vestido midi de linho | Vestidos › Geral | 7 | 7 | 1,00 |', $relatorio);
        $this->assertStringContainsString('| Vestido linho 100 | 100.00 |', $relatorio);
        $this->assertStringContainsString('Média do Jaccard (1 peças, sem as recusadas): **1,00**. Abaixo de 0,40: nenhuma. Critério (média ≥ 0,60 e nenhuma abaixo de 0,40): **APROVADO**.', $relatorio);
    }

    public function test_comando_deixa_a_peca_recusada_fora_da_media_e_reprova_sem_peca_avaliada(): void
    {
        $this->escolherDescricoes([]);
        $saida = $this->pasta.DIRECTORY_SEPARATOR.'relatorio.md';

        $this->artisan('comparacao-peca:estabilidade', [
            '--email' => $this->loja->user->email, '--rodadas' => 3, '--saida' => $saida, '--confirmar' => true,
        ])->assertSuccessful();

        $relatorio = (string) file_get_contents($saida);
        $this->assertStringContainsString('| Vestido midi de linho | Vestidos › Geral | 0 | 0 | - (recusada) |', $relatorio);
        $this->assertStringContainsString('Média do Jaccard (0 peças, sem as recusadas): **-**.', $relatorio);
        $this->assertStringContainsString('**REPROVADO**', $relatorio);
    }

    public function test_comando_soma_os_tokens_da_anthropic(): void
    {
        $this->usarAnthropic();
        Http::fake(['api.anthropic.com/*' => function (HttpRequest $request) {
            $payload = json_decode($request['messages'][0]['content'], true);

            return Http::response([
                'content' => [['type' => 'text', 'text' => json_encode(['comparaveis' => array_map(
                    fn ($c) => ['id' => $c['id'], 'justificativa' => 'ok'], array_slice($payload['candidatas'], 0, 7)
                )])]],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 100, 'output_tokens' => 40],
            ]);
        }]);
        $saida = $this->pasta.DIRECTORY_SEPARATOR.'relatorio.md';

        $this->artisan('comparacao-peca:estabilidade', [
            '--email' => $this->loja->user->email, '--rodadas' => 3, '--saida' => $saida, '--confirmar' => true,
        ])->assertSuccessful();

        Http::assertSentCount(3);
        $relatorio = (string) file_get_contents($saida);
        $this->assertStringContainsString('3 requisições HTTP enviadas ao provedor (teto 30). Tokens: 300 de entrada, 120 de saída.', $relatorio);
        $this->assertStringContainsString('| 100 / 40 |', $relatorio);
    }

    public function test_teto_do_comando_conta_as_novas_tentativas_e_nao_passa(): void
    {
        Sleep::fake();
        $this->usarAnthropic();
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'overloaded'], 529)]);
        $saida = $this->pasta.DIRECTORY_SEPARATOR.'relatorio.md';

        // 1 peça × 3 rodadas cabe no teto de 4, mas cada rodada tenta 3 vezes.
        $this->artisan('comparacao-peca:estabilidade', [
            '--email' => $this->loja->user->email, '--pecas' => 1, '--rodadas' => 3, '--maximo-chamadas' => 4,
            '--saida' => $saida, '--confirmar' => true,
        ])->assertSuccessful();

        Http::assertSentCount(4);
        $this->assertStringContainsString('4 requisições HTTP enviadas ao provedor (teto 4), execução interrompida no teto.', (string) file_get_contents($saida));
    }

    private function usarAnthropic(): void
    {
        config(['services.ia_provider' => 'anthropic', 'services.anthropic.key' => 'chave-ficticia']);
        $this->app->offsetUnset(ComparacaoPecaIaInterface::class);
        (new \App\Providers\AppServiceProvider($this->app))->register();
        $this->app->instance(CatalogoPecasRepository::class, new CatalogoPecasRepository($this->pasta));
    }

    // ─── apoio ───────────────────────────────────────────────────────────

    private function consultar(?string $produtoId = null): TestResponse
    {
        return $this->getJson('/api/mercado/pecas-comparaveis?produto_id='.($produtoId ?? $this->produto->id));
    }

    /**
     * Grava um JSON por loja na pasta temporária.
     *
     * @param  array<string, array<int, array{0: string, 1: float, 2?: string, 3?: string}>>  $lojas
     */
    private function catalogo(array $lojas): void
    {
        foreach ($lojas as $loja => $pecas) {
            file_put_contents($this->pasta.DIRECTORY_SEPARATOR.$loja.'.json', json_encode([
                'loja' => $loja,
                'nome_ficticio' => 'Loja Teste Mapeada',
                'pecas' => array_map(fn (array $p) => [
                    'descricao' => $p[0],
                    'categoria_pai' => $p[2] ?? 'Vestidos',
                    'sub_categoria' => 'Geral',
                    'genero' => $p[3] ?? 'feminino',
                    'preco' => $p[1],
                ], $pecas),
            ], JSON_UNESCAPED_UNICODE));
        }
    }

    private function provedorFalso(): ComparacaoPecaIaInterface
    {
        $teste = $this;

        return new class($teste) implements ComparacaoPecaIaInterface
        {
            public function __construct(private ComparacaoPecaTest $teste) {}

            public function selecionarComparaveis(array $payload): array
            {
                return $this->teste->responder($payload);
            }

            public function identificador(): string
            {
                return 'falso';
            }
        };
    }

    /** Chamado pelo provedor falso. */
    public function responder(array $payload): array
    {
        $this->chamadas[] = $payload;

        return ($this->escolha)($payload);
    }

    /** Escolhe todas as peças adultas (os sete "Vestido linho"). */
    private function escolherTodas(string $justificativa = 'mesmo tecido'): void
    {
        $this->escolha = fn (array $payload) => ['comparaveis' => array_values(array_map(
            fn ($c) => ['id' => $c['id'], 'justificativa' => $justificativa],
            array_filter($payload['candidatas'], fn ($c) => str_starts_with($c['descricao'], 'Vestido linho'))
        ))];
    }

    /** @param  string[]  $descricoes */
    private function escolherDescricoes(array $descricoes): void
    {
        $this->escolha = function (array $payload) use ($descricoes): array {
            $ids = $this->idsPorDescricao($payload);

            return ['comparaveis' => array_map(fn ($d) => ['id' => $ids[$d], 'justificativa' => 'ok'], $descricoes)];
        };
    }

    /** @return array<string, string> descrição → identificador desta requisição */
    private function idsPorDescricao(array $payload): array
    {
        return array_column($payload['candidatas'], 'id', 'descricao');
    }
}
