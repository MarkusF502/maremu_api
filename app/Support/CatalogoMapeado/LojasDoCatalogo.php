<?php

namespace App\Support\CatalogoMapeado;

use App\Models\User;
use Closure;
use Database\Seeders\CatalogoMapeadoSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delimita as lojas do catálogo mapeado e tudo o que pende delas.
 *
 * Uma loja é do catálogo mapeado quando é demo (`is_demo = true`) e o usuário
 * dono tem e-mail no domínio reservado (`@catalogo.maremu.demo`). O "@" antes
 * do domínio deixa de fora qualquer outro domínio que termine igual.
 *
 * Usado pelo CatalogoMapeadoSeeder (antes de recriar) e pelo comando
 * `catalogo:remover-lojas` (reversão). `contar()` só faz SELECT.
 */
final class LojasDoCatalogo
{
    public const DOMINIO = CatalogoMapeadoSeeder::DOMINIO;

    /** Ids das lojas do catálogo mapeado (subconsulta). */
    public static function lojas(): Builder
    {
        return DB::table('lojas')
            ->join('users', 'users.id', '=', 'lojas.user_id')
            ->where('lojas.is_demo', true)
            ->where('users.email', 'like', '%@'.self::DOMINIO)
            ->select('lojas.id');
    }

    /**
     * Ids dos usuários do domínio reservado (subconsulta), com ou sem loja.
     *
     * Fica de fora o usuário que tenha alguma loja real (`is_demo = false`):
     * apagá-lo apagaria a loja em cascata. Isso não deve existir; a verificação
     * de produção conta esse caso à parte.
     */
    public static function usuarios(): Builder
    {
        return self::usuariosDoDominio()->select('users.id');
    }

    /** Usuários do domínio reservado sem loja real, ainda sem select. */
    private static function usuariosDoDominio(): Builder
    {
        return DB::table('users')
            ->where('users.email', 'like', '%@'.self::DOMINIO)
            ->whereNotExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('lojas as real')
                ->whereColumn('real.user_id', 'users.id')
                ->where('real.is_demo', false));
    }

    /**
     * O que sai, em ordem de dependência: tabela => consulta das linhas.
     * As subconsultas são refeitas a cada passo: a lista de ids nunca vai
     * inteira como parâmetro.
     *
     * @return array<string, Closure(): Builder>
     */
    public static function plano(): array
    {
        $lojas = fn () => self::lojas();
        $usuarios = fn () => self::usuarios();
        $produtos = fn () => DB::table('produtos')->select('id')->whereIn('loja_id', $lojas());
        $pedidos = fn () => DB::table('pedidos')->select('id')->whereIn('loja_id', $lojas());
        $categorias = fn () => DB::table('categorias')->select('id')->whereIn('loja_id', $lojas());

        $plano = [
            'itens_pedido' => fn () => DB::table('itens_pedido')
                ->where(fn (Builder $q) => $q->whereIn('pedido_id', $pedidos())->orWhereIn('produto_id', $produtos())),
            'pedidos' => fn () => DB::table('pedidos')->whereIn('loja_id', $lojas()),
            'metricas_categoria_loja' => fn () => DB::table('metricas_categoria_loja')
                ->where(fn (Builder $q) => $q->whereIn('loja_id', $lojas())->orWhereIn('categoria_id', $categorias())),
            'logs_sugestao_ia' => fn () => DB::table('logs_sugestao_ia')->whereIn('produto_id', $produtos()),
            'entradas' => fn () => DB::table('entradas')
                ->where(fn (Builder $q) => $q->whereIn('loja_id', $lojas())->orWhereIn('produto_id', $produtos())),
            'variantes_produto' => fn () => DB::table('variantes_produto')->whereIn('produto_id', $produtos()),
            'produtos' => fn () => DB::table('produtos')->whereIn('loja_id', $lojas()),
            'categorias' => fn () => DB::table('categorias')->whereIn('loja_id', $lojas()),
            'canais_venda_loja' => fn () => DB::table('canais_venda_loja')->whereIn('loja_id', $lojas()),
            'logs_onboarding_ia' => fn () => DB::table('logs_onboarding_ia')
                ->where(fn (Builder $q) => $q->whereIn('loja_id', $lojas())->orWhereIn('user_id', $usuarios())),
            // Sem subconsulta na própria tabela apagada (o MySQL recusa).
            'lojas' => fn () => DB::table('lojas')
                ->where('is_demo', true)
                ->whereIn('user_id', DB::table('users')->select('id')->where('email', 'like', '%@'.self::DOMINIO)),
            'personal_access_tokens' => fn () => DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->whereIn('tokenable_id', $usuarios()),
            'password_reset_tokens' => fn () => DB::table('password_reset_tokens')
                ->where('email', 'like', '%@'.self::DOMINIO),
            'users' => fn () => self::usuariosDoDominio(),
        ];

        // password_reset_tokens é da instalação padrão do Laravel; num banco
        // sem ela não há o que apagar.
        if (! Schema::hasTable('password_reset_tokens')) {
            unset($plano['password_reset_tokens']);
        }

        return $plano;
    }

    /**
     * Quantas linhas cada passo apagaria. Só SELECT.
     *
     * @return array<string, int>
     */
    public static function contar(): array
    {
        return array_map(fn (Closure $consulta) => $consulta()->count(), self::plano());
    }

    /**
     * Apaga as lojas do catálogo mapeado e o que pende delas, numa transação.
     *
     * @return array<string, int> linhas apagadas por tabela
     */
    public static function remover(): array
    {
        return DB::transaction(function () {
            $apagadas = [];
            foreach (self::plano() as $tabela => $consulta) {
                $apagadas[$tabela] = $consulta()->delete();
            }

            return $apagadas;
        });
    }
}
