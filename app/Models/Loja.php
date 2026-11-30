<?php

namespace App\Models;

use App\Models\Categoria;
use App\Models\Produto;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Loja extends Model
{
    use HasFactory, HasUuids;

    /** Loja cadastrada por um lojista. */
    public const ORIGEM_REAL = 'real';

    /** Loja sintética do DemoSeeder (@maremu.demo). */
    public const ORIGEM_DEMO_SINTETICO = 'demo_sintetico';

    /** Loja do CatalogoMapeadoSeeder (@catalogo.maremu.demo): preços reais de catálogos. */
    public const ORIGEM_CATALOGO_MAPEADO = 'catalogo_mapeado';

    /** @var string[] */
    public const ORIGENS = [self::ORIGEM_REAL, self::ORIGEM_DEMO_SINTETICO, self::ORIGEM_CATALOGO_MAPEADO];

    /**
     * Defaults do banco, para o modelo recém-criado já ter os valores que a
     * camada 3 lê, sem precisar de refresh().
     */
    protected $attributes = [
        'origem_dados'     => self::ORIGEM_REAL,
        'entra_na_amostra' => true,
    ];

    protected $fillable = [
        'user_id',
        'nome',
        'posicionamento',
        'regime_tributario',
        'faturamento_medio_mensal',
        'custo_fixo_mensal',
        'custo_fixo_origem',
        'margem_lucro_desejada',
        'aliquota_efetiva',
        'aliquota_origem',
        'volume_vendas_esperado',
    ];

    /**
     * `is_demo`, `origem_dados` e `entra_na_amostra` não entram em `$fillable`:
     * nenhuma rota pode marcar uma loja como demonstração nem tirá-la da
     * amostra. Seeders e testes atribuem o valor direto (ver definirOrigem()).
     */
    protected $casts = [
        'is_demo'                  => 'boolean',
        'entra_na_amostra'         => 'boolean',
        'faturamento_medio_mensal' => 'decimal:2',
        'custo_fixo_mensal'        => 'decimal:2',
        'margem_lucro_desejada'    => 'decimal:4',
        'aliquota_efetiva'         => 'decimal:4',
        'volume_vendas_esperado'   => 'integer',
    ];

    /**
     * Grava a origem dos dados e mantém `is_demo` coerente com ela: verdadeiro
     * nas duas origens de demonstração, falso na real. Não salva.
     */
    public function definirOrigem(string $origem): static
    {
        if (! in_array($origem, self::ORIGENS, true)) {
            throw new \InvalidArgumentException("Origem de dados desconhecida: {$origem}.");
        }

        $this->origem_dados = $origem;
        $this->is_demo = $origem !== self::ORIGEM_REAL;

        return $this;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function canais(): HasMany
    {
        return $this->hasMany(CanalVendaLoja::class);
    }

    public function canaisAtivos(): HasMany
    {
        return $this->hasMany(CanalVendaLoja::class)->where('ativo', true);
    }

    public function categorias(): HasMany
    {
        return $this->hasMany(Categoria::class);
    }

    public function produtos(): HasMany
    {
        return $this->hasMany(Produto::class);
    }
}