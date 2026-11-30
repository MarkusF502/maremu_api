<?php

namespace Tests\Feature;

use App\Services\AnonimizadorPecas;
use App\Services\CatalogoPecasRepository;
use Tests\Concerns\LeArquivosPrivadosDaPesquisa;
use Tests\TestCase;

/**
 * O que vai para a IA na comparação por peça: só identificador aleatório,
 * descrição limpa, sub-categoria e preço. Nunca a loja, o identificador
 * interno dela, o nome fictício, link, e-mail ou perfil.
 */
class AnonimizadorPecasTest extends TestCase
{
    use LeArquivosPrivadosDaPesquisa;

    /** @return array{candidatas: array, mapa: array} o catálogo inteiro anonimizado */
    private function catalogoAnonimizado(): array
    {
        return app(AnonimizadorPecas::class)->anonimizar(app(CatalogoPecasRepository::class)->pecas());
    }

    public function test_cada_candidata_leva_so_id_descricao_e_sub_categoria(): void
    {
        $candidatas = $this->catalogoAnonimizado()['candidatas'];

        $this->assertCount(777, $candidatas);

        foreach ($candidatas as $candidata) {
            $this->assertSame(['id', 'descricao', 'sub_categoria'], array_keys($candidata));
            $this->assertMatchesRegularExpression('/^[a-z2-9]{6}$/', $candidata['id']);
        }
    }

    /**
     * Nenhum preço sai para a IA, nem como número com cara de preço. As
     * descrições do catálogo só têm números de peça ("100% linho", "manga
     * 3/4", "tamanhos 4 ao 10"), nunca decimais nem R$.
     */
    public function test_nenhum_preco_nem_numero_com_cara_de_preco_sai_no_payload(): void
    {
        $anonima = $this->catalogoAnonimizado();
        $json = json_encode($anonima['candidatas'], JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('preco', mb_strtolower($json));
        $this->assertStringNotContainsString('preço', mb_strtolower($json));
        $this->assertStringNotContainsString('r$', mb_strtolower($json));
        $this->assertDoesNotMatchRegularExpression('/\d+[.,]\d{1,2}(?!\d)/', $json, 'Número decimal no payload.');

        foreach ($anonima['candidatas'] as $candidata) {
            // Todo valor é texto: nenhum número solto.
            foreach ($candidata as $campo => $valor) {
                $this->assertIsString($valor, "Campo {$campo} não é texto.");
            }

            // Fora a descrição (texto da peça) e o id, nenhum dígito.
            $this->assertDoesNotMatchRegularExpression('/\d/', $candidata['sub_categoria']);

            // O preço desta peça, em qualquer formato com centavos, não aparece.
            $preco = (float) $anonima['mapa'][$candidata['id']]['preco'];
            foreach ([sprintf('%.2f', $preco), str_replace('.', ',', sprintf('%.2f', $preco)), number_format($preco, 2, ',', '.')] as $formato) {
                $this->assertStringNotContainsString($formato, json_encode($candidata, JSON_UNESCAPED_UNICODE));
            }
        }
    }

    public function test_nenhum_identificador_interno_nome_de_loja_ou_url_sai_no_payload(): void
    {
        $json = mb_strtolower(json_encode($this->catalogoAnonimizado()['candidatas'], JSON_UNESCAPED_UNICODE));
        $catalogos = app(CatalogoPecasRepository::class)->catalogos();

        $this->assertDoesNotMatchRegularExpression('/loja-\d+/', $json, 'O identificador interno da loja saiu no payload.');
        $this->assertStringNotContainsString('mapead', $json, 'O nome fictício da loja saiu no payload.');
        $this->assertStringNotContainsString('"loja"', $json);
        $this->assertStringNotContainsString('http', $json);
        $this->assertStringNotContainsString('www.', $json);
        $this->assertDoesNotMatchRegularExpression('/\S+@\S+/', $json);

        foreach ($catalogos as $catalogo) {
            $this->assertStringNotContainsString(mb_strtolower($catalogo['nome_ficticio']), $json);
        }
    }

    /**
     * Com a tabela privada da pesquisa na máquina, nenhum nome de loja real
     * nem domínio dela aparece no que vai para a IA.
     */
    public function test_payload_nao_tem_nome_real_nem_dominio_da_tabela_privada(): void
    {
        $proibidos = $this->termosDaTabelaPrivada();

        if ($proibidos === null) {
            $this->markTestSkipped('Tabela privada da pesquisa não está nesta máquina.');
        }

        $json = json_encode($this->catalogoAnonimizado()['candidatas'], JSON_UNESCAPED_UNICODE);

        foreach ($proibidos as $termo) {
            $this->assertFalse($this->citaTermo($json, $termo), 'O payload cita um nome ou domínio da tabela privada.');
        }
    }

    public function test_identificadores_mudam_a_cada_requisicao_e_o_mapa_volta_para_a_peca(): void
    {
        $primeira = $this->catalogoAnonimizado();
        $segunda = $this->catalogoAnonimizado();

        $ids1 = array_column($primeira['candidatas'], 'id');
        $ids2 = array_column($segunda['candidatas'], 'id');

        $this->assertCount(count($ids1), array_unique($ids1), 'Identificador repetido na mesma requisição.');
        $this->assertLessThan(10, count(array_intersect($ids1, $ids2)), 'Os identificadores não mudaram entre requisições.');

        foreach ($primeira['candidatas'] as $candidata) {
            $peca = $primeira['mapa'][$candidata['id']];
            $this->assertMatchesRegularExpression('/^loja-\d{2}$/', $peca['loja']);
            $this->assertSame($candidata['descricao'], $peca['descricao']);
            // O preço fica só no mapa do servidor.
            $this->assertIsFloat($peca['preco']);
            $this->assertGreaterThan(0, $peca['preco']);
        }
    }

    public function test_limpar_tira_links_dominios_emails_perfis_simbolos_e_termos_bloqueados(): void
    {
        $anonimizador = new AnonimizadorPecas(['loja oficial', 'oficial', 'termo bloqueado']);

        $this->assertSame(
            'Vestido midi linho',
            $anonimizador->limpar('Vestido midi linho https://exemplo.com.br/p/123 www.exemplo.com')
        );
        $this->assertSame('Camisa de linho', $anonimizador->limpar('Camisa de linho exemplo.com.br'));
        $this->assertSame('Camisa de linho', $anonimizador->limpar('Camisa de linho contato@exemplo.com.br'));
        $this->assertSame('Camisa de linho', $anonimizador->limpar('Camisa de linho @perfil.exemplo'));
        $this->assertSame('Camisa de linho', $anonimizador->limpar('Camisa® de linho™'));
        $this->assertSame('Saia longa', $anonimizador->limpar('Saia longa - Loja Oficial'));
        $this->assertSame('Saia longa plissada', $anonimizador->limpar('Saia TERMO BLOQUEADO longa plissada'));
        // Termo bloqueado só como palavra inteira: "oficialmente" fica.
        $this->assertSame('Saia oficialmente longa', $anonimizador->limpar('Saia oficialmente longa'));
    }

    public function test_termos_extras_vem_da_variavel_de_ambiente_e_nao_do_repositorio(): void
    {
        config(['comparacao_peca.termos_bloqueados_extra' => ['Nome Inventado']]);

        $this->assertSame('Blusa de seda', app(AnonimizadorPecas::class)->limpar('Blusa de seda nome inventado'));
    }

    public function test_descricao_que_fica_vazia_na_limpeza_nao_vai_para_a_ia(): void
    {
        $resultado = (new AnonimizadorPecas(['oficial']))->anonimizar([
            ['loja' => 'loja-90', 'descricao' => 'Oficial', 'sub_categoria' => 'Geral', 'preco' => 10.0],
            ['loja' => 'loja-90', 'descricao' => 'Blusa', 'sub_categoria' => 'Geral', 'preco' => 20.0],
        ]);

        $this->assertCount(1, $resultado['candidatas']);
        $this->assertSame('Blusa', $resultado['candidatas'][0]['descricao']);
    }
}
