<?php

namespace Tests\Feature;

use App\Models\Loja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Migração 2026_11_30_000000: lojas.origem_dados e lojas.entra_na_amostra,
 * com o preenchimento das lojas que já existem.
 */
class OrigemDadosLojaMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRACAO = 'migrations/2026_11_30_000000_add_origem_dados_to_lojas_table.php';

    private function migracao(): object
    {
        return require database_path(self::MIGRACAO);
    }

    /** Loja gravada como antes da migração: sem as duas colunas. */
    private function lojaAntiga(string $email, bool $isDemo): string
    {
        $userId = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $userId,
            'name' => 'Lojista',
            'email' => $email,
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $id = (string) Str::uuid();

        DB::table('lojas')->insert([
            'id' => $id,
            'user_id' => $userId,
            'nome' => 'Loja '.$email,
            'posicionamento' => 'premium',
            'is_demo' => $isDemo,
            'regime_tributario' => 'simples_nacional',
            'faturamento_medio_mensal' => 20000,
            'custo_fixo_mensal' => 3000,
            'margem_lucro_desejada' => 0.3,
            'aliquota_efetiva' => 0.06,
            'volume_vendas_esperado' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_preenche_a_origem_pelo_dominio_e_mantem_is_demo_coerente(): void
    {
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('lojas', 'origem_dados'));

        $ids = [
            'sintetica' => $this->lojaAntiga('m01@maremu.demo', true),
            'catalogo' => $this->lojaAntiga('loja-01@catalogo.maremu.demo', true),
            // Domínio do seeder, mas gravada sem is_demo: a migração corrige.
            'catalogo_sem_flag' => $this->lojaAntiga('loja-02@CATALOGO.maremu.demo', false),
            'real' => $this->lojaAntiga('lojista@exemplo.test', false),
            // Termina igual, mas sem o "@" antes: não é do DemoSeeder.
            'parecida' => $this->lojaAntiga('lojista@xmaremu.demo', false),
            // Demo de outro domínio: já ficava fora da amostra das reais.
            'demo_outro_dominio' => $this->lojaAntiga('teste@outro.test', true),
        ];

        $this->migracao()->up();

        $esperado = [
            'sintetica' => ['demo_sintetico', true],
            'catalogo' => ['catalogo_mapeado', true],
            'catalogo_sem_flag' => ['catalogo_mapeado', true],
            'real' => ['real', false],
            'parecida' => ['real', false],
            'demo_outro_dominio' => ['demo_sintetico', true],
        ];

        foreach ($esperado as $caso => [$origem, $isDemo]) {
            $loja = DB::table('lojas')->where('id', $ids[$caso])->first();
            $this->assertSame($origem, $loja->origem_dados, $caso);
            $this->assertSame($isDemo, (bool) $loja->is_demo, $caso);
            $this->assertTrue((bool) $loja->entra_na_amostra, $caso);
        }
    }

    public function test_loja_nova_nasce_real_e_dentro_da_amostra(): void
    {
        $loja = Loja::factory()->create();

        $this->assertSame('real', $loja->origem_dados);
        $this->assertTrue($loja->entra_na_amostra);
        $this->assertSame('real', $loja->fresh()->origem_dados);
        $this->assertTrue($loja->fresh()->entra_na_amostra);
        $this->assertFalse((bool) $loja->fresh()->is_demo);
    }

    public function test_definir_origem_mantem_is_demo_coerente(): void
    {
        $loja = Loja::factory()->make();

        $this->assertTrue($loja->definirOrigem('catalogo_mapeado')->is_demo);
        $this->assertTrue($loja->definirOrigem('demo_sintetico')->is_demo);
        $this->assertFalse($loja->definirOrigem('real')->is_demo);

        $this->expectException(\InvalidArgumentException::class);
        $loja->definirOrigem('inventada');
    }

    public function test_origem_e_amostra_nao_sao_preenchiveis_por_rota(): void
    {
        $loja = new Loja(['origem_dados' => 'catalogo_mapeado', 'entra_na_amostra' => false, 'nome' => 'X']);

        $this->assertSame('real', $loja->origem_dados);
        $this->assertTrue($loja->entra_na_amostra);
    }

    public function test_banco_recusa_origem_fora_da_lista(): void
    {
        $loja = Loja::factory()->create();

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('lojas')->where('id', $loja->id)->update(['origem_dados' => 'inventada']);
    }

    public function test_down_remove_as_colunas(): void
    {
        $this->migracao()->down();

        $this->assertFalse(Schema::hasColumn('lojas', 'origem_dados'));
        $this->assertFalse(Schema::hasColumn('lojas', 'entra_na_amostra'));
        $this->assertTrue(Schema::hasColumn('lojas', 'is_demo'));

        $this->migracao()->up();
        $this->assertTrue(Schema::hasColumn('lojas', 'origem_dados'));
    }
}
