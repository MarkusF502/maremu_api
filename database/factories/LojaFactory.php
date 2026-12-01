<?php

namespace Database\Factories;

use App\Models\Loja;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Loja>
 */
class LojaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id'                  => User::factory(),
            'nome'                     => $this->faker->company(),
            'posicionamento'           => $this->faker->randomElement(['popular', 'medio', 'premium']),
            'regime_tributario'        => 'simples_nacional',
            'faturamento_medio_mensal' => $this->faker->numberBetween(10000, 50000),
            'custo_fixo_mensal'        => $this->faker->numberBetween(2000, 8000),
            'margem_lucro_desejada'    => $this->faker->randomFloat(2, 0.25, 0.50),
            'aliquota_efetiva'         => $this->faker->randomFloat(3, 0.06, 0.12),
            'volume_vendas_esperado'   => $this->faker->numberBetween(100, 500),
        ];
    }

    /**
     * Loja de demonstração sintética (a do DemoSeeder). Como `is_demo` e
     * `origem_dados` ficam fora de `$fillable`, o estado atribui o valor direto
     * no modelo antes de ele ser gravado.
     */
    public function demo(): static
    {
        return $this->origem(Loja::ORIGEM_DEMO_SINTETICO);
    }

    /** Loja de uma origem de dados (real, demo_sintetico ou catalogo_mapeado). */
    public function origem(string $origem): static
    {
        return $this->afterMaking(function (Loja $loja) use ($origem): void {
            $loja->definirOrigem($origem);
        });
    }

    /** Loja que nunca entra na amostra da camada 3 de outra loja. */
    public function foraDaAmostra(): static
    {
        return $this->afterMaking(function (Loja $loja): void {
            $loja->entra_na_amostra = false;
        });
    }
}
