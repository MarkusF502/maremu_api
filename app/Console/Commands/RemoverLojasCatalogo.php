<?php

namespace App\Console\Commands;

use App\Support\CatalogoMapeado\LojasDoCatalogo;
use App\Support\CatalogoMapeado\SessaoSomenteLeitura;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reversão do CatalogoMapeadoSeeder: remove só as lojas demo com usuário no
 * domínio catalogo.maremu.demo e tudo o que pende delas (produtos, estoque, vendas,
 * métricas, categorias, canais, logs, tokens e os próprios usuários), numa
 * transação. Nenhuma outra loja é tocada.
 *
 * Não desfaz a sincronização da taxonomia nem as métricas que o job recalculou
 * para as outras lojas: essas são derivadas e o job diário as refaz.
 *
 * Sem --force mostra o que sairia e pede confirmação. --dry-run só conta, em
 * sessão somente leitura.
 */
class RemoverLojasCatalogo extends Command
{
    protected $signature = 'catalogo:remover-lojas
        {--dry-run : Só mostra o que seria apagado, sem apagar}
        {--force : Não pede confirmação}';

    protected $description = 'Remove só as lojas do catálogo mapeado (@catalogo.maremu.demo) e o que pende delas';

    public function handle(): int
    {
        if ($this->laravel->configurationIsCached()) {
            $this->error('A configuração está em cache: rode php artisan config:clear e repita.');

            return self::FAILURE;
        }

        $this->line(sprintf('Ambiente: %s · banco: %s em %s',
            $this->laravel->environment(),
            DB::connection()->getDatabaseName(),
            config('database.connections.'.DB::getDefaultConnection().'.host') ?? '-'));

        $dryRun = (bool) $this->option('dry-run');
        $sessao = $dryRun ? new SessaoSomenteLeitura(DB::connection()) : null;
        $sessao?->entrar();

        try {
            $previsto = LojasDoCatalogo::contar();
            $outras = DB::table('lojas')->count() - $previsto['lojas'];
        } finally {
            $sessao?->sair();
        }

        $this->table(['tabela', 'linhas a apagar'], collect($previsto)->map(fn ($n, $t) => [$t, $n])->values()->all());
        $this->line("Lojas que ficam intactas: {$outras}");

        if ($dryRun) {
            $this->info('--dry-run: nada foi apagado.');

            return self::SUCCESS;
        }

        if (array_sum($previsto) === 0) {
            $this->info('Não há lojas do catálogo mapeado neste banco. Nada a fazer.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Apagar {$previsto['lojas']} lojas do catálogo mapeado e o que pende delas?")) {
            $this->warn('Cancelado. Nada foi apagado.');

            return self::FAILURE;
        }

        $apagadas = LojasDoCatalogo::remover();

        $this->table(['tabela', 'linhas apagadas'], collect($apagadas)->map(fn ($n, $t) => [$t, $n])->values()->all());
        $this->info('Lojas restantes: '.DB::table('lojas')->count()." (antes da remoção, fora o catálogo: {$outras}).");

        return self::SUCCESS;
    }
}
