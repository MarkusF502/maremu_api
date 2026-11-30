<?php

namespace App\Services;

use RuntimeException;

/**
 * CatalogoPecasRepository
 *
 * Leitura das peças de catálogo usadas na comparação por peça, direto dos
 * JSON anonimizados em database/data/catalogos_mapeados (uma loja fictícia
 * por arquivo). Nada vai para o banco: as lojas do catálogo não existem
 * como lojas do sistema.
 *
 * Cada peça sai com a descrição limpa, a categoria-pai, a sub-categoria, o
 * gênero, o preço praticado e `loja`, o identificador interno da loja de
 * origem (código loja-NN do arquivo). Esse identificador serve só para
 * contar lojas distintas: nunca sai da API nem vai para a IA (ver
 * AnonimizadorPecas).
 */
class CatalogoPecasRepository
{
    /** @var array<int, array{loja: string, descricao: string, categoria_pai: string, sub_categoria: string, genero: string, preco: float}>|null */
    private ?array $pecas = null;

    private ?string $versao = null;

    /** @param  string|null  $pasta  pasta absoluta; sem ela, database/{comparacao_peca.pasta} */
    public function __construct(private ?string $pasta = null) {}

    public function pasta(): string
    {
        return $this->pasta ??= database_path((string) config('comparacao_peca.pasta', 'data/catalogos_mapeados'));
    }

    /** @return string[] caminhos dos JSON, em ordem estável */
    public function arquivos(): array
    {
        $arquivos = glob($this->pasta().DIRECTORY_SEPARATOR.'loja-*.json') ?: [];
        sort($arquivos);

        return $arquivos;
    }

    /**
     * Os catálogos inteiros, como estão nos arquivos (para os testes de
     * anonimização). O resto do sistema usa pecas().
     *
     * @return array<int, array<string, mixed>>
     */
    public function catalogos(): array
    {
        $arquivos = $this->arquivos();

        if ($arquivos === []) {
            throw new RuntimeException('Nenhum catálogo de peças em '.$this->pasta().'.');
        }

        return array_map(function (string $arquivo): array {
            $dados = json_decode((string) file_get_contents($arquivo), true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($dados) || ! is_string($dados['loja'] ?? null) || ! is_array($dados['pecas'] ?? null)) {
                throw new RuntimeException(basename($arquivo).': catálogo fora do formato esperado.');
            }

            return $dados;
        }, $arquivos);
    }

    /**
     * Todas as peças com preço, na ordem dos arquivos e das peças.
     *
     * @return array<int, array{loja: string, descricao: string, categoria_pai: string, sub_categoria: string, genero: string, preco: float}>
     */
    public function pecas(): array
    {
        if ($this->pecas !== null) {
            return $this->pecas;
        }

        $pecas = [];

        foreach ($this->catalogos() as $catalogo) {
            foreach ($catalogo['pecas'] as $peca) {
                $preco = (float) ($peca['preco'] ?? 0);
                $descricao = trim((string) ($peca['descricao'] ?? ''));

                if ($preco <= 0 || $descricao === '') {
                    continue;
                }

                $pecas[] = [
                    'loja'          => (string) $catalogo['loja'],
                    'descricao'     => $descricao,
                    'categoria_pai' => (string) ($peca['categoria_pai'] ?? ''),
                    'sub_categoria' => (string) ($peca['sub_categoria'] ?? ''),
                    'genero'        => (string) ($peca['genero'] ?? ''),
                    'preco'         => round($preco, 2),
                ];
            }
        }

        return $this->pecas = $pecas;
    }

    /**
     * Versão dos catálogos: hash do conteúdo de todos os JSON. Muda quando
     * qualquer peça muda, o que invalida o cache da comparação.
     */
    public function versao(): string
    {
        if ($this->versao !== null) {
            return $this->versao;
        }

        $hashes = array_map(
            fn (string $arquivo) => basename($arquivo).':'.hash_file('sha256', $arquivo),
            $this->arquivos()
        );

        return $this->versao = substr(hash('sha256', implode("\n", $hashes)), 0, 16);
    }
}
