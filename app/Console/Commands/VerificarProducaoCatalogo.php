<?php

namespace App\Console\Commands;

use App\Support\CatalogoMapeado\ReferenciaDaSimulacao;
use App\Support\CatalogoMapeado\RetratoDoMundoDemo;
use App\Support\CatalogoMapeado\SessaoSomenteLeitura;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Verificação de produção, só de leitura, antes de cadastrar as lojas do
 * catálogo mapeado.
 *
 * Antes da primeira consulta a sessão do banco passa a ser somente leitura
 * (SET SESSION ... READ ONLY no Postgres e no MySQL, PRAGMA query_only no
 * SQLite): qualquer escrita, por engano, seria recusada pelo próprio banco.
 * Depois disso só há SELECT. Não usa cache nem fila e não grava arquivo,
 * a não ser o JSON pedido com --salvar, que tem de ficar fora de repositório.
 */
class VerificarProducaoCatalogo extends Command
{
    protected $signature = 'catalogo:verificar-producao
        {--referencia= : JSON da simulação (padrão: database/data/catalogos_mapeados/simulacao-camada3.json)}
        {--salvar= : Grava o retrato em JSON neste caminho, fora de qualquer repositório}
        {--linhas : Mostra o número de linhas de cada tabela}
        {--linhas-de= : Compara as linhas de cada tabela com um retrato salvo antes (conferência de backup)}
        {--desde= : Depois da gravação: exige lojas reais iguais às de um retrato salvo antes e mostra o que mudou por tabela}';

    protected $description = 'Só leitura: confere o banco antes de cadastrar as lojas do catálogo mapeado';

    /** @var string[] */
    private array $bloqueios = [];

    /** @var string[] */
    private array $avisos = [];

    public function handle(RetratoDoMundoDemo $retratista): int
    {
        if ($this->laravel->configurationIsCached()) {
            $this->error('A configuração está em cache (bootstrap/cache/config.php): o .env não seria lido e a conexão '
                .'pode não ser a que você espera. Rode php artisan config:clear e repita.');

            return self::FAILURE;
        }

        $salvar = $this->option('salvar');
        if ($salvar && ($repo = self::repositorioQueContem($salvar)) !== null) {
            $this->error("--salvar aponta para dentro de um repositório git ({$repo}). Use uma pasta privada fora de repositório.");

            return self::FAILURE;
        }

        $sessao = new SessaoSomenteLeitura(DB::connection());

        try {
            $sessao->entrar();
        } catch (Throwable $e) {
            $this->error('Não consegui abrir a conexão em modo somente leitura: '.$e->getMessage());

            return self::FAILURE;
        }

        try {
            $retrato = $this->verificar($retratista, $sessao);
        } finally {
            $sessao->sair();
        }

        if ($salvar) {
            file_put_contents($salvar, json_encode($retrato, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
            $this->line("Retrato salvo em {$salvar}");
        }

        return $this->concluir();
    }

    /** @return array<string, mixed> */
    private function verificar(RetratoDoMundoDemo $retratista, SessaoSomenteLeitura $sessao): array
    {
        $conexao = $this->conexao($sessao);

        $this->secao('2. Esquema');
        $pendentes = $retratista->migracoesPendentes();
        $this->line('Migrações pendentes em relação ao código: '.($pendentes === [] ? 'nenhuma' : count($pendentes)));
        foreach ($pendentes as $migracao) {
            $this->line("  - {$migracao}");
        }
        if ($pendentes !== []) {
            $this->bloqueios[] = 'há migrações pendentes: a produção não está no mesmo esquema do código';
        }

        $faltando = $retratista->colunasFaltando();
        $this->line('Colunas que o seeder usa e faltam no banco: '.($faltando === [] ? 'nenhuma' : ''));
        foreach ($faltando as $tabela => $colunas) {
            $this->line("  - {$tabela}: ".($colunas === ['*'] ? '(tabela inteira)' : implode(', ', $colunas)));
        }
        if ($faltando !== []) {
            $this->bloqueios[] = 'faltam tabelas ou colunas que o seeder usa';
        }

        $retrato = ['conexao' => $conexao, 'migracoes_pendentes' => $pendentes, 'colunas_faltando' => $faltando]
            + $retratista->tirar();

        $this->secao('3. Lojas por domínio de e-mail');
        $lojas = $retrato['lojas'];
        $this->table(['grupo', 'quantidade'], [
            ['lojas demo @maremu.demo (DemoSeeder)', $lojas['demo_maremu_demo']],
            ['lojas demo @catalogo.maremu.demo (catálogo mapeado)', $lojas['demo_catalogo_maremu_demo']],
            ['lojas demo de outros domínios', $lojas['demo_outros_dominios']],
            ['lojas reais (is_demo = false)', $lojas['reais']],
        ]);

        $this->secao('4. Usuários @catalogo.maremu.demo');
        $this->line("Usuários no domínio: {$lojas['usuarios_catalogo_maremu_demo']}");
        if ($lojas['usuarios_catalogo_maremu_demo'] > 0) {
            $this->avisos[] = "existem {$lojas['usuarios_catalogo_maremu_demo']} usuários @catalogo.maremu.demo: rodar o seeder de novo os apaga e recria";
        }
        if ($lojas['lojas_reais_com_usuario_do_catalogo'] > 0) {
            $this->bloqueios[] = "{$lojas['lojas_reais_com_usuario_do_catalogo']} loja(s) REAL(is) têm usuário @catalogo.maremu.demo: investigue antes de seguir";
        }
        if ($lojas['demo_outros_dominios'] > 0) {
            $this->avisos[] = "há {$lojas['demo_outros_dominios']} loja(s) demo de outro domínio: a camada 3 as compara pela origem_dados de cada uma";
        }

        $this->secao('4b. Origem dos dados (lojas.origem_dados)');
        $origens = $retrato['origens'];
        if ($origens === null) {
            $this->warn('O banco ainda não tem lojas.origem_dados / lojas.entra_na_amostra (migração pendente).');
        } else {
            $this->table(['origem', 'lojas'], collect($origens['por_origem'])->map(fn ($n, $o) => [$o, $n])->values()->all());
            $this->line("Lojas fora da amostra (entra_na_amostra = false): {$origens['fora_da_amostra']}");
            foreach ($origens['incoerencias'] as $caso => $n) {
                if ($n > 0) {
                    $this->bloqueios[] = "{$n} loja(s) com incoerência de origem: {$caso}";
                }
            }
        }

        $this->secao('5. Métricas (metricas_categoria_loja)');
        $m = $retrato['metricas'];
        $this->line('Última agregação (qualquer loja): '.($m['ultima_agregacao_qualquer_loja'] ?? 'nunca'));
        $this->line("A camada 3 só usa registros desde {$m['janela_camada3_desde']}.");
        foreach (['demo_maremu_demo' => '@maremu.demo', 'demo_catalogo_maremu_demo' => '@catalogo.maremu.demo'] as $chave => $rotulo) {
            $d = $m[$chave];
            $this->line(sprintf('  %s: %d categorias com métrica, de %s a %s; %d fora da janela',
                $rotulo, $d['categorias_com_metrica'], $d['mais_antiga'] ?? '-', $d['mais_recente'] ?? '-', $d['fora_da_janela_da_camada3']));
        }
        if ($m['demo_maremu_demo']['fora_da_janela_da_camada3'] > 0) {
            $this->avisos[] = 'há métricas do mundo demo fora da janela de 90 dias: o job de métricas não tem rodado (o seeder roda o job e as renova)';
        }
        if ($m['demo_catalogo_maremu_demo']['fora_da_janela_da_camada3'] > 0) {
            $this->avisos[] = 'há métricas do catálogo mapeado fora da janela de 90 dias: rode php artisan metricas:agregar (ou o job diário)';
        }

        $this->secao('6. Taxonomia');
        $tax = $retrato['taxonomia'];
        $this->line(sprintf('A sincronização que o seeder roda criaria %d e alteraria %d registros (ela nunca apaga).',
            count($tax['criar']), count($tax['alterar'])));
        foreach (array_merge(array_map(fn ($t) => "criar: {$t}", $tax['criar']), array_map(fn ($t) => "alterar: {$t}", $tax['alterar'])) as $linha) {
            $this->line("  - {$linha}");
        }

        $this->secao('7. Camada 3 da Loja Demo Apresentação, hoje');
        if ($retrato['consulente'] === null) {
            $this->bloqueios[] = 'a Loja Demo Apresentação não existe neste banco: rode o DemoSeeder (main) antes, ou a simulação não vale';
            $this->warn('Loja Demo Apresentação não encontrada.');
        } else {
            $c = $retrato['consulente'];
            $this->line("Posicionamento {$c['posicionamento']}, faixa {$c['faixa_faturamento']}, {$c['categorias']} categorias, {$c['produtos']} produtos.");
            $this->table(['sub-categoria', 'ela vende', 'amostra', 'preço p25 / mediana / p75', 'filtros'], self::linhasDaCamada3($retrato['camada3']));
        }

        $this->secao('7b. Camada 3 da Loja Demo Catálogo, hoje');
        if ($retrato['consulente_catalogo'] === null) {
            $this->line('Loja Demo Catálogo não existe neste banco (o CatalogoMapeadoSeeder a cria).');
        } else {
            $c = $retrato['consulente_catalogo'];
            $this->line("Origem {$c['origem_dados']}, ".($c['entra_na_amostra'] ? 'ENTRA' : 'fora').' da amostra das outras lojas, '
                ."posicionamento {$c['posicionamento']}, faixa {$c['faixa_faturamento']}, {$c['categorias']} categorias, {$c['produtos']} produtos.");
            if ($c['entra_na_amostra']) {
                $this->bloqueios[] = 'a Loja Demo Catálogo está com entra_na_amostra = true: os dados dela entrariam na faixa das lojas do catálogo';
            }
            $this->table(['sub-categoria', 'ela vende', 'amostra', 'preço p25 / mediana / p75', 'filtros'],
                self::linhasDaCamada3(array_filter($retrato['camada3_catalogo'], fn (array $l) => $l['vende'])));
        }

        $this->compararComSimulacao($retrato);

        if ($this->option('linhas') || $this->option('linhas-de') || $this->option('desde')) {
            $retrato['linhas_por_tabela'] = $retratista->linhasPorTabela();
        }
        if ($this->option('linhas') || $this->option('linhas-de')) {
            $this->compararLinhas($retrato['linhas_por_tabela']);
        }
        if ($this->option('desde')) {
            $this->compararDesde($retrato);
        }

        return $retrato;
    }

    /**
     * Depois da gravação: as lojas reais (em agregado) têm de estar iguais às do
     * retrato salvo antes; o resto mostra quantas linhas cada tabela ganhou.
     *
     * @param  array<string, mixed>  $retrato
     */
    private function compararDesde(array $retrato): void
    {
        $this->secao('10. O que mudou desde o retrato salvo');
        $arquivo = (string) $this->option('desde');
        $anterior = json_decode((string) @file_get_contents($arquivo), true);

        if (! is_array($anterior) || ! isset($anterior['reais'], $anterior['linhas_por_tabela'])) {
            $this->bloqueios[] = "{$arquivo} não é um retrato salvo com --linhas --salvar";

            return;
        }

        $this->table(['lojas reais (agregado)', 'no retrato salvo', 'agora'], collect($retrato['reais'])
            ->map(fn ($v, $k) => [$k, json_encode($anterior['reais'][$k] ?? null), json_encode($v)])->values()->all());

        if (json_encode($anterior['reais']) === json_encode($retrato['reais'])) {
            $this->info('Lojas reais: IGUAIS ao retrato salvo (cadastro, catálogo, estoque e vendas).');
        } else {
            $this->bloqueios[] = 'as lojas reais mudaram desde o retrato salvo (pode ser uso normal do app; confira antes de seguir)';
        }

        $linhas = [];
        foreach ($retrato['linhas_por_tabela'] as $tabela => $agora) {
            $antes = $anterior['linhas_por_tabela'][$tabela] ?? 0;
            if ($agora !== $antes) {
                $linhas[] = [$tabela, $antes, $agora, sprintf('%+d', $agora - $antes)];
            }
        }
        $this->table(['tabela', 'no retrato salvo', 'agora', 'diferença'], $linhas);
    }

    /** @return array<string, mixed> */
    private function conexao(SessaoSomenteLeitura $sessao): array
    {
        $nome = DB::getDefaultConnection();
        $cfg = config("database.connections.{$nome}", []);
        $url = ! empty($cfg['url']) ? parse_url($cfg['url']) : [];
        parse_str($url['query'] ?? '', $query);

        $dados = [
            'ambiente' => $this->laravel->environment(),
            'conexao' => $nome,
            'driver' => DB::connection()->getDriverName(),
            'host' => $url['host'] ?? ($cfg['host'] ?? null),
            'porta' => $url['port'] ?? ($cfg['port'] ?? null),
            'banco' => isset($url['path']) ? ltrim($url['path'], '/') : DB::connection()->getDatabaseName(),
            'usuario' => isset($url['user']) ? urldecode($url['user']) : ($cfg['username'] ?? null),
            'sslmode' => $query['sslmode'] ?? ($cfg['sslmode'] ?? null),
            'versao_servidor' => $sessao->versaoDoServidor(),
            'sessao_somente_leitura' => $sessao->confirmada(),
            'cache' => config('cache.default'),
        ];

        $this->secao('1. Ambiente e banco conectados');
        $this->table(['item', 'valor'], collect($dados)->map(fn ($v, $k) => [$k, is_bool($v) ? ($v ? 'sim' : 'não') : (string) $v])->values()->all());

        $regras = self::regrasDeConexao($dados);
        array_push($this->bloqueios, ...$regras['bloqueios']);
        array_push($this->avisos, ...$regras['avisos']);

        return $dados;
    }

    /**
     * @param  array<string, mixed>  $dados  ambiente, driver, host, sslmode, cache, sessao_somente_leitura
     * @return array{bloqueios: string[], avisos: string[]}
     */
    public static function regrasDeConexao(array $dados): array
    {
        $bloqueios = [];
        $avisos = [];

        $remoto = $dados['driver'] !== 'sqlite' && ! in_array($dados['host'], ['127.0.0.1', 'localhost', '::1', null], true);
        if ($remoto && $dados['ambiente'] !== 'production') {
            $bloqueios[] = "o banco é remoto ({$dados['host']}) mas APP_ENV é \"{$dados['ambiente']}\": use --env=production, "
                .'senão o seeder usaria a senha de desenvolvimento';
        }
        if ($dados['driver'] === 'pgsql' && $remoto && ! in_array($dados['sslmode'], ['require', 'verify-ca', 'verify-full'], true)) {
            $bloqueios[] = 'conexão remota sem SSL obrigatório: defina DB_SSLMODE=require';
        }
        if (($dados['cache'] ?? null) === 'database') {
            $avisos[] = 'CACHE_STORE=database: para rodar daqui contra a produção use CACHE_STORE=array';
        }
        if (! ($dados['sessao_somente_leitura'] ?? false)) {
            $bloqueios[] = 'não consegui confirmar a sessão somente leitura';
        }

        return ['bloqueios' => $bloqueios, 'avisos' => $avisos];
    }

    /** @param  array<string, mixed>  $retrato */
    private function compararComSimulacao(array $retrato): void
    {
        $this->secao('8. Comparação com a simulação local');

        try {
            $referencia = ReferenciaDaSimulacao::ler($this->option('referencia') ?: null);
        } catch (Throwable $e) {
            $this->avisos[] = 'sem referência da simulação: '.$e->getMessage();
            $this->warn($e->getMessage());

            return;
        }

        if (($referencia['codigo'] ?? null) !== ReferenciaDaSimulacao::hashDoCodigo()) {
            $this->avisos[] = 'a referência foi gerada com outro código: rode php artisan catalogo:simular-camada3 e repita';
        }

        $resultado = ReferenciaDaSimulacao::comparar($retrato, $referencia);

        if ($resultado['lado'] === null) {
            $this->bloqueios[] = $resultado['diferencas'][0];
            $this->warn($resultado['diferencas'][0]);

            return;
        }

        $this->line("Este banco foi comparado com o lado \"{$resultado['lado']}\" da simulação (gerada em {$referencia['gerada_em']}).");

        if ($resultado['diferencas'] === []) {
            $this->info('BATE: mundo demo, Loja Demo Apresentação e camada 3 iguais aos da simulação. A tabela antes × depois vale para este banco.');

            return;
        }

        $this->warn(count($resultado['diferencas']).' diferença(s) em relação à simulação:');
        foreach (array_slice($resultado['diferencas'], 0, 40) as $diferenca) {
            $this->line("  - {$diferenca}");
        }
        $this->avisos[] = 'o banco não bate com a simulação: a tabela antes × depois pode não valer (veja a seção 8)';
    }

    /** @param  array<string, int>  $linhas */
    private function compararLinhas(array $linhas): void
    {
        $this->secao('9. Linhas por tabela');
        $anterior = null;

        if ($arquivo = $this->option('linhas-de')) {
            $anterior = json_decode((string) @file_get_contents($arquivo), true)['linhas_por_tabela'] ?? null;
            if ($anterior === null) {
                $this->bloqueios[] = "{$arquivo} não tem linhas_por_tabela (salve o retrato com --linhas --salvar)";
            }
        }

        $diferentes = 0;
        $tabela = [];
        foreach (array_unique(array_merge(array_keys($linhas), array_keys($anterior ?? []))) as $nome) {
            $agora = $linhas[$nome] ?? null;
            $antes = $anterior === null ? null : ($anterior[$nome] ?? null);
            $igual = $anterior === null || $agora === $antes;
            $diferentes += $igual ? 0 : 1;
            $tabela[] = $anterior === null
                ? [$nome, $agora]
                : [$nome, $antes ?? '-', $agora ?? '-', $igual ? 'igual' : 'DIFERENTE'];
        }

        $this->table($anterior === null ? ['tabela', 'linhas'] : ['tabela', 'no retrato salvo', 'neste banco', ''], $tabela);

        if ($anterior !== null) {
            $diferentes === 0
                ? $this->info('Todas as tabelas têm o mesmo número de linhas do retrato salvo.')
                : $this->bloqueios[] = "{$diferentes} tabela(s) com número de linhas diferente do retrato salvo";
        }
    }

    private function concluir(): int
    {
        $this->secao('Resultado');

        foreach ($this->avisos as $aviso) {
            $this->warn("AVISO: {$aviso}");
        }
        foreach ($this->bloqueios as $bloqueio) {
            $this->error("BLOQUEIO: {$bloqueio}");
        }

        if ($this->bloqueios !== []) {
            $this->error('NÃO siga para a gravação.');

            return self::FAILURE;
        }

        $this->info($this->option('desde')
            ? 'Nenhum bloqueio. A verificação não gravou nada. Pare aqui e mostre esta saída (conferência pós-gravação).'
            : 'Nenhum bloqueio. Nada foi gravado. Pare aqui e mostre esta saída antes de gravar.');

        return self::SUCCESS;
    }

    private function secao(string $titulo): void
    {
        $this->newLine();
        $this->line("<options=bold>── {$titulo}</>");
    }

    /**
     * @param  array<string, array<string, mixed>>  $camada3
     * @return array<int, array<int, string>>
     */
    public static function linhasDaCamada3(array $camada3): array
    {
        $linhas = [];
        foreach ($camada3 as $chave => $linha) {
            $linhas[] = [
                str_replace('|', ' › ', $chave),
                $linha['vende'] ? 'sim' : 'não',
                $linha['disponivel'] ? $linha['n_lojas'].' lojas' : 'indisponível',
                $linha['disponivel'] ? self::faixa($linha['preco']) : $linha['motivo'],
                $linha['disponivel'] ? implode(' + ', $linha['filtros']) : '',
            ];
        }

        return $linhas;
    }

    /** @param  array{p25: float, mediana: float, p75: float}  $preco */
    public static function faixa(array $preco): string
    {
        return 'R$ '.implode(' / ', array_map(fn ($v) => number_format((float) $v, 2, ',', '.'), [$preco['p25'], $preco['mediana'], $preco['p75']]));
    }

    /** Raiz do repositório git que contém o caminho, ou null. */
    public static function repositorioQueContem(string $caminho): ?string
    {
        $dir = is_dir($caminho) ? $caminho : dirname($caminho);
        $dir = realpath($dir) ?: $dir;

        while ($dir !== '' && $dir !== dirname($dir)) {
            if (file_exists($dir.DIRECTORY_SEPARATOR.'.git')) {
                return $dir;
            }
            $dir = dirname($dir);
        }

        return null;
    }
}
