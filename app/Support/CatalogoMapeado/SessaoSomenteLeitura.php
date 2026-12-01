<?php

namespace App\Support\CatalogoMapeado;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Põe a sessão do banco em modo somente leitura, para que nenhuma escrita
 * passe nem por engano: o próprio banco a recusa.
 *
 *  - pgsql:  SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY
 *  - mysql:  SET SESSION TRANSACTION READ ONLY
 *  - sqlite: PRAGMA query_only = ON
 *
 * `sair()` desfaz, para a conexão poder ser reaproveitada no mesmo processo
 * (os testes usam a mesma conexão antes e depois).
 */
final class SessaoSomenteLeitura
{
    private bool $confirmada = false;

    public function __construct(private readonly Connection $conexao) {}

    public function entrar(): void
    {
        match ($this->driver()) {
            'pgsql' => $this->conexao->statement('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY'),
            'mysql', 'mariadb' => $this->conexao->statement('SET SESSION TRANSACTION READ ONLY'),
            'sqlite' => $this->conexao->statement('PRAGMA query_only = ON'),
            default => throw new RuntimeException('Driver sem modo somente leitura conhecido: '.$this->driver()),
        };

        $this->confirmada = $this->ativa();

        if (! $this->confirmada) {
            throw new RuntimeException('O banco não confirmou o modo somente leitura.');
        }
    }

    public function sair(): void
    {
        match ($this->driver()) {
            'pgsql' => $this->conexao->statement('SET SESSION CHARACTERISTICS AS TRANSACTION READ WRITE'),
            'mysql', 'mariadb' => $this->conexao->statement('SET SESSION TRANSACTION READ WRITE'),
            'sqlite' => $this->conexao->statement('PRAGMA query_only = OFF'),
            default => null,
        };
    }

    /** O banco diz que a sessão está somente leitura? */
    public function ativa(): bool
    {
        $valor = match ($this->driver()) {
            'pgsql' => $this->conexao->selectOne('SELECT current_setting(\'default_transaction_read_only\') AS v')->v,
            'mysql', 'mariadb' => $this->conexao->selectOne('SELECT @@SESSION.transaction_read_only AS v')->v,
            'sqlite' => $this->conexao->selectOne('PRAGMA query_only')->query_only,
            default => null,
        };

        return in_array(strtolower((string) $valor), ['on', '1', 'true'], true);
    }

    public function confirmada(): bool
    {
        return $this->confirmada;
    }

    public function versaoDoServidor(): ?string
    {
        return match ($this->driver()) {
            'pgsql' => $this->conexao->selectOne('SHOW server_version')->server_version,
            'mysql', 'mariadb' => $this->conexao->selectOne('SELECT VERSION() AS v')->v,
            'sqlite' => $this->conexao->selectOne('SELECT sqlite_version() AS v')->v,
            default => null,
        };
    }

    private function driver(): string
    {
        return $this->conexao->getDriverName();
    }
}
