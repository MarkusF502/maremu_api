<?php

namespace App\Support\CatalogoMapeado;

use Database\Seeders\CatalogoMapeadoSeeder;
use RuntimeException;

/**
 * Referência gerada por `catalogo:simular-camada3`: o retrato do mundo demo
 * antes e depois do CatalogoMapeadoSeeder, num banco descartável.
 *
 * A verificação de produção compara o retrato da produção com o "antes" (sem
 * lojas do catálogo mapeado) ou com o "depois" (com as 14): se bater, a tabela
 * antes × depois da simulação vale para a produção.
 */
final class ReferenciaDaSimulacao
{
    public const ARQUIVO = 'data/catalogos_mapeados/simulacao-camada3.json';

    /** O que entra na comparação da camada 3. O giro fica de fora: ele muda com a data das vendas. */
    private const CAMPOS_CAMADA3 = ['vende', 'disponivel', 'motivo', 'n_lojas', 'origem_amostra', 'filtros', 'preco', 'margem'];

    /**
     * Arquivos cujo conteúdo define o resultado da simulação. Se algum mudar,
     * a referência precisa ser gerada de novo.
     *
     * @return string[] caminhos relativos à raiz do projeto
     */
    public static function arquivosDeOrigem(): array
    {
        $arquivos = [
            'database/seeders/DemoSeeder.php',
            'database/seeders/CatalogoMapeadoSeeder.php',
            'database/data/demo/premissas.php',
            'app/Services/Camada3MercadoService.php',
            'app/Services/OnboardingService.php',
            'app/Jobs/AgregarMetricasCategoria.php',
        ];

        foreach (glob(database_path(CatalogoMapeadoSeeder::PASTA.'/loja-*.json')) ?: [] as $json) {
            $arquivos[] = 'database/'.CatalogoMapeadoSeeder::PASTA.'/'.basename($json);
        }
        $arquivos[] = 'database/data/taxonomia.json';

        sort($arquivos);

        return $arquivos;
    }

    /** Hash do código de origem, sem diferença de fim de linha (CRLF/LF). */
    public static function hashDoCodigo(): string
    {
        $contexto = hash_init('sha256');
        foreach (self::arquivosDeOrigem() as $arquivo) {
            hash_update($contexto, $arquivo."\n".str_replace("\r\n", "\n", (string) file_get_contents(base_path($arquivo))));
        }

        return hash_final($contexto);
    }

    /** @return array<string, mixed> */
    public static function ler(?string $caminho = null): array
    {
        $caminho ??= database_path(self::ARQUIVO);

        if (! is_file($caminho)) {
            throw new RuntimeException("Referência da simulação não encontrada em {$caminho}. Rode php artisan catalogo:simular-camada3.");
        }

        return json_decode((string) file_get_contents($caminho), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Compara um retrato com a referência. Escolhe o lado pelo número de lojas
     * do catálogo mapeado no retrato: 0 = "antes"; o total do "depois" = "depois".
     *
     * @param  array<string, mixed>  $retrato
     * @param  array<string, mixed>  $referencia
     * @return array{lado: ?string, diferencas: string[]}
     */
    public static function comparar(array $retrato, array $referencia): array
    {
        $lojasCatalogo = (int) ($retrato['lojas']['demo_catalogo_maremu_demo'] ?? 0);
        $totalDepois = (int) ($referencia['depois']['lojas']['demo_catalogo_maremu_demo'] ?? -1);

        $lado = match (true) {
            $lojasCatalogo === 0 => 'antes',
            $lojasCatalogo === $totalDepois => 'depois',
            default => null,
        };

        if ($lado === null) {
            return ['lado' => null, 'diferencas' => [
                "o banco tem {$lojasCatalogo} lojas do catálogo mapeado: nem 0 (antes) nem {$totalDepois} (depois)",
            ]];
        }

        $esperado = $referencia[$lado];
        $diferencas = [];

        foreach (['mundo_demo', 'catalogo', 'consulente', 'consulente_catalogo'] as $secao) {
            self::diferencasEntre($secao, $esperado[$secao] ?? null, $retrato[$secao] ?? null, $diferencas);
        }

        $filtrar = fn (?array $linha) => $linha === null ? null : array_intersect_key($linha, array_flip(self::CAMPOS_CAMADA3));
        foreach (['camada3', 'camada3_catalogo'] as $secao) {
            $chaves = array_unique(array_merge(array_keys($esperado[$secao] ?? []), array_keys($retrato[$secao] ?? [])));
            sort($chaves);
            foreach ($chaves as $chave) {
                self::diferencasEntre(
                    $secao.'.'.str_replace('|', ' › ', $chave),
                    $filtrar($esperado[$secao][$chave] ?? null),
                    $filtrar($retrato[$secao][$chave] ?? null),
                    $diferencas,
                );
            }
        }

        return ['lado' => $lado, 'diferencas' => $diferencas];
    }

    /** @param  string[]  $diferencas */
    private static function diferencasEntre(string $caminho, mixed $esperado, mixed $obtido, array &$diferencas): void
    {
        if (is_array($esperado) && is_array($obtido) && ! array_is_list($esperado) && ! array_is_list($obtido)) {
            foreach (array_unique(array_merge(array_keys($esperado), array_keys($obtido))) as $chave) {
                self::diferencasEntre($caminho.'.'.$chave, $esperado[$chave] ?? null, $obtido[$chave] ?? null, $diferencas);
            }

            return;
        }

        if (self::normalizar($esperado) !== self::normalizar($obtido)) {
            $diferencas[] = sprintf('%s: simulação %s, banco %s', $caminho, self::mostrar($esperado), self::mostrar($obtido));
        }
    }

    /** Números como float arredondado: o JSON não distingue 10 de 10.0. */
    private static function normalizar(mixed $valor): mixed
    {
        if (is_int($valor) || is_float($valor)) {
            return round((float) $valor, 4);
        }
        if (is_array($valor)) {
            return array_map(self::normalizar(...), $valor);
        }

        return $valor;
    }

    private static function mostrar(mixed $valor): string
    {
        return $valor === null ? '(nada)' : json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
