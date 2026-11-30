<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Origem dos dados de cada loja. A camada 3 compara uma loja só com lojas
     * da MESMA origem: `is_demo` sozinho juntava as lojas sintéticas do
     * DemoSeeder com as do catálogo mapeado (preços reais de catálogos).
     *
     *   real              loja cadastrada por um lojista;
     *   demo_sintetico    DemoSeeder, usuários em @maremu.demo;
     *   catalogo_mapeado  CatalogoMapeadoSeeder, usuários em @catalogo.maremu.demo.
     *
     * `entra_na_amostra = false` tira a loja da amostra de qualquer outra loja
     * (ela continua vendo a própria faixa). Serve para uma loja consulente de
     * apresentação, cujos dados não podem mexer em faixa nenhuma.
     *
     * As duas colunas ficam fora de `$fillable`, como `is_demo`: nenhuma rota as
     * altera. Em PostgreSQL o `enum` do Laravel vira varchar com CHECK (não cria
     * tipo), então ampliar a lista depois é trocar a constraint, sem ALTER TYPE.
     */
    private const DOMINIO_DEMO = 'maremu.demo';

    private const DOMINIO_CATALOGO = 'catalogo.maremu.demo';

    public function up(): void
    {
        Schema::table('lojas', function (Blueprint $table) {
            $table->enum('origem_dados', ['real', 'demo_sintetico', 'catalogo_mapeado'])
                ->default('real')
                ->after('is_demo');
            $table->boolean('entra_na_amostra')->default(true)->after('origem_dados');

            // A camada 3 filtra sempre por origem e posicionamento juntos.
            $table->index(['origem_dados', 'posicionamento'], 'ix_lojas_origem_posicionamento');
        });

        $this->preencher();
    }

    /**
     * Preenche as lojas que já existem. O "@" antes do domínio separa
     * @maremu.demo de @catalogo.maremu.demo. Loja demo (is_demo = true) fora
     * dos dois domínios vira `demo_sintetico`, e não `real`: antes desta
     * migração ela já ficava fora da amostra das lojas reais, e continua fora.
     */
    private function preencher(): void
    {
        $doDominio = fn (string $dominio) => DB::table('users')
            ->select('id')
            ->whereRaw('LOWER(email) LIKE ?', ['%@'.$dominio]);

        DB::table('lojas')
            ->whereIn('user_id', $doDominio(self::DOMINIO_CATALOGO))
            ->update(['origem_dados' => 'catalogo_mapeado', 'is_demo' => true]);

        DB::table('lojas')
            ->whereIn('user_id', $doDominio(self::DOMINIO_DEMO))
            ->update(['origem_dados' => 'demo_sintetico', 'is_demo' => true]);

        DB::table('lojas')
            ->where('is_demo', true)
            ->where('origem_dados', 'real')
            ->update(['origem_dados' => 'demo_sintetico']);
    }

    public function down(): void
    {
        Schema::table('lojas', function (Blueprint $table) {
            $table->dropIndex('ix_lojas_origem_posicionamento');
            $table->dropColumn(['origem_dados', 'entra_na_amostra']);
        });
    }
};
