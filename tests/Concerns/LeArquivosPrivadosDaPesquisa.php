<?php

namespace Tests\Concerns;

/**
 * Lê, em tempo de teste, os arquivos privados da pesquisa
 * (~/maremu-pesquisa, fora do repositório) para conferir que nenhum nome de
 * loja real, domínio ou link chegou ao repositório ou ao que vai para a IA.
 * Nenhum termo proibido fica versionado: todos vêm desses arquivos.
 */
trait LeArquivosPrivadosDaPesquisa
{
    protected function pastaPrivadaDaPesquisa(): ?string
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE');

        return $home ? $home.DIRECTORY_SEPARATOR.'maremu-pesquisa' : null;
    }

    /**
     * Nomes reais e domínios da tabela privada (fontes.md), em minúsculas, ou
     * null quando a tabela não está nesta máquina.
     *
     * @return string[]|null
     */
    protected function termosDaTabelaPrivada(): ?array
    {
        $base = $this->pastaPrivadaDaPesquisa();
        $fontes = $base ? $base.DIRECTORY_SEPARATOR.'fontes.md' : null;

        if ($fontes === null || ! is_file($fontes)) {
            return null;
        }

        $texto = (string) file_get_contents($fontes);
        $proibidos = [];

        // Nome real: terceira coluna das linhas "| loja-NN | rodada | nome real | ...".
        preg_match_all('/^\|\s*loja-\d+\s*\|\s*\d+\s*\|\s*([^|]+?)\s*\|/mu', $texto, $nomes);
        foreach ($nomes[1] as $nome) {
            foreach (preg_split('/\s*[()]\s*/u', $nome) as $parte) {
                if (mb_strlen(trim($parte)) >= 3) {
                    $proibidos[] = mb_strtolower(trim($parte));
                }
            }
        }

        // Links e domínios citados em qualquer parte da tabela.
        preg_match_all('#(?:https?://)?(?:www\.)?([a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:com\.br|com|net|store|online))#i', $texto, $links);
        foreach ($links[1] as $dominio) {
            $proibidos[] = mb_strtolower($dominio);
            $proibidos[] = mb_strtolower(explode('.', $dominio)[0]);
        }

        $this->assertNotEmpty($nomes[1], 'A tabela privada não tem as linhas esperadas.');

        return array_values(array_unique($proibidos));
    }

    /** O texto cita o termo como palavra inteira (sem pegar pedaço de palavra)? */
    protected function citaTermo(string $texto, string $termo): bool
    {
        return (bool) preg_match(
            '/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower($termo), '/').'(?![\p{L}\p{N}])/u',
            mb_strtolower($texto)
        );
    }
}
