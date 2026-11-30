<?php

namespace Tests\Feature;

use App\Services\CatalogoPecasRepository;
use Tests\Concerns\LeArquivosPrivadosDaPesquisa;
use Tests\TestCase;

/**
 * Anonimização dos JSON do catálogo de peças (database/data/catalogos_mapeados)
 * e leitura pelo CatalogoPecasRepository.
 *
 * Adaptado de CatalogoMapeadoSeederTest (branch catalogos-mapeados) sem
 * depender do seeder: as lojas do catálogo não vão para o banco, só os JSON
 * são lidos pela comparação por peça.
 */
class CatalogoPecasAnonimizacaoTest extends TestCase
{
    use LeArquivosPrivadosDaPesquisa;

    private const CAMPOS_DO_CATALOGO = [
        'loja', 'nome_ficticio', 'segmento',
        'posicionamento', 'posicionamento_estimado', 'criterio_posicionamento',
        'faixa_faturamento', 'faixa_faturamento_origem',
        'preco', 'pecas',
    ];

    private const CAMPOS_DA_PECA = ['descricao', 'categoria_pai', 'sub_categoria', 'genero', 'preco'];

    private function repositorio(): CatalogoPecasRepository
    {
        return app(CatalogoPecasRepository::class);
    }

    // ─── anonimização dos JSON ───────────────────────────────────────────

    /**
     * Quando a tabela privada da pesquisa (~/maremu-pesquisa/fontes.md) está
     * na máquina, nenhum nome de loja real nem link listado nela pode
     * aparecer nos JSON versionados.
     */
    public function test_json_do_repositorio_nao_tem_nome_nem_link_da_tabela_privada(): void
    {
        $proibidos = $this->termosDaTabelaPrivada();

        if ($proibidos === null) {
            $this->markTestSkipped('Tabela privada da pesquisa não está nesta máquina.');
        }

        foreach ($this->repositorio()->arquivos() as $arquivo) {
            $conteudo = (string) file_get_contents($arquivo);

            foreach ($proibidos as $termo) {
                $this->assertFalse(
                    $this->citaTermo($conteudo, $termo),
                    basename($arquivo).' cita um nome ou link da tabela privada.'
                );
            }

            $this->assertStringNotContainsString('http', mb_strtolower($conteudo), basename($arquivo).' tem link.');
        }
    }

    /**
     * As descrições limpas, peça a peça, contra os catálogos privados da
     * pesquisa (~/maremu-pesquisa/catalogos):
     *
     *   - nome real e domínios (links consultados e url de cada peça) de cada
     *     catálogo privado não aparecem em nenhuma descrição;
     *   - toda palavra de toda descrição está no vocabulário permitido usado na
     *     limpeza (scripts/vocabulario.txt). Marca de terceiro, nome de modelo ou
     *     nome de loja que escapasse da limpeza ficaria fora dele;
     *   - nenhuma palavra que a limpeza tirou de uma descrição original (e que
     *     não é do vocabulário) volta em outra descrição.
     */
    public function test_descricoes_limpas_nao_tem_marca_nem_nome_de_loja_dos_arquivos_privados(): void
    {
        $base = $this->pastaPrivadaDaPesquisa();
        $privados = $base ? (glob($base.DIRECTORY_SEPARATOR.'catalogos'.DIRECTORY_SEPARATOR.'loja-*.json') ?: []) : [];
        $vocabulario = $base ? $base.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'vocabulario.txt' : null;

        if ($privados === [] || $vocabulario === null || ! is_file($vocabulario)) {
            $this->markTestSkipped('Catálogos privados da pesquisa não estão nesta máquina.');
        }

        $palavras = function (string $texto): array {
            preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($texto), $m);

            return array_values(array_filter($m[0], fn ($w) => ! ctype_digit($w)));
        };

        $permitidas = array_fill_keys($palavras((string) file_get_contents($vocabulario)), true);

        $nomes = [];
        $removidas = [];
        foreach ($privados as $arquivo) {
            $catalogo = json_decode((string) file_get_contents($arquivo), true, flags: JSON_THROW_ON_ERROR);

            foreach (preg_split('/\s*[()]\s*/u', (string) $catalogo['nome_real']) as $parte) {
                if (mb_strlen(trim($parte)) >= 3) {
                    $nomes[] = mb_strtolower(trim($parte));
                }
            }

            $urls = array_merge($catalogo['links_consultados'] ?? [], array_column($catalogo['pecas'], 'url'));
            foreach ($urls as $url) {
                $host = parse_url(str_contains((string) $url, '//') ? (string) $url : '//'.$url, PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $host = preg_replace('/^www\./', '', mb_strtolower($host));
                    $nomes[] = $host;
                    $nomes[] = explode('.', $host)[0];
                }
            }

            foreach ($catalogo['pecas'] as $peca) {
                $limpa = array_fill_keys($palavras($peca['descricao_limpa']), true);
                foreach ($palavras($peca['descricao_original']) as $palavra) {
                    if (mb_strlen($palavra) >= 3 && ! isset($limpa[$palavra]) && ! isset($permitidas[$palavra])) {
                        $removidas[$palavra] = true;
                    }
                }
            }
        }

        $nomes = array_unique($nomes);
        $this->assertCount(16, $privados, 'Os catálogos privados não são os esperados.');
        $this->assertNotEmpty($removidas, 'A limpeza não tirou nada das descrições originais?');

        $pecas = 0;
        foreach ($this->repositorio()->catalogos() as $catalogo) {
            foreach ($catalogo['pecas'] as $indice => $peca) {
                $pecas++;
                $onde = $catalogo['loja'].' peça '.$indice;
                $descricao = mb_strtolower($peca['descricao']);

                foreach ($nomes as $nome) {
                    $this->assertFalse(
                        $this->citaTermo($descricao, $nome),
                        $onde.': a descrição cita nome ou domínio de loja dos arquivos privados.'
                    );
                }

                foreach ($palavras($descricao) as $palavra) {
                    $this->assertArrayNotHasKey($palavra, $removidas, $onde.': a descrição tem palavra que a limpeza tirou de outra peça.');
                    $this->assertArrayHasKey($palavra, $permitidas, $onde.': a descrição tem palavra fora do vocabulário permitido.');
                }
            }
        }

        $this->assertSame(778, $pecas);
    }

    public function test_json_tem_so_os_campos_previstos(): void
    {
        foreach ($this->repositorio()->catalogos() as $catalogo) {
            $this->assertSame(self::CAMPOS_DO_CATALOGO, array_keys($catalogo), $catalogo['loja'].' tem campos fora do previsto.');
            $this->assertMatchesRegularExpression('/^loja-\d{2}$/', $catalogo['loja']);
            $this->assertStringContainsString('Mapead', $catalogo['nome_ficticio']);
            $this->assertArrayNotHasKey('nome_real', $catalogo);
            $this->assertArrayNotHasKey('cidade', $catalogo);

            foreach ($catalogo['pecas'] as $peca) {
                $this->assertSame(self::CAMPOS_DA_PECA, array_keys($peca));
                $this->assertGreaterThan(0, $peca['preco']);
            }
        }
    }

    /**
     * A lista de termos bloqueados do repositório não pode conter nome real:
     * ela é pública. Os nomes reais vêm da tabela privada em tempo de teste.
     */
    public function test_lista_de_termos_bloqueados_nao_tem_nome_real(): void
    {
        $proibidos = $this->termosDaTabelaPrivada();

        if ($proibidos === null) {
            $this->markTestSkipped('Tabela privada da pesquisa não está nesta máquina.');
        }

        $lista = implode("\n", config('comparacao_peca.termos_bloqueados'));
        $arquivo = (string) file_get_contents(config_path('comparacao_peca.php'));

        foreach ($proibidos as $termo) {
            $this->assertFalse($this->citaTermo($lista, $termo), 'A lista de termos bloqueados cita um nome da tabela privada.');
            $this->assertFalse($this->citaTermo($arquivo, $termo), 'config/comparacao_peca.php cita um nome da tabela privada.');
        }
    }

    // ─── leitura ─────────────────────────────────────────────────────────

    /**
     * 778 peças nos JSON; uma (loja-08, peça 42) ficou com a descrição vazia
     * na limpeza da coleta e não serve para comparar, então o repositório a
     * deixa de fora.
     */
    public function test_repositorio_le_as_pecas_com_descricao_e_a_loja_de_origem(): void
    {
        $pecas = $this->repositorio()->pecas();

        $this->assertCount(777, $pecas);
        $this->assertCount(14, array_unique(array_column($pecas, 'loja')));

        foreach ($pecas as $peca) {
            $this->assertSame(['loja', 'descricao', 'categoria_pai', 'sub_categoria', 'genero', 'preco'], array_keys($peca));
            $this->assertMatchesRegularExpression('/^loja-\d{2}$/', $peca['loja']);
            $this->assertNotSame('', $peca['descricao']);
            $this->assertIsFloat($peca['preco']);
            $this->assertGreaterThan(0, $peca['preco']);
        }
    }

    public function test_versao_muda_quando_um_catalogo_muda(): void
    {
        $pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'catalogo-pecas-'.bin2hex(random_bytes(4));
        mkdir($pasta);

        try {
            $catalogo = ['loja' => 'loja-90', 'pecas' => [
                ['descricao' => 'Camisa de linho', 'categoria_pai' => 'Camisetas e tops', 'sub_categoria' => 'Geral', 'genero' => 'masculino', 'preco' => 100.0],
            ]];
            file_put_contents($pasta.'/loja-90.json', json_encode($catalogo));
            $antes = (new CatalogoPecasRepository($pasta))->versao();

            $this->assertSame($antes, (new CatalogoPecasRepository($pasta))->versao(), 'A versão não é estável.');

            $catalogo['pecas'][0]['preco'] = 110.0;
            file_put_contents($pasta.'/loja-90.json', json_encode($catalogo));

            $this->assertNotSame($antes, (new CatalogoPecasRepository($pasta))->versao());
        } finally {
            array_map('unlink', glob($pasta.'/*') ?: []);
            rmdir($pasta);
        }
    }
}
