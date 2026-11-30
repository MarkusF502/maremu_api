<?php

namespace App\Services;

/**
 * AnonimizadorPecas
 *
 * Intermediário entre o catálogo de peças e a IA. Monta a lista enviada com
 * só três campos por peça: um identificador aleatório desta requisição, a
 * descrição limpa e a sub-categoria. Nunca o preço (a IA escolhe pela peça,
 * não pelo preço, e assim não há circularidade com a faixa), nem a loja, nem
 * o identificador interno dela, nem o nome fictício, nem link. O preço fica
 * no mapa do servidor, para a faixa e para a lista mostrada ao lojista.
 *
 * Os identificadores mudam a cada chamada de anonimizar(); o mapa de volta
 * (identificador → peça com a loja) fica só no servidor, no retorno do
 * método, e nunca é serializado para a IA nem para o frontend.
 *
 * As descrições do catálogo já foram limpas na coleta (ver
 * CatalogoPecasAnonimizacaoTest). Mesmo assim, limpar() tira de novo links,
 * domínios, e-mails, @perfis, símbolos de marca e os termos bloqueados da
 * configuração (comparacao_peca.termos_bloqueados e _extra), como rede de
 * segurança. A lista versionada não tem nome real; nomes reais, se for
 * preciso, entram por COMPARACAO_PECA_TERMOS_BLOQUEADOS, fora do repositório.
 */
class AnonimizadorPecas
{
    /** Alfabeto dos identificadores: sem 0/o, 1/l/i, para a IA não confundir. */
    private const ALFABETO = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const TAMANHO_ID = 6;

    /** @var string[] termos em minúsculas, os mais longos primeiro */
    private array $termos;

    /** @param  string[]|null  $termos  sem eles, os da configuração */
    public function __construct(?array $termos = null)
    {
        $termos ??= array_merge(
            (array) config('comparacao_peca.termos_bloqueados', []),
            (array) config('comparacao_peca.termos_bloqueados_extra', []),
        );

        $termos = array_values(array_unique(array_filter(array_map(
            fn ($termo) => mb_strtolower(trim((string) $termo)),
            $termos
        ))));
        usort($termos, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $this->termos = $termos;
    }

    /**
     * Lista anônima para a IA e o mapa de volta (só no servidor).
     *
     * @param  array<int, array{loja: string, descricao: string, sub_categoria: string, preco: float}>  $pecas
     * @return array{
     *   candidatas: array<int, array{id: string, descricao: string, sub_categoria: string}>,
     *   mapa: array<string, array{loja: string, descricao: string, sub_categoria: string, preco: float}>,
     * }
     */
    public function anonimizar(array $pecas): array
    {
        $candidatas = [];
        $mapa = [];

        foreach (array_values($pecas) as $peca) {
            do {
                $id = $this->novoId();
            } while (isset($mapa[$id]));

            $descricao = $this->limpar((string) $peca['descricao']);

            // Descrição que ficou vazia na limpeza não serve para comparar.
            if ($descricao === '') {
                continue;
            }

            $peca['descricao'] = $descricao;
            $mapa[$id] = $peca;
            $candidatas[] = [
                'id'            => $id,
                'descricao'     => $descricao,
                'sub_categoria' => (string) $peca['sub_categoria'],
            ];
        }

        return ['candidatas' => $candidatas, 'mapa' => $mapa];
    }

    /**
     * Tira de um texto livre o que pode identificar uma loja ou marca: links,
     * domínios, e-mails, @perfis, ®/™/© e os termos bloqueados.
     */
    public function limpar(string $texto): string
    {
        $padroes = [
            '~\b(?:https?://|www\.)\S+~iu',                      // links
            '~\S+@\S+\.\S+~u',                                   // e-mails
            '~@[\p{L}\p{N}_.]+~u',                               // @perfis
            '~\b[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.(?:com|net|org|store|shop|online|site|loja)(?:\.br)?\b~iu', // domínios
            '~[®™©]~u',
        ];

        $texto = preg_replace($padroes, ' ', $texto) ?? '';

        foreach ($this->termos as $termo) {
            $texto = preg_replace(
                '/(?<![\p{L}\p{N}])'.preg_quote($termo, '/').'(?![\p{L}\p{N}])/iu',
                ' ',
                $texto
            ) ?? '';
        }

        // Espaços e pontuação que sobraram nas bordas ou repetidos.
        $texto = preg_replace('/\s+/u', ' ', $texto) ?? '';
        $texto = preg_replace('/\s+([,.;:!?])/u', '$1', $texto) ?? '';

        return trim($texto, " \t\n\r\0\x0B-–—|,.;:");
    }

    private function novoId(): string
    {
        $id = '';
        $max = strlen(self::ALFABETO) - 1;

        for ($i = 0; $i < self::TAMANHO_ID; $i++) {
            $id .= self::ALFABETO[random_int(0, $max)];
        }

        return $id;
    }
}
